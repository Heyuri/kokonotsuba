<?php

namespace Kokonotsuba\config;

/**
 * Loads and caches the board configuration schema.
 *
 * The schema is defined by the PHP files under configs/ (see getConfigSchemaDir()).
 * Each file `return`s an associative array describing a group of settings:
 *
 *   return [
 *       // optional human-readable group label; falls back to a humanized filename
 *       '_group' => 'Appearance & pagination',
 *
 *       // one entry per editable setting, keyed by its config dot-path
 *       // (the same path understood by board::getConfigValue(), e.g. 'REPLIES_PER_PAGE')
 *       'REPLIES_PER_PAGE' => [
 *           'default' => 200,
 *           'type'    => 'int',                       // bool|int|string|text|array (optional; inferred from default)
 *           'label'   => 'Replies per thread page',
 *           'desc'    => 'Replies shown (excluding OP) per thread page.',
 *           'min'     => 0,                           // int only; omit for 0, null for no lower bound
 *       ],
 *   ];
 *
 * Modules declare their own settings in module/{name}/config.php (bare keys prefixed with
 * "modules.{name}." and folded into the "_group" thematic group under a "_module" sub-header).
 *
 * Only settings declared here are editable through the board config editor and stored as
 * per-board overrides. Truly-global, board-immutable values stay in global/globalconfig.php
 * and never appear in the schema.
 */
class configSchema {
	public const TYPE_BOOL     = 'bool';
	public const TYPE_INT      = 'int';
	public const TYPE_STRING   = 'string';
	public const TYPE_TEXT     = 'text';
	public const TYPE_ARRAY    = 'array';
	public const TYPE_TEMPLATE = 'template';
	public const TYPE_SELECT   = 'select';

	/** Lower bound applied to int fields that don't declare their own 'min'. */
	public const DEFAULT_INT_MIN = 0;

	/** @var array<string, array<string, array>>|null Cached groups: groupName => [dotpath => normalizedMeta]. */
	private static ?array $groups = null;

	/** @var array<string, string>|null Cached group labels: groupName => human label. */
	private static ?array $groupLabels = null;

	/** @var array<string, array>|null Cached flattened field map: dotpath => normalizedMeta. */
	private static ?array $fields = null;

	/**
	 * Load and cache the schema from disk. Idempotent within a request.
	 *
	 * @return void
	 */
	private static function load(): void {
		if (self::$groups !== null) {
			return;
		}

		self::$groups = [];
		self::$groupLabels = [];
		self::$fields = [];

		// 1) Core config files (configs/*.php). Their keys are full config dot-paths and
		//    have no owning module. Loaded first so core fields lead each group.
		$coreDir = getConfigSchemaDir();
		if (is_dir($coreDir)) {
			$coreFiles = glob($coreDir . '*.php') ?: [];
			sort($coreFiles, SORT_STRING);

			foreach ($coreFiles as $file) {
				$base = basename($file, '.php');

				// Files beginning with "_" are shared helpers (e.g. _fieldTypes.php), not groups.
				if (str_starts_with($base, '_')) {
					continue;
				}

				$definition = require $file;
				if (!is_array($definition)) {
					continue;
				}

				$groupName = $definition['_group'] ?? self::humanizeGroupName($base);
				unset($definition['_group'], $definition['_module']);

				self::ingestGroup($groupName, $definition, '', '');
			}
		}

		// 2) Per-module config files (module/{name}/config.php). Their keys are bare and get
		//    prefixed with "modules.{name}."; their fields fold into the thematic group named by
		//    "_group", each preceded by a "_module" sub-header label.
		$moduleDir = getBackendDir() . 'module/';
		if (is_dir($moduleDir)) {
			$moduleFiles = glob($moduleDir . '*/config.php') ?: [];
			sort($moduleFiles, SORT_STRING);

			foreach ($moduleFiles as $file) {
				$moduleName = basename(dirname($file));

				$definition = require $file;
				if (!is_array($definition)) {
					continue;
				}

				$groupName = $definition['_group'] ?? 'Modules';
				$moduleLabel = $definition['_module'] ?? $moduleName;
				unset($definition['_group'], $definition['_module']);

				self::ingestGroup($groupName, $definition, $moduleLabel, "modules.{$moduleName}.");
			}
		}
	}

