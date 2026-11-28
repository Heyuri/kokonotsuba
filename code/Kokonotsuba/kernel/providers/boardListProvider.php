<?php

namespace Kokonotsuba\kernel\providers;

use Kokonotsuba\board\boardRegistry;
use Kokonotsuba\board\boardPostNumbers;
use Kokonotsuba\board\boardRepository;
use Kokonotsuba\board\boardService;
use Kokonotsuba\cache\path_cache\boardPathRepository;
use Kokonotsuba\cache\path_cache\boardPathService;
use Kokonotsuba\config\configRepository;
use Kokonotsuba\config\configService;
use Kokonotsuba\containers\appContainer;
use Kokonotsuba\front_pages\frontPageCache;

/** The board services, config service and the list of every board. Needs no request board. */
final class boardListProvider {
	public static function register(appContainer $container): void {
		$databaseConnection = $container->get('databaseConnection');
		$tableNames = $container->get('tableNames');

		$boardPostNumbers = new boardPostNumbers($databaseConnection, $tableNames['POST_NUMBER_TABLE']);

		$boardPathRepository = new boardPathRepository($databaseConnection, $tableNames['BOARD_PATH_CACHE_TABLE']);

		$boardPathService = new boardPathService($boardPathRepository);

		$boardRepository = new boardRepository($databaseConnection, $tableNames['BOARD_TABLE']);

		$configRepository = new configRepository($databaseConnection, $tableNames['BOARD_CONFIG_TABLE']);
		$configService = new configService($configRepository);

		// Register in container before boardService uses them via assembleBoard()
		$container->set('boardPostNumbers', $boardPostNumbers);
		$container->set('boardPathService', $boardPathService);
		$container->set('boardRepository', $boardRepository);
		$container->set('configRepository', $configRepository);
		$container->set('configService', $configService);

		$boardService = new boardService($boardRepository, $container, $boardPathService);
		$container->set('boardService', $boardService);

		// the front page caches the board list in its side nav
		$boardService->onChange(static fn() => frontPageCache::forSite()->forgetAll());

		// every regular board, looked up by uid or identifier
		$boardRegistry = new boardRegistry($boardService->getAllRegularBoards() ?? []);
		// share the registry
		$container->set('boardRegistry', $boardRegistry);

		// The lib_post lookups have no container, so they read the first registry a process
		// boots (a background process boots once).
		if (!boardRegistry::isBooted()) {
			boardRegistry::setCurrent($boardRegistry);
		}

		// every board
		$container->set('boardList', $boardRegistry->all());
		// only listed boards
		$container->set('visibleBoards', $boardRegistry->listed());
	}
}
