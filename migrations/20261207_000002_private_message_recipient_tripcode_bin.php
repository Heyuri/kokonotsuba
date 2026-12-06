<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\migrationContext;

/**
 * Compare private_messages.recipient_tripcode byte for byte.
 *
 * Under an accent- and case-insensitive collation a trip differing only by case matched
 * another's inbox rows. Tripcodes are hashes, so only an exact match may count.
 */
return new class extends migration {
	public function description(): string {
		return 'Binary collation on private_messages.recipient_tripcode';
	}

	/** DDL, so MariaDB commits implicitly: not a rollback unit. */
	public function isTransactional(): bool {
		return false;
	}

	public function up(migrationContext $ctx): void {
		if (!$this->detect($ctx)) {
			$ctx->schema->table('PRIVATE_MESSAGE_TABLE')->modifyColumn('recipient_tripcode', 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
		}
	}

	public function down(migrationContext $ctx): void {
		$ctx->schema->table('PRIVATE_MESSAGE_TABLE')->modifyColumn('recipient_tripcode', 'VARCHAR(255) NOT NULL');
	}

	public function detect(migrationContext $ctx): ?bool {
		$table = $ctx->table('PRIVATE_MESSAGE_TABLE');
		if (!$ctx->inspector->tableExists($table)) {
			return true;
		}

		$column = $ctx->inspector->getColumns($table)['recipient_tripcode'] ?? null;

		return $column === null || $column['collation'] === 'utf8mb4_bin';
	}
};
