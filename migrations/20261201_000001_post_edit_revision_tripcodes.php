<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\migrationContext;

/**
 * Edit revisions hold the post's tripcode and secure tripcode too.
 *
 * An edited name can now change the trip, so restoring a revision has to bring the old one back.
 * Rows recorded before this keep NULL in both, which a restore reads as "leave the trip alone".
 */
return new class extends migration {
	public function description(): string {
		return 'Post edit revisions hold the tripcodes';
	}

	/** DDL, so MariaDB commits implicitly: not a rollback unit. */
	public function isTransactional(): bool {
		return false;
	}

	public function up(migrationContext $ctx): void {
		$ctx->schema->table('POST_EDIT_REVISION_TABLE')
			->addColumn('tripcode', 'VARCHAR(255) DEFAULT NULL', 'name')
			->addColumn('secure_tripcode', 'VARCHAR(255) DEFAULT NULL', 'tripcode');
	}

	public function down(migrationContext $ctx): void {
		$ctx->schema->table('POST_EDIT_REVISION_TABLE')
			->dropColumn('secure_tripcode')
			->dropColumn('tripcode');
	}

	public function detect(migrationContext $ctx): ?bool {
		return $ctx->schema->columnExists('POST_EDIT_REVISION_TABLE', 'tripcode');
	}
};
