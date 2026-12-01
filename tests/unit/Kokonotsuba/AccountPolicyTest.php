<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\policy\accountPolicy;
use Kokonotsuba\userRole;

/** Who may manage accounts, act on which account, and give which role. */
final class AccountPolicyTest extends TestCase {
	private const SELF_ID = 1;
	private const OTHER_ID = 2;

	private function policy(userRole $role, array $authLevels = []): accountPolicy {
		return new accountPolicy($authLevels, $role, self::SELF_ID);
	}

	public function testManagingAccountsDefaultsToAdmin(): void {
		// below Admin: no account management
		$this->assertFalse($this->policy(userRole::LEV_MANAGER)->canManageAccounts());
		$this->assertTrue($this->policy(userRole::LEV_ADMIN)->canManageAccounts());

		// a configured level replaces the default
		$levels = ['CAN_MANAGE_ACCOUNTS' => userRole::LEV_MANAGER];
		$this->assertTrue($this->policy(userRole::LEV_MANAGER, $levels)->canManageAccounts());
	}

	public function testActsOnlyOnRolesStrictlyBelow(): void {
		$admin = $this->policy(userRole::LEV_ADMIN);

		// lower roles are fair game
		$this->assertTrue($admin->canActOn(self::OTHER_ID, userRole::LEV_MANAGER));
		$this->assertTrue($admin->canActOn(self::OTHER_ID, userRole::LEV_USER));

		// equal or higher is not
		$this->assertFalse($admin->canActOn(self::OTHER_ID, userRole::LEV_ADMIN));
		$this->assertFalse($admin->canActOn(self::OTHER_ID, userRole::LEV_SYSTEM));
	}

	public function testNeverActsOnSelf(): void {
		// even with a stale lower role on the target row, your own id is refused
		$this->assertFalse($this->policy(userRole::LEV_ADMIN)->canActOn(self::SELF_ID, userRole::LEV_USER));
	}

	public function testNonManagersActOnNobody(): void {
		$this->assertFalse($this->policy(userRole::LEV_MANAGER)->canActOn(self::OTHER_ID, userRole::LEV_USER));
	}

	public function testAdminMayGrantAdminButNotSystem(): void {
		$admin = $this->policy(userRole::LEV_ADMIN);

		// every assignable role up to and including Admin
		foreach (userRole::assignableRoles() as $role) {
			$this->assertTrue($admin->canAssignRole($role), $role->name);
		}

		// LEV_NONE and LEV_SYSTEM are never given
		$this->assertFalse($admin->canAssignRole(userRole::LEV_NONE));
		$this->assertFalse($admin->canAssignRole(userRole::LEV_SYSTEM));
	}

	public function testDelegatedManagerGivesOnlyLowerRoles(): void {
		$manager = $this->policy(userRole::LEV_MANAGER, ['CAN_MANAGE_ACCOUNTS' => userRole::LEV_MANAGER]);

		// below Manager only
		$this->assertTrue($manager->canAssignRole(userRole::LEV_MODERATOR));
		$this->assertFalse($manager->canAssignRole(userRole::LEV_MANAGER));
		$this->assertFalse($manager->canAssignRole(userRole::LEV_ADMIN));
	}

	public function testChangeRoleNeedsBothChecks(): void {
		$admin = $this->policy(userRole::LEV_ADMIN);

		// promote a Manager to Admin: allowed
		$this->assertTrue($admin->canChangeRole(self::OTHER_ID, userRole::LEV_MANAGER, userRole::LEV_ADMIN));

		// demote another Admin: the target is not below you
		$this->assertFalse($admin->canChangeRole(self::OTHER_ID, userRole::LEV_ADMIN, userRole::LEV_MANAGER));

		// change your own role: refused
		$this->assertFalse($admin->canChangeRole(self::SELF_ID, userRole::LEV_MANAGER, userRole::LEV_ADMIN));
	}
}
