<?php

use Kokonotsuba\migrations\migration;
use Kokonotsuba\migrations\tableBlueprint;
use Kokonotsuba\migrations\migrationContext;

/**
 * How each post reached the board: Tor exit, VPN/datacenter range, bare, or not checked.
 *
 * One row per post, written once when the post is inserted, so the verdict outlives the
 * IP being anonymized and the lists changing later. No IP is stored here.
 */
return new class extends migration {
	public function description(): string {
		return 'Proxy check verdicts per post';
	}

	/** DDL, so MariaDB commits implicitly: not a rollback unit. */
	public function isTransactional(): bool {
		return false;
	}

	public function up(migrationContext $ctx): void {
		$ctx->schema->createTable('PROXY_CHECK_TABLE', function (tableBlueprint $t): void {
			$t->column('post_uid', 'INT(11) NOT NULL');
			// proxyConnectionType value: 0 unknown, 1 bare, 2 vpn, 3 tor
			$t->column('connection_type', 'TINYINT(1) NOT NULL DEFAULT 0');
			$t->column('checked_at', 'DATETIME NOT NULL');
			$t->primary('post_uid');
			$t->index('idx_proxy_check_type', ['connection_type']);
			$t->foreign('fk_proxy_check_post_uid', 'post_uid', 'POST_TABLE', 'post_uid', 'CASCADE');
		});
	}

	public function down(migrationContext $ctx): void {
		$ctx->schema->dropTable('PROXY_CHECK_TABLE');
	}

	public function detect(migrationContext $ctx): ?bool {
		return $ctx->schema->tableExists('PROXY_CHECK_TABLE');
	}
};
