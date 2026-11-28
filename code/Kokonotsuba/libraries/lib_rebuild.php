<?php
/*
* Library for triggering boards to rebuild their HTML pages
*/

namespace Kokonotsuba\libraries;

use Kokonotsuba\board\boardRegistry;
use Kokonotsuba\cache\thread_fragment\threadFragments;

use Kokonotsuba\post\postRepository;
use Kokonotsuba\post\postService;

// rebuild all boards' html pages
function rebuildAllBoards(): void {
    // every board
    $allBoards = boardRegistry::current()->all();

    // rebuild boards
    foreach($allBoards as $board) {
        $board->rebuildBoard(true);
    }

}

// rebuild selected boards from board uid array
function rebuildBoardsByArray(array $boardsToRebuild, bool $logRebuild = false): void {
    // rebuild boards
    foreach($boardsToRebuild as $board) {
        $board->rebuildBoard($logRebuild);
    }

}

/**
 * Rebuild boards that contain the given post UIDs
 *
 * @param array $postUids Array of post UIDs that were affected by an action
 * @param postService $postService Service to fetch post data and associated board UIDs
 * @param bool $logRebuild Whether to log the rebuilds
 *
 * @return void
 */
function rebuildBoardsFromPosts(array $postUids, postService $postService, bool $logRebuild = false): void {
    // the posts changed, so their threads' cached markup is stale
    threadFragments::forgetThreadPairs($postService->getThreadPairsFromPostUids($postUids));

    // get board UIDs from post UIDs
    $boardUids = $postService->getBoardUidsFromPostUids($postUids);
	
    // get boards from board UIDs
    $boards = getBoardsByUIDs($boardUids);
	
    // rebuild boards
    rebuildBoardsByArray($boards, $logRebuild);
}