<?php

namespace Kokonotsuba\post;

use DateTimeImmutable;
use DateTimeZone;

/** Service for full-text post searching: field sanitization, boolean query building, and result pagination. */
class postSearchService {
	/** Full-text terms kept per field: each prefix term widens the index scan. */
	private const MAX_TERMS = 8;

	/** Sentence punctuation and quotes trimmed off a term's edges. */
	private const EDGE_PUNCTUATION = ',.;:!?"';

	/** Deepest result page served: every page before it is read and thrown away. */
	public const MAX_PAGE = 100;

	public function __construct(
		private readonly postSearchRepository $postSearchRepository
	) {}

	/**
	 * Sanitizes user input for use in MySQL FULLTEXT (BOOLEAN MODE) searches.
	 *
	 * Removes MySQL boolean operators and special characters, keeps only
	 * letters, numbers, and whitespace (UTF-8 safe), and normalizes spacing.
	 *
	 * @param string $input Raw user search input
	 * @return string Sanitized string safe for FULLTEXT processing
	 */
	private function sanitizeFulltextInput(string $input): string {
		// Normalize encoding & trim
		$input = trim($input);

		// Remove MySQL boolean operators and special chars
		// + - > < ( ) ~ * " @
		$input = preg_replace('/[+\-><\(\)~*"@]/u', ' ', $input);

		// Keep letters, numbers, underscores (an InnoDB word character) and spaces (UTF-8 safe)
		$input = preg_replace('/[^\p{L}\p{N}_\s]/u', ' ', $input);

		// Collapse multiple spaces
		$input = preg_replace('/\s+/u', ' ', $input);

		return trim($input);
	}

	/**
	 * Compile user input into one field's search terms.
	 *
	 * Terms shorter than $minWordLength are dropped, symbols counted. A plain word
	 * goes to the FULLTEXT index; a term holding symbols (e.g. "[OC]"), which the
	 * index cannot store, is matched literally. A leading '-' excludes a term and a
	 * leading '+' is ignored. In 'and' mode every wanted term is required, in 'or'
	 * mode any one may match. Without $matchWholeWord, words match as prefixes.
	 *
	 * @param string $input          Raw user search input
	 * @param bool   $matchWholeWord Whether to match exact words without wildcards
	 * @param array  $stopWords      List or lookup table of FULLTEXT stopwords
	 * @param int    $minWordLength  Minimum term length to include
	 * @param string $searchMode     How to combine terms: 'and' (all required) or 'or' (any)
	 * @return postSearchTerms
	 */
	private function parseSearchTerms(
		string $input,
		bool $matchWholeWord,
		array $stopWords,
		int $minWordLength = 3,
		string $searchMode = 'and'
	): postSearchTerms {
		// OR mode lets any wanted term match
		$terms = new postSearchTerms($searchMode === 'or');

		// whitespace-separated terms as typed
		$rawWords = preg_split('/\s+/u', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];

		$stopWordLookup = $this->stopWordLookup($stopWords);

		// sort each term into the index or the literal matches
		foreach ($rawWords as $rawWord) {
			$this->addRawWord($terms, $rawWord, $matchWholeWord, $stopWordLookup, $minWordLength, $searchMode);
		}

		return $terms;
	}

	/**
	 * Stop words as a lowercase lookup table.
	 *
	 * @param array $stopWords List or lookup table of stop words.
	 * @return array<string, mixed>
	 */
	private function stopWordLookup(array $stopWords): array {
		// already a lookup table
		if (array_keys($stopWords) !== range(0, count($stopWords) - 1)) {
			return $stopWords;
		}

		return array_flip(array_map('mb_strtolower', $stopWords));
	}

	/**
	 * Add one typed term to the field's terms.
	 *
	 * @param postSearchTerms $terms          Terms being built.
	 * @param string          $rawWord        Term as typed.
	 * @param bool            $matchWholeWord Whether to match exact words without wildcards.
	 * @param array           $stopWordLookup Lowercase stop word lookup.
	 * @param int             $minWordLength  Minimum term length.
	 * @param string          $searchMode     'and' or 'or'.
	 * @return void
	 */
	private function addRawWord(postSearchTerms $terms, string $rawWord, bool $matchWholeWord, array $stopWordLookup, int $minWordLength, string $searchMode): void {
		// the first few terms only: each widens the scan
		if ($terms->count() >= self::MAX_TERMS) {
			return;
		}

		// a leading '-' excludes the term
		$exclude = str_starts_with($rawWord, '-');

		// operators and sentence punctuation on the edges are not part of the term
		$body = trim(ltrim($rawWord, '+-'), self::EDGE_PUNCTUATION);

		// too short, symbols included in the count
		if (mb_strlen($body) < $minWordLength) {
			return;
		}

		// a plain word goes to the index
		if ($this->isIndexableWord($body)) {
			$this->addIndexedWord($terms, $body, $matchWholeWord, $exclude, $stopWordLookup, $searchMode);

			return;
		}

		// the index drops symbols, so the term is matched as typed
		$terms->addLiteral($body, $exclude);

		// a required literal also requires its words, which lets the index narrow the scan
		if (!$exclude && $searchMode === 'and') {
			$this->addNarrowingWords($terms, $body, $stopWordLookup, $minWordLength);
		}
	}

	/**
	 * Whether the term is made only of InnoDB word characters.
	 *
	 * @param string $term Trimmed term.
	 * @return bool
	 */
	private function isIndexableWord(string $term): bool {
		return preg_match('/^[\p{L}\p{N}_]+$/u', $term) === 1;
	}

	/**
	 * Add a plain word as a full-text token, unless it is a stop word.
	 *
	 * @param postSearchTerms $terms          Terms being built.
	 * @param string          $word           Plain word.
	 * @param bool            $matchWholeWord Whether to match the exact word.
	 * @param bool            $exclude        Whether posts holding it are left out.
	 * @param array           $stopWordLookup Lowercase stop word lookup.
	 * @param string          $searchMode     'and' or 'or'.
	 * @return void
	 */
	private function addIndexedWord(postSearchTerms $terms, string $word, bool $matchWholeWord, bool $exclude, array $stopWordLookup, string $searchMode): void {
		// the index ignores stop words
		if (isset($stopWordLookup[mb_strtolower($word)])) {
			return;
		}

		// wanted words are required in AND mode
		$required = !$exclude && $searchMode === 'and';

		$terms->addWord($this->buildFulltextToken($word, $matchWholeWord, $required), $exclude);
	}

	/**
	 * Require the indexable words inside a literal term, as prefixes.
	 *
	 * The literal match decides; these only let the index skip posts that cannot hold it.
	 *
	 * @param postSearchTerms $terms          Terms being built.
	 * @param string          $literal        Literal term.
	 * @param array           $stopWordLookup Lowercase stop word lookup.
	 * @param int             $minWordLength  Minimum word length.
	 * @return void
	 */
	private function addNarrowingWords(postSearchTerms $terms, string $literal, array $stopWordLookup, int $minWordLength): void {
		// the words the index holds for the literal
		$words = explode(' ', $this->sanitizeFulltextInput($literal));

		foreach ($words as $word) {
			// too short or a stop word: the index has nothing for it
			$unindexed = mb_strlen($word) < $minWordLength || isset($stopWordLookup[mb_strtolower($word)]);

			// always a prefix, since the index may hold the word joined to more text
			if (!$unindexed && $terms->count() < self::MAX_TERMS) {
				$terms->addWord($this->buildFulltextToken($word, false, true), false);
			}
		}
	}

	/**
	 * Clamp a requested page to 1..MAX_PAGE.
	 *
	 * @param int $page Requested 1-based page.
	 * @return int
	 */
	private function clampPage(int $page): int {
		return min(max(1, $page), self::MAX_PAGE);
	}

	/**
	 * Compile a single sanitized word into a FULLTEXT boolean token.
	 *
	 * @param string $word Sanitized word body
	 * @param bool $matchWholeWord Whether to leave off the prefix wildcard
	 * @param bool $required Whether every post must hold it (AND mode)
	 * @return string A single boolean-mode token, e.g. "+cat*" or "cat*"
	 */
	private function buildFulltextToken(string $word, bool $matchWholeWord, bool $required): string {
		// '+' requires (AND); excluded and OR-mode words carry no operator
		$prefix = $required ? '+' : '';

		$suffix = $matchWholeWord ? '' : '*';

		return $prefix . $word . $suffix;
	}