	/**
	 * Merge a set of fields into a named group, normalizing and prefixing keys.
	 *
	 * @param string $groupName   Human-readable group name (also its label).
	 * @param array  $fields      Raw dotpath/key => meta pairs.
	 * @param string $moduleLabel Sub-header label for these fields ('' for core fields).
	 * @param string $prefix      Dot-path prefix to prepend to each key ('' for core).
	 * @return void
	 */
	private static function ingestGroup(string $groupName, array $fields, string $moduleLabel, string $prefix): void {
		if (!isset(self::$groups[$groupName])) {
			self::$groups[$groupName] = [];
			self::$groupLabels[$groupName] = $groupName;
		}

		foreach ($fields as $key => $meta) {
			$dotpath = $prefix . $key;
			$normalized = self::normalizeField($dotpath, $meta, $moduleLabel);
			self::$groups[$groupName][$dotpath] = $normalized;
			self::$fields[$dotpath] = $normalized;
		}
	}

	/**
	 * Normalize a raw field definition into a consistent shape.
	 *
	 * Int fields get a lower bound of zero unless the definition names its own 'min' (which may
	 * be null for no lower bound); 'min' is meaningless for every other type and is left null.
	 *
	 * @param string $dotpath     Config dot-path key.
	 * @param mixed  $meta        Raw metadata array from a schema file.
	 * @param string $moduleLabel Owning module's sub-header label ('' for core fields).
	 * @return array{default: mixed, type: string, label: string, desc: string, module: string, min: int|null, global: bool, map: bool, options: array}
	 */
	private static function normalizeField(string $dotpath, mixed $meta, string $moduleLabel = ''): array {
		$meta = is_array($meta) ? $meta : ['default' => $meta];

		$default = $meta['default'] ?? null;
		$type = $meta['type'] ?? self::inferType($default);

		$min = null;
		if ($type === self::TYPE_INT) {
			$rawMin = array_key_exists('min', $meta) ? $meta['min'] : self::DEFAULT_INT_MIN;
			$min = $rawMin === null ? null : (int)$rawMin;
		}

		return [
			'default' => $default,
			'type'    => $type,
			'label'   => $meta['label'] ?? $dotpath,
			'desc'    => $meta['desc'] ?? '',
			'module'  => $moduleLabel,
			'min'     => $min,
			'global'  => (bool)($meta['global'] ?? false),
			'map'     => $type === self::TYPE_ARRAY && !empty($meta['map']),
			'options' => $type === self::TYPE_SELECT ? (array)($meta['options'] ?? []) : [],
		];
	}

	/**
	 * Find the select option a raw value names, compared as strings since form posts are strings.
	 *
	 * @param array $meta Normalized field metadata.
	 * @param mixed $raw  Submitted or stored value.
	 * @return int|string|null The option's own value (keeping its int type), or null when it is not an option.
	 */
	public static function matchOption(array $meta, mixed $raw): int|string|null {
		if (!is_scalar($raw)) {
			return null;
		}
		$wanted = trim((string)$raw);
		foreach (array_keys($meta['options'] ?? []) as $value) {
			if ((string)$value === $wanted) {
				return $value;
			}
		}
		return null;
	}

	/**
	 * Infer an editor field type from a default value's PHP type.
	 *
	 * @param mixed $value Default value.
	 * @return string One of the TYPE_* constants.
	 */
	private static function inferType(mixed $value): string {
		return match (true) {
			is_bool($value)  => self::TYPE_BOOL,
			is_int($value)   => self::TYPE_INT,
			is_array($value) => self::TYPE_ARRAY,
			default          => self::TYPE_STRING,
		};
	}

