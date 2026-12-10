<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\tableBlueprint;
use Kokonotsuba\migrations\migrationContext;

/**
 * One row per post a spam rule refused, kept for tuning the rules.
 *
 * Every text field is stored as the rule saw it (normalized, or as typed for regex rules), with
 * the matched span as byte offsets into the field that tripped. The rule's pattern is copied
 * so the hit still reads right after the rule is edited or deleted.
 */
return new class extends migration {
	public function description(): string {
		return 'Spam filter hit records';
	}

	/** DDL, so MariaDB commits implicitly: not a rollback unit. */
	public function isTransactional(): bool {
		return false;
	}

	public function up(migrationContext $ctx): void {
		$ctx->schema->createTable('SPAM_HIT_TABLE', function (tableBlueprint $t): void {
			$t->column('id', 'BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT');
			$t->column('rule_id', 'BIGINT(20) UNSIGNED DEFAULT NULL');
			$t->column('rule_pattern', 'TEXT NOT NULL');
			$t->column('match_type', 'VARCHAR(16) NOT NULL');
			$t->column('rule_action', 'VARCHAR(16) NOT NULL');
			$t->column('ban_id', 'BIGINT(20) UNSIGNED DEFAULT NULL');
			$t->column('board_uid', 'INT(11) NOT NULL');
			// subject, comment, name, email or filename
			$t->column('hit_field', 'VARCHAR(16) NOT NULL');
			$t->column('match_start', 'INT(10) UNSIGNED NOT NULL DEFAULT 0');
			$t->column('match_length', 'INT(10) UNSIGNED NOT NULL DEFAULT 0');
			$t->column('name', 'TEXT NOT NULL');
			$t->column('email', 'TEXT NOT NULL');
			$t->column('subject', 'TEXT NOT NULL');
			$t->column('comment', 'MEDIUMTEXT NOT NULL');
			// one file name per line
			$t->column('filenames', 'TEXT NOT NULL');
			$t->column('ip_address', 'VARCHAR(255) DEFAULT NULL');
			$t->column('hit_at', 'DATETIME NOT NULL');
			$t->primary('id');
			$t->index('idx_spam_hit_at', ['hit_at']);
			$t->index('idx_spam_hit_rule', ['rule_id', 'hit_at']);
			$t->foreign('fk_spam_hit_rule', 'rule_id', 'SPAM_STRING_TABLE', 'id', 'SET NULL', 'CASCADE');
		});
	}

	public function down(migrationContext $ctx): void {
		$ctx->schema->dropTable('SPAM_HIT_TABLE');
	}

	public function detect(migrationContext $ctx): ?bool {
		return $ctx->schema->tableExists('SPAM_HIT_TABLE');
	}
};
