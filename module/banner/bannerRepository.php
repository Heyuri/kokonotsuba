<?php

namespace Kokonotsuba\Modules\banner;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;
use Kokonotsuba\database\query\queryBuilder;
use Kokonotsuba\database\query\sql;

class bannerRepository extends baseRepository {
	public function __construct(
		databaseConnection $databaseConnection,
		string $bannerTable,
	) {
		parent::__construct($databaseConnection, $bannerTable);
	}

	/** Approved and active banners of one preset. */
	public function getApprovedActivePaginated(string $preset, int $limit, int $offset = 0): array {
		// one page, newest first
		return $this->approvedActive($preset)
			->orderBy('date_submitted', 'DESC')
			->limit($limit, $offset)
			->getAs(bannerEntry::class);
	}

	/**
	 * Builder over one preset's approved and active banners.
	 *
	 * @param string $preset Preset name.
	 * @return queryBuilder
	 */
	private function approvedActive(string $preset): queryBuilder {
		return $this->from()
			->where('preset', $preset)
			->where('is_active', 1)
			->where('is_approved', 1);
	}

	public function countApprovedActive(string $preset): int {
		return $this->approvedActive($preset)->count();
	}

	public function hasApprovedActive(string $preset): bool {
		return $this->countApprovedActive($preset) > 0;
	}

	/**
	 * Banners submitted by readers that no one has approved or deleted yet — the queue behind
	 * the staff alerts widget's Banners row. Every preset counts towards it.
	 */
	public function countPending(): int {
		return $this->from()->where('is_approved', 0)->count();
	}

	/** Every banner, or only one preset's when $preset is given. */
	public function getAllPaginated(?string $preset, int $limit, int $offset = 0): array {
		// one page, newest first
		return $this->inPreset($preset)
			->orderBy('date_submitted', 'DESC')
			->limit($limit, $offset)
			->getAs(bannerEntry::class);
	}

	public function countAll(?string $preset): int {
		return $this->inPreset($preset)->count();
	}

	/**
	 * Every banner, or only one preset's when $preset is given.
	 *
	 * @param string|null $preset Preset name, or null for all.
	 * @return queryBuilder
	 */
	private function inPreset(?string $preset): queryBuilder {
		// every banner
		$query = $this->from();

		// narrow to the preset
		if ($preset !== null) {
			$query->where('preset', $preset);
		}

		return $query;
	}

	public function getRandomActive(string $preset): ?bannerEntry {
		// one approved and active banner picked at random
		$result = $this->approvedActive($preset)
			->orderBy(sql::fn('RAND'))
			->limit(1)
			->firstAs(bannerEntry::class);

		return $result ?: null;
	}

	public function insertBanner(string $preset, string $fileName, ?string $link, ?string $ipAddress, bool $isApproved, bool $isActive): void {
		$this->insert([
			'preset' => $preset,
			'banner_file_name' => $fileName,
			'link' => $link,
			'ip_address' => $ipAddress,
			'is_approved' => $isApproved ? 1 : 0,
			'is_active' => $isActive ? 1 : 0,
		]);
	}

	/** @return string[] every file name stored for a preset */
	public function getFileNames(string $preset): array {
		return $this->pluckAll('banner_file_name', 'preset', $preset);
	}

	public function approveBanners(array $ids): void {
		if (empty($ids)) return;
		$this->updateWhereIn(['is_approved' => 1, 'is_active' => 1], 'id', $ids);
	}

	/** @return string[] the file names of the deleted rows, for the caller to unlink */
	public function deleteBanners(array $ids): array {
		if (empty($ids)) return [];

		$banners = $this->findAllWhereIn('id', $ids, bannerEntry::class);
		$fileNames = array_map(fn ($b) => $b->banner_file_name, $banners);

		$this->deleteWhereIn('id', $ids);

		return $fileNames;
	}

	public function setActive(int $id, bool $isActive): void {
		$data = ['is_active' => $isActive ? 1 : 0];
		if ($isActive) {
			$data['is_approved'] = 1;
		}
		$this->updateWhere($data, 'id', $id);
	}

	/** Last submission this address made towards one preset, for the flood check. */
	public function getLastSubmissionTimeForIp(string $preset, string $ip): ?string {
		// newest submission from this address
		$result = $this->from()
			->select('date_submitted')
			->where('preset', $preset)
			->where('ip_address', $ip)
			->orderBy('date_submitted', 'DESC')
			->limit(1)
			->value();

		return $result !== false && $result !== null ? (string) $result : null;
	}

	public function findById(int $id): ?bannerEntry {
		return $this->findBy('id', $id, bannerEntry::class);
	}
}