	/**
	 * Turn a group filename into a human-readable label (e.g. "moduleOptions" -> "Module options").
	 *
	 * @param string $name Group filename without extension.
	 * @return string Humanized label.
	 */
	private static function humanizeGroupName(string $name): string {
		$spaced = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $name);
		$spaced = str_replace(['_', '-'], ' ', (string)$spaced);
		return ucfirst(trim($spaced));
	}

	/**
	 * Return all groups and their fields.
	 *
	 * @return array<string, array<string, array>> groupName => [dotpath => meta].
	 */
	public static function getGroups(): array {
		self::load();
		return self::$groups;
	}

	/**
	 * Return the human-readable label for each group.
	 *
	 * @return array<string, string> groupName => label.
	 */
	public static function getGroupLabels(): array {
		self::load();
		return self::$groupLabels;
	}

	/**
	 * Return every declared field as a flat map keyed by dot-path.
	 *
	 * @return array<string, array> dotpath => meta.
	 */
	public static function getAllFields(): array {
		self::load();
		return self::$fields;
	}

	/**
	 * Return the default value for every declared field.
	 *
	 * @return array<string, mixed> dotpath => default value.
	 */
	public static function getDefaults(): array {
		self::load();
		$defaults = [];
		foreach (self::$fields as $dotpath => $meta) {
			$defaults[$dotpath] = $meta['default'];
		}
		return $defaults;
	}

	/**
	 * Look up the metadata for a single field.
	 *
	 * @param string $dotpath Config dot-path key.
	 * @return array|null Normalized metadata, or null if the field is not in the schema.
	 */
	public static function getFieldMeta(string $dotpath): ?array {
		self::load();
		return self::$fields[$dotpath] ?? null;
	}

	/**
	 * Whether the given dot-path is a declared (editable) schema field.
	 *
	 * @param string $dotpath Config dot-path key.
	 * @return bool True if declared.
	 */
	public static function hasField(string $dotpath): bool {
		self::load();
		return isset(self::$fields[$dotpath]);
	}

	/**
	 * Whether a field is site-wide: set on the global scope only, never overridden by a board.
	 *
	 * @param string $dotpath Config dot-path key.
	 * @return bool True for a declared field marked global.
	 */
	public static function isGlobalOnly(string $dotpath): bool {
		self::load();
		return !empty(self::$fields[$dotpath]['global']);
	}

	/** @var array<string, true>|null Every board-editable field path and each of its parents. */
	private static ?array $boardScopedPaths = null;

	/**
	 * Whether a board's own overrides can change what a config key reads as: the key is a
	 * board-editable field, one of its parents ('modules'), or sits inside one.
	 * Anything else reads the same on every board, so it can come from the site config.
	 *
	 * @param string $key Config dot-path key, as passed to getConfigValue().
	 * @return bool True when a board override may touch the key.
	 */
	public static function isBoardScoped(string $key): bool {
		// make sure the schema is loaded
		self::load();

		// the key itself, or a parent of a field
		if (isset(self::boardScopedPaths()[$key])) {
			return true;
		}

		// or the key sits inside a board-editable field
		return self::isInsideBoardScopedField($key);
	}

	/**
	 * Every non-global field path and all its parents, indexed once.
	 *
	 * @return array<string, true>
	 */
	private static function boardScopedPaths(): array {
		// already indexed
		if (self::$boardScopedPaths !== null) {
			return self::$boardScopedPaths;
		}

		// index the fields
		self::$boardScopedPaths = [];
		foreach (self::$fields as $dotpath => $meta) {
			self::indexBoardScopedField((string)$dotpath, $meta);
		}

		// kept for the rest of the request
		return self::$boardScopedPaths;
	}

	/** Index one field path and its parents, unless the field is global. */
	private static function indexBoardScopedField(string $dotpath, array $meta): void {
		// a global field is not a board's to set
		if (!empty($meta['global'])) {
			return;
		}

		// the path and each parent of it
		$prefixes = self::pathPrefixes($dotpath);
		foreach ($prefixes as $path) {
			self::$boardScopedPaths[$path] = true;
		}
	}

	/** Whether a key is, or lies under, a field boards may edit. */
	private static function isInsideBoardScopedField(string $key): bool {
		// shortest path first
		$prefixes = self::pathPrefixes($key);
		foreach ($prefixes as $path) {
			// a field at this depth that is not global
			if (isset(self::$fields[$path]) && empty(self::$fields[$path]['global'])) {
				return true;
			}
		}

		// not under any such field
		return false;
	}

	/**
	 * Each leading part of a dot-path, shortest first: a, a.b, a.b.c.
	 *
	 * @return string[]
	 */
	private static function pathPrefixes(string $dotpath): array {
		// the path's parts
		$segments = explode('.', $dotpath);

		// grow the path one part at a time
		$prefixes = [];
		$path = '';
		foreach ($segments as $segment) {
			$path = $path === '' ? $segment : $path . '.' . $segment;
			$prefixes[] = $path;
		}

		// shortest first
		return $prefixes;
	}

	/**
	 * Derive the camelCase HTML form input key for a field from its config dot-path.
	 *
	 * Config dot-paths use mixed conventions (e.g. 'modules.antiFlood.RENZOKU3',
	 * 'REPLIES_PER_PAGE'); this produces a clean, dot-free camelCase identifier used as the
	 * form input name/id (e.g. 'modulesAntifloodRenzoku3', 'repliesPerPage'). It is deterministic
	 * so the form renderer and the save handler compute the same key without a stored mapping.
	 *
	 * @param string $dotpath Config dot-path key.
	 * @return string camelCase input key.
	 */
	public static function inputKey(string $dotpath): string {
		$words = preg_split('/[^a-zA-Z0-9]+/', $dotpath, -1, PREG_SPLIT_NO_EMPTY) ?: [];

		$key = '';
		foreach ($words as $i => $word) {
			$word = strtolower($word);
			$key .= $i === 0 ? $word : ucfirst($word);
		}

		return $key;
	}
}
