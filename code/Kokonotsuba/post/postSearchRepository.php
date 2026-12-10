<?php

namespace Kokonotsuba\post;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\basePostQuery;
use Kokonotsuba\database\query\conditionGroup;
use Kokonotsuba\database\query\postQueryTables;
use Kokonotsuba\database\query\postVisibility;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;
use Kokonotsuba\database\query\sqlExpr;
use Kokonotsuba\quote_link\textQuoteMatcher;

use function Kokonotsuba\libraries\mergeMultiplePostRows;

/** Repository for full-text post search queries. */
class postSearchRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $postTable, 
		private readonly string $threadTable,
		private readonly string $deletedPostsTable,
		private readonly string $fileTable,
		private readonly string $soudaneTable,
		private readonly string $noteTable,
		private readonly string $accountTable,
		private readonly string $countryFlagTable = '',
		private readonly string $displayIpTable = '',
	) {
		parent::__construct($databaseConnection, $postTable);
		self::validateTableNames($threadTable, $deletedPostsTable, $fileTable, $soudaneTable, $noteTable, $accountTable);
	}
	
	/** Columns each search field matches: full-text unless listed in EXACT_FIELDS. */
	private const FIELD_COLUMNS = [
		'com'       => 'p.com',
		'name'      => 'p.name',
		'email'     => 'p.email',
		'sub'       => 'p.sub',
		'no'        => 'p.no',
		'tag'       => 'p.tag',
	];

	/** Fields compared by equality rather than MATCH. */
	private const EXACT_FIELDS = ['no', 'tag'];

	/** Thread columns a thread search may sort by. */
	private const THREAD_ORDERS = ['last_bump_time', 'last_reply_time', 'thread_created_time'];

	/**
	 * Fetch a paginated list of posts matching the given full-text search fields.
	 *
	 * @param array  $fields           Map of field name => boolean full-text search string.
	 * @param array  $boardUids        Board UIDs to restrict the search to (empty = all boards).
	 * @param bool   $openingPostsOnly If true, return only OP posts.
	 * @param int    $limit            Maximum number of results to return.
	 * @param int    $offset           Pagination offset.
	 * @return array|false Array of merged post data arrays, or false if none found.
	 */
	public function fetchPostsByFullText(array $fields, array $boardUids, bool $openingPostsOnly, int $limit, int $offset): false|array {
		// For general search, run two fast FULLTEXT queries separately and merge in PHP
		if (isset($fields['general'])) {
			return $this->fetchGeneralSearch($fields, $boardUids, $openingPostsOnly, $limit, $offset);
		}

		// Phase 1: find matching post UIDs with a lightweight query (no soudane/notes/account JOINs)
		$postUids = $this->lightweightSearch($fields, $boardUids, $openingPostsOnly)
			->select('p.post_uid')
			->orderBy('p.root', 'DESC')
			->orderBy('p.post_uid', 'DESC')
			->limit($limit, $offset)
			->pluck();

		// nothing matched
		if (empty($postUids)) {
			return false;
		}

		return $this->loadFullPostData($postUids);
	}

	/**
	 * Return the total count of posts matching the given full-text search fields.
	 *
	 * @param array $fields          Map of field name => boolean full-text search string.
	 * @param array $boardUids       Board UIDs to restrict the search to.
	 * @param bool  $openingPostsOnly If true, count only OP posts.
	 * @return int Total matching post count.
	 */
	public function countPostsByFullText(array $fields, array $boardUids, bool $openingPostsOnly): int {
		// general search counts the distinct hits of its FULLTEXT union
		if (isset($fields['general'])) {
			return $this->countGeneralSearch($fields, $boardUids, $openingPostsOnly);
		}

		// distinct matching posts
		return (int) $this->lightweightSearch($fields, $boardUids, $openingPostsOnly)
			->select(sql::countDistinct('p.post_uid'))
			->value();
	}

	/**
	 * Thread UIDs whose opening post matches the search, in thread order.
	 *
	 * @param array   $fields         Compiled search fields; 'general' is not supported here.
	 * @param array   $boardUids      Board UIDs to restrict the search to.
	 * @param string  $threadOrder    Thread column to sort by, newest first.
	 * @param int     $limit          Maximum number of results.
	 * @param int     $offset         Pagination offset.
	 * @param ?string $excludeThread  Thread left out of the results.
	 * @return string[]
	 */
	public function fetchMatchingThreadUids(array $fields, array $boardUids, string $threadOrder, int $limit, int $offset, ?string $excludeThread = null): array {
		// only whitelisted columns reach the ORDER BY
		$threadOrder = in_array($threadOrder, self::THREAD_ORDERS, true) ? $threadOrder : 'last_bump_time';

		// one page of thread uids, newest first
		return $this->threadMatchQuery($fields, $boardUids, $excludeThread)
			->select('t.thread_uid')
			->orderBy("t.{$threadOrder}", 'DESC')
			->orderBy('t.thread_uid', 'DESC')
			->limit($limit, $offset)
			->pluck();
	}

	/**
	 * Count of the threads fetchMatchingThreadUids() pages through.
	 *
	 * @param array   $fields        Compiled search fields.
	 * @param array   $boardUids     Board UIDs to restrict the search to.
	 * @param ?string $excludeThread Thread left out of the count.
	 * @return int
	 */
	public function countMatchingThreads(array $fields, array $boardUids, ?string $excludeThread = null): int {
		// every matching thread
		return (int) $this->threadMatchQuery($fields, $boardUids, $excludeThread)
			->select(sql::count())
			->value();
	}

	/**
	 * Opening posts matching the fields, joined to their live thread row.
	 *
	 * @param array   $fields        Compiled search fields.
	 * @param array   $boardUids     Board UIDs to restrict the search to.
	 * @param ?string $excludeThread Thread left out.
	 * @return queryBuilder
	 */
	private function threadMatchQuery(array $fields, array $boardUids, ?string $excludeThread): queryBuilder {
		// visible posts joined to their thread
		$query = $this->visiblePosts()->join($this->threadTable, 't', 't.thread_uid', '=', 'p.thread_uid');

		// opening posts only, so each thread appears once
		$this->applySearchFields($query, $fields, $boardUids, true);

		// leave one thread out
		if ($excludeThread !== null) {
			$query->where('t.thread_uid', '<>', $excludeThread);
		}

		return $query;
	}

	/**
	 * Fetch general search results by running two independent FULLTEXT queries
	 * (post columns + file name) via UNION in SQL with pagination.
	 *
	 * @param array $fields           Search fields including 'general'.
	 * @param array $boardUids        Board UIDs to restrict the search to.
	 * @param bool  $openingPostsOnly If true, only OP posts.
	 * @param int   $limit            Maximum number of results.
	 * @param int   $offset           Pagination offset.
	 * @return array|false
	 */
	private function fetchGeneralSearch(array $fields, array $boardUids, bool $openingPostsOnly, int $limit, int $offset): false|array {
		// one page of hits, newest first
		$postUids = $this->fromDerived($this->generalSearchUnion($fields, $boardUids, $openingPostsOnly), 'search_hits')
			->select('post_uid')
			->orderBy('root', 'DESC')
			->orderBy('post_uid', 'DESC')
			->limit($limit, $offset)
			->pluck();

		// nothing matched
		if (empty($postUids)) {
			return false;
		}

		return $this->loadFullPostData($postUids);
	}

	/**
	 * Count general search results via UNION of two FULLTEXT queries.
	 *
	 * @param array $fields           Search fields including 'general'.
	 * @param array $boardUids        Board UIDs to restrict the search to.
	 * @param bool  $openingPostsOnly If true, only OP posts.
	 * @return int
	 */
	private function countGeneralSearch(array $fields, array $boardUids, bool $openingPostsOnly): int {
		// every distinct hit
		return (int) $this->fromDerived($this->generalSearchUnion($fields, $boardUids, $openingPostsOnly), 'search_hits')
			->select(sql::count())
			->value();
	}

	/**
	 * UNION of two FULLTEXT queries for general search.
	 *
	 * Query 1: MATCH(name, email, sub, com) on the posts table (uses ft_general index)
	 * Query 2: MATCH(file_name) on the files table (uses ft_file_name index)
	 *
	 * @param array $fields           Search fields including 'general'.
	 * @param array $boardUids        Board UIDs to restrict the search to.
	 * @param bool  $openingPostsOnly If true, only OP posts.
	 * @return sqlExpr
	 */
	private function generalSearchUnion(array $fields, array $boardUids, bool $openingPostsOnly): sqlExpr {
		$nonGeneralFields = array_diff_key($fields, ['general' => true]);

		$general = $fields['general'];

		// Query 1: composite FULLTEXT on post columns
		$postQuery = $this->visiblePosts()
			->select('p.post_uid', 'p.root')
			->whereExpr($this->termsMatch(['p.name', 'p.email', 'p.sub', 'p.com'], $general));

		// Query 2: file_name FULLTEXT
		$fileQuery = $this->visiblePosts()
			->select('p.post_uid', 'p.root')
			->join($this->fileTable, 'f', 'f.post_uid', '=', 'p.post_uid')
			->whereExpr($this->termsMatch(['f.file_name'], $general));

		// the remaining filters apply to both branches
		$this->applySearchFields($postQuery, $nonGeneralFields, $boardUids, $openingPostsOnly);
		$this->applySearchFields($fileQuery, $nonGeneralFields, $boardUids, $openingPostsOnly);

		return sql::union($postQuery, $fileQuery);
	}

	/**
	 * Lightweight search query for non-general fields.
	 *
	 * @param array $fields           Search fields.
	 * @param array $boardUids        Board UIDs to restrict the search to.
	 * @param bool  $openingPostsOnly If true, only OP posts.
	 * @return queryBuilder
	 */
	private function lightweightSearch(array $fields, array $boardUids, bool $openingPostsOnly): queryBuilder {
		return $this->applySearchFields($this->visiblePosts(), $fields, $boardUids, $openingPostsOnly);
	}

	/**
	 * Posts aliased p that have no open post-level deletion.
	 *
	 * @return queryBuilder
	 */
	private function visiblePosts(): queryBuilder {
		$query = $this->from($this->table, 'p');

		// no open deletion row keyed on the post
		postVisibility::whereVisible($query, $query, $this->deletedPostsTable, 'p.post_uid');

		return $query;
	}

	/**
	 * Narrow a post query by the search fields, board scopes and OP flag.
	 *
	 * @param queryBuilder $query            Query on posts aliased p.
	 * @param array        $fields           Search fields; unknown keys are ignored.
	 * @param array        $boardUids        Board UIDs to restrict the search to.
	 * @param bool         $openingPostsOnly If true, only OP posts.
	 * @return queryBuilder
	 */
	private function applySearchFields(queryBuilder $query, array $fields, array $boardUids, bool $openingPostsOnly): queryBuilder {
		// per-column matches
		$this->applyFieldMatches($query, $fields);

		// file names live on the file rows, matched by subquery so no join is needed
		$this->applyFileFields($query, $fields);

		// A pasted tripcode in the Name field matches the stored tripcode /
		// secure tripcode columns by exact equality. Kept as its own clause (never
		// OR-ed alongside a MATCH()) so the optimizer can index_merge the two
		// tripcode indexes instead of falling back to a full table scan.
		if (isset($fields['name_tripcode'])) {
			$query->whereExpr($this->tripcodeMatches($fields['name_tripcode']));
		}

		// the range is half-open - inclusive lower bound, exclusive upper bound - and
		// compares against the UTC timestamp column, which idx_post_root covers
		if (isset($fields['root_after'])) {
			$query->where('p.root', '>=', $fields['root_after']);
		}

		if (isset($fields['root_before'])) {
			$query->where('p.root', '<', $fields['root_before']);
		}

		// board scopes
		if (!empty($boardUids)) {
			$query->whereIn('p.boardUID', array_map('intval', array_values($boardUids)));
		}

		// if onlyOpeningPosts is true then only OPs will be fetched
		if ($openingPostsOnly) {
			$query->where('p.is_op', 1);
		}

		return $query;
	}

	/**
	 * One condition per searchable field: equality for post numbers and tags, MATCH otherwise.
	 *
	 * @param queryBuilder $query  Query to narrow.
	 * @param array        $fields Search fields; unknown keys are skipped.
	 * @return void
	 */
	private function applyFieldMatches(queryBuilder $query, array $fields): void {
		// only fields that map to a column
		$searchable = array_intersect_key($fields, self::FIELD_COLUMNS);

		foreach ($searchable as $field => $value) {
			$this->applyFieldMatch($query, self::FIELD_COLUMNS[$field], in_array($field, self::EXACT_FIELDS, true), $value);
		}
	}

	/**
	 * Narrow by one field.
	 *
	 * @param queryBuilder $query  Query to narrow.
	 * @param string       $column Column reference.
	 * @param bool         $exact  Equality instead of MATCH.
	 * @param mixed        $value  Exact value, or the field's postSearchTerms.
	 * @return void
	 */
	private function applyFieldMatch(queryBuilder $query, string $column, bool $exact, mixed $value): void {
		// post number or tag: equality
		if ($exact) {
			$query->where($column, $value);

			return;
		}

		// full-text and literal terms
		$query->whereExpr($this->termsMatch([$column], $value));
	}

	/**
	 * Posts whose columns match the terms: the wanted ones, and none of the excluded ones.
	 *
	 * @param string[]        $columns Columns searched together; one FULLTEXT index must cover them.
	 * @param postSearchTerms $terms   Compiled terms.
	 * @return conditionGroup
	 */
	private function termsMatch(array $columns, postSearchTerms $terms): conditionGroup {
		$group = new conditionGroup();

		// exclusions alone match nothing
		if (!$terms->hasWanted()) {
			return $group->whereNever();
		}

		$group->whereExpr($this->wantedTermsMatch($columns, $terms));

		// excluded words, through the index
		if ($terms->excludedFulltext() !== '') {
			$group->whereExpr(sql::not(sql::match($columns, $terms->excludedFulltext())));
		}

		// excluded literals
		$excludedLiterals = $terms->excludedLiterals();

		foreach ($excludedLiterals as $literal) {
			$group->whereExpr(sql::not($this->literalMatch($columns, $literal)));
		}

		return $group;
	}

	/**
	 * The wanted terms, all required or any one (OR mode).
	 *
	 * @param string[]        $columns Columns searched together.
	 * @param postSearchTerms $terms   Compiled terms.
	 * @return conditionGroup
	 */
	private function wantedTermsMatch(array $columns, postSearchTerms $terms): conditionGroup {
		$group = new conditionGroup();

		// the indexed words
		if ($terms->wantedFulltext() !== '') {
			$group->whereExpr(sql::match($columns, $terms->wantedFulltext()));
		}

		// literals, joined the way the mode joins terms
		$literals = $terms->wantedLiterals();

		foreach ($literals as $literal) {
			$this->joinWantedTerm($group, $this->literalMatch($columns, $literal), $terms->matchesAny());
		}

		return $group;
	}

	/**
	 * Add a wanted term with AND, or with OR when any term may match.
	 *
	 * @param conditionGroup $group     Wanted terms so far.
	 * @param sqlExpr        $condition The term's condition.
	 * @param bool           $matchAny  OR mode.
	 * @return void
	 */
	private function joinWantedTerm(conditionGroup $group, sqlExpr $condition, bool $matchAny): void {
		// OR mode: any one term may match
		if ($matchAny) {
			$group->orWhereExpr($condition);

			return;
		}

		$group->whereExpr($condition);
	}

	/**
	 * Any column containing the literal as typed, or as a LEGACY_HTML row stores it.
	 *
	 * @param string[] $columns Columns searched.
	 * @param string   $literal Literal term.
	 * @return conditionGroup
	 */
	private function literalMatch(array $columns, string $literal): conditionGroup {
		// the typed text, plus its escaped form when that differs
		$needles = array_unique([$literal, textQuoteMatcher::legacyNeedle($literal)]);

		$group = new conditionGroup();

		foreach ($columns as $column) {
			$this->addLikeAlternatives($group, $column, $needles);
		}

		return $group;
	}

	/**
	 * OR the column against each needle; a null column counts as empty so NOT stays true.
	 *
	 * @param conditionGroup $group   Group joined with OR.
	 * @param string         $column  Column reference.
	 * @param string[]       $needles Text searched for.
	 * @return void
	 */
	private function addLikeAlternatives(conditionGroup $group, string $column, array $needles): void {
		// null-safe column
		$value = sql::coalesce(sql::col($column), sql::value(''));

		foreach ($needles as $needle) {
			$group->orWhere($value, 'LIKE', textQuoteMatcher::likePattern($needle));
		}
	}

	/**
	 * Narrow to posts owning a file that matches the file name, extension and stored name fields.
	 *
	 * @param queryBuilder $query  Query on posts aliased p.
	 * @param array        $fields Search fields; file_name, file_ext and file_stored are read.
	 * @return void
	 */
	private function applyFileFields(queryBuilder $query, array $fields): void {
		// the parts of the file name field that were typed
		$name = $fields['file_name'] ?? null;

		$ext = $fields['file_ext'] ?? null;

		$stored = $fields['file_stored'] ?? null;

		// nothing typed for files
		if ($name === null && $stored === null && $ext === null) {
			return;
		}

		// a timestamp stem matches by name or by stored name
		if ($name !== null && $stored !== null) {
			$query->whereIn('p.post_uid', $this->nameOrStoredMatches($name, $stored, $ext));

			return;
		}

		// one of name, stored name or extension, plus the extension if given
		$query->whereIn('p.post_uid', $this->fileMatches($name, $stored, $ext));
	}

	/**
	 * Name match UNION stored name match. An OR of two IN lists would make the full-text
	 * subquery dependent (run per post); the union runs each index once.
	 *
	 * @param postSearchTerms $name   Terms for the file name.
	 * @param string          $stored Stored file name, compared for equality.
	 * @param string|null     $ext    Extension both must also have.
	 * @return queryBuilder Subquery selecting post_uid.
	 */
	private function nameOrStoredMatches(postSearchTerms $name, string $stored, ?string $ext): queryBuilder {
		// both branches, deduplicated
		$union = sql::union($this->fileMatches($name, null, $ext), $this->fileMatches(null, $stored, $ext));

		return $this->fromDerived($union, 'fu')->select('fu.post_uid');
	}

	/**
	 * Post uids owning a file matching every given part.
	 *
	 * @param postSearchTerms|null $name   Terms for the file name.
	 * @param string|null          $stored Stored file name, compared for equality.
	 * @param string|null          $ext    File extension, compared for equality.
	 * @return queryBuilder Subquery selecting post_uid.
	 */
	private function fileMatches(?postSearchTerms $name, ?string $stored, ?string $ext): queryBuilder {
		// uncorrelated, so its index runs once
		$files = $this->from($this->fileTable, 'fn')->select('fn.post_uid');

		// ft_file_name
		if ($name !== null) {
			$files->whereExpr($this->termsMatch(['fn.file_name'], $name));
		}

		// idx_file_stored_filename
		if ($stored !== null) {
			$files->where('fn.stored_filename', $stored);
		}

		// idx_file_ext
		if ($ext !== null) {
			$files->where('fn.file_ext', $ext);
		}

		return $files;
	}

	/**
	 * Tripcode or secure tripcode equal to the value.
	 *
	 * @param mixed $tripcode Tripcode searched for.
	 * @return conditionGroup
	 */
	private function tripcodeMatches(mixed $tripcode): conditionGroup {
		// either stored tripcode column
		return (new conditionGroup())
			->where('p.tripcode', $tripcode)
			->orWhere('p.secure_tripcode', $tripcode);
	}

	/**
	 * Load full post data (with attachments, votes, notes) for the given UIDs.
	 *
	 * @param array $postUids Post uids.
	 * @return array|false Merged posts, or false if none.
	 */
	private function loadFullPostData(array $postUids): false|array {
		$tables = new postQueryTables($this->table, $this->deletedPostsTable, $this->fileTable, $this->threadTable, $this->soudaneTable, $this->noteTable, $this->accountTable, $this->countryFlagTable, $this->displayIpTable);

		// full rows of the matches, newest first
		$postsResults = basePostQuery::postCentric($this->selectWithoutTable(), $tables)
			->whereIn('p.post_uid', array_values($postUids))
			->orderBy('p.root', 'DESC')
			->orderBy('p.post_uid', 'DESC')
			->get();

		return mergeMultiplePostRows($postsResults);
	}
}
