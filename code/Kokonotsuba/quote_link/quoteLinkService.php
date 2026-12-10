<?php

namespace Kokonotsuba\quote_link;

use Exception;
use Kokonotsuba\board\board;
use Kokonotsuba\post\postRepository;

use function Kokonotsuba\libraries\searchBoardArrayForBoardByReference;

/** Service for creating, moving, copying, and querying post quote-link records. */
class quoteLinkService {
	public function __construct(
		private readonly quoteLinkRepository $quoteLinkRepository,
		private readonly postRepository $postRepository
	) {}

	/**
	 * Fetch quote-links for the given post UIDs.
	 *
	 * @param array $postUids                     Array of post UIDs (host or target).
	 * @param bool  $includeDeletedPostQuotelinks Whether to include links from deleted posts.
	 * @param bool  $deletedInPositions           Count deleted posts in target positions, as pages drawn with them do.
	 * @return array Quote-link results indexed by host_post_uid.
	 */
	public function getQuoteLinksByPostUids(array $postUids, bool $includeDeletedPostQuotelinks = false, bool $deletedInPositions = false): array {
		$quoteLinks = $this->quoteLinkRepository->getQuoteLinksByPostUids($postUids, $includeDeletedPostQuotelinks, $deletedInPositions);
	
		return $quoteLinks;
	}

	/**
	 * Fetch quote-links belonging to the given board UID.
	 *
	 * @param int  $boardUid                     Board UID.
	 * @param bool $includeDeletedPostQuotelinks Whether to include links from deleted posts.
	 * @return array Quote-link results.
	 */
	public function getQuoteLinksByBoardUid(int $boardUid, bool $includeDeletedPostQuotelinks = false): array {
		$quoteLinks = $this->quoteLinkRepository->getQuoteLinksByBoardUid($boardUid, $includeDeletedPostQuotelinks);

		return $quoteLinks;
	}

	/**
	 * Batch-insert quote-link records.
	 *
	 * @param array $quoteLinks Array of link data (board_uid, host_post_uid, target_post_uid).
	 * @return int Number of rows inserted.
	 */
	public function insertQuoteLinks(array $quoteLinks): int {
		return $this->quoteLinkRepository->insertQuoteLinks($quoteLinks);
	}

	/**
	 * Update the board UID of the given quoteLink objects to the destination board.
	 *
	 * @param quoteLink[] $quoteLinks Array of quoteLink objects to move.
	 * @param int         $boardUid   Destination board UID.
	 * @return void
	 */
	public function moveQuoteLinksToBoard(array $quoteLinks, int $boardUid): void {
		$ids = [];

		foreach ($quoteLinks as $ql) {
			if ($ql instanceof quoteLink) {
				$ids[] = $ql->getQuoteLinkId();
			}
		}

		$this->quoteLinkRepository->updateQuoteLinkBoardUids($ids, $boardUid);
	}

	/**
	 * Duplicate the given quoteLink objects under a different board UID.
	 *
	 * @param quoteLink[] $quoteLinks Array of quoteLink objects to copy.
	 * @param int         $boardUid   Destination board UID for the copies.
	 * @return void
	 */
	public function copyQuoteLinksToBoard(array $quoteLinks, int $boardUid): void {
		$newLinks = [];

		foreach ($quoteLinks as $ql) {
			if (!$ql instanceof quoteLink) {
				continue;
			}

			$newLinks[] = [
				'board_uid'       => $boardUid,
				'host_post_uid'   => $ql->getHostPostUid(),
				'target_post_uid' => $ql->getTargetPostUid(),
			];
		}

		$this->quoteLinkRepository->insertQuoteLinks($newLinks);
	}

	/**
	 * Create quote-link records for a post replying to multiple target posts.
	 *
	 * @param int   $boardUid       Board UID.
	 * @param int   $postUid        UID of the post that contains the quote links (host).
	 * @param array $targetPostUids Array of post UIDs being quoted.
	 * @return void
	 */
	public function createQuoteLinksFromArray(int $boardUid, int $postUid, array $targetPostUids): void {
		$quoteLinksToInsert = [];
		foreach ($targetPostUids as $targetPostUid) {
			$quoteLinksToInsert[] = [
				'board_uid' => $boardUid,
				'host_post_uid' => $postUid,
				'target_post_uid' => $targetPostUid,
			];
		}

		$this->quoteLinkRepository->insertQuoteLinks($quoteLinksToInsert);
	}

	/**
	 * Move all quote-links belonging to posts in a thread to a different board.
	 *
	 * @param string $threadUid Thread UID whose posts' quote-links will be moved.
	 * @param int    $boardUid  Destination board UID.
	 * @return void
	 */
	public function moveQuoteLinksFromThread(string $threadUid, int $boardUid): void {
		$postUids = $this->postRepository->getPostUidsFromThread($threadUid);
		$threadQuoteLinks = $this->quoteLinkRepository->getQuoteLinksFromHostPostUids($postUids);
		$this->moveQuoteLinksToBoard($threadQuoteLinks, $boardUid);
	}

