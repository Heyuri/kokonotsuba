<?php

namespace Kokonotsuba\database\query;

/**
 * The post + thread + attachment + vote + note + deletion select every post listing reads. Its
 * column names are the ones the row helpers in lib_query expect, so
 * mergeMultiplePostRows(), mergeDeletedPostRows() and the strip helpers work on its rows as-is.
 *
 * The caller adds WHERE / ORDER BY / LIMIT to the returned builder. Aliases it can use:
 * post-centric p (posts), t, f, n, a, dp, dpa, cf, dip; deletion-centric dp, p, t, fk, pk, da,
 * ra, n, na.
 */
final class basePostQuery {
	/** Attachment column => output alias. */
	private const ATTACHMENT_COLUMNS = [
		'id'                => 'attachment_id',
		'file_name'         => 'attachment_file_name',
		'stored_filename'   => 'attachment_stored_filename',
		'file_ext'          => 'attachment_file_ext',
		'file_md5'          => 'attachment_file_md5',
		'file_size'         => 'attachment_file_size',
		'file_width'        => 'attachment_file_width',
		'file_height'       => 'attachment_file_height',
		'thumb_file_width'  => 'attachment_thumb_width',
		'thumb_file_height' => 'attachment_thumb_height',
		'mime_type'         => 'attachment_mime_type',
		'is_hidden'         => 'attachment_is_hidden',
		'is_animated'       => 'attachment_is_animated',
		'is_spoilered'      => 'attachment_is_spoilered',
		'is_deleted'        => 'attachment_is_deleted',
		'timestamp_added'   => 'attachment_timestamp_added',
	];

	/** Deletion row column => output alias (null keeps the column name). */
	private const DELETION_COLUMNS = [
		'open_flag'   => null,
		'id'          => 'deleted_post_id',
		'deleted_at'  => null,
		'deleted_by'  => null,
		'restored_at' => null,
		'by_proxy'    => null,
		'file_only'   => 'file_only_deleted',
		'file_id'     => null,
	];

	/** Note column => output alias (null keeps the column name). */
	private const NOTE_COLUMNS = [
		'id'             => 'note_id',
		'note_submitted' => null,
		'added_by'       => 'note_added_by',
		'note_text'      => null,
	];

	/**
	 * Post-centric form: posts aliased p, with
	 * deleted posts left out unless $viewDeleted. Call it on any builder of the repository, e.g.
	 * basePostQuery::postCentric($this->selectWithoutTable(), $tables)->whereIn('p.post_uid', $uids).
	 *
	 * @param queryBuilder $factory Any builder on the connection; only used to start new ones.
	 * @param postQueryTables $tables Table names; countryFlag, displayIp and report are optional.
	 * @param bool $viewDeleted Include deleted posts.
	 * @param bool $includeObjectivePosition Select objective_position (a correlated COUNT per row).
	 * @return queryBuilder
	 */
	public static function postCentric(queryBuilder $factory, postQueryTables $tables, bool $viewDeleted = false, bool $includeObjectivePosition = true): queryBuilder {
		// posts, optionally without the deleted ones, as derived table p
		$query = $factory->sub(self::postSource($factory, $tables, $viewDeleted), 'p');

		// post, thread and optional per-post columns
		$query->select('p.*')->selectAs(sql::fn('UNIX_TIMESTAMP', 'p.root'), 'root_epoch');
		self::selectOptionalPostColumns($query, $tables, $viewDeleted, $includeObjectivePosition);

		// attachment, deletion, vote and note columns
		self::selectAttachments($query, 'f');
		self::selectDeletionColumns($query, 'dp');
		$query->selectAs('dpa.role', 'deleted_by_role');
		self::selectVoteSums($query, $tables->soudane);
		self::selectNoteColumns($query, 'n');
		$query->selectAs('a.username', 'note_added_by_username');

		// joins, in the order of the string version
		self::joinPostCentric($query, $tables);

		return $query;
	}

