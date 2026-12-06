<?php

namespace Koko\Tests\Unit\Kokonotsuba;

use Koko\Tests\Framework\TestCase;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\basePostQuery;
use Kokonotsuba\database\query\postQueryTables;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\schemaProvider;

/**
 * Tests for the deletion-state predicates and the post queries that use them.
 *
 * "Is this post deleted?" has one answer: an open post-level row exists in the deleted-posts
 * table. The table also holds every past deletion and restore, so the question used to be
 * answered by grouping the whole table to find each post's newest row, written out by hand in
 * several places that drifted apart. These tests pin the single spelling that replaced them: a
 * lookup on the open_key generated column, whose UNIQUE index guarantees at most one open
 * post-level row per post.
 *
 * Everything here compiles builders without a database; what MariaDB makes of the result is
 * covered by the integration suite.
 */
final class DeletionPredicateTest extends TestCase {

	/** Table names are passed in by the caller in the real app; fixed stand-ins keep assertions readable. */
	private const POSTS = 'posts';
	private const DELETED = 'deleted_posts';

	/**
	 * Builder over a schema that accepts every column, with a connection that is never opened.
	 *
	 * @param string|null $table Table.
	 * @param string|null $alias Alias.
	 * @return queryBuilder
	 */
	private function qb(?string $table = null, ?string $alias = null): queryBuilder {
		// column checks are not under test here
		$schema = new class implements schemaProvider {
			/**
			 * @param string $table Table.
			 * @param string $column Column.
			 * @return bool Always true.
			 */
			public function hasColumn(string $table, string $column): bool {
				return true;
			}
		};

		// never connects
		$connection = (new \ReflectionClass(databaseConnection::class))->newInstanceWithoutConstructor();

		return new queryBuilder($connection, $schema, $table, $alias);
	}

	/**
	 * Compiled SQL with whitespace collapsed, so assertions do not depend on layout.
	 *
	 * @param queryBuilder $query Builder.
	 * @return string
	 */
	private function sql(queryBuilder $query): string {
		return preg_replace('/\s+/', ' ', $query->toSql()[0]);
	}

	/**
	 * Table set of the post queries.
	 *
	 * @return postQueryTables
	 */
	private function tables(): postQueryTables {
		return new postQueryTables(self::POSTS, self::DELETED, 'files', 'threads', 'soudane_votes', 'notes', 'accounts');
	}

	/**
	 * The deletion-centric query used by the deleted-posts admin pages.
	 *
	 * @return string
	 */
	private function deletionCentricQuery(): string {
		return $this->sql(basePostQuery::deletionCentric($this->qb(), $this->tables()));
	}

	/**
	 * The post-centric query used for board indexes, threads and search.
	 *
	 * @param bool $viewDeleted Include deleted posts.
	 * @param bool $includeObjectivePosition Select objective_position.
	 * @return string
	 */
	private function postCentricQuery(bool $viewDeleted, bool $includeObjectivePosition = true): string {
		return $this->sql(basePostQuery::postCentric($this->qb(), $this->tables(), $viewDeleted, $includeObjectivePosition));
	}

	/**
	 * Posts p filtered by one predicate built on the query.
	 *
	 * @param callable $predicate Takes the query, returns a condition expression.
	 * @return string
	 */
	private function postsWhere(callable $predicate): string {
		// predicate on posts p
		$query = $this->qb(self::POSTS, 'p');
		$query->whereExpr($predicate($query));

		return $this->sql($query);
	}

	/**
	 * Posts p selecting their objective position.
	 *
	 * @param bool $viewDeleted Count deleted replies too.
	 * @return string
	 */
	private function objectivePositionQuery(bool $viewDeleted): string {
		// the position subquery as a column
		$query = $this->qb(self::POSTS, 'p');
		$query->selectAs(postVisibility::objectivePosition($query, self::POSTS, self::DELETED, 'p', $viewDeleted), 'objective_position');

		return $this->sql($query);
	}

	// ---- the canonical primitives ------------------------------------------

	public function testOpenDeletionExistsTestsTheGivenPostAgainstOpenKey(): void {
		$sql = $this->postsWhere(fn(queryBuilder $q) => postVisibility::openDeletionExists($q, self::DELETED, 'p.post_uid'));

		$this->assertStringContains('EXISTS (', $sql, 'should be an EXISTS test');
		$this->assertStringContains('FROM `deleted_posts`', $sql, 'should read the deleted-posts table');
		$this->assertStringContains('`deleted_posts`.`open_key` = `p`.`post_uid`', $sql, 'should match on the open_key unique index');
	}

