<?php

namespace Kokonotsuba\board;

use Exception;
use Kokonotsuba\cache\path_cache\boardPathService;
use Kokonotsuba\containers\appContainer;
use Kokonotsuba\containers\moduleEngineContext;
use Kokonotsuba\database\transactionManager;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\module_classes\moduleEngine;
use Kokonotsuba\post\helper\postDateFormatter;
use Kokonotsuba\template\templateEngine;
use Kokonotsuba\userRole;
use Throwable;

use function Kokonotsuba\libraries\logError;
use function Puchiko\createDirectory;
use function Puchiko\createFileAndWriteText;
use function Puchiko\rollbackCreatedPaths;
use function Puchiko\safeRmdir;
use function Puchiko\strings\isValidSubdomain;
use function Puchiko\strings\normalizeSubdomain;
use function Puchiko\strings\sanitizeStr;

/** Service for assembling, creating, editing, and deleting board objects. */
class boardService {
	/** @var list<callable(): void> */
	private array $changeListeners = [];

	public function __construct(
		private readonly boardRepository $boardRepository,
		private readonly appContainer $container,
		private readonly boardPathService $boardPathService
	) {}

	/** Called after a board is created, edited or deleted, e.g. to forget cached front page HTML. */
	public function onChange(callable $listener): void {
		$this->changeListeners[] = $listener;
	}

	private function notifyChange(): void {
		foreach ($this->changeListeners as $listener) {
			$listener();
		}
	}

	/**
	 * Update editable fields on an existing board.
	 *
	 * @param board $board       The board object to edit.
	 * @param array $inputFields Associative array of field names to new values.
	 * @return void
	 * @throws Exception If no valid fields are provided.
	 */
	public function editBoard(board $board, array $inputFields): void {
		if (empty($inputFields)) {
			throw new BoardException("Fields left empty.");
		}

		$fields = [];

		if (!empty($inputFields['board_identifier'])) {
			$fields['board_identifier'] = $inputFields['board_identifier'];
		}
		if (!empty($inputFields['board_title'])) {
			$fields['board_title'] = $inputFields['board_title'];
		}
		if (!empty($inputFields['board_sub_title'])) {
			$fields['board_sub_title'] = $inputFields['board_sub_title'];
		}
		if (!empty($inputFields['storage_directory_name'])) {
			$fields['storage_directory_name'] = $inputFields['storage_directory_name'];
		}
		if (isset($inputFields['listed'])) {
			$fields['listed'] = $inputFields['listed'] ? 1 : 0;
		}
		// Checked with array_key_exists, not empty(): an empty subdomain is a meaningful value that
		// moves the board back onto the site-wide host, so it has to be saveable.
		if (array_key_exists('subdomain', $inputFields)) {
			$fields['subdomain'] = $this->sanitizeSubdomain((string)$inputFields['subdomain']);
		}

		if (empty($fields)) {
			throw new BoardException("No valid fields provided to update.");
		}

		$this->boardRepository->updateBoardByUID($board->getBoardUID(), $fields);
		$this->notifyChange();
	}

	/**
	 * Delete a board from the database and remove its files and directories.
	 *
	 * @param int $boardUid Board UID to delete.
	 * @return void
	 */
	public function deleteBoard(int $boardUid): void {
		// get the full board data
		$board = $this->getBoard($boardUid);
		
		// get board file properties
		$boardPath = $board->getBoardCachedPath();
		$boardStoragePath = $board->getBoardStoragePath();
		$boardCdnDir = $board->getBoardCdnDir();

		// Delete board from the database. The board_configs row is removed automatically
		// via the ON DELETE CASCADE foreign key on board_uid.
		$this->boardRepository->deleteBoardByUID($boardUid);

		// delete files and directories
		safeRmdir($boardPath);
		safeRmDir($boardStoragePath);
		safeRmDir($boardCdnDir);
		$this->notifyChange();
	}

