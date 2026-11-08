<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\migrationContext;

/**
 * Carry stored antiFlood RENZOKU3 overrides over to POST_COOLDOWN, its new name. Without this
 * the old key is ignored as unknown and the board falls back to the default cooldown.
 */
return new class extends migration {
	private const OLD_KEY = 'modules.antiFlood.RENZOKU3';
	private const NEW_KEY = 'modules.antiFlood.POST_COOLDOWN';

	public function description(): string {
		return 'Rename the antiFlood RENZOKU3 override to POST_COOLDOWN';
	}

	public function up(migrationContext $ctx): void {
		// every scope still holding the old key
		$rows = $this->rowsWithOldKey($ctx);
		foreach ($rows as $boardUid => $values) {
			$this->renameKey($ctx, $boardUid, $values);
		}

		// report what was carried over
		$ctx->note('Renamed the antiFlood cooldown override on ' . count($rows) . ' scope(s).');
	}

	/** Move one scope's value to the new key and store the row. */
	private function renameKey(migrationContext $ctx, int $boardUid, array $values): void {
		// a value already set under the new name is the newer one
		$values[self::NEW_KEY] ??= $values[self::OLD_KEY];
		unset($values[self::OLD_KEY]);

		// the same encoding configService stores
		$json = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$ctx->execute('UPDATE {BOARD_CONFIG_TABLE} SET conf_values = ? WHERE board_uid = ?', [$json, $boardUid]);
	}

	/** No-op: the renamed value is an ordinary override now. */
	public function down(migrationContext $ctx): void {
	}

	public function detect(migrationContext $ctx): ?bool {
		// done when no scope holds the old key
		return $this->rowsWithOldKey($ctx) === [];
	}

	/** @return array<int, array<string, mixed>> board uid => stored overrides holding the old key */
	private function rowsWithOldKey(migrationContext $ctx): array {
		// baseline and dry runs can get here before the table exists
		if (!$ctx->inspector->tableExists($ctx->table('BOARD_CONFIG_TABLE'))) {
			return [];
		}

		// decode every scope and keep the matches
		$found = [];
		$rows = $ctx->fetchAll('SELECT board_uid, conf_values FROM {BOARD_CONFIG_TABLE}');
		foreach ($rows as $row) {
			$this->collectIfHoldsOldKey($row, $found);
		}

		return $found;
	}

	/** Keep one row when its overrides hold the old key. */
	private function collectIfHoldsOldKey(array $row, array &$found): void {
		// a corrupt row is not this migration's concern
		$decoded = json_decode((string) $row['conf_values'], true);
		if (is_array($decoded) && array_key_exists(self::OLD_KEY, $decoded)) {
			$found[(int) $row['board_uid']] = $decoded;
		}
	}
};