	/**
	 * Deletion-centric form: deleted_posts aliased
	 * dp as the main table, posts LEFT JOINed as p, with the deleter and restorer usernames.
	 *
	 * @param queryBuilder $factory Any builder on the connection; only used to start new ones.
	 * @param postQueryTables $tables Table names; the optional ones are ignored.
	 * @return queryBuilder
	 */
	public static function deletionCentric(queryBuilder $factory, postQueryTables $tables): queryBuilder {
		$query = $factory->sub($tables->deletedPosts, 'dp');

		// deletion row first, then the post over it
		self::selectDeletionColumns($query, 'dp');
		$query->select('dp.post_uid', 'dp.restored_by', 'p.*')
			->selectAs(sql::fn('UNIX_TIMESTAMP', 'p.root'), 'root_epoch')
			->select('t.post_op_number');

		// attachment by file id or by post uid
		self::selectCoalescedAttachments($query, 'fk', 'pk');

		// accounts, votes and notes
		$query->selectAs('da.username', 'deleted_by_username')->selectAs('ra.username', 'restored_by_username');
		self::selectVoteCounts($query, $tables->soudane);
		self::selectNoteColumns($query, 'n');
		$query->selectAs('na.username', 'note_added_by_username');

		// joins, in the order of the string version
		self::joinDeletionCentric($query, $tables);

		return $query;
	}

	/**
	 * Select the attachment columns of one file alias (f.id AS attachment_id, ...).
	 *
	 * @param queryBuilder $query Query with the file table joined under $alias.
	 * @param string $alias File table alias.
	 * @return queryBuilder The query.
	 */
	public static function selectAttachments(queryBuilder $query, string $alias = 'f'): queryBuilder {
		// one aliased column per attachment field
		foreach (self::ATTACHMENT_COLUMNS as $column => $outputAlias) {
			$query->selectAs("{$alias}.{$column}", $outputAlias);
		}

		return $query;
	}

	/**
	 * Select the attachment columns from two file aliases, whichever matched
	 * (COALESCE(fk.x, pk.x) AS attachment_x).
	 *
	 * @param queryBuilder $query Query with both aliases joined.
	 * @param string $fileIdAlias Alias joined on the file id.
	 * @param string $postUidAlias Alias joined on the post uid.
	 * @return queryBuilder The query.
	 */
	public static function selectCoalescedAttachments(queryBuilder $query, string $fileIdAlias, string $postUidAlias): queryBuilder {
		// one coalesced column per attachment field
		foreach (self::ATTACHMENT_COLUMNS as $column => $outputAlias) {
			$query->selectAs(sql::coalesce("{$fileIdAlias}.{$column}", "{$postUidAlias}.{$column}"), $outputAlias);
		}

		return $query;
	}

	/**
	 * The derived posts source: every post, or only those without an open deletion.
	 *
	 * @param queryBuilder $factory Builder factory.
	 * @param postQueryTables $tables Table names.
	 * @param bool $viewDeleted Include deleted posts.
	 * @return queryBuilder
	 */
	private static function postSource(queryBuilder $factory, postQueryTables $tables, bool $viewDeleted): queryBuilder {
		// SELECT * FROM posts
		if ($viewDeleted) {
			return $factory->sub($tables->post);
		}

		// SELECT p1.* FROM posts p1 WHERE NOT EXISTS (open deletion)
		$visible = $factory->sub($tables->post, 'p1')->select('p1.*');
		postVisibility::whereVisible($visible, $factory, $tables->deletedPosts, 'p1.post_uid');

		return $visible;
	}

	/**
	 * objective_position, post_op_number and the columns of the optional tables.
	 *
	 * @param queryBuilder $query Post-centric query.
	 * @param postQueryTables $tables Table names.
	 * @param bool $viewDeleted Count deleted replies in positions.
	 * @param bool $includeObjectivePosition Select objective_position.
	 * @return void
	 */
	private static function selectOptionalPostColumns(queryBuilder $query, postQueryTables $tables, bool $viewDeleted, bool $includeObjectivePosition): void {
		// correlated position subquery
		if ($includeObjectivePosition) {
			$position = postVisibility::objectivePosition($query, $tables->post, $tables->deletedPosts, 'p', $viewDeleted);
			$query->selectAs($position, 'objective_position');
		}

		$query->select('t.post_op_number');

		// country flag
		if ($tables->countryFlag !== '') {
			$query->selectAs('cf.country', 'country_flag_country');
		}

		// display ip
		if ($tables->displayIp !== '') {
			$query->selectAs('dip.ip_part', 'display_ip_ip_part');
		}

		// pending reports
		if ($tables->report !== '') {
			$query->selectAs(self::pendingReportCount($query, $tables->report), 'pending_report_count');
		}
	}

