<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\migrationContext;

/** Lets the file name search find a file by its stored timestamp name. */
return new class extends migration {
	public function description(): string {
		return 'Index files by stored file name';
	}

	/** DDL, so MariaDB commits implicitly: not a rollback unit. */
	public function isTransactional(): bool {
		return false;
	}

	public function up(migrationContext $ctx): void {
		// TEXT column, so a prefix; stored names are millisecond timestamps
		$ctx->schema->table('FILE_TABLE')
			->addIndex('idx_file_stored_filename', ['stored_filename(32)']);
	}

	public function down(migrationContext $ctx): void {
		$ctx->schema->table('FILE_TABLE')
			->dropIndex('idx_file_stored_filename');
	}

	public function detect(migrationContext $ctx): ?bool {
		return $ctx->schema->indexExists('FILE_TABLE', 'idx_file_stored_filename');
	}
};