	public function testOpenDeletionExistsDoesNotSearchForALatestRow(): void {
		$sql = $this->postsWhere(fn(queryBuilder $q) => postVisibility::openDeletionExists($q, self::DELETED, 'p.post_uid'));

		// the unique index means at most one open post-level row, so no "newest row" step
		$this->assertStringNotContains('MAX(', $sql, 'must not scan for a latest row');
		$this->assertStringNotContains('GROUP BY', $sql, 'must not group the deletion table');
	}

	public function testNoOpenDeletionIsTheNegation(): void {
		$sql = $this->postsWhere(fn(queryBuilder $q) => postVisibility::noOpenDeletion($q, self::DELETED, 'p.post_uid'));

		$this->assertStringContains('NOT EXISTS (', $sql, 'visible posts have no open deletion');
		$this->assertStringContains('`open_key` = `p`.`post_uid`', $sql, 'should use the open_key index');
	}

	public function testOpenDeletionJoinAttachesAtMostOneRowViaOpenKey(): void {
		// join, then keep the rows it did not match
		$query = $this->qb(self::POSTS, 'p');
		postVisibility::leftJoinOpenDeletion($query, self::DELETED, 'p.post_uid', 'dp');
		postVisibility::whereNotDeletedJoined($query, 'dp');
		$sql = $this->sql($query);

		$this->assertStringContains('LEFT JOIN `deleted_posts` AS `dp` ON ((`dp`.`open_key` = `p`.`post_uid`))', $sql, 'join should be a plain unique-index lookup');
		$this->assertStringContains('`dp`.`open_key` IS NULL', $sql, 'an unmatched join row is a visible post');
	}

	public function testOpenFileDeletionIsADifferentQuestionFromPostDeletion(): void {
		$fileLevel = $this->postsWhere(fn(queryBuilder $q) => postVisibility::openFileDeletionExists($q, self::DELETED, 'p.post_uid'));
		$postLevel = $this->postsWhere(fn(queryBuilder $q) => postVisibility::openDeletionExists($q, self::DELETED, 'p.post_uid'));

		// attachment-level deletions leave the post visible, and the reverse
		$this->assertStringContains('`file_id` IS NOT NULL', $fileLevel, 'should select attachment-level rows');
		$this->assertStringNotContains('open_key', $fileLevel, 'open_key deliberately excludes attachment-level rows');
		$this->assertNotSame($postLevel, $fileLevel, 'the two predicates must not be interchangeable');
	}

	public function testThreadVisibilityTestsTheThreadsOpPost(): void {
		// threads t without a deleted OP
		$query = $this->qb('threads', 't');
		postVisibility::whereThreadVisible($query, self::DELETED);
		$sql = $this->sql($query);

		$this->assertStringContains('NOT EXISTS', $sql, 'deleted threads are left out');
		$this->assertStringContains('`open_key` = `t`.`post_op_post_uid`', $sql, 'a thread is deleted when its OP is');
	}

	// ---- deletion-centric query (the deleted-posts pages) -------------------

	public function testDeletionCentricJoinsTheFileTableOnceForEachWayAnAttachmentIsReached(): void {
		$sql = $this->deletionCentricQuery();

		// a file-only deletion names one attachment, a post-level one takes all: two ref joins
		$this->assertStringContains('LEFT JOIN `files` AS `fk` ON ((`fk`.`id` = `dp`.`file_id`))', $sql, 'should join by file id');
		$this->assertStringContains('LEFT JOIN `files` AS `pk` ON ((`pk`.`post_uid` = `dp`.`post_uid`)', $sql, 'should join by post uid');
		$this->assertStringNotContains('`dp`.`file_id` IS NOT NULL AND', $sql, 'the OR-ed join should be gone');
	}

	public function testDeletionCentricSelectsAttachmentColumnsFromWhicheverFileJoinMatched(): void {
		$sql = $this->deletionCentricQuery();

		$this->assertStringContains('COALESCE(`fk`.`id`, `pk`.`id`) AS `attachment_id`', $sql, 'should coalesce the two aliases');
		$this->assertStringContains(
			'COALESCE(`fk`.`stored_filename`, `pk`.`stored_filename`) AS `attachment_stored_filename`',
			$sql,
			'every attachment column should be coalesced, not just the id'
		);
		$this->assertSame(16, substr_count($sql, 'COALESCE(`fk`.'), 'all 16 attachment columns buildAttachment() reads');
	}

