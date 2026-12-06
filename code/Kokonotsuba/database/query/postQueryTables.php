<?php

namespace Kokonotsuba\database\query;

/**
 * Table names basePostQuery reads. The optional tables ('' = leave out) add their columns and
 * joins only when set.
 */
final class postQueryTables {
	/**
	 * @param string $post Posts table.
	 * @param string $deletedPosts Deleted-posts table.
	 * @param string $file Attachments table.
	 * @param string $thread Threads table.
	 * @param string $soudane Soudane votes table.
	 * @param string $note Staff notes table.
	 * @param string $account Accounts table.
	 * @param string $countryFlag Country flags table, or '' (post-centric only).
	 * @param string $displayIp Display IP table, or '' (post-centric only).
	 * @param string $report Reports table, or '' (post-centric only).
	 */
	public function __construct(
		public readonly string $post,
		public readonly string $deletedPosts,
		public readonly string $file,
		public readonly string $thread,
		public readonly string $soudane,
		public readonly string $note,
		public readonly string $account,
		public readonly string $countryFlag = '',
		public readonly string $displayIp = '',
		public readonly string $report = '',
	) {}
}