	/**
	 * Create a new board: validate input, insert the row, then provision its directories and files
	 * inside one transaction. The row is rolled back and created paths removed on failure.
	 *
	 * @param array    $inputFields          User-submitted board creation fields.
	 * @param array    $templateBoardConfig  Config template array with path and file constants.
	 * @param string   $backendDirectory     Absolute path to the backend directory.
	 * @param userRole $requiredRoleLevel    Minimum role level required to create a board.
	 * @param userRole $userRoleLevel        Actual role level of the requesting user.
	 * @return board The newly created board object.
	 * @throws BoardException If the input is invalid, the user is unauthorized, or the board exists.
	 * @throws Throwable If creating the row or its files fails.
	 */
	public function createBoard(array $inputFields, array $templateBoardConfig, string $backendDirectory, userRole $requiredRoleLevel, userRole $userRoleLevel): board {
		// identifier and title are required
		if (empty($inputFields['boardIdentifier']) || empty($inputFields['boardTitle'])) {
			throw new BoardException("Required fields missing.");
		}

		// role gate
		if ($userRoleLevel->isLessThan($requiredRoleLevel)) {
			throw new BoardException("User not authorized for board creation.", 403);
		}

		// validated and normalized fields
		$fields = $this->validateNewBoardFields($inputFields);

		// paths to remove if anything below fails
		$createdPaths = [];

		try {
			// row first, so every directory is named after the id the insert returns
			$newBoardUID = $this->transactionManager()->run(
				function () use (&$createdPaths, $fields, $templateBoardConfig, $backendDirectory): int {
					// the row and the board's files
					return $this->insertBoardAndProvision($fields, $templateBoardConfig, $backendDirectory, $createdPaths);
				}
			);
		} catch (Throwable $e) {
			// run() rolled the row back, remove the directories
			rollbackCreatedPaths($createdPaths);
			throw $e;
		}

		// the committed board, as the database now holds it
		$newBoardFromDatabase = $this->getBoard($newBoardUID);

		// its first static pages; a failure here leaves a board the Rebuild page can finish
		$this->rebuildNewBoard($newBoardFromDatabase);

		// listeners forget what they cached about the board list
		$this->notifyChange();

		return $newBoardFromDatabase;
	}

	/**
	 * Build a just-created board's static pages. The board is already committed, so an error is
	 * logged instead of thrown: throwing would report a failed creation for a board that exists.
	 *
	 * @param board $board The newly created board.
	 * @return void
	 */
	private function rebuildNewBoard(board $board): void {
		try {
			// draw its index pages
			$board->rebuildBoard();
		} catch (Throwable $e) {
			// keep the board, record why its pages are missing
			logError('[createBoard] first rebuild of board ' . $board->getBoardUID() . ' failed: ' . $e->getMessage());
		}
	}

	/**
	 * Validate and normalize the submitted fields of a new board.
	 *
	 * @param array $inputFields User-submitted board creation fields.
	 * @return array{identifier: string, title: string, subTitle: string, listed: int, subdomain: string, fullPath: string}
	 * @throws BoardException If a field is invalid, the identifier is taken or the directory exists.
	 */
	private function validateNewBoardFields(array $inputFields): array {
		// sanitized input
		$boardIdentifier = $this->sanitizeBoardIdentifier($inputFields['boardIdentifier']);

		$boardPath = $this->sanitizeBoardPath($inputFields['boardPath']);

		$boardListed = isset($inputFields['boardListed']) ? (int) $inputFields['boardListed'] : 0;

		// listed is a 0/1 flag
		if (!in_array($boardListed, [0, 1], true)) {
			throw new BoardException("Invalid value for 'boardListed'. Expected 0 or 1.");
		}

		// a clear error instead of a second board with the same identifier
		if ($this->boardRepository->isIdentifierTaken($boardIdentifier)) {
			throw new BoardException("A board with the identifier '{$boardIdentifier}' already exists.");
		}

		// never adopt an existing directory
		$fullBoardPath = $boardPath . '/' . $boardIdentifier . '/';

		if (file_exists($fullBoardPath)) {
			throw new BoardException("The directory '{$fullBoardPath}' already exists.");
		}

		// the fields the insert and provisioning need
		return [
			'identifier' => $boardIdentifier,
			'title' => $this->sanitizeTextField($inputFields['boardTitle']),
			'subTitle' => isset($inputFields['boardSubTitle']) ? $this->sanitizeTextField($inputFields['boardSubTitle']) : '',
			'listed' => $boardListed,
			'subdomain' => $this->sanitizeSubdomain((string) ($inputFields['boardSubdomain'] ?? '')),
			'fullPath' => $fullBoardPath,
		];
	}

