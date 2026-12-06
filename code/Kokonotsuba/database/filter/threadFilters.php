<?php

namespace Kokonotsuba\database\filter;

/** Filters of the thread listing. */
final class threadFilters {
	/**
	 * The thread filter rules.
	 *
	 * @return filterSet
	 */
	public static function rules(): filterSet {
		return new filterSet([
			new intListRule('board', 'boardUID'),
			new equalsRule('thread_uid', 'thread_uid'),
			new compareRule('created_before', 'thread_created_time', '<'),
			new compareRule('created_after', 'thread_created_time', '>'),
			new compareRule('bumped_after', 'last_bump_time', '>'),
			new compareRule('replied_after', 'last_reply_time', '>'),
		]);
	}
}
