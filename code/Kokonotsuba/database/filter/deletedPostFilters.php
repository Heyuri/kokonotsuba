<?php

namespace Kokonotsuba\database\filter;

/** Filters of the deleted-posts listing; columns span dp (deletions), p (posts) and da (accounts). */
final class deletedPostFilters {
	/**
	 * The deleted-post filter rules.
	 *
	 * @return filterSet
	 */
	public static function rules(): filterSet {
		return new filterSet([
			new choiceRule('deleted_by_type', 'dp.deleted_by', ['staff' => choiceRule::IS_NOT_NULL, 'user' => choiceRule::IS_NULL]),
			new choiceRule('post_type', 'p.is_op', ['op' => 1, 'reply' => 0]),
			new wildcardIpRule('ip_address', 'p.host'),
			new containsRule('staff_username', ['da.username']),
		]);
	}

	/**
	 * Whether the filters need the posts table joined.
	 *
	 * @param array<string, mixed> $filters Filter values.
	 * @return bool
	 */
	public static function needsPostJoin(array $filters): bool {
		return filterInput::text($filters, 'post_type') !== null || filterInput::text($filters, 'ip_address') !== null;
	}

	/**
	 * Whether the filters need the deleting account joined.
	 *
	 * @param array<string, mixed> $filters Filter values.
	 * @return bool
	 */
	public static function needsAccountJoin(array $filters): bool {
		return filterInput::text($filters, 'staff_username') !== null;
	}
}