	/**
	 * Sanitize search field values, compile them into boolean full-text tokens, and return paginated results.
	 *
	 * @param array  $stopWords       Map of stop words to exclude from the search.
	 * @param array  $fields          Map of field name => raw search value.
	 * @param array  $boardUids       Board UIDs to restrict the search to (empty = all boards).
	 * @param bool   $matchWholeWords If true, match whole words rather than using prefix wildcards.
	 * @param bool   $openingPostOnly If true, return only OP posts.
	 * @param int    $page            Zero-based page number.
	 * @param int    $postsPerPage    Number of posts per page.
	 * @param string $searchMode      How to combine keywords: 'and' (all required) or 'or' (any). '-word' always excludes.
	 * @param string|null $dateAfter  Inclusive lower bound on the post timestamp, as a UTC 'Y-m-d H:i:s' string.
	 * @param string|null $dateBefore Exclusive upper bound on the post timestamp, as a UTC 'Y-m-d H:i:s' string.
	 * @return array|null Associative array with 'results_data' and 'total_posts', or null if no results.
	 */
	public function searchPosts(
		array $stopWords,
		array $fields,
		array $boardUids,
		bool $matchWholeWords,
		bool $openingPostOnly = false,
		int $page = 1,
		int $postsPerPage = 20,
		string $searchMode = 'and',
		?string $dateAfter = null,
		?string $dateBefore = null
	): ?array {
		// Normalize the combine mode; anything other than 'or' falls back to 'and'.
		$searchMode = strtolower($searchMode) === 'or' ? 'or' : 'and';

		$fields = $this->compileFields($stopWords, $fields, $matchWholeWords, $searchMode);

		// The date range is compared against the timestamp column rather than tokenized,
		// so it is added after the full-text pass. It arrives as its own arguments (not
		// through $fields) so a caller cannot smuggle a raw value into the comparison.
		$fields += $this->buildDateRangeFields($dateAfter, $dateBefore);

		// calculate pagination parameters, never past MAX_PAGE
		$offset = ($this->clampPage($page) - 1) * $postsPerPage;

		return $this->searchByFullText($fields, $boardUids, $openingPostOnly, $postsPerPage, $offset);
	}

	/**
	 * Sanitize the fields and compile each into its boolean FULLTEXT token.
	 */
	private function compileFields(array $stopWords, array $fields, bool $matchWholeWords, string $searchMode): array {
		// sanitize fields
		$fields = $this->sanitizeFields($fields);

		// Capture the raw name value before full-text tokenization mangles it.
		// A user may paste a tripcode (e.g. "!Ep8pui8Vw2") into the Name field, and we
		// want that to also match posts by their stored tripcode / secure tripcode.
		$tripcodeCandidate = isset($fields['name']) ? $this->extractTripcodeCandidate($fields['name']) : '';

		// the extension and a stored timestamp name are matched exactly, so they leave before tokenizing
		$fileFields = $this->splitFileNameField($fields);

		unset($fields['file_name']);

		// tokenize and compile each field for boolean full-text search
		foreach ($fields as $field => $value) {
			// dont parse post number or tag (exact match fields)
			if($field === 'no' || $field === 'tag') {
				continue;
			}

			$fields[$field] = $this->parseSearchTerms($value, $matchWholeWords, $stopWords, 3, $searchMode);
		}

		// A genuine pasted tripcode is a trip search, not a name search: the name
		// FULLTEXT token would just be the trip hash and match nothing useful. Drop
		// it and hand the repository only the trip candidate, which it matches against
		// the indexed tripcode / secure_tripcode columns. Kept separate from the
		// full-text token because tripcodes contain characters the sanitizer strips.
		if ($tripcodeCandidate !== '' && isset($fields['name'])) {
			unset($fields['name']);
			$fields['name_tripcode'] = $tripcodeCandidate;
		}

		// the file name stem is tokenized like any other field
		$fileFields = $this->compileFileStem($fileFields, $stopWords, $matchWholeWords, $searchMode);

		return $fields + $fileFields;
	}

	/**
	 * Split the raw file name field into its stem, extension and stored-name parts.
	 *
	 * "cat.png" searches the name "cat" among png files, ".png" every png, and a bare
	 * number of 10 to 17 digits also matches the stored timestamp name.
	 *
	 * @param array $fields Sanitized search fields.
	 * @return array{file_name?: string, file_ext?: string, file_stored?: string}
	 */
	private function splitFileNameField(array $fields): array {
		// nothing typed in the file name field
		$raw = trim((string) ($fields['file_name'] ?? ''));

		if ($raw === '') {
			return [];
		}

		// a trailing ".ext" of letters and digits is the extension
		$parts = $this->splitExtension($raw);

		// a timestamp stem is looked up by the stored name as well
		if (preg_match('/^\d{10,17}$/', $parts['file_name'] ?? '')) {
			$parts['file_stored'] = $parts['file_name'];
		}

		return array_filter($parts, fn($part) => $part !== '');
	}