	public function testBothQueryModesExposeIdenticalAttachmentColumnAliases(): void {
		// row merging reads attachments by alias and is shared by both modes
		preg_match_all('/AS `(attachment_\w+)`/', $this->deletionCentricQuery(), $deletionCentric);
		preg_match_all('/AS `(attachment_\w+)`/', $this->postCentricQuery(true), $postCentric);

		$a = $deletionCentric[1];
		$b = $postCentric[1];
		sort($a);
		sort($b);

		$this->assertSame($b, $a, 'attachment aliases must match between the two query modes');
	}

	public function testDeletionCentricDoesNotAggregateTheWholeVotesTable(): void {
		// an unmergeable aggregate would be materialised in full on every call
		$this->assertStringNotContains('GROUP BY', $this->deletionCentricQuery(), 'must not group the entire votes table');
	}

	public function testDeletionCentricStillReportsVoteCounts(): void {
		$sql = $this->deletionCentricQuery();

		// deleted posts render through the same postRenderer; dropping these zeroes every score
		foreach (['votes_total_count', 'votes_yeah_count', 'votes_nope_count'] as $column) {
			$this->assertStringContains("AS `{$column}`", $sql, "should still select {$column}");
		}
		$this->assertStringContains('FROM `soudane_votes` AS `sv` WHERE ((`sv`.`post_uid` = `dp`.`post_uid`)', $sql, 'counts should be correlated per post');
	}

	// ---- post-centric query (board index, threads, search) ------------------

	public function testPostCentricHidesPostsWithAnOpenPostLevelDeletion(): void {
		$sql = $this->postCentricQuery(false);

		$this->assertStringContains('FROM `posts` AS `p1` WHERE (NOT EXISTS', $sql, 'visible posts are those with no open deletion');
		$this->assertStringContains('`open_key` = `p1`.`post_uid`', $sql, 'should filter via the open_key index');
	}

	public function testPostCentricIncludesEverythingWhenViewingDeleted(): void {
		$this->assertStringContains('FROM (SELECT * FROM `posts` AS `posts`) AS `p`', $this->postCentricQuery(true), 'admin views should not filter at all');
	}

	public function testPostCentricCorrelatesItsVoteAggregate(): void {
		$sql = $this->postCentricQuery(false);

		// a grouped derived table here once materialised every vote and blocked the caller's WHERE
		$this->assertStringNotContains('GROUP BY', $sql, 'must not aggregate the whole votes table');
		$this->assertStringContains('FROM `soudane_votes` AS `sv` WHERE ((`sv`.`post_uid` = `p`.`post_uid`)', $sql, 'counts should be correlated per post');
		foreach (['votes_total_count', 'votes_yeah_count', 'votes_nope_count'] as $column) {
			$this->assertStringContains("AS `{$column}`", $sql, "should still select {$column}");
		}
	}

	public function testPostCentricOmitsObjectivePositionOnRequest(): void {
		// a correlated COUNT per row; attachObjectivePositions() callers opt out
		$this->assertStringContains('AS `objective_position`', $this->postCentricQuery(false), 'the column is selected by default');
		$this->assertStringNotContains('AS `objective_position`', $this->postCentricQuery(false, false), 'and omitted when the caller derives it separately');
	}

	public function testNeitherQueryModeSearchesForALatestDeletionRow(): void {
		$queries = [
			'deletion-centric' => $this->deletionCentricQuery(),
			'post-centric visible' => $this->postCentricQuery(false),
			'post-centric all' => $this->postCentricQuery(true),
		];

		// no mode ranks deletion rows
		foreach ($queries as $label => $sql) {
			$this->assertStringNotContains('MAX(', $sql, "{$label} must not rank deletion rows");
		}
	}

	// ---- objective position -------------------------------------------------

	public function testObjectivePositionSkipsDeletedRepliesViaOpenKey(): void {
		$sql = $this->objectivePositionQuery(false);

		// pagination slices on this ordinal, so it counts the replies the page renders
		$this->assertStringContains('`open_key` = `objpos`.`post_uid`', $sql, 'should exclude deleted replies');
		$this->assertStringNotContains('MAX(', $sql, 'must not rank deletion rows');
	}

	public function testObjectivePositionCountsEveryReplyWhenViewingDeleted(): void {
		$this->assertStringNotContains('deleted_posts', $this->objectivePositionQuery(true), 'admin pagination counts deleted replies too');
	}
}
