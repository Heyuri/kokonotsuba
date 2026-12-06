<?php

namespace Kokonotsuba\quote_link;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\existsExpr;
use Kokonotsuba\database\query\nullCheckExpr;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

/**
 * Finds the posts a text or file name quote could refer to: visible posts of one thread that
 * come before the quoting post, nearest first.
 *
 * Everything a lookup needs is asked in one statement. The replies in range, the thread's
 * opening post and the posts carrying a file of that name are three branches of one union, and
 * whether the quoting post is real, in this thread and not the opening post is a condition on
 * each of them rather than a question asked first: a lookup from a post that fails it comes back
 * empty, which is the same answer for one round trip less.
 *
 * The comparison is made on the bytes (CAST ... AS BINARY) rather than in the column's own
 * collation, which is accent- and case-insensitive: a quote is the text somebody copied, so
 * "cafe" is not "café". That is also what textQuoteMatcher does in PHP, so the rows that come
 * back are the rows that will be accepted rather than a looser set to be whittled down - which
 * is most of the cost of a search that finds nothing.
 */
class textQuoteRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable,
		private readonly string $threadTable,
		private readonly string $deletedPostsTable,
		private readonly string $fileTable
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableNames($threadTable, $deletedPostsTable, $fileTable);
	}

	/**
	 * Everything that could be the source of a quote, in one statement.
	 *
	 * Only the newest $window replies before the quoting post are looked at, so the cost of a
	 * quote that matches nothing is bounded however long the thread is. A row with a file_name
	 * is a post carrying a file of that name; the rest are posts whose comment holds the text.
	 *
	 * @param string[] $needles    Needles to match anywhere in a comment.
	 * @param array{0: string, 1: string}|null $fileName The quoted name split into name and extension.
	 * @return array<int, array{post_uid: int, is_op: int, com: string, text_format: int, file_name: ?string, file_ext: ?string}>
	 */
	public function findCandidates(
		string $threadUid,
		int $beforeUid,
		array $needles,
		int $window,
		int $limit,
		bool $withOpeningPost,
		?array $fileName = null
	): array {
		$window = max(1, $window);
		$limit = max(1, $limit);

		// replies in range, always
		$branches = [$this->replyBranch($threadUid, $beforeUid, $needles, $window, $limit)];

		// the thread's opening post
		if ($withOpeningPost) {
			$branches[] = $this->openingPostBranch($threadUid, $beforeUid, $needles);
		}

		// posts carrying a file of that name
		if ($fileName !== null) {
			$branches[] = $this->fileBranch($threadUid, $beforeUid, $fileName, $limit);
		}

		if (count($branches) === 1) {
			return $branches[0]->get();
		}

		// nearest first: replies by uid, then the opening post, and a file row after the comment
		// row of the same post, since a comment holding the text is the better answer
		return $this->fromDerived(sql::unionAll(...$branches), 'c')
			->select('c.*')
			->orderBy('c.is_op', 'ASC')
			->orderBy('c.post_uid', 'DESC')
			->orderBy(new nullCheckExpr(sql::col('c.file_name'), true), 'ASC')
			->get();
	}

	/**
	 * Branch of the newest $window replies before the quoting post that hold a needle.
	 *
	 * @param string $threadUid Thread uid.
	 * @param int $beforeUid Quoting post uid.
	 * @param string[] $needles Needles.
	 * @param int $window Replies looked at.
	 * @param int $limit Rows returned.
	 * @return queryBuilder
	 */
	private function replyBranch(string $threadUid, int $beforeUid, array $needles, int $window, int $limit): queryBuilder {
		// the window of recent replies
		$recent = $this->from($this->table, 'w')
			->select('w.post_uid')
			->where('w.thread_uid', $threadUid)
			->where('w.is_op', 0)
			->where('w.post_uid', '<', $beforeUid)
			->whereExpr($this->quotingPostExists($threadUid, $beforeUid))
			->orderBy('w.post_uid', 'DESC')
			->limit($window);

		// their rows, when they hold a needle and are visible
		$query = $this->candidateColumns($this->fromDerived($recent, 'recent'))
			->join($this->table, 'p', 'p.post_uid', '=', 'recent.post_uid')
			->join($this->threadTable, 't', 't.thread_uid', '=', 'p.thread_uid')
			->whereGroup(fn(conditionGroup $group) => $this->holdsAnyNeedle($group, $needles));

		return $this->whereLive($query)->orderBy('p.post_uid', 'DESC')->limit($limit);
	}

	/**
	 * Branch of the thread's opening post when it holds a needle.
	 *
	 * @param string $threadUid Thread uid.
	 * @param int $beforeUid Quoting post uid.
	 * @param string[] $needles Needles.
	 * @return queryBuilder
	 */
	private function openingPostBranch(string $threadUid, int $beforeUid, array $needles): queryBuilder {
		$query = $this->candidateColumns($this->from($this->table, 'p'))
			->join($this->threadTable, 't', 't.thread_uid', '=', 'p.thread_uid')
			->where('p.thread_uid', $threadUid)
			->where('p.is_op', 1)
			->whereGroup(fn(conditionGroup $group) => $this->holdsAnyNeedle($group, $needles))
			->whereExpr($this->quotingPostExists($threadUid, $beforeUid));

		// the opening post only counts in a live thread
		return postVisibility::whereThreadVisible($query, $this->deletedPostsTable)->limit(1);
	}

	/**
	 * Branch of visible posts before the quoting post carrying a file of the quoted name.
	 *
	 * @param string $threadUid Thread uid.
	 * @param int $beforeUid Quoting post uid.
	 * @param array{0: string, 1: string} $fileName Name and extension.
	 * @param int $limit Rows returned.
	 * @return queryBuilder
	 */
	private function fileBranch(string $threadUid, int $beforeUid, array $fileName, int $limit): queryBuilder {
		$query = $this->from($this->table, 'p')
			->select('p.post_uid', 'p.is_op', 'p.com', 'p.text_format', 'f.file_name', 'f.file_ext')
			->join($this->threadTable, 't', 't.thread_uid', '=', 'p.thread_uid')
			->join($this->fileTable, 'f', 'f.post_uid', '=', 'p.post_uid')
			->where('p.thread_uid', $threadUid);

		// the opening post or an earlier reply, never the quoting post itself
		$this->whereBeforeQuotingPost($query, $beforeUid);

		// the file by name, with or without the dot, when not hidden
		$query->where('f.file_name', $fileName[0])
			->whereIn('f.file_ext', [$fileName[1], '.' . $fileName[1]])
			->where('f.is_hidden', 0)
			->whereExpr($this->quotingPostExists($threadUid, $beforeUid));

		return $this->whereLive($query)->orderBy('p.is_op', 'ASC')->orderBy('p.post_uid', 'DESC')->limit($limit);
	}

	/**
	 * Select the candidate columns of p, with NULL file columns.
	 *
	 * @param queryBuilder $query Query with posts aliased p.
	 * @return queryBuilder The query.
	 */
	private function candidateColumns(queryBuilder $query): queryBuilder {
		return $query->select('p.post_uid', 'p.is_op', 'p.com', 'p.text_format')
			->selectAs(sql::keyword('NULL'), 'file_name')
			->selectAs(sql::keyword('NULL'), 'file_ext');
	}

	/**
	 * (p.is_op = 1 OR p.post_uid < before) AND p.post_uid <> before.
	 *
	 * @param queryBuilder $query Query with posts aliased p.
	 * @param int $beforeUid Quoting post uid.
	 * @return queryBuilder The query.
	 */
	private function whereBeforeQuotingPost(queryBuilder $query, int $beforeUid): queryBuilder {
		return $query->whereGroup(fn(conditionGroup $group) => $group->where('p.is_op', 1)->orWhere('p.post_uid', '<', $beforeUid))
			->where('p.post_uid', '<>', $beforeUid);
	}

	/**
	 * Visible post p in a live thread t.
	 *
	 * @param queryBuilder $query Query with posts aliased p and threads aliased t.
	 * @return queryBuilder The query.
	 */
	private function whereLive(queryBuilder $query): queryBuilder {
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');

		return postVisibility::whereThreadVisible($query, $this->deletedPostsTable);
	}

	/**
	 * A visible post of the thread by its number, when it comes before the quoting post.
	 *
	 * @return int|null The post uid.
	 */
	public function findPostUidByNumber(string $threadUid, int $beforeUid, int $postNumber): ?int {
		$query = $this->from($this->table, 'p')
			->select('p.post_uid')
			->join($this->threadTable, 't', 't.thread_uid', '=', 'p.thread_uid')
			->where('p.thread_uid', $threadUid)
			->where('p.no', $postNumber);

		// before the quoting post, which must be real
		$this->whereBeforeQuotingPost($query, $beforeUid)->whereExpr($this->quotingPostExists($threadUid, $beforeUid));

		$postUid = $this->whereLive($query)->limit(1)->value();

		return $postUid ? (int)$postUid : null;
	}

	/**
	 * The condition that makes a lookup legitimate: the post the quote was typed in exists, is
	 * a reply of the thread it names, and so has posts before it.
	 *
	 * @param string $threadUid Thread uid named by the lookup.
	 * @param int $beforeUid Quoting post uid.
	 * @return existsExpr
	 */
	private function quotingPostExists(string $threadUid, int $beforeUid): existsExpr {
		$quotingPost = $this->from($this->table, 'q')
			->select(sql::value(1))
			->where('q.post_uid', $beforeUid)
			->where('q.thread_uid', $threadUid)
			->where('q.is_op', 0);

		return new existsExpr($quotingPost);
	}

	/**
	 * Byte-exact "holds this text" conditions, one per needle, OR'd together; no needles
	 * match nothing.
	 *
	 * @param conditionGroup $group Group to fill.
	 * @param string[] $needles Needles.
	 * @return void
	 */
	private function holdsAnyNeedle(conditionGroup $group, array $needles): void {
		// nothing to look for
		if ($needles === []) {
			$group->whereNever();
			return;
		}

		// CAST(p.com AS BINARY) LIKE CAST(pattern AS BINARY)
		foreach ($needles as $needle) {
			$pattern = sql::cast(sql::value(textQuoteMatcher::likePattern($needle)), 'BINARY');
			$group->orWhereExpr(sql::op(sql::cast('p.com', 'BINARY'), 'LIKE', $pattern));
		}
	}
}
