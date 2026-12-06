<?php

namespace Kokonotsuba\front_pages;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\sql;

/** Front page pages, in navigation order. */
class frontPageRepository extends baseRepository {
	public function __construct(databaseConnection $databaseConnection, string $frontPagesTable) {
		parent::__construct($databaseConnection, $frontPagesTable);
	}

	/** @return frontPage[] published pages shown in the navigation */
	public function listNavPages(): array {
		// published pages flagged for the navigation
		return $this->listPages(true);
	}

	/** @return frontPage[] every page, drafts included */
	public function listAllPages(): array {
		// every page
		return $this->listPages(false);
	}

	public function findBySlug(string $slug): ?frontPage {
		// the page with this slug
		$row = $this->from()->where('slug', $slug)->first();

		return $row ? frontPage::fromRow($row) : null;
	}

	public function findById(int $id): ?frontPage {
		// the page with this id
		$row = $this->from()->where('id', $id)->first();

		return $row ? frontPage::fromRow($row) : null;
	}

	/** Whether another page already has this slug. */
	public function slugTaken(string $slug, ?int $exceptId = null): bool {
		return $this->from()
			->where('slug', $slug)
			->where('id', '<>', $exceptId ?? 0)
			->exists();
	}

	/** @return int the new page's id */
	public function insertPage(string $slug, string $title, string $body, bool $isPublished, bool $showInNav, int $navOrder, ?int $authorId): int {
		$this->insert([
			'slug' => $slug,
			'title' => $title,
			'body' => $body,
			'is_published' => (int)$isPublished,
			'show_in_nav' => (int)$showInNav,
			'nav_order' => $navOrder,
			'author_id' => $authorId,
		]);

		return (int)$this->lastInsertId();
	}

	public function updatePage(int $id, string $slug, string $title, string $body, bool $isPublished, bool $showInNav, int $navOrder): void {
		$this->updateWhere([
			'slug' => $slug,
			'title' => $title,
			'body' => $body,
			'is_published' => (int)$isPublished,
			'show_in_nav' => (int)$showInNav,
			'nav_order' => $navOrder,
			'updated_at' => sql::now(),
		], 'id', $id);
	}

	public function deletePage(int $id): void {
		$this->deleteWhere('id', $id);
	}

	/**
	 * Pages in navigation order.
	 *
	 * @param bool $navOnly Only published pages shown in the navigation.
	 * @return frontPage[]
	 */
	private function listPages(bool $navOnly): array {
		// every page
		$query = $this->from();

		// narrow to the navigation's pages
		if ($navOnly) {
			$query->where('is_published', 1)->where('show_in_nav', 1);
		}

		// navigation order
		$rows = $query
			->orderBy('nav_order')
			->orderBy('title')
			->orderBy('id')
			->get();

		return array_map(frontPage::fromRow(...), $rows);
	}
}
