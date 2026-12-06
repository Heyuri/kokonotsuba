<?php

namespace Kokonotsuba\Modules\sideNav;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

/** Side nav groups and their links. */
class sideNavRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $groupTable,
		private readonly string $linkTable,
	) {
		parent::__construct($databaseConnection, $groupTable);
		self::validateTableNames($linkTable);
	}

	/** @return array<int, array{id: int, title: string, kind: string, sort_order: int}> */
	public function getGroups(): array {
		// every group in display order
		return $this->from()
			->select('id', 'title', 'kind', 'sort_order')
			->orderBy('sort_order')
			->orderBy('id')
			->get();
	}

	/** @return array<int, array{id: int, label: string, url: string, slug: string, source: ?string, hidden: int, group_id: int, sort_order: int}> */
	public function getLinks(): array {
		// every link in display order
		return $this->from($this->linkTable)
			->select('id', 'label', 'url', 'slug', 'source', 'hidden', 'group_id', 'sort_order')
			->orderBy('sort_order')
			->orderBy('id')
			->get();
	}

	/** @return array<int, array> groups in order, each with its links in order under 'links' */
	public function getLayout(): array {
		$layout = [];
		foreach ($this->getGroups() as $group) {
			$group['links'] = [];
			$layout[(int) $group['id']] = $group;
		}
		foreach ($this->getLinks() as $link) {
			$layout[(int) $link['group_id']]['links'][] = $link;
		}
		return array_values($layout);
	}

	public function addGroup(string $title, string $kind, int $sortOrder): int {
		$this->insert(['title' => $title, 'kind' => $kind, 'sort_order' => $sortOrder]);
		return (int) $this->lastInsertId();
	}

	public function updateGroup(int $id, string $title, int $sortOrder): void {
		$this->updateWhere(['title' => $title, 'sort_order' => $sortOrder], 'id', $id);
	}

	/** @param int[] $ids */
	public function deleteGroups(array $ids): void {
		if ($ids) {
			$this->deleteWhereIn('id', $ids);
		}
	}

	/** @param array{label: string, url: string, slug: string, source: ?string, hidden: int} $link */
	public function addLink(array $link, int $groupId, int $sortOrder): void {
		// store the link under its group
		$this->from($this->linkTable)->insert($this->linkRow($link, $groupId, $sortOrder));
	}

	/** @param array{label: string, url: string, slug: string, source: ?string, hidden: int} $link */
	public function updateLink(int $id, array $link, int $groupId, int $sortOrder): void {
		// overwrite every field of the link
		$this->from($this->linkTable)
			->where('id', $id)
			->update($this->linkRow($link, $groupId, $sortOrder));
	}

	/**
	 * Column values of a link row.
	 *
	 * @param array $link Link fields (label, url, slug, source, hidden).
	 * @param int $groupId Owning group id.
	 * @param int $sortOrder Position inside the group.
	 * @return array<string, mixed> column => value
	 */
	private function linkRow(array $link, int $groupId, int $sortOrder): array {
		return [
			'label' => $link['label'],
			'url' => $link['url'],
			'slug' => (string) ($link['slug'] ?? ''),
			'source' => $link['source'],
			'hidden' => (int) $link['hidden'],
			'group_id' => $groupId,
			'sort_order' => $sortOrder,
		];
	}

	/** @param int[] $ids */
	public function deleteLinks(array $ids): void {
		if (!$ids) {
			return;
		}

		// drop the listed links
		$this->from($this->linkTable)->whereIn('id', $ids)->delete();
	}
}
