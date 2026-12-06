<?php

namespace Kokonotsuba\Modules\privateMessage;

use Closure;
use function Kokonotsuba\libraries\containsFakeTripSymbol;
use function Kokonotsuba\libraries\generateTripcode;
use function Kokonotsuba\libraries\markFraudsterName;
use function Kokonotsuba\libraries\stripNameControls;
use function Puchiko\strings\sanitizeStr;
use function Puchiko\session\ensureSession;

class messageUtility {
	public function __construct(
        private Closure $getModulePageURLCallable,
		private string $tripSalt = '',
	) {}

	public function isValidTripCode(string $tripCode): bool {
		// accepts secure and regular tripcodes; '!'/'!!' are legacy
		// equivalents of the '◆'/'★' trip key prefixes
		return (
			preg_match('/^◆.{10,}$/u', $tripCode) === 1 ||
			preg_match('/^★.{10,}$/u', $tripCode) === 1 ||
			preg_match('/^!{1,2}.{10,}$/u', $tripCode) === 1
		);
	}

	public function isValidTripCodeInput(string $tripCode): bool {
		return preg_match('/^#{1,2}.+$/', $tripCode) === 1;
	}

	/**
	 * Build the prefixed tripcode identity used as a PM address from a post's
	 * raw tripcode columns. Secure tripcodes take priority over regular ones.
	 * Returns an empty string when the post has no tripcode.
	 */
	public function buildTripcodeIdentity(string $tripcode, string $secureTripcode): string {
		if ($secureTripcode !== '') {
			return '★' . $secureTripcode;
		}

		if ($tripcode !== '') {
			return '◆' . $tripcode;
		}

		return '';
	}

	public function getUsertripCode(): ?string {
		return $_SESSION['private_message_tripcode'] ?? null;
	}

	/**
	 * @param bool $automatic True when the identity was adopted from a post rather
	 *                        than chosen on the login form.
	 */
	public function setUsertripCode(string $tripCode, bool $automatic = false): void {
		// the identity is kept in the session, so make sure one is running
		ensureSession();

		$_SESSION['private_message_tripcode'] = $tripCode;
		$_SESSION['private_message_tripcode_automatic'] = $automatic;
	}

	public function logoutUser(): void {
		unset($_SESSION['private_message_tripcode'], $_SESSION['private_message_tripcode_automatic']);
	}

	public function isLoggedIn(): bool {
		$tripCode = $this->getUsertripCode();
		return $tripCode !== null && $this->isValidTripCode($tripCode);
	}

	public function loginUser(string $input): void {
		$tripcode = '';
		$secure_tripcode = '';
		if (str_starts_with($input, '##')) {
			$secure_tripcode = substr($input, 2);
		} else {
			$tripcode = substr($input, 1);
		}

		generateTripcode($tripcode, $secure_tripcode, $this->tripSalt);

		if ($secure_tripcode) {
			$this->setUsertripCode('★' . $secure_tripcode);
		} else {
			$this->setUsertripCode('◆' . $tripcode);
		}
	}

	/**
	 * Log in as the tripcode a post was just made with. Posting with a tripcode proves
	 * the same thing the login form asks for, so no second login is needed, and it
	 * replaces any earlier identity: a login forced on the user by someone else is
	 * undone the next time they post with their own trip.
	 *
	 * @param string $tripcode Regular tripcode column of the post.
	 * @param string $secureTripcode Secure tripcode column of the post.
	 * @return void
	 */
	public function loginFromPostTripcode(string $tripcode, string $secureTripcode): void {
		$identity = $this->buildTripcodeIdentity($tripcode, $secureTripcode);

		// no trip, or already signed in as it
		if ($identity === '' || $identity === $this->getUsertripCode()) {
			return;
		}

		$this->setUsertripCode($identity, true);
	}

	public function getModulePageURL(array $additionalParams = [], bool $includeBaseUrl = false): string {
        return ($this->getModulePageURLCallable)($additionalParams, false, $includeBaseUrl);
	}

	public function parseName(string $rawName): array {
		[$nameOnly, $tripcode, $secureTripcode] = array_map('trim', explode('#', $rawName . '##'));

		generateTripcode($tripcode, $secureTripcode, $this->tripSalt);

		$tripcodeHash = '';
		if ($secureTripcode) {
			$tripcodeHash = '★' . $secureTripcode;
		} elseif ($tripcode) {
			$tripcodeHash = '◆' . $tripcode;
		}

		// the same fake-trip rule as a post's name
		$nameOnly = $this->cleanSenderName($nameOnly);

		return [
			'name' => sanitizeStr($nameOnly),
			'tripcode' => $tripcodeHash,
		];
	}

	/**
	 * Strip bidi and zero-width characters from a PM sender name and mark one that fakes a trip.
	 *
	 * @param string $name Name part of what the sender typed.
	 * @return string Cleaned name.
	 */
	private function cleanSenderName(string $name): string {
		$name = stripNameControls($name);

		// a name passing for a trip is marked, as on posts
		if (containsFakeTripSymbol($name)) {
			return markFraudsterName($name);
		}

		return $name;
	}
}