<?php

namespace Kokonotsuba\Modules\tripcode;

use function Puchiko\strings\sanitizeStr;

class tripcodeRenderer {
	/**
	 * @param array|\Closure $userCapcodes  The enabled user capcodes, or a closure returning them,
	 *                                      called the first time a tripcode is looked up.
	 * @param array|\Closure $staffCapcodes The capcode key => ['capcodeHtml' => ...] map, or a closure
	 *                                      returning it once every module has had its say.
	 */
	public function __construct(
		private array|\Closure $userCapcodes,
		private array|\Closure $staffCapcodes
	) {}

	private function staffCapcodes(): array {
		if ($this->staffCapcodes instanceof \Closure) {
			$this->staffCapcodes = ($this->staffCapcodes)();
		}

		return $this->staffCapcodes;
	}

	private function userCapcodes(): array {
		if ($this->userCapcodes instanceof \Closure) {
			$this->userCapcodes = ($this->userCapcodes)();
		}

		return $this->userCapcodes;
	}

	public function renderTripcode(
		string $nameHtml, 
		string $tripcode, 
		string $secure_tripcode, 
		string $capcode
	): string {
		// generate the tripcode html
		$tripcodeHtml = $this->generateTripcode($tripcode, $secure_tripcode);

		// generate staff and user capcode html
		$capcodeHtml = $this->generateCapcodeHtml($tripcode, $secure_tripcode, $capcode);

		// build the name + trip html
		$nameHtml = $nameHtml . $tripcodeHtml;
		
		// then wrap it in the capcode html if its noe empty
		if(!empty($capcodeHtml)) {
			$nameHtml = sprintf($capcodeHtml, $nameHtml);
		}

		// return the nameHtml
		return $nameHtml;
	}
	
	private function generateTripcode(string $tripcode, string $secure_tripcode): string {
		// Check for secure tripcode first; use ★ symbol if present
		if($secure_tripcode) {
			return '<span class="postertrip">★' . $secure_tripcode . '</span>';
		}
		// Check for regular tripcode with ◆ symbol
		else if($tripcode) {
			return '<span class="postertrip">◆' . $tripcode . '</span>';
		}
	
		// return empty string if no conditions were met
		return '';
	}

	private function generateCapcodeHtml(string $tripcode = '', string $secure_tripcode = '', string $capcode = ''): string {
		// Staff capcode takes priority
		if($capcode) {
			// generate the staff capcode
			return $this->generateStaffCapcodeWrapper($capcode);
		}

		// Check if either tripcode or secure tripcode has a defined user capcode
		if (!empty($tripcode) || !empty($secure_tripcode)) {
			// generate user capcode html
			$capcodeHtml = $this->generateUserCapcodeHtml($tripcode, $secure_tripcode);
			if (!empty($capcodeHtml)) {
				return $capcodeHtml;
			}
		}

		// otherwise set it blank
		return '';
	}

	private function generateUserCapcodeHtml(string $tripcode, string $secure_tripcode): string {
		// Retrieve the corresponding capcode
		$capcode = $this->findUserCapcode($tripcode, $secure_tripcode);
	
		// If there was no capcode, then return
		if(!$capcode) {
			return '';
		}

		// Extract the capcode color, only a plain hex colour reaches the style attribute
		$capcodeColor = preg_match('/^#?[0-9a-fA-F]{3,8}$/', (string)$capcode['color_hex']) ? $capcode['color_hex'] : 'inherit';
	
		// Extract the capcode text, escaped, with % doubled: the result is used as a sprintf format
		$capcodeText = str_replace('%', '%%', sanitizeStr((string)$capcode['cap_text']));
	
		// Wrap the name HTML and append capcode text, applying the capcode color
		// %s is where the name goes
		$capcodeHtml = '<span class="capcodeSection" style="color:' . $capcodeColor . ';">%s<span class="postercap"> ## ' . $capcodeText . '</span> </span>';

		// return the user capcode html
		return $capcodeHtml;
	}

	private function generateStaffCapcodeWrapper(string $capcode): string {
		$staffCapcodes = $this->staffCapcodes();

		// Handle staff capcodes if defined in the config
		if(array_key_exists($capcode, $staffCapcodes)) {
			// Retrieve the corresponding capcode HTML template
			$capcodeMap = $staffCapcodes[$capcode];
			$capcodePlaceholder = $capcodeMap['capcodeHtml'];
		
			// Apply the capcode formatting (usually wraps or replaces nameHtml)
			$capcodeHtml = '<span class="postername">' . $capcodePlaceholder . '</span>';
		
			// return the html
			return $capcodeHtml;
		} 
		// a capcode nothing defines any more: no wrapper, rather than a format string that eats the name
		else {
			return '';
		}
	}

	/**
	 * The user capcode a post's trip earns: a secure row matches the secure trip, a regular
	 * row the regular trip. A secure trip is checked first, as it is the one that took effect.
	 *
	 * @param string $tripcode Regular tripcode of the post.
	 * @param string $secure_tripcode Secure tripcode of the post.
	 * @return array|null The capcode row, or null.
	 */
	private function findUserCapcode(string $tripcode, string $secure_tripcode): ?array {
		$rows = $this->userCapcodes();

		// secure rows are keyed on the secure trip
		$secureRow = $this->findCapcodeRow($rows, $secure_tripcode, true);
		if ($secureRow !== null) {
			return $secureRow;
		}

		// regular rows on the regular trip
		return $this->findCapcodeRow($rows, $tripcode, false);
	}

	/**
	 * First row with this trip and this secure flag.
	 *
	 * @param array $rows Capcode rows.
	 * @param string $trip Trip to match exactly.
	 * @param bool $isSecure Which kind of row to match.
	 * @return array|null
	 */
	private function findCapcodeRow(array $rows, string $trip, bool $isSecure): ?array {
		// an empty trip never matches
		if ($trip === '') {
			return null;
		}

		foreach ($rows as $row) {
			if ($row['tripcode'] === $trip && !empty($row['is_secure']) === $isSecure) {
				return $row;
			}
		}

		return null;
	}

}