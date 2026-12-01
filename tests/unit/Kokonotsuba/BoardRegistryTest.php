<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\InMemoryConfigRepository;
use Koko\Tests\Framework\TestCase;
use Kokonotsuba\board\board;
use Kokonotsuba\board\boardData;
use Kokonotsuba\board\boardPostNumbers;
use Kokonotsuba\board\boardRegistry;
use Kokonotsuba\cache\path_cache\boardPathService;
use Kokonotsuba\config\configSchema;
use Kokonotsuba\config\configService;
use ReflectionClass;

use const Kokonotsuba\GLOBAL_BOARD_UID;

/**
 * The lazy board registry: lookups by uid, identifier and quote reference, and boards that
 * resolve their own config only when something board-scoped is read.
 */
class BoardRegistryTest extends TestCase {

	/** A board with a lazy config that counts how often it is resolved. */
	private function lazyBoard(int $uid, string $identifier, string $subdomain = '', array $site = [], ?int &$resolved = null, bool $listed = true): board {
		// the row the board is built from
		$data = new boardData();
		$data->board_uid = $uid;
		$data->board_identifier = $identifier;
		$data->board_title = "Board {$identifier}";
		$data->subdomain = $subdomain;
		$data->listed = $listed;

		// collaborators the tested paths never call
		$postNumbers = (new ReflectionClass(boardPostNumbers::class))->newInstanceWithoutConstructor();
		$paths = (new ReflectionClass(boardPathService::class))->newInstanceWithoutConstructor();

		// the board's own config is the site config plus one override
		$resolved = 0;
		$resolver = function () use (&$resolved, $site): array {
			$resolved++;
			return ['PAGE_DEF' => 99] + $site;
		};

		return new board($postNumbers, $data, $paths, $resolver, $site);
	}

	// ---- lookups ------------------------------------------------------------

	public function testLookupsByUidAndIdentifier(): void {
		$registry = new boardRegistry([$this->lazyBoard(1, 'b'), $this->lazyBoard(2, 'g')]);

		$this->assertSame('g', $registry->get(2)?->getBoardIdentifier());
		$this->assertNull($registry->get(3));
		$this->assertSame(1, $registry->getByIdentifier('b')?->getBoardUID());
		$this->assertNull($registry->getByIdentifier('nope'));
		$this->assertSame([1, 2], $registry->uids());
		$this->assertSame(2, $registry->count());
	}

	public function testGetManyKeepsBoardListOrderAndSkipsUnknownUids(): void {
		$registry = new boardRegistry([$this->lazyBoard(1, 'b'), $this->lazyBoard(2, 'g'), $this->lazyBoard(3, 'lit')]);

		$uids = array_map(fn(board $b) => $b->getBoardUID(), $registry->getMany(['3', 1, 99]));

		$this->assertSame([1, 3], $uids);
	}

	public function testListedLeavesUnlistedBoardsOut(): void {
		$registry = new boardRegistry([$this->lazyBoard(1, 'b'), $this->lazyBoard(2, 'staff', listed: false)]);

		$this->assertSame(['b'], array_map(fn(board $b) => $b->getBoardIdentifier(), $registry->listed()));
		$this->assertCount(2, $registry->all());
	}

	public function testPlainReferencePrefersTheBoardWithoutASubdomain(): void {
		$registry = new boardRegistry([$this->lazyBoard(5, 'b', 'img'), $this->lazyBoard(1, 'b')]);

		$this->assertSame(1, $registry->getByReference('b')?->getBoardUID());
		$this->assertSame(5, $registry->getByReference('IMG.b')?->getBoardUID(), 'the subdomain part is case-insensitive');
		$this->assertNull($registry->getByReference('cgi.b'));
	}

	public function testPlainReferenceFallsBackToASubdomainedBoard(): void {
		$registry = new boardRegistry([$this->lazyBoard(5, 'dis', 'cgi')]);

		$this->assertSame(5, $registry->getByReference('dis')?->getBoardUID());
	}

	public function testNumericIdentifiersStillResolve(): void {
		$registry = new boardRegistry([$this->lazyBoard(4, '123')]);

		$this->assertSame(4, $registry->getByIdentifier('123')?->getBoardUID());
		$this->assertSame(4, $registry->getByReference('123')?->getBoardUID());
	}

	// ---- lazy config --------------------------------------------------------

	public function testSiteWideKeysDoNotResolveTheBoardConfig(): void {
		$site = ['WEBSITE_URL' => 'https://example.net/', 'LIVE_INDEX_FILE' => 'koko.php', 'PAGE_DEF' => 15];
		$board = $this->lazyBoard(1, 'b', '', $site, $resolved);

		$this->assertSame('https://example.net/b/koko.php', $board->getBoardURL(true));
		$this->assertSame(0, $resolved, 'a board URL needs no board config');

		$this->assertSame(99, $board->getConfigValue('PAGE_DEF'));
		$this->assertSame(1, $resolved, 'a board-scoped key resolves it once');

		$board->getConfigValue('PAGE_DEF');
		$board->loadBoardConfig();
		$this->assertSame(1, $resolved, 'and only once');
	}

	public function testSubdomainIsAppliedBeforeAndAfterResolving(): void {
		$site = ['WEBSITE_URL' => 'https://example.net/', 'LIVE_INDEX_FILE' => 'koko.php'];
		$board = $this->lazyBoard(6, 'dis', 'cgi', $site, $resolved);

		$this->assertSame('https://cgi.example.net/', $board->getConfigValue('WEBSITE_URL'));
		$this->assertSame(0, $resolved);

		$this->assertSame('https://cgi.example.net/', $board->loadBoardConfig()['WEBSITE_URL']);
		$this->assertSame('https://cgi.example.net/', $board->getBoardRootURL());
	}

	public function testMissingKeysReturnTheDefault(): void {
		$board = $this->lazyBoard(1, 'b', '', ['LIVE_INDEX_FILE' => 'koko.php']);

		$this->assertSame('fallback', $board->getConfigValue('NOT_A_KEY', 'fallback'));
		$this->assertSame('fallback', $board->getConfigValue('WEBSITE_URL', 'fallback'));
	}

	public function testAnArrayConfigIsUsedAsIs(): void {
		$data = new boardData();
		$data->board_uid = 1;
		$data->board_identifier = 'b';
		$data->subdomain = 'img';
		$postNumbers = (new ReflectionClass(boardPostNumbers::class))->newInstanceWithoutConstructor();
		$paths = (new ReflectionClass(boardPathService::class))->newInstanceWithoutConstructor();

		$board = new board($postNumbers, $data, $paths, ['WEBSITE_URL' => 'https://example.net/', 'PAGE_DEF' => 7]);

		$this->assertSame(7, $board->getConfigValue('PAGE_DEF'));
		$this->assertSame('https://img.example.net/', $board->getConfigValue('WEBSITE_URL'));
	}

	// ---- which keys a board can override ------------------------------------

	public function testBoardScopedKeys(): void {
		$this->assertTrue(configSchema::isBoardScoped('PAGE_DEF'), 'a board-editable field');
		$this->assertTrue(configSchema::isBoardScoped('modules'), 'a parent of board-editable fields');
		$this->assertFalse(configSchema::isBoardScoped('WEBSITE_URL'), 'set in globalconfig.php only');
		$this->assertFalse(configSchema::isBoardScoped('LIVE_INDEX_FILE'));
		$this->assertFalse(configSchema::isBoardScoped('NOT_A_KEY'));
	}

	public function testGlobalOnlyFieldsAreNotBoardScoped(): void {
		// every field marked global, checked against the rule
		foreach (array_keys(configSchema::getDefaults()) as $dotpath) {
			if (configSchema::isGlobalOnly((string)$dotpath)) {
				$this->assertFalse(configSchema::isBoardScoped((string)$dotpath), "{$dotpath} is global-only");
			}
		}
	}

	// ---- site config --------------------------------------------------------

	public function testSiteConfigIsRebuiltAfterAGlobalWrite(): void {
		$repository = new InMemoryConfigRepository();
		$service = new configService($repository);

		$before = $service->getSiteConfig()['PAGE_DEF'];
		$service->setOverride(GLOBAL_BOARD_UID, 'PAGE_DEF', $before + 1);

		$this->assertSame($before + 1, $service->getSiteConfig()['PAGE_DEF']);
		$this->assertSame($before + 1, $service->getEffectiveConfig(3)['PAGE_DEF'], 'boards inherit the new global value');
	}

	public function testABoardWriteIsSeenOnTheNextRead(): void {
		$repository = new InMemoryConfigRepository();
		$service = new configService($repository);

		$service->getEffectiveConfig(3);
		$service->setOverride(3, 'PAGE_DEF', 42);

		$this->assertSame(42, $service->getEffectiveConfig(3)['PAGE_DEF']);
	}
}
