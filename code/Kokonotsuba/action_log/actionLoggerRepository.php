<?php

namespace Kokonotsuba\action_log;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\OrderFieldWhitelistTrait;
use Kokonotsuba\database\query\queryBuilder;

use Kokonotsuba\database\filter\actionLogFilters;

/** Repository for the staff action log table. */
class actionLoggerRepository extends baseRepository {
	use OrderFieldWhitelistTrait;

	private array $allowedOrderFields;

	public function __construct(
		databaseConnection $databaseConnection,
		string $actionLogTable,
		private readonly string $boardTable
	) {
		parent::__construct($databaseConnection, $actionLogTable);
		self::validateTableNames($boardTable);
		$this->allowedOrderFields = ['id', 'time_added', 'action_type', 'name', 'role', 'board_uid', 'board_title'];
	}

	/**
	 * Count the total number of log entries, optionally filtered.
	 *
	 * @param array $filters Optional filter criteria.
	 * @return int Number of matching entries.
	 */
	public function getAmountOfLogEntries($filters = []): int {
		return $this->filteredEntries($filters)->count();
	}
	
	/**
	 * Fetch the entire action log ordered by time ascending.
	 *
	 * @return loggedActionEntry[] All log entries as hydrated objects.
	 */
	public function getFullActionLog(): array {
		return $this->findAll('time_added', 'ASC', '\Kokonotsuba\action_log\loggedActionEntry');
	}
	
	/**
	 * Fetch a paginated, optionally filtered slice of the action log.
	 *
	 * @param int    $amount  Maximum number of entries to return.
	 * @param int    $offset  Row offset for pagination.
	 * @param array  $filters Optional filter criteria.
	 * @param string $order     Column to order by (validated against an allowlist).
	 * @param string $direction Sort direction, ASC or DESC.
	 * @return loggedActionEntry[] Array of hydrated log entry objects.
	 */
	public function fetchLogEntries(int $amount, int $offset, array $filters, string $order, string $direction = 'DESC'): array {
		if ($amount == 0) return [];

		$order = $this->validateOrderField($order, 'time_added');
		$direction = strtoupper($direction) === 'ASC' ? 'ASC' : 'DESC';

		$query = $this->filteredEntries($filters)->orderBy($order, $direction);

		// id breaks ties so paging stays stable when a column repeats across rows
		if ($order !== 'id') {
			$query->orderBy('id', $direction);
		}

		return $query->limit($amount, $offset)->getAs('\Kokonotsuba\action_log\loggedActionEntry');
	}

	/**
	 * Log entries matching the filter form.
	 *
	 * @param array $filters Filter values.
	 * @return queryBuilder
	 */
	private function filteredEntries(array $filters): queryBuilder {
		$query = $this->from();
		actionLogFilters::rules()->apply($query, $filters);

		return $query;
	}

	/**
	 * Insert a new action log entry.
	 *
	 * @param string $name      Username of the acting staff member.
	 * @param string $role      Role level string of the acting member.
	 * @param string $action    Human-readable description of the action performed.
	 * @param string $type      Action type key the entry is filtered by.
	 * @param string $ipAddress IP address of the acting staff member.
	 * @param int    $board_uid Board UID the action was performed on.
	 * @return void
	 */
	public function insertLogEntry(string $name, string $role, string $action, string $type, string $ipAddress, int $board_uid): void {
		// insert the entry, copying the board title at the time of the action
		$this->from()->insert([
			'name' => $name,
			'role' => $role,
			'log_action' => $action,
			'action_type' => $type,
			'ip_address' => $ipAddress,
			'board_uid' => $board_uid,
			'board_title' => $this->boardTitleSubquery($board_uid),
		]);
	}

	/**
	 * Scalar subquery for a board's title.
	 *
	 * @param int $board_uid Board UID.
	 * @return queryBuilder
	 */
	private function boardTitleSubquery(int $board_uid): queryBuilder {
		return $this->from($this->boardTable)
			->select('board_title')
			->where('board_uid', $board_uid)
			->limit(1);
	}
}