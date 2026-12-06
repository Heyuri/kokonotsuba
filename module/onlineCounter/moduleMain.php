<?php

namespace Kokonotsuba\Modules\onlineCounter;

use Kokonotsuba\module_classes\abstractModuleMain;
use Kokonotsuba\module_classes\traits\listeners\PostMenuListListenerTrait;
use Kokonotsuba\module_classes\traits\listeners\IncludeScriptTrait;
use Kokonotsuba\module_classes\traits\listeners\ModuleHeaderListenerTrait;

use function Kokonotsuba\libraries\_T;

class moduleMain extends abstractModuleMain {
	use ModuleHeaderListenerTrait;
	use PostMenuListListenerTrait;
	use IncludeScriptTrait;

	private $modulePageUrl, $usercounter, $timeout, $staticUrl;

	public function getName(): string {
		return 'Online user count module';
	}

	public function getVersion(): string  {
		return 'Kokonotsuba 2024';
	}

	public function initialize(): void {
		// Clamp to at least 1 minute: this value is emitted as data-timeout and drives the
		// client's poll interval, where 0/empty would become a zero-delay fetch loop. An old
		// stored override can still be 0, so the schema min alone isn't enough.
		$this->timeout = max(1, (int)$this->getModuleConfig('USER_COUNT_TIMEOUT', 10));
		
		$this->staticUrl = $this->getConfig('STATIC_URL');
		
		$this->usercounter = $this->moduleContext->board->getBoardStoragePath().$this->getModuleConfig('USER_COUNT_DAT_FILE');
		
		$this->modulePageUrl = $this->getModulePageURL();

		$this->listenPostMenuList('onRenderPostMenuList');

		$this->registerScript('onlineCounterUpdater.js?v=2');
		$this->listenModuleHeader('onModuleHeaderStylesheet');
	}

	/** The module's own stylesheet. */
	private function onModuleHeaderStylesheet(string &$moduleHeader): void {
		$this->includeStylesheet('onlineCounter.css', $moduleHeader);
	}

	/** Rows the counter file may hold; past it the oldest are dropped. */
	private const MAX_ROWS = 20000;

	/** Seconds before the same visitor's row is rewritten. */
	private const REFRESH_SECONDS = 60;

	/**
	 * Record the visitor and return how many distinct visitors were active within the timeout.
	 * Visitors are stored as keyed hashes of their /24 (IPv4) or /64 (IPv6), never raw addresses.
	 *
	 * @return int
	 */
	private function getUserCount(): int {
		// a separate lock file: the data file is swapped by rename, so a lock on it locks nothing
		$lock = @fopen($this->usercounter . '.lock', 'c');
		if (!$lock) {
			return 0;
		}

		flock($lock, LOCK_EX);

		// active rows, this visitor's included
		$activeUsers = $this->recordVisit($this->readActiveUsers(time()), time());

		flock($lock, LOCK_UN);
		fclose($lock);

		return count($activeUsers);
	}

	/**
	 * Add or refresh this visitor's row, writing the file only when something changed.
	 *
	 * @param array<string, int> $activeUsers Active rows, key => timestamp.
	 * @param int $currentTime Now.
	 * @return array<string, int> Rows after the visit.
	 */
	private function recordVisit(array $activeUsers, int $currentTime): array {
		$key = $this->visitorKey();

		// seen recently: nothing to write
		if (isset($activeUsers[$key]) && $currentTime - $activeUsers[$key] < self::REFRESH_SECONDS) {
			return $activeUsers;
		}

		$activeUsers[$key] = $currentTime;

		// newest last, capped
		$activeUsers = $this->capRows($activeUsers);

		$this->writeActiveUsers($activeUsers);

		return $activeUsers;
	}

	/**
	 * Keep only the newest MAX_ROWS rows.
	 *
	 * @param array<string, int> $activeUsers Rows.
	 * @return array<string, int>
	 */
	private function capRows(array $activeUsers): array {
		// under the cap
		if (count($activeUsers) <= self::MAX_ROWS) {
			return $activeUsers;
		}

		asort($activeUsers);

		return array_slice($activeUsers, -self::MAX_ROWS, null, true);
	}

	/**
	 * The visitor's stored key: an HMAC of its /24 or /64, so the file never holds an address
	 * and rotating through one IPv6 /64 counts once.
	 *
	 * @return string
	 */
	private function visitorKey(): string {
		$ip = $this->moduleContext->request->userIp()->__toString();

		return substr(hash_hmac('sha256', $this->networkOf($ip), (string)$this->getConfig('TRIPSALT', '')), 0, 20);
	}

	/**
	 * The /24 of an IPv4 address or the /64 of an IPv6 one, as text.
	 *
	 * @param string $ip Address.
	 * @return string
	 */
	private function networkOf(string $ip): string {
		$packed = @inet_pton($ip);

		// not an address: use it as given
		if ($packed === false) {
			return $ip;
		}

		// first three or first eight bytes
		return bin2hex(substr($packed, 0, strlen($packed) === 4 ? 3 : 8));
	}