	/**
	 * Split "name.ext" into stem and lowercase extension; anything else is all stem.
	 *
	 * @param string $raw Trimmed file name query.
	 * @return array{file_name: string, file_ext?: string}
	 */
	private function splitExtension(string $raw): array {
		// no extension-shaped tail
		if (!preg_match('/^(.*)\.([\p{L}\p{N}]{1,16})$/u', $raw, $matches)) {
			return ['file_name' => $raw];
		}

		return ['file_name' => trim($matches[1]), 'file_ext' => mb_strtolower($matches[2])];
	}

	/**
	 * Compile the file name stem into its search terms.
	 *
	 * @param array  $fileFields      Output of splitFileNameField().
	 * @param array  $stopWords       Full-text stop words.
	 * @param bool   $matchWholeWords Match whole words rather than prefixes.
	 * @param string $searchMode      'and' or 'or'.
	 * @return array The file fields, the stem dropped when nothing indexable is left.
	 */
	private function compileFileStem(array $fileFields, array $stopWords, bool $matchWholeWords, string $searchMode): array {
		// no stem typed
		if (!isset($fileFields['file_name'])) {
			return $fileFields;
		}

		// tokenize the stem
		$fileFields['file_name'] = $this->parseSearchTerms($fileFields['file_name'], $matchWholeWords, $stopWords, 3, $searchMode);

		// short or stop words only: the extension or stored name still narrows
		if ($fileFields['file_name']->isEmpty()) {
			unset($fileFields['file_name']);
		}

		return $fileFields;
	}

	/**
	 * A page of thread UIDs whose opening post matches the fields, sorted by a thread column.
	 *
	 * @return array{thread_uids: string[], total: int}
	 */
	public function searchThreads(array $stopWords, array $fields, array $boardUids, string $threadOrder, int $page, int $perPage, ?string $excludeThread = null): array {
		// general spans replies and file names, which a thread search has no use for
		unset($fields['general']);
		$fields = $this->compileFields($stopWords, $fields, false, 'and');

		$offset = ($this->clampPage($page) - 1) * $perPage;
		return [
			'thread_uids' => $this->postSearchRepository->fetchMatchingThreadUids($fields, $boardUids, $threadOrder, $perPage, $offset, $excludeThread),
			'total' => $this->postSearchRepository->countMatchingThreads($fields, $boardUids, $excludeThread),
		];
	}

	/**
	 * Extract a tripcode candidate from a raw Name-field value.
	 *
	 * Display renders a trip as the poster's name followed by a marker and the
	 * stored hash (e.g. "test◆ViBjFlRv5." for a regular trip, "★…" for a secure
	 * one). When a user pastes that whole string into the Name search field we
	 * take everything after the marker as the trip hash to match against the
	 * tripcode / secure_tripcode columns:
	 *
	 *   "test◆ViBjFlRv5."  -> "ViBjFlRv5."
	 *   "◆ViBjFlRv5."      -> "ViBjFlRv5."
	 *   "Anonymous"         -> ""   (no marker: ordinary name search)
	 *
	 * Only '◆' (regular) and '★' (secure) are treated as markers — they cannot
	 * legitimately appear in a name (they are flagged as fraud symbols on post),
	 * so finding one unambiguously signals a pasted trip. The legacy '!' posting
	 * marker is intentionally excluded: it can occur in real names, and what
	 * follows it when posting is the secret, not the stored hash.
	 *
	 * A plain name (no marker) returns ''. This also keeps such searches on the
	 * fast ft_name FULLTEXT path: a candidate makes the repository add an exact
	 * tripcode comparison, which only the trip indexes (not ft_name) can serve.
	 *
	 * @param string $name Raw name search value.
	 * @return string Hash to compare against tripcode / secure_tripcode columns, or '' if the input has no trip marker.
	 */
	private function extractTripcodeCandidate(string $name): string {
		// Take everything after the first trip marker (which may sit after a name).
		if (preg_match('/[◆♦★]+(.*)$/u', trim($name), $matches) !== 1) {
			return '';
		}

		return trim($matches[1]);
	}

