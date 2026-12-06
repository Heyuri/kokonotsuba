<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\migrationContext;

/**
 * Mark a private message deleted by the sender only.
 *
 * Deleting used to remove the row for both sides; now each side hides its own copy and the
 * row goes once both have.
 */
return new class extends migration {
	public function description(): string {
		return 'Add private_messages.sender_deleted';
	}

	/** DDL, so MariaDB commits implicitly: not a rollback unit. */
	public function isTransactional(): bool {
		return false;
	}

	public function up(migrationContext $ctx): void {
		if (!$this->detect($ctx)) {
			$ctx->schema->table('PRIVATE_MESSAGE_TABLE')->addColumn('sender_deleted', 'TINYINT(1) NOT NULL DEFAULT 0');
		}
	}

	public function down(migrationContext $ctx): void {
		$ctx->schema->table('PRIVATE_MESSAGE_TABLE')->dropColumn('sender_deleted');
	}

	public function detect(migrationContext $ctx): ?bool {
		$table = $ctx->table('PRIVATE_MESSAGE_TABLE');
		if (!$ctx->inspector->tableExists($table)) {
			return true;
		}

		$column = $ctx->inspector->getColumns($table)['sender_deleted'] ?? null;

		return $column !== null;
	}
};