	/**
	 * Read the rows still inside the timeout. Rows past MAX_ROWS are never read.
	 *
	 * @param int $currentTime Now.
	 * @return array<string, int> key => timestamp.
	 */
	private function readActiveUsers(int $currentTime): array {
		$fp = @fopen($this->usercounter, 'r');

		// no file yet
		if (!$fp) {
			return [];
		}

		$activeUsers = [];

		// line by line, bounded
		for ($i = 0; $i <= self::MAX_ROWS && ($line = fgets($fp, 256)) !== false; $i++) {
			$this->keepActiveLine($activeUsers, $line, $currentTime);
		}

		fclose($fp);

		return $activeUsers;
	}

	/**
	 * Add one "key|timestamp" line to the rows if it is still inside the timeout.
	 *
	 * @param array<string, int> &$activeUsers Rows.
	 * @param string $line Line from the file.
	 * @param int $currentTime Now.
	 * @return void
	 */
	private function keepActiveLine(array &$activeUsers, string $line, int $currentTime): void {
		[$key, $stamp] = explode('|', trim($line)) + [null, null];

		// malformed or expired
		if ($key === null || $key === '' || !is_numeric($stamp) || ($currentTime - (int)$stamp) >= ($this->timeout * 60)) {
			return;
		}

		$activeUsers[$key] = (int)$stamp;
	}

	/**
	 * Write the rows to a temporary file and rename it over the counter file.
	 *
	 * @param array<string, int> $activeUsers Rows, key => timestamp.
	 * @return void
	 */
	private function writeActiveUsers(array $activeUsers): void {
		$lines = '';

		// one "key|timestamp" per line
		foreach ($activeUsers as $key => $stamp) {
			$lines .= "{$key}|{$stamp}\n";
		}

		// atomic replace
		$tempFile = $this->usercounter . '.tmp';
		if (file_put_contents($tempFile, $lines) !== false) {
			rename($tempFile, $this->usercounter);
		}
	}
	
	private function onRenderPostMenuList(string &$hookPostInfoHtml): void {
		$userCount = $this->getUserCount();

		// Handle pluralization
		$userWordKey   = $userCount === 1 ? 'online_counter_user_singular'   : 'online_counter_user_multiple';
		$minuteWordKey = $this->timeout === 1 ? 'online_counter_minute_singular' : 'online_counter_minute_multiple';

		$userWord   = _T($userWordKey);
		$minuteWord = _T($minuteWordKey);

		// Build full localized counter text
        $userCounterText = _T(
			'online_counter_text',
			'<span id="countnumber">'.$userCount.'</span>',
			$userWord,
			$this->timeout,
			$minuteWord
		);

		$userCounterHTML = '
			<li id="counterListItemJS" class="js-only">
				<div data-timeout="'.$this->timeout.'" data-modurl="'.$this->modulePageUrl.'&usercountjson" id="usercounter">
					' . $userCounterText . '
				</div>
			</li>';

		$noScriptHtml = '
				<li id="counterListItemNoJS" class="no-js-only">
					<iframe id="counterIframe" title="User counter" src="'.$this->modulePageUrl.'"></iframe>
				</li>
			';

		$hookPostInfoHtml .= $noScriptHtml . $userCounterHTML;
	}

	/**
	 * Outputs the current user count as a JSON response.
	 * 
	 * This helper ensures consistent JSON formatting and prevents any
	 * further processing or template rendering after sending the response.
	 */
	private function outputUserCountJson() {
		// Get the current user count (integer value)
		$userCount = $this->getUserCount();

		// Build the JSON response structure
		$response = [
			'success' => true,
			'active_users' => $userCount,
			'timestamp' => time() // optional metadata for debugging or caching
		];

		// Set header to indicate JSON output
		header('Content-Type: application/json; charset=utf-8');

		// Output the JSON-encoded response safely
		echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

		// Stop execution to avoid sending additional output
		exit;
	}

	public function ModulePage() {
		// If the "usercountjson" parameter is set, output the user count as JSON and stop execution
		if ($this->moduleContext->request->hasParameter('usercountjson', 'GET')) {
			$this->outputUserCountJson();
			return;
		}

		$pageHTML = '<!DOCTYPE html><html>';
		
		// Add CSS so it appears properly inside the iframe
		$pageHTML .= '
			<head>
				<meta charset="utf-8">
				<meta name="viewport" content="width=device-width, initial-scale=1.0">
				<link rel="stylesheet" href="' . $this->staticUrl . 'css/kokoimg/base.css">
			</head>
			<body id="counterIframeBody">';

		$userCount = $this->getUserCount();

		// Handle pluralization
		$userWordKey   = $userCount === 1 ? 'online_counter_user_singular'   : 'online_counter_user_multiple';
		$minuteWordKey = $this->timeout === 1 ? 'online_counter_minute_singular' : 'online_counter_minute_multiple';

		$userWord   = _T($userWordKey);
		$minuteWord = _T($minuteWordKey);

		$userCounterText = _T(
			'online_counter_text',
			'<span id="countnumber">'.$userCount.'</span>',
			$userWord,
			$this->timeout,
			$minuteWord
		);

		$userCounterHTML = '<div id="usercounter" value="'.$this->timeout.'">'.$userCounterText.'</div>';
		$pageHTML .= $userCounterHTML;
		$pageHTML .= '</body></html>';
		
		echo $pageHTML;
	}
}