	/**
	 * (SELECT COUNT(*) FROM reports rp WHERE rp.post_uid = p.post_uid AND rp.status = 0).
	 *
	 * @param queryBuilder $factory Builder factory.
	 * @param string $reportTable Reports table.
	 * @return queryBuilder
	 */
	private static function pendingReportCount(queryBuilder $factory, string $reportTable): queryBuilder {
		return $factory->sub($reportTable, 'rp')
			->select(sql::count())
			->whereColumn('rp.post_uid', '=', 'p.post_uid')
			->where('rp.status', 0);
	}

	/**
	 * Select the deletion row columns (dp.open_flag, dp.id AS deleted_post_id, ...).
	 *
	 * @param queryBuilder $query Query with the deleted-posts table under $alias.
	 * @param string $alias Deleted-posts alias.
	 * @return void
	 */
	private static function selectDeletionColumns(queryBuilder $query, string $alias): void {
		self::selectColumns($query, $alias, self::DELETION_COLUMNS);
	}

	/**
	 * Select the note columns (n.id AS note_id, ...).
	 *
	 * @param queryBuilder $query Query with the note table under $alias.
	 * @param string $alias Note alias.
	 * @return void
	 */
	private static function selectNoteColumns(queryBuilder $query, string $alias): void {
		self::selectColumns($query, $alias, self::NOTE_COLUMNS);
	}

	/**
	 * Select columns of one alias, aliased where the map says so.
	 *
	 * @param queryBuilder $query Query.
	 * @param string $alias Table alias.
	 * @param array<string, string|null> $columns Column => output alias or null.
	 * @return void
	 */
	private static function selectColumns(queryBuilder $query, string $alias, array $columns): void {
		// keep the name, or rename
		foreach ($columns as $column => $outputAlias) {
			$query->selectAs("{$alias}.{$column}", $outputAlias ?? $column);
		}
	}

	/**
	 * Post-centric vote columns: SUMs, NULL for a post without votes.
	 *
	 * @param queryBuilder $query Post-centric query.
	 * @param string $soudaneTable Votes table.
	 * @return void
	 */
	private static function selectVoteSums(queryBuilder $query, string $soudaneTable): void {
		$query->selectAs(self::voteSum($query, $soudaneTable, 'p', 1, -1), 'votes_total_count')
			->selectAs(self::voteSum($query, $soudaneTable, 'p', 1, 0), 'votes_yeah_count')
			->selectAs(self::voteSum($query, $soudaneTable, 'p', 0, 0, 1), 'votes_nope_count');
	}

	/**
	 * Deletion-centric vote columns: total as a SUM, yeah and nope as COUNTs (0 without votes).
	 *
	 * @param queryBuilder $query Deletion-centric query.
	 * @param string $soudaneTable Votes table.
	 * @return void
	 */
	private static function selectVoteCounts(queryBuilder $query, string $soudaneTable): void {
		$query->selectAs(self::voteSum($query, $soudaneTable, 'dp', 1, -1), 'votes_total_count')
			->selectAs(self::voteCount($query, $soudaneTable, 1), 'votes_yeah_count')
			->selectAs(self::voteCount($query, $soudaneTable, 0), 'votes_nope_count');
	}

	/**
	 * (SELECT SUM(CASE WHEN sv.yeah = $yeah THEN $match ELSE $otherwise END) FROM votes sv
	 * WHERE sv.post_uid = <alias>.post_uid).
	 *
	 * @param queryBuilder $factory Builder factory.
	 * @param string $soudaneTable Votes table.
	 * @param string $postAlias Alias holding post_uid.
	 * @param int $yeah Vote value tested.
	 * @param int $otherwise Value summed for other votes.
	 * @param int $match Value summed for matching votes.
	 * @return queryBuilder
	 */
	private static function voteSum(queryBuilder $factory, string $soudaneTable, string $postAlias, int $yeah, int $otherwise, int $match = 1): queryBuilder {
		$case = sql::case()->when(sql::op('sv.yeah', '=', sql::value($yeah)), sql::value($match))->else(sql::value($otherwise));

		return $factory->sub($soudaneTable, 'sv')
			->select(sql::sum($case))
			->whereColumn('sv.post_uid', '=', "{$postAlias}.post_uid");
	}

	/**
	 * (SELECT COUNT(*) FROM votes sv WHERE sv.post_uid = dp.post_uid AND sv.yeah = $yeah).
	 *
	 * @param queryBuilder $factory Builder factory.
	 * @param string $soudaneTable Votes table.
	 * @param int $yeah Vote value counted.
	 * @return queryBuilder
	 */
	private static function voteCount(queryBuilder $factory, string $soudaneTable, int $yeah): queryBuilder {
		return $factory->sub($soudaneTable, 'sv')
			->select(sql::count())
			->whereColumn('sv.post_uid', '=', 'dp.post_uid')
			->where('sv.yeah', $yeah);
	}

	/**
	 * Post-centric joins: files, notes, thread, open deletions, optional tables.
	 *
	 * @param queryBuilder $query Post-centric query.
	 * @param postQueryTables $tables Table names.
	 * @return void
	 */
	private static function joinPostCentric(queryBuilder $query, postQueryTables $tables): void {
		$query->leftJoin($tables->file, 'f', 'f.post_uid', '=', 'p.post_uid')
			->leftJoin($tables->note, 'n', 'n.post_uid', '=', 'p.post_uid')
			->leftJoin($tables->account, 'a', 'a.id', '=', 'n.added_by')
			->join($tables->thread, 't', 'p.thread_uid', '=', 't.thread_uid')
			->leftJoin($tables->deletedPosts, 'dp', fn(conditionGroup $on) => self::openDeletionsOn($on, $query, $tables->deletedPosts))
			->leftJoin($tables->account, 'dpa', 'dpa.id', '=', 'dp.deleted_by');

		// country flag
		if ($tables->countryFlag !== '') {
			$query->leftJoin($tables->countryFlag, 'cf', 'cf.post_uid', '=', 'p.post_uid');
		}

		// display ip
		if ($tables->displayIp !== '') {
			$query->leftJoin($tables->displayIp, 'dip', 'dip.post_uid', '=', 'p.post_uid');
		}
	}

	/**
	 * ON for the open deletion rows: the post-level one if the post is deleted, otherwise every
	 * attachment-level one, so mergeRowIntoPost() can mark individually deleted files.
	 *
	 * @param conditionGroup $on Join condition.
	 * @param queryBuilder $factory Builder factory.
	 * @param string $deletedPostsTable Deleted-posts table.
	 * @return void
	 */
	private static function openDeletionsOn(conditionGroup $on, queryBuilder $factory, string $deletedPostsTable): void {
		$visible = postVisibility::noOpenDeletion($factory, $deletedPostsTable, 'p.post_uid');

		// open rows of this post, post-level first
		$on->whereColumn('dp.post_uid', '=', 'p.post_uid')
			->where('dp.open_flag', 1)
			->whereGroup(fn(conditionGroup $either) => $either->whereColumn('dp.open_key', '=', 'p.post_uid')->orWhereExpr($visible));
	}

	/**
	 * Deletion-centric joins: post, both file aliases, accounts, thread, notes.
	 *
	 * @param queryBuilder $query Deletion-centric query.
	 * @param postQueryTables $tables Table names.
	 * @return void
	 */
	private static function joinDeletionCentric(queryBuilder $query, postQueryTables $tables): void {
		$query->leftJoin($tables->post, 'p', 'p.post_uid', '=', 'dp.post_uid')
			->leftJoin($tables->file, 'fk', 'fk.id', '=', 'dp.file_id')
			->leftJoin($tables->file, 'pk', fn(conditionGroup $on) => $on->whereColumn('pk.post_uid', '=', 'dp.post_uid')->whereNull('dp.file_id'))
			->leftJoin($tables->account, 'da', 'dp.deleted_by', '=', 'da.id')
			->leftJoin($tables->account, 'ra', 'dp.restored_by', '=', 'ra.id')
			->leftJoin($tables->thread, 't', 'p.thread_uid', '=', 't.thread_uid')
			->leftJoin($tables->note, 'n', 'n.post_uid', '=', 'dp.post_uid')
			->leftJoin($tables->account, 'na', 'na.id', '=', 'n.added_by');
	}
}
