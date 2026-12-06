<?php

namespace Kokonotsuba\database\filter;

/** Filters of the post listing (manage posts, deleted posts). */
final class postFilters {
	/**
	 * The post filter rules.
	 *
	 * @return filterSet
	 */
	public static function rules(): filterSet {
		return new filterSet([
			new intListRule('board', 'boardUID'),
			new containsRule('tripcode', ['tripcode', 'secure_tripcode']),
			new containsRule('capcode', ['capcode']),
			new containsRule('comment', ['com']),
			new containsRule('subject', ['sub']),
			new containsRule('post_name', ['name']),
			// exact: staff see only half the hash, a prefix match would gather other browsers
			new equalsRule('visitor_token_hash', 'visitor_token_hash'),
			new wildcardIpRule('ip_address', 'host'),
		]);
	}
}
