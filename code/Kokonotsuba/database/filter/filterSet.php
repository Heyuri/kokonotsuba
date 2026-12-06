<?php

namespace Kokonotsuba\database\filter;

use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\request\request;

use function Puchiko\request\redirect;
use function Puchiko\strings\buildSmartQuery;

/**
 * A filter form's rules: reads and cleans its request input, then adds the matching conditions.
 *
 * Every filter (posts, threads, action log, ...) is a list of the shared rule classes, so input
 * cleaning, LIKE escaping and binding are written once.
 */
final class filterSet {
	/**
	 * @param filterRule[] $rules Rules of this form.
	 */
	public function __construct(private readonly array $rules) {}

	/**
	 * Add every applicable condition.
	 *
	 * @param conditionGroup $where Builder or group to add to.
	 * @param array<string, mixed> $filters Filter values (from fromRequest() or a caller).
	 * @param string $alias Table alias of the filtered columns ('' for none).
	 * @return void
	 */
	public function apply(conditionGroup $where, array $filters, string $alias = ''): void {
		foreach ($this->rules as $rule) {
			$rule->apply($where, $filters, $alias);
		}
	}

	/**
	 * Read the form's values from the query string, falling back to the defaults.
	 *
	 * Every key of $defaults is read; list keys (rule lists or array defaults) become arrays of
	 * trimmed strings, everything else a trimmed string.
	 *
	 * @param request $request Current request.
	 * @param array<string, mixed> $defaults Key => default value.
	 * @return array<string, mixed>
	 */
	public function fromRequest(request $request, array $defaults): array {
		$listKeys = $this->listKeys();
		$filters = [];

		// one value per declared key
		foreach ($defaults as $key => $default) {
			$filters[$key] = $this->cleanValue($request->getParameter($key, 'GET', $default), isset($listKeys[$key]) || is_array($default));
		}

		return $filters;
	}

	/**
	 * After a form submission, redirect to the clean URL of the chosen filters (does not return).
	 *
	 * @param string $url Page URL.
	 * @param bool $isSubmission Whether the form was just submitted.
	 * @param array<string, mixed> $defaults Defaults (left out of the URL).
	 * @param array<string, mixed> $filters Chosen filters.
	 * @return void
	 */
	public function redirectIfSubmitted(string $url, bool $isSubmission, array $defaults, array $filters): void {
		// plain page views stay
		if (!$isSubmission) {
			return;
		}

		redirect(buildSmartQuery($url, $defaults, $filters));
		exit;
	}

	/**
	 * "alias.column"; a column that is already qualified, or no alias, stays as written.
	 *
	 * @param string $alias Alias or ''.
	 * @param string $column Column.
	 * @return string
	 */
	public static function qualify(string $alias, string $column): string {
		return $alias === '' || str_contains($column, '.') ? $column : "{$alias}.{$column}";
	}

	/**
	 * Keys any rule reads as a list.
	 *
	 * @return array<string, true>
	 */
	private function listKeys(): array {
		$lists = [];

		// collect from every rule
		foreach ($this->rules as $rule) {
			$lists += array_fill_keys(array_keys(array_filter($rule->keys())), true);
		}

		return $lists;
	}

	/**
	 * Clean one raw request value.
	 *
	 * @param mixed $value Raw value.
	 * @param bool $isList Whether the key holds a list.
	 * @return mixed
	 */
	private function cleanValue(mixed $value, bool $isList): mixed {
		// lists: arrays of trimmed strings
		if ($isList) {
			return filterInput::list($value);
		}

		return is_string($value) ? trim($value) : '';
	}
}
