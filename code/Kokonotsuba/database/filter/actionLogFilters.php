<?php

namespace Kokonotsuba\database\filter;

/** Filters of the action log. */
final class actionLogFilters {
	/**
	 * The action log filter rules.
	 *
	 * @return filterSet
	 */
	public static function rules(): filterSet {
		return new filterSet([
			new intListRule('board', 'board_uid'),
			new equalsRule('id', 'id', true),
			new equalsRule('time_added', 'time_added'),
			new equalsRule('log_name', 'name'),
			new intListRule('role', 'role'),
			new containsRule('log_action', ['log_action']),
			new dateRangeRule('date_after', 'date_before', 'date_added'),
			new wildcardIpRule('ip_address', 'ip_address', true),
			// the caller drops unknown types and the select-all case: an empty list matches nothing
			new stringListRule('action_type', 'action_type', true),
		]);
	}
}
