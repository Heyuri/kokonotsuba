<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\board\board;
use Kokonotsuba\board\boardData;
use Kokonotsuba\board\boardPostNumbers;
use Kokonotsuba\cache\path_cache\boardPathService;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\post\postTextCleaner;
use Kokonotsuba\quote_link\quoteLinkParser;
use ReflectionClass;

/**
 * The pieces the post form and the editor share, so an edited comment is read and cleaned the
 * same way as a new one: quote parsing and the text cleanup.
 */
final class PostTextSharingTest extends TestCase {

	/**
	 * A board with the given config and no collaborators the cleaner calls.
	 *
	 * @param array $config Board config.
	 * @return board The board.
	 */
	private function boardWithConfig(array $config): board {
		// the row the board is built from
		$data = new boardData();
		$data->board_uid = 1;
		$data->board_identifier = 'b';
		$data->subdomain = '';

		// collaborators the tested paths never call
		$postNumbers = (new ReflectionClass(boardPostNumbers::class))->newInstanceWithoutConstructor();
		$paths = (new ReflectionClass(boardPathService::class))->newInstanceWithoutConstructor();

		return new board($postNumbers, $data, $paths, $config);
	}

	public function testSameBoardQuotesAreFoundOnceInEverySpelling(): void {
		$comment = ">>12 >>No.34\n&gt;&gt;56 ＞＞78 >>12";

		$this->assertSame([12, 34, 56, 78], quoteLinkParser::sameBoardNumbers($comment));
	}

	public function testCrossBoardQuotesAreGroupedByBoard(): void {
		$comment = ">>>/b/1 >>>/img.b/2 &gt;&gt;&gt;/b/3 >>>/b/1";

		$this->assertSame(['b' => [1, 3], 'img.b' => [2]], quoteLinkParser::crossBoardNumbers($comment));
	}

	public function testCommentWithoutQuotesYieldsNothing(): void {
		$this->assertSame([], quoteLinkParser::sameBoardNumbers('> greentext 12'));

		$this->assertSame([], quoteLinkParser::crossBoardNumbers('>>12'));
	}

	public function testCommentCleanupNormalizesWhitespace(): void {
		$cleaner = new postTextCleaner($this->boardWithConfig(['BR_CHECK' => 0]));

		$this->assertSame("a\nb\nc", $cleaner->cleanComment("a\r\nb\n\n\n\n\nc \n\n"));
	}

	public function testCommentOverTheBreakLimitIsFlattened(): void {
		$cleaner = new postTextCleaner($this->boardWithConfig(['BR_CHECK' => 2]));

		$this->assertSame('abc', $cleaner->cleanComment("a\nb\nc"));
	}

	public function testUnsentFieldsStayUnsent(): void {
		$cleaner = new postTextCleaner($this->boardWithConfig([]));

		$this->assertSame(['sub' => 'ab'], $cleaner->clean(['sub' => "a\r\nb"]));
	}

	public function testOverlongCommentIsRefusedUnlessExempt(): void {
		$cleaner = new postTextCleaner($this->boardWithConfig(['COMM_MAX' => 3, 'INPUT_MAX' => 10]));

		$this->assertThrows(fn() => $cleaner->finalize(['com' => 'abcd']), BoardException::class);

		$this->assertSame(['com' => 'abcd'], $cleaner->finalize(['com' => 'abcd'], false));
	}

	public function testReadTextRefusesArraysAndDropsBadBytes(): void {
		$this->assertSame('', postTextCleaner::readText(['x']));

		$this->assertSame('ab', postTextCleaner::readText("a\xFFb"));
	}
}
