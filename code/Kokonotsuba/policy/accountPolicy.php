<?php

namespace Kokonotsuba\policy;

use Kokonotsuba\userRole;

/**
 * What the viewer may do to accounts. A viewer acts only on accounts strictly below their own
 * role and never on themselves; Admin is the one role an Admin may also hand out.
 */
class accountPolicy extends policyBase {
	/** The account list, creation and the per-account actions. */
	public function canManageAccounts(): bool {
		return $this->roleLevel->isAtLeast($this->authLevels['CAN_MANAGE_ACCOUNTS'] ?? userRole::LEV_ADMIN);
	}

	/** Delete, demote, promote or reset the password of the account with this id and role. */
	public function canActOn(int $targetId, userRole $targetRole): bool {
		// account managers only
		if (!$this->canManageAccounts()) {
			return false;
		}

		// never on yourself
		if ($this->accountId !== null && $targetId === $this->accountId) {
			return false;
		}

		// only on roles strictly below your own
		return $targetRole->isLessThan($this->roleLevel);
	}

	/** Whether the viewer may give this role, at creation or by promotion. */
	public function canAssignRole(userRole $role): bool {
		// account managers only, and only roles an account can hold
		if (!$this->canManageAccounts() || !$role->isAssignable()) {
			return false;
		}

		// an Admin may make another Admin
		if ($role === userRole::LEV_ADMIN && $this->roleLevel->isAtLeast(userRole::LEV_ADMIN)) {
			return true;
		}

		// otherwise strictly below your own role
		return $role->isLessThan($this->roleLevel);
	}

	/** Change the target's role from what it is to $newRole. */
	public function canChangeRole(int $targetId, userRole $targetRole, userRole $newRole): bool {
		return $this->canActOn($targetId, $targetRole) && $this->canAssignRole($newRole);
	}
}