	/**
	 * Copy all quote-links from a thread's posts to a new board, remapping post UIDs.
	 *
	 * @param string $threadUid      Original thread UID.
	 * @param int    $boardUid       Destination board UID.
	 * @param array  $postUidMapping Map of old post UID => new post UID.
	 * @return void
	 */
	public function copyQuoteLinksFromThread(string $threadUid, int $boardUid, array $postUidMapping): void {
		$postUids = $this->postRepository->getPostUidsFromThread($threadUid);
		$quoteLinks = $this->quoteLinkRepository->getQuoteLinksFromHostPostUids($postUids);

		$newLinks = [];

		foreach ($quoteLinks as $ql) {
			$oldHostUid = $ql->getHostPostUid();
			$oldTargetUid = $ql->getTargetPostUid();

			if (isset($postUidMapping[$oldHostUid]) && isset($postUidMapping[$oldTargetUid])) {
				$newLinks[] = [
					'board_uid'       => $boardUid,
					'host_post_uid'   => $postUidMapping[$oldHostUid],
					'target_post_uid' => $postUidMapping[$oldTargetUid],
				];
			}
		}

		$this->quoteLinkRepository->insertQuoteLinks($newLinks);
	}

	/**
	 * Convenience wrapper: fetch all quote-links for the given board UID.
	 *
	 * @param int $boardUid Board UID.
	 * @return array Quote-link results.
	 */
	public function getQuoteLinksFromBoard(int $boardUid): array {
		return $this->getQuoteLinksByBoardUid($boardUid);
	}

	/**
	 * Record the quote-links a newly made post's comment holds.
	 *
	 * @param board  $board   Board the post is on.
	 * @param int    $postUid UID of the post that holds the comment.
	 * @param string $comment Comment as stored.
	 * @return void
	 */
	public function linkQuotesInComment(board $board, int $postUid, string $comment): void {
		// the posts the comment quotes, on any board
		$targetPostUids = $this->resolveQuotedPostUids($board, $comment);

		// nothing quoted, nothing to write
		if (!$targetPostUids) {
			return;
		}

		$this->createQuoteLinksFromArray($board->getBoardUID(), $postUid, $targetPostUids);
	}

	/**
	 * Replace a post's quote-links with the ones its edited comment holds.
	 *
	 * @param board  $board   Board the post is on.
	 * @param int    $postUid UID of the edited post.
	 * @param string $comment Comment as stored after the edit.
	 * @return void
	 */
	public function relinkQuotesInComment(board $board, int $postUid, string $comment): void {
		// quotes the edit removed must stop linking
		$this->quoteLinkRepository->deleteQuoteLinksFromHostPostUid($postUid);

		$this->linkQuotesInComment($board, $postUid, $comment);
	}

	/**
	 * Resolve every post a comment quotes, same-board and cross-board, to post UIDs.
	 *
	 * @param board  $board   Board the comment is on; ">>123" resolves here.
	 * @param string $comment Comment as stored.
	 * @return array<int, int> Quoted post UIDs, each once.
	 */
	private function resolveQuotedPostUids(board $board, string $comment): array {
		// ">>123" quotes on the comment's own board
		$sameBoardUids = $this->postRepository->resolvePostUidsFromArray($board, quoteLinkParser::sameBoardNumbers($comment));

		// ">>>/b/123" quotes on any board
		$crossBoardUids = $this->resolveCrossBoardPostUids(quoteLinkParser::crossBoardNumbers($comment));

		return array_values(array_unique(array_merge(array_values($sameBoardUids), $crossBoardUids)));
	}

	/**
	 * Resolve cross-board quotes to post UIDs, skipping references to boards that do not exist.
	 *
	 * @param array<string, array<int, int>> $numbersByBoard Board reference => quoted post numbers.
	 * @return array<int, int> Quoted post UIDs.
	 */
	private function resolveCrossBoardPostUids(array $numbersByBoard): array {
		$postUids = [];

		// each referenced board resolves its own numbers
		foreach ($numbersByBoard as $reference => $postNumbers) {
			$postUids = array_merge($postUids, $this->resolveBoardReference((string)$reference, $postNumbers));
		}

		return $postUids;
	}

	/**
	 * Resolve post numbers on the board a quote reference names.
	 *
	 * @param string          $reference   Board reference as written ('b', 'img.b').
	 * @param array<int, int> $postNumbers Post numbers on that board.
	 * @return array<int, int> Post UIDs, empty when the board does not exist.
	 */
	private function resolveBoardReference(string $reference, array $postNumbers): array {
		$targetBoard = searchBoardArrayForBoardByReference($reference);

		// a quote to an unknown board links nothing
		if (!$targetBoard) {
			return [];
		}

		return array_values($this->postRepository->resolvePostUidsFromArray($targetBoard, $postNumbers));
	}
}
