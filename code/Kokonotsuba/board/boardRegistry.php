<?php

namespace Kokonotsuba\board;

/**
 * Every regular board of the install, looked up by uid, identifier or quote reference.
 *
 * Built once per request (or background process) by boardListProvider and held in the container
 * as 'boardRegistry'. Code without the container (the lib_post lookups) reaches it through
 * current(). Boards resolve their config on first use, so holding all of them is cheap.
 */
final class boardRegistry {
	/** The registry the running request booted, for code that has no container. */
	private static ?self $current = null;

	/** @var array<int, board> Boards by uid, in board list order. */
	private array $byUid = [];

	/** @var array<string, list<board>> Boards by identifier; one per subdomain. */
	private array $byIdentifier = [];

	/** @param board[] $boards Every regular board, in board list order. */
	public function __construct(array $boards) {
		// index each board under its uid and identifier
		foreach ($boards as $board) {
			$this->byUid[$board->getBoardUID()] = $board;
			$this->byIdentifier[$board->getBoardIdentifier()][] = $board;
		}
	}

	/** Make this the registry current() returns. */
	public static function setCurrent(self $registry): void {
		// make this registry the current one
		self::$current = $registry;
	}

	/** The registry the running request booted; an empty one before boot (CLI tools, tests). */
	public static function current(): self {
		// the booted registry, or a throwaway empty one so a later boot can still install itself
		return self::$current ?? new self([]);
	}

	/** Whether a request has booted a registry yet. */
	public static function isBooted(): bool {
		// whether a registry has been booted
		return self::$current !== null;
	}

	/** The board with this uid, or null. */
	public function get(int $boardUid): ?board {
		// the board under this uid
		return $this->byUid[$boardUid] ?? null;
	}

	/** The first board with this identifier, or null. */
	public function getByIdentifier(string $identifier): ?board {
		// the board registered under this identifier
		return $this->byIdentifier[$identifier][0] ?? null;
	}

	/**
	 * Resolve a cross-board quote reference to a board: a plain identifier ('b'), or an identifier
	 * qualified by the target board's subdomain ('img.b', 'cgi.b') for when boards on different
	 * subdomains share an identifier.
	 *
	 * Board identifiers cannot contain dots, so everything after the reference's last dot is the
	 * identifier and everything before it is the subdomain ('a.b.c' → subdomain 'a.b', identifier
	 * 'c'). A plain reference matches by identifier alone; if several boards share that identifier,
	 * the one without a subdomain wins, so '>>>/b/…' keeps pointing at the main /b/ even after a
	 * subdomained sibling /b/ appears.
	 *
	 * @param string $reference Board reference as written in the quote (without the slashes).
	 * @return board|null The referenced board, or null if nothing matches.
	 */
	public function getByReference(string $reference): ?board {
		// the position of the last dot
		$lastDot = strrpos($reference, '.');

		// Plain identifier: prefer the board with no subdomain, fall back to the first match.
		if ($lastDot === false) {
			$matches = $this->byIdentifier[$reference] ?? [];

			// no subdomain first, otherwise whichever comes first
			return self::withSubdomain($matches, '') ?? $matches[0] ?? null;
		}

		// Subdomain-qualified: both parts must match. Subdomains are stored lowercased, so compare
		// the reference's subdomain case-insensitively; identifiers stay case-sensitive as elsewhere.
		$subdomain = strtolower(substr($reference, 0, $lastDot));
		// the identifier after the dot
		$identifier = substr($reference, $lastDot + 1);

		$matches = $this->byIdentifier[$identifier] ?? [];

		// both parts have to match
		return self::withSubdomain($matches, $subdomain);
	}

	/**
	 * The first of these boards on this subdomain.
	 *
	 * @param board[] $boards
	 */
	private static function withSubdomain(array $boards, string $subdomain): ?board {
		// walk them in list order
		foreach ($boards as $board) {
			// the first match wins
			if ($board->getBoardSubdomain() === $subdomain) {
				return $board;
			}
		}

		// no board on that subdomain
		return null;
	}

	/**
	 * The boards with these uids, in board list order; unknown uids are skipped.
	 *
	 * @param array $boardUids Board uids (ints or numeric strings).
	 * @return board[]
	 */
	public function getMany(array $boardUids): array {
		// a uid set, so order follows the board list rather than the input
		$wanted = array_flip(array_map('intval', $boardUids));

		// the boards whose uids were requested
		return array_values(array_intersect_key($this->byUid, $wanted));
	}

	/** @return board[] Every regular board, in board list order. */
	public function all(): array {
		// every board
		return array_values($this->byUid);
	}

	/** @return board[] The boards shown in board lists. */
	public function listed(): array {
		// only boards marked as listed
		return array_values(array_filter($this->byUid, static fn(board $board): bool => (bool)$board->getBoardListed()));
	}

	/** @return int[] Every regular board's uid. */
	public function uids(): array {
		// the board uids
		return array_keys($this->byUid);
	}

	/** How many regular boards there are. */
	public function count(): int {
		// the number of boards
		return count($this->byUid);
	}
}
