<?php

namespace Kokonotsuba\account;

use Kokonotsuba\action_log\actionType;
use Kokonotsuba\action_log\actionLoggerService;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\log_in\loginSessionHandler;
use Kokonotsuba\policy\accountPolicy;
use Kokonotsuba\request\request;
use Kokonotsuba\userRole;

use function Kokonotsuba\libraries\_T;

use const Kokonotsuba\GLOBAL_BOARD_UID;

/** Service for managing staff account lifecycle: creation, deletion, promotion, and password resets. */
class accountService {
	public function __construct(
        private readonly accountRepository $accountRepository, 
        private readonly actionLoggerService $actionLoggerService,
        private readonly request $request) {}
	
	/**
	 * Load an account the viewer may act on.
	 *
	 * @throws BoardException 404 when it does not exist, 403 when it is the viewer or not below their role.
	 */
	private function requireActionableAccount(int $id, accountPolicy $accountPolicy): staffAccount {
		// the account must exist
		$account = $this->accountRepository->getAccountByID($id);
		if(!$account instanceof staffAccount) {
			throw new BoardException(_T('account_not_found'), 404);
		}

		// and sit strictly below the viewer, who is not acting on themselves
		if(!$accountPolicy->canActOn($account->getId(), $account->getRoleLevel())) {
			throw new BoardException(_T('account_action_denied'), 403);
		}

		return $account;
	}

	/**
	 * Delete an account by its primary key.
	 *
	 * @param int $id Account primary key.
	 * @throws BoardException When the viewer may not act on it.
	 * @return void
	 */
	public function handleAccountDelete(int $id, accountPolicy $accountPolicy) {
		$this->requireActionableAccount($id, $accountPolicy);
		$this->accountRepository->deleteAccountByID($id);	
	}

	/**
	 * Delete several accounts, all or none: every id is checked before any is deleted.
	 *
	 * @param int[] $ids Account primary keys.
	 * @throws BoardException When the viewer may not act on one of them.
	 */
	public function handleAccountBulkDelete(array $ids, accountPolicy $accountPolicy): void {
		// check them all first so one refusal deletes nothing
		$ids = array_unique(array_map('intval', $ids));
		foreach($ids as $id) {
			$this->requireActionableAccount($id, $accountPolicy);
		}

		// then delete
		foreach($ids as $id) {
			$this->accountRepository->deleteAccountByID($id);
		}
	}

	/**
	 * Demote an account to the next role down the assignable ladder.
	 * No-ops if the account is already at the lowest assignable role.
	 *
	 * @param int $id Account primary key.
	 * @throws BoardException When the viewer may not act on it.
	 * @return void
	 */
	public function handleAccountDemote(int $id, accountPolicy $accountPolicy) {
		$account = $this->requireActionableAccount($id, $accountPolicy);

		// already at the bottom of the ladder
		$demotedRole = $account->getRoleLevel()->demoted();
		if($demotedRole === null) return;

		$this->accountRepository->updateAccountRoleByID($id, $demotedRole->value);
	}

	/**
	 * Promote an account to the next role up the assignable ladder.
	 * No-ops if the account is already at the highest assignable role.
	 *
	 * @param int $id Account primary key.
	 * @throws BoardException When the viewer may not act on it or may not give the next role.
	 * @return void
	 */
	public function handleAccountPromote(int $id, accountPolicy $accountPolicy) {
		$account = $this->requireActionableAccount($id, $accountPolicy);

		// already at the top of the ladder
		$promotedRole = $account->getRoleLevel()->promoted();
		if($promotedRole === null) return;

		// the new role must be one the viewer may give
		if(!$accountPolicy->canAssignRole($promotedRole)) {
			throw new BoardException(_T('account_role_denied'), 403);
		}

		$this->accountRepository->updateAccountRoleByID($id, $promotedRole->value);
	}

	/**
	 * Create a new staff account.
	 *
	 * @param bool   $isHashed Whether $password is already bcrypt-hashed.
	 * @param string $password Plain-text password (or hash if $isHashed is true).
	 * @param string $username New account username.
	 * @param int    $role     Initial role level integer.
	 * @throws BoardException If the role is not one the viewer may give, or the username is taken.
	 * @return void
	 */
	public function handleAccountCreation(bool $isHashed, string $password, string $username, int $role, accountPolicy $accountPolicy) {
		// role comes straight off the form - only accept an assignable role the viewer may give
		$roleLevel = userRole::fromStored($role);
		if(!$accountPolicy->canAssignRole($roleLevel)) {
			throw new BoardException(_T('account_role_denied'), 403);
		}

		// a taken username is the client's mistake, not a crash
		if($this->accountRepository->getAccountByUsername($username)) {
			throw new BoardException(_T('account_username_taken'), 409);
		}

		// don't hash the password if its being passed as hashed from the request
		if(!$isHashed) {
			$passwordHash = password_hash($password, PASSWORD_DEFAULT);
		} else {
			$passwordHash = $password;
		}

		// a create racing this one still trips the unique index
		try {
			$this->accountRepository->addNewAccount($username, $roleLevel->value, $passwordHash);
		} catch(\PDOException $e) {
			if($e->getCode() === '23000') {
				throw new BoardException(_T('account_username_taken'), 409);
			}
			throw $e;
		}
		$this->actionLoggerService->logAction("Registered a new account ($username)", GLOBAL_BOARD_UID, actionType::ACCOUNT_CREATE);
	}

	/**
	 * Reset a staff member's own password and refresh the live session.
	 *
	 * @param staffAccountFromSession $staffAccountFromSession Session wrapper of the account resetting their password.
	 * @param string $newAccountPasswordForReset New plain-text password.
	 * @return void
	 */
	public function handleAccountPasswordReset(staffAccountFromSession $staffAccountFromSession, string $newAccountPasswordForReset) {
		$loginSessionHandler = new loginSessionHandler($this->request);
		$accountID = $staffAccountFromSession->getUID();
		
		// hash the password
		$passwordHash = password_hash($newAccountPasswordForReset, PASSWORD_DEFAULT);

		// update the account in database
		$this->accountRepository->updateAccountPasswordHashById($accountID, $passwordHash);

		//refresh session values
		$accountAfterPasswordUpdate = $this->accountRepository->getAccountById($accountID);
		$loginSessionHandler->login($accountAfterPasswordUpdate);

		$this->actionLoggerService->logAction("Reset password", GLOBAL_BOARD_UID, actionType::ACCOUNT_PASSWORD);
	}

	/**
	 * Admin: reset another account's password by ID.
	 *
	 * @param int    $accountId  Target account primary key.
	 * @param string $newPassword New plain-text password.
	 * @throws BoardException When the viewer may not act on it.
	 * @return void
	 */
	public function handleAdminPasswordReset(int $accountId, string $newPassword, accountPolicy $accountPolicy): void {
		$this->requireActionableAccount($accountId, $accountPolicy);

		$passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
		$this->accountRepository->updateAccountPasswordHashById($accountId, $passwordHash);
		$this->actionLoggerService->logAction("Admin reset password for account #$accountId", GLOBAL_BOARD_UID, actionType::ACCOUNT_PASSWORD);
	}
	
}