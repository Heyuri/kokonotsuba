<?php

namespace Kokonotsuba\Modules\antiFlood;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\ip\ipNetwork;

/**
 * Per-poster and per-board post rates, read off the posts table. A poster is matched on address,
 * IPv6 /64 and visitor token (floodPoster).
 *
 * Deleted posts still count, so cleaning up a flood does not hand the flooder a fresh allowance.
 * Times are UTC 'Y-m-d H:i:s' strings, as posts.root is.
 */
class floodRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable,
		private readonly string $fileTable
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableName($fileTable);
	}

	/**
	 * Whether this poster posted on the board at or after $since.
	 *
	 * @param int         $boardUid Board uid.
	 * @param floodPoster $poster   Address, /64 and token to match.
	 * @param string      $since    UTC 'Y-m-d H:i:s'.
	 * @param bool        $withFile Only posts carrying an attachment.
	 * @param bool        $opOnly   Only thread openers.
	 * @return bool
	 */
	public function postedSince(int $boardUid, floodPoster $poster, string $since, bool $withFile = false, bool $opOnly = false): bool {
		$query = $this->postsFromSince($boardUid, $poster, $since);

		// thread openers only
		if ($opOnly) {
			$query->where('p.is_op', 1);
		}

		// posts carrying an attachment only
		if ($withFile) {
			$query->whereExists($this->filesOfPost($query));
		}

		return $query->exists();
	}

	/**
	 * Posts from this poster on the board since $since.
	 *
	 * @param int         $boardUid Board uid.
	 * @param floodPoster $poster   Address, /64 and token to match.
	 * @param string      $since    UTC 'Y-m-d H:i:s'.
	 * @return int
	 */
	public function countPostsFrom(int $boardUid, floodPoster $poster, string $since): int {
		// matching posts counted
		return $this->postsFromSince($boardUid, $poster, $since)->count();
	}

	/** Every post on the board since $since, for surge detection. */
	public function countBoardPosts(int $boardUid, string $since): int {
		// board posts in the window
		return $this->postsSince($boardUid, $since)->count();
	}

	/**
	 * Posts ("p") on a board at or after $since.
	 *
	 * @param int    $boardUid Board uid.
	 * @param string $since    UTC 'Y-m-d H:i:s'.
	 * @return queryBuilder
	 */
	private function postsSince(int $boardUid, string $since): queryBuilder {
		// board and time window
		return $this->from($this->table, 'p')
			->where('p.boardUID', $boardUid)
			->where('p.root', '>=', $since);
	}

	/**
	 * Posts ("p") from this poster on a board at or after $since.
	 *
	 * @param int         $boardUid Board uid.
	 * @param floodPoster $poster   Address, /64 and token to match.
	 * @param string      $since    UTC 'Y-m-d H:i:s'.
	 * @return queryBuilder
	 */
	private function postsFromSince(int $boardUid, floodPoster $poster, string $since): queryBuilder {
		// window narrowed to anything that identifies the poster
		return $this->postsSince($boardUid, $since)->whereExpr($this->posterMatch($poster));
	}

	/**
	 * (host IN forms OR host's /64 = poster's /64 OR visitor_token_hash = poster's token).
	 * The /64 and token arms are left out when the poster has none.
	 *
	 * @param floodPoster $poster Poster to match.
	 * @return conditionGroup
	 */
	private function posterMatch(floodPoster $poster): conditionGroup {
		// the address, in either stored form
		$match = (new conditionGroup())->whereIn('p.host', $poster->hostForms);

		// any address of the same IPv6 /64
		if ($poster->ipv6Prefix64Hex !== null) {
			$match->orWhereExpr(sql::op(ipNetwork::prefix64ColumnExpr('p.host'), '=', sql::value($poster->ipv6Prefix64Hex)));
		}

		// the same browser from any address; a cookieless post ('') is nobody in particular
		if ($poster->tokenHash !== '') {
			$match->orWhere('p.visitor_token_hash', $poster->tokenHash);
		}

		return $match;
	}

	/**
	 * Correlated subquery: the attachments of the outer post "p".
	 *
	 * @param queryBuilder $outer Builder on posts aliased "p".
	 * @return queryBuilder
	 */
	private function filesOfPost(queryBuilder $outer): queryBuilder {
		// f.post_uid = p.post_uid
		return $outer->sub($this->fileTable, 'f')->whereColumn('f.post_uid', '=', 'p.post_uid');
	}

	/**
	 * Take a named lock without waiting. Session-scoped, so it outlives the posting transaction
	 * and is dropped with the connection at the latest.
	 */
	public function tryLock(string $name): bool {
		// zero timeout: fail at once when held
		$got = $this->selectWithoutTable()
			->selectAs(sql::fn('GET_LOCK', sql::value($name), sql::value(0)), 'got')
			->value();

		return (int) $got === 1;
	}

	/**
	 * Release a lock taken by tryLock().
	 *
	 * @param string $name Lock name.
	 * @return void
	 */
	public function releaseLock(string $name): void {
		// result ignored: releasing a lock not held is harmless
		$this->selectWithoutTable()->selectAs(sql::fn('RELEASE_LOCK', sql::value($name)), 'released')->value();
	}
}