	/**
	 * Insert the board row, then create its directories, entry point, UID file and cached path.
	 *
	 * @param array  $fields              Fields from validateNewBoardFields().
	 * @param array  $templateBoardConfig Config template array with path and file constants.
	 * @param string $backendDirectory    Absolute path to the backend directory.
	 * @param array  $createdPaths        Collects every created path, for cleanup on failure.
	 * @return int The new board's UID.
	 */
	private function insertBoardAndProvision(array $fields, array $templateBoardConfig, string $backendDirectory, array &$createdPaths): int {
		// the insert's own id names the storage directory
		$boardUid = $this->boardRepository->addNewBoard($fields['identifier'], $fields['title'], $fields['subTitle'], $fields['listed'], '', $fields['subdomain']);

		$boardStorageDirectoryName = 'storage-' . $boardUid;

		$this->boardRepository->updateBoardByUID($boardUid, ['storage_directory_name' => $boardStorageDirectoryName]);

		// board, upload and thumbnail directories
		$this->createBoardDirectories($boardUid, $fields['fullPath'], $templateBoardConfig, $createdPaths);

		// entry point requiring the backend's koko.php
		$requireString = "\"$backendDirectory{$templateBoardConfig['LIVE_INDEX_FILE']}\"";
		createFileAndWriteText($fields['fullPath'], $templateBoardConfig['LIVE_INDEX_FILE'], "<?php require_once {$requireString}; ?>");

		// board config lives in board_configs, written on the first config save
		$createdPaths[] = createDirectory(getBoardStoragesDir() . $boardStorageDirectoryName);

		// UID file the board bootstrap reads, and the cached path
		createFileAndWriteText($fields['fullPath'], 'boardUID.ini', "board_uid = $boardUid");

		$this->boardPathService->addNew($boardUid, $fields['fullPath']);

		return $boardUid;
	}

	/**
	 * Create the board directory, plus the CDN one when uploads live there, and the upload dirs.
	 *
	 * @param int    $boardUid            The new board's UID.
	 * @param string $fullBoardPath       The board's web-root directory.
	 * @param array  $templateBoardConfig Config template array with path and file constants.
	 * @param array  $createdPaths        Collects every created path, for cleanup on failure.
	 * @return void
	 */
	private function createBoardDirectories(int $boardUid, string $fullBoardPath, array $templateBoardConfig, array &$createdPaths): void {
		// the board's own directory
		$createdPaths[] = createDirectory($fullBoardPath);

		// uploads go under the CDN directory when one is used
		$uploadRoot = $fullBoardPath;

		if ($templateBoardConfig['USE_CDN']) {
			$uploadRoot = $templateBoardConfig['CDN_DIR'] . '/' . $boardUid . '/';
			$createdPaths[] = createDirectory($uploadRoot);
		}

		// upload and thumbnail directories
		$createdPaths[] = createDirectory($uploadRoot . $templateBoardConfig['IMG_DIR']);

		$createdPaths[] = createDirectory($uploadRoot . $templateBoardConfig['THUMB_DIR']);
	}

	/**
	 * The shared transaction manager.
	 *
	 * @return transactionManager
	 */
	private function transactionManager(): transactionManager {
		// registered by coreProvider
		return $this->container->get('transactionManager');
	}


