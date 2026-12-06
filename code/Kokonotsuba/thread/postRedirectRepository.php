<?php

namespace Kokonotsuba\thread;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;

/** Repository for thread redirect records (used after a thread is moved to another board). */
class postRedirectRepository extends baseRepository {
	public function __construct(
        databaseConnection $databaseConnection,
        string $redirectsTable,
        private readonly string $threadTable,
    ) {
		parent::__construct($databaseConnection, $redirectsTable);
		self::validateTableNames($threadTable);
	}

	/**
	 * Add a redirect record for a moved thread.
	 * Any existing redirect for the same thread_uid is replaced first.
	 *
	 * @param int    $original_board_uid Board UID the thread moved from.
	 * @param int    $new_board_uid      Board UID the thread moved to.
	 * @param string $thread_uid         Thread UID of the moved thread.
	 * @return void
	 */
	public function addRedirect(int $original_board_uid, int $new_board_uid, string $thread_uid): void {
		if(intval($original_board_uid) === intval($new_board_uid)) return;

		$this->deleteWhere('thread_uid', $thread_uid);

		// insert the redirect, copying the OP number from the thread row
		$this->from()->insert([
			'original_board_uid' => $original_board_uid,
			'new_board_uid' => $new_board_uid,
			'thread_uid' => $thread_uid,
			'post_op_number' => $this->threadOpNumberSubquery($thread_uid),
		]);
	}

	/**
	 * Scalar subquery for a thread's OP post number.
	 *
	 * @param string $thread_uid Thread UID.
	 * @return queryBuilder
	 */
	private function threadOpNumberSubquery(string $thread_uid): queryBuilder {
		return $this->from($this->threadTable)
			->select('post_op_number')
			->where('thread_uid', $thread_uid);
	}

	/**
	 * Fetch a redirect record by its primary key.
	 *
	 * @param int $id Primary key.
	 * @return threadRedirect|null Null if not found.
	 */
	public function getRedirectByID(int $id): ?threadRedirect {
		return $this->findBy('redirect_id', $id, 'Kokonotsuba\thread\threadRedirect');
	}

	/**
	 * Delete a redirect record by its primary key.
	 *
	 * @param int $id Primary key.
	 * @return void
	 */
	public function deleteRedirectByID(int $id): void {
		$this->deleteWhere('redirect_id', $id);
	}

	/**
	 * Delete a redirect record by the thread UID it refers to.
	 *
	 * @param string $thread_uid Thread UID.
	 * @return void
	 */
	public function deleteRedirectByThreadUID(string $thread_uid): void {
		$this->deleteWhere('thread_uid', $thread_uid);
	}

	/**
	 * Fetch a redirect by the originating board UID and OP post number.
	 *
	 * @param int $board_uid      Original board UID.
	 * @param int $post_op_number OP post number on the original board.
	 * @return threadRedirect|null Null if no matching redirect found.
	 */
	public function getRedirectByBoardAndPostOpNumber(int $board_uid, int $post_op_number): ?threadRedirect {
		// first redirect for that board and OP number
		$result = $this->from()
			->where('original_board_uid', $board_uid)
			->where('post_op_number', $post_op_number)
			->firstAs('Kokonotsuba\thread\threadRedirect');

		return $result !== false ? $result : null;
	}

}
