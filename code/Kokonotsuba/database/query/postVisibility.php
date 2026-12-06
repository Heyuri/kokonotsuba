<?php

namespace Kokonotsuba\database\query;

/**
 * Builder forms of the deletion-state predicates in lib_query.php.
 *
 * A post is hidden exactly when an open post-level deletion row exists for it, which the STORED
 * column deleted_posts.open_key (unique, uq_open_post) states as "open_key = post_uid". Every
 * visibility test goes through these helpers so the rule is stated once.
 *
 * Each helper takes a queryBuilder it uses only to start subqueries on the same connection
 * ($query->sub()); its own state is left alone unless the helper says it adds to it.
 */
final class postVisibility {
	/**
	 * EXISTS (SELECT 1 FROM deleted_posts WHERE open_key = <post uid>): the post is deleted.
	 *
	 * @param queryBuilder $query Any builder on the connection, used to start the subquery.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postUidColumn Column holding the post uid, e.g. 'p.post_uid'.
	 * @return existsExpr
	 */
	public static function openDeletionExists(queryBuilder $query, string $deletedPostsTable, string $postUidColumn): existsExpr {
		return new existsExpr(self::openDeletionRow($query, $deletedPostsTable, $postUidColumn));
	}

	/**
	 * NOT EXISTS form of openDeletionExists(): the post is visible.
	 *
	 * @param queryBuilder $query Any builder on the connection, used to start the subquery.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postUidColumn Column holding the post uid.
	 * @return existsExpr
	 */
	public static function noOpenDeletion(queryBuilder $query, string $deletedPostsTable, string $postUidColumn): existsExpr {
		return new existsExpr(self::openDeletionRow($query, $deletedPostsTable, $postUidColumn), true);
	}

	/**
	 * AND NOT EXISTS (open deletion of the post) on a WHERE or ON group.
	 *
	 * @param conditionGroup $target Group to add the condition to (a queryBuilder or a join ON).
	 * @param queryBuilder $query Any builder on the connection, used to start the subquery.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postUidColumn Column holding the post uid.
	 * @return conditionGroup The target.
	 */
	public static function whereVisible(conditionGroup $target, queryBuilder $query, string $deletedPostsTable, string $postUidColumn): conditionGroup {
		return $target->whereExpr(self::noOpenDeletion($query, $deletedPostsTable, $postUidColumn));
	}

	/**
	 * AND NOT EXISTS (open deletion of the thread's OP), on the thread alias given.
	 *
	 * @param queryBuilder $query Query with the thread table joined under $threadAlias.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $threadAlias Alias of the thread table.
	 * @return queryBuilder The query.
	 */
	public static function whereThreadVisible(queryBuilder $query, string $deletedPostsTable, string $threadAlias = 't'): queryBuilder {
		// the thread lives while its opening post does
		self::whereVisible($query, $query, $deletedPostsTable, "{$threadAlias}.post_op_post_uid");

		return $query;
	}

	/**
	 * EXISTS (open attachment-level deletion of the post); independent of openDeletionExists().
	 *
	 * @param queryBuilder $query Any builder on the connection, used to start the subquery.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postUidColumn Column holding the post uid.
	 * @return existsExpr
	 */
	public static function openFileDeletionExists(queryBuilder $query, string $deletedPostsTable, string $postUidColumn): existsExpr {
		// open rows on the post that name one file
		$fileDeletion = $query->sub($deletedPostsTable)
			->select(sql::value(1))
			->whereColumn("{$deletedPostsTable}.post_uid", '=', $postUidColumn)
			->where("{$deletedPostsTable}.open_flag", 1)
			->whereNotNull("{$deletedPostsTable}.file_id");

		return new existsExpr($fileDeletion);
	}

	/**
	 * LEFT JOIN deleted_posts <alias> ON <alias>.open_key = <post uid>: attaches the post's open
	 * post-level deletion row, at most one.
	 *
	 * @param queryBuilder $query Query to add the join to.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postUidColumn Column holding the post uid.
	 * @param string $alias Alias of the joined row.
	 * @return queryBuilder The query.
	 */
	public static function leftJoinOpenDeletion(queryBuilder $query, string $deletedPostsTable, string $postUidColumn, string $alias = 'dp'): queryBuilder {
		return $query->leftJoin($deletedPostsTable, $alias, "{$alias}.open_key", '=', $postUidColumn);
	}

	/**
	 * AND <alias>.open_key IS NULL: the row joined by leftJoinOpenDeletion() is absent, so the
	 * post is visible.
	 *
	 * @param conditionGroup $target Group to add the condition to.
	 * @param string $alias Alias used for leftJoinOpenDeletion().
	 * @return conditionGroup The target.
	 */
	public static function whereNotDeletedJoined(conditionGroup $target, string $alias = 'dp'): conditionGroup {
		return $target->whereNull("{$alias}.open_key");
	}

	/**
	 * Scalar subquery yielding a post's objective position in its thread (OP 0, replies numbered
	 * by post_uid among the visible ones). Select it
	 * with $query->selectAs(postVisibility::objectivePosition(...), 'objective_position').
	 *
	 * @param queryBuilder $query Any builder on the connection, used to start the subquery.
	 * @param string $postTable Posts table name.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postAlias Alias of the post row to position, e.g. 'p'.
	 * @param bool $viewDeleted Count deleted replies too.
	 * @return queryBuilder Subquery, usable as an expression.
	 */
	public static function objectivePosition(queryBuilder $query, string $postTable, string $deletedPostsTable, string $postAlias, bool $viewDeleted = false): queryBuilder {
		// replies of the same thread up to this post
		$position = $query->sub($postTable, 'objpos')
			->select(sql::count())
			->whereColumn('objpos.thread_uid', '=', "{$postAlias}.thread_uid")
			->where('objpos.is_op', 0)
			->whereColumn('objpos.post_uid', '<=', "{$postAlias}.post_uid");

		// deleted replies do not take a place
		if (!$viewDeleted) {
			self::whereVisible($position, $query, $deletedPostsTable, 'objpos.post_uid');
		}

		return $position;
	}

	/**
	 * SELECT 1 FROM deleted_posts WHERE open_key = <post uid>.
	 *
	 * @param queryBuilder $query Any builder on the connection.
	 * @param string $deletedPostsTable Deleted-posts table name.
	 * @param string $postUidColumn Column holding the post uid.
	 * @return queryBuilder
	 */
	private static function openDeletionRow(queryBuilder $query, string $deletedPostsTable, string $postUidColumn): queryBuilder {
		return $query->sub($deletedPostsTable)
			->select(sql::value(1))
			->whereColumn("{$deletedPostsTable}.open_key", '=', $postUidColumn);
	}
}
