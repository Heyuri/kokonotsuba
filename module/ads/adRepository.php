<?php

namespace Kokonotsuba\Modules\ads;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;

class adRepository extends baseRepository {
	public function __construct(databaseConnection $databaseConnection, string $adsTable) {
		parent::__construct($databaseConnection, $adsTable);
	}

	/**
	 * Return all enabled ads for the given slot, ordered by ID.
	 */
	public function getEnabledAdsForSlot(string $slot): array {
		// enabled ads of one slot, oldest first
		return $this->from()
			->where('slot', $slot)
			->where('enabled', 1)
			->orderBy('id')
			->getAs(adEntry::class);
	}

	/**
	 * Every enabled ad, grouped by slot and ordered by ID within it.
	 *
	 * @return array<string, adEntry[]>
	 */
	public function getAllEnabledBySlot(): array {
		// every enabled ad, oldest first
		$ads = $this->from()
			->where('enabled', 1)
			->orderBy('id')
			->getAs(adEntry::class);

		// group them by slot
		$bySlot = [];
		foreach ($ads as $ad) {
			$bySlot[$ad->slot][] = $ad;
		}

		return $bySlot;
	}

	/**
	 * Return a paginated page of ads, optionally filtered by slot.
	 */
	public function getPagedAds(int $limit, int $offset, ?string $slot = null): array {
		// newest first, one page
		return $this->adsInSlot($slot)
			->orderBy('id', 'DESC')
			->limit($limit, $offset)
			->getAs(adEntry::class);
	}

	/**
	 * Count ads, optionally filtered by slot.
	 */
	public function countAll(?string $slot = null): int {
		// count the slot, or every ad
		return $this->adsInSlot($slot)->count();
	}

	/**
	 * Builder over the ads table, narrowed to one slot when given.
	 *
	 * @param string|null $slot Slot name, null for every slot.
	 * @return queryBuilder
	 */
	private function adsInSlot(?string $slot): queryBuilder {
		// every ad
		$query = $this->from();

		// narrow to the slot
		if ($slot !== null) {
			$query->where('slot', $slot);
		}

		return $query;
	}

	/**
	 * Insert a new ad entry.
	 */
	public function insertAd(
		string $slot,
		string $type,
		?string $src,
		?string $href,
		?string $alt,
		?string $html,
	): void {
		$this->insert([
			'slot'    => $slot,
			'type'    => $type,
			'src'     => $src,
			'href'    => $href,
			'alt'     => $alt,
			'html'    => $html,
			'enabled' => 1,
		]);
	}

	/**
	 * Delete an ad by its primary key.
	 */
	public function deleteAd(int $id): void {
		$this->deleteWhere('id', $id);
	}

	/**
	 * Enable or disable an ad.
	 */
	public function setEnabled(int $id, bool $enabled): void {
		$this->updateWhere(['enabled' => (int)$enabled], 'id', $id);
	}

	/**
	 * Fetch a single ad by primary key, or null if not found.
	 */
	public function getAdById(int $id): ?adEntry {
		// one ad by id
		$ad = $this->from()
			->where('id', $id)
			->limit(1)
			->firstAs(adEntry::class);

		return $ad === false ? null : $ad;
	}

	/**
	 * Update all mutable fields of an existing ad.
	 */
	public function updateAd(int $id, string $slot, string $type, ?string $src, ?string $href, ?string $alt, ?string $html): void {
		$this->updateWhere(
			['slot' => $slot, 'type' => $type, 'src' => $src, 'href' => $href, 'alt' => $alt, 'html' => $html],
			'id',
			$id
		);
	}
}