	/**
	 * Validate and sanitize a board identifier (alphanumeric, dashes, underscores only).
	 *
	 * @param string $input Raw identifier input.
	 * @return string Sanitized board identifier.
	 * @throws Exception If the identifier contains invalid characters.
	 */
    private function sanitizeBoardIdentifier($input) {
        $input = trim($input);
        // Only allow alphanumeric, underscores, and dashes
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $input)) {
            throw new BoardException("Invalid board identifier.");
        }
        return $input;
    }

	/**
	 * Validate and normalize a board subdomain ('cgi', 'dis', …).
	 *
	 * Rejecting a bad value here means a typo surfaces as an error on the board form instead of
	 * silently producing a broken host when the board is rendered. An empty subdomain is valid and
	 * means "serve this board from the site-wide WEBSITE_URL".
	 *
	 * @param string $input Raw subdomain input.
	 * @return string Normalized subdomain, or '' for none.
	 * @throws Exception If the value is not a usable DNS name.
	 */
	private function sanitizeSubdomain(string $input): string {
		$subdomain = normalizeSubdomain($input);

		if ($subdomain !== '' && !isValidSubdomain($subdomain)) {
			throw new BoardException("Invalid board subdomain. Use dot-separated DNS labels of letters, digits and hyphens (e.g. 'cgi'), or leave it empty.");
		}

		return $subdomain;
	}

	/**
	 * Validate that a board path is an existing directory and strip trailing slashes.
	 *
	 * @param string $input Raw path input.
	 * @return string Normalized directory path.
	 * @throws Exception If the path is not a valid existing directory.
	 */
    private function sanitizeBoardPath($input) {
        $input = rtrim(trim($input), '/');  // Remove any trailing slashes
        if (!is_dir($input)) {
            throw new BoardException("Invalid board path.");
        }
        return $input;
    }

	/**
	 * Strip dangerous characters from a free-text board field.
	 *
	 * @param string $input Raw text input.
	 * @return string HTML-entity-escaped text.
	 */
    private function sanitizeTextField($input) {
        return sanitizeStr(trim($input));  // Convert special chars to HTML entities
    }

	/**
	 * Assemble and return board objects for an array of board UIDs.
	 *
	 * @param int[] $boardUIDs Array of board UIDs to fetch.
	 * @return board[]|null Array of board objects, or null if none found.
	 */
	public function getBoardsFromUIDs(array $boardUIDs): ?array {
		// Ensure $uidList is an array
		if (!is_array($boardUIDs)) {
			$boardUIDs = [$boardUIDs];
		}
	
		// Sanitize each value to be an integer
		$boardUIDs = array_map('intval', $boardUIDs);

		$boardDataList = $this->boardRepository->getBoardsFromUIDs($boardUIDs);

		$boards = $this->assembleBoardsFromArray($boardDataList);

		return $boards;
	}

	
	/**
	 * Assemble and return all regular boards (UID > 0).
	 *
	 * @return board[]|null Array of board objects, or null if none found.
	 */
	public function getAllRegularBoards(): ?array {
		$allBoardsData = $this->boardRepository->getAllRegularBoards();

		$boards = $this->assembleBoardsFromArray($allBoardsData);

		return $boards;
	}

	/**
	 * Assemble and return all listed boards.
	 *
	 * @return board[]|null Array of board objects, or null if none found.
	 */
	public function getAllListedBoards(): ?array {
		$allBoardsData = $this->boardRepository->getAllListedBoards();

		$boards = $this->assembleBoardsFromArray($allBoardsData);

		return $boards;
	}

	/** The first listed board's URL, where the front page sends staff to log in; '' when none is listed. */
	public function getFirstListedBoardUrl(): string {
		$boards = $this->getAllListedBoards() ?? [];
		$firstBoard = reset($boards);

		return $firstBoard ? $firstBoard->getBoardURL(true) : '';
	}

	/**
	 * Assemble and return all boards.
	 *
	 * @return board[]|null Array of board objects, or null if none found.
	 */
	public function getAllBoards(): ?array {
		$allBoardsData = $this->boardRepository->getAllBoards();

		$boards = $this->assembleBoardsFromArray($allBoardsData);

		return $boards;
	}

	private function assembleBoardsFromArray(array $boardDataList): ?array {
		$boards = [];

		foreach($boardDataList as $boardData) {
			$boards[] = $this->assembleBoard($boardData);
		}

		return $boards;
	}

	/**
	 * Fetch a single board object by its UID.
	 *
	 * @param int $boardUid Board UID.
	 * @return board|null The assembled board, or null if not found.
	 * @throws Exception If the board data exists but cannot be assembled into a board instance.
	 */
	public function getBoard(int $boardUid): ?board {
		$boardData = $this->boardRepository->getBoardByUID($boardUid);

		// return null if board data doesn't exist
		if(!$boardData) {
			return null;
		}

		$board = $this->assembleBoard($boardData);

		// If it's not a proper instance of a board - throw exception
		if (!$board instanceof board) {
			throw new Exception("Board could not be assembled.");
		}

		return $board;
	}

	/**
	 * Build a board object from a boardData DTO, wiring all required dependencies.
	 *
	 * @param boardData $boardData Hydrated board data DTO.
	 * @return board|null Fully assembled board object, or null on failure.
	 */
	private function assembleBoard(boardData $boardData): ?board {
		// The board's own config (site config + its overrides) is resolved on first use; until then
		// keys no board can override are read from the shared site config.
		$configService = $this->container->get('configService');
		// the board uid
		$boardUid = $boardData->getBoardUID();
		// a lazy config resolver for this board
		$resolveConfig = static fn(): array => $configService->getEffectiveConfig($boardUid);

		// the assembled board
		$board = new board($this->container->get('boardPostNumbers'), $boardData, $this->container->get('boardPathService'), $resolveConfig, $configService->getSiteConfig());

		// initialize dependencies for setter inject
		// Engines instantiate every enabled module, so they are built on first use rather than for
		// every board in the list on every request.
		$board->setEngineFactory(function (board $board): void {
			$templateEngine = $this->initializeTemplateEngine($board);
			$board->setTemplateEngine($templateEngine);
		
			$liveIndexFile = $board->getConfigValue('LIVE_INDEX_FILE');

			$boardConfig = $board->loadBoardConfig();
			$postDateFormatter = new postDateFormatter($boardConfig['TIME_ZONE']);

			$moduleEngineContext = new moduleEngineContext(
				$boardConfig,
				$liveIndexFile,
				$board->getConfigValue('ModuleList'),
				$templateEngine,
				$board,
				$postDateFormatter,
				$this->container
			);
			
			$moduleEngine = new moduleEngine($moduleEngineContext);
		
			// setter inject certain dependencies
			$board->setModuleEngine($moduleEngine);

			$boardRebuilder = new boardRebuilder($board,
				$moduleEngine,
				$templateEngine,
				$this->container->get('actionLoggerService'),
				$this->container->get('threadRepository'),
				$this->container->get('threadService'),
				$this->container->get('quoteLinkService'),
				$this->container->get('postRenderingPolicy'),
				$this->container->get('request'));

			$board->setBoardRebuilder($boardRebuilder);
		});

		// It's all set up now. So we can return it 
		return $board;
	}

	/**
	 * Instantiate and configure the template engine for the given board.
	 *
	 * @param board $board Board object to resolve the template file for.
	 * @return templateEngine Configured template engine instance.
	 * @throws BoardException If the resolved template file path is null.
	 */
	private function initializeTemplateEngine(board $board): templateEngine {
		$config = $board->loadBoardConfig();

		$templateFile = null;

		// If not viewing a thread, it's a reply page, otherwise it's an index page
		$isReply = $this->container->get('request')->isViewingThread() === true;

		$templateKey = $isReply ? 'REPLY_TEMPLATE_FILE' : 'TEMPLATE_FILE';
		$templateFileName = $board->getConfigValue($templateKey, 'TEMPLATE_FILE');

		if ($templateFileName !== null) {
			$templateFile = getBackendDir() . 'templates/' . str_replace('.tpl', '', $templateFileName);
		}

		if ($templateFile === null) {
			throw new BoardException("Template file path is null!");
		}

		$dependencies = [
			'config'	=> $config,
			'boardData'	=> [
				'title'		=> $board->getBoardTitle(),
				'subtitle'	=> $board->getBoardSubTitle()
			]
		];

		return new templateEngine($templateFile, $dependencies);
	}

	/**
	 * Load a board by reading its board_uid from a boardUID.ini bootstrap file.
	 *
	 * @param string $bootstrapFile Absolute path to the boardUID.ini file.
	 * @return board The assembled board object.
	 */
	public function getBoardFromBootstrapFile(string $bootstrapFile): board {
		$boardUIDIni = parse_ini_file($bootstrapFile, true);

		if (!$boardUIDIni) {
			die("Error: Failed to parse '$bootstrapFile'. Please check that the file exists and has valid INI syntax.");
		}

		if (!isset($boardUIDIni['board_uid']) || empty($boardUIDIni['board_uid'])) {
			die("Error: 'board_uid' is not set or is empty in 'boardUID.ini'. Please provide a valid board UID.");
		}

		$boardUID = $boardUIDIni['board_uid'];
		$board = $this->getBoard($boardUID);

		if (!$board) {
			die("Error: Board with UID '$boardUID' not found in the database. Contact the administrator if you believe this is incorrect.");
		}

		return $board;
	}

}