	/**
	 * Validate the date-range bounds and turn them into repository search fields.
	 *
	 * The range is half-open: 'root_after' is compared with >= and 'root_before' with
	 * <, so a caller wanting a whole calendar day included passes midnight of the day
	 * after it. Both bounds are UTC, matching how post timestamps are stored — the
	 * caller is responsible for converting from whatever time zone it displays. A
	 * bound that is not a well-formed datetime is dropped rather than rejected, so a
	 * mangled URL narrows the search instead of erroring out.
	 *
	 * @param string|null $dateAfter  Lower bound as a UTC 'Y-m-d H:i:s' string.
	 * @param string|null $dateBefore Upper bound as a UTC 'Y-m-d H:i:s' string.
	 * @return array Map with optional 'root_after' / 'root_before' keys.
	 */
	private function buildDateRangeFields(?string $dateAfter, ?string $dateBefore): array {
		$after = $this->normalizeSqlDateTime($dateAfter);
		$before = $this->normalizeSqlDateTime($dateBefore);

		// A reversed range can never match; read it as the range the user meant.
		if ($after !== null && $before !== null && $after > $before) {
			[$after, $before] = [$before, $after];
		}

		$dateFields = [];

		if ($after !== null) {
			$dateFields['root_after'] = $after;
		}

		if ($before !== null) {
			$dateFields['root_before'] = $before;
		}

		return $dateFields;
	}

	/**
	 * Accept a UTC 'Y-m-d H:i:s' string, rejecting anything that is not exactly that.
	 *
	 * Values that only look like dates (impossible days such as 2026-02-31, or extra
	 * trailing text) fail the round-trip check and return null.
	 *
	 * @param string|null $value Raw bound value.
	 * @return string|null The normalized datetime, or null if the input is empty or malformed.
	 */
	private function normalizeSqlDateTime(?string $value): ?string {
		$value = trim((string) $value);

		if ($value === '') {
			return null;
		}

		$date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new DateTimeZone('UTC'));

		if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
			return null;
		}

		return $value;
	}

	private function sanitizeFields(array $fields): array {
		// Define allowed fields
		$allowedFields = [
			// general, searches all text fields
			'general', 

			// comment field
			'com', 
			
			// name field
			'name', 
			
			// email field
			'email',
			
			// subject field
			'sub', 
			
			// post number
			'no', 
			
			// file name field for any files attached to the post
			'file_name',

			// tag (exact match abbreviation)
			'tag',
		];

		// note: the post timestamp ('root') is deliberately absent — it is a datetime
		// with no FULLTEXT index, and is filtered through the $dateAfter / $dateBefore
		// arguments of searchPosts() instead.

		// Remove any fields that are not allowed
		$fields = array_intersect_key($fields, array_flip($allowedFields));

		// loop through and remove empty fields
		$fields = array_filter($fields, fn($field) => !empty($field));

		return $fields;
	}

	/**
	 * One page of full-text hits plus the total, counting only when the page cannot tell.
	 *
	 * @param array $fields Compiled search fields.
	 * @param array $boardUids Board UIDs to search.
	 * @param bool $openingPostsOnly Only opening posts.
	 * @param int $limit Page size.
	 * @param int $offset Page offset.
	 * @return array|null Formatted results, or null when nothing matched
	 */
	private function searchByFullText(array $fields, array $boardUids, bool $openingPostsOnly, int $limit, int $offset): ?array {
		$posts = $this->postSearchRepository->fetchPostsByFullText($fields, $boardUids, $openingPostsOnly, $limit, $offset);

		// no posts found: skip the second FULLTEXT pass entirely
		if(!$posts) {
			return null;
		}

		$count = $this->totalForPage($posts, $fields, $boardUids, $openingPostsOnly, $limit, $offset);

		return $this->formatResults($posts, $count);
	}

	/**
	 * Total hits for a fetched page: a first page that was not filled is the whole result set.
	 *
	 * @param array $posts The fetched page.
	 * @param array $fields Compiled search fields.
	 * @param array $boardUids Board UIDs to search.
	 * @param bool $openingPostsOnly Only opening posts.
	 * @param int $limit Page size.
	 * @param int $offset Page offset.
	 * @return int Total matching posts
	 */
	private function totalForPage(array $posts, array $fields, array $boardUids, bool $openingPostsOnly, int $limit, int $offset): int {
		// everything fit on the first page, so the page is the total
		if ($offset === 0 && count($posts) < $limit) {
			return count($posts);
		}

		// otherwise count separately
		return $this->postSearchRepository->countPostsByFullText($fields, $boardUids, $openingPostsOnly);
	}

	private function formatResults(array $posts, int $totalPostCount): array {
		$results = [];
		foreach ($posts as $post) {
			$post_uid = $post->getUid();

			$results[$post_uid] = [
				'post' => $post,
			];
		}
		return ['results_data' => $results, 'total_posts' => $totalPostCount];
	}
}