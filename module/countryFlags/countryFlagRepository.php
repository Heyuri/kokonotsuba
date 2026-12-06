<?php

namespace Kokonotsuba\Modules\countryFlags;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

class countryFlagRepository extends baseRepository {

	public function __construct(databaseConnection $databaseConnection, string $countryFlagTable) {
		parent::__construct($databaseConnection, $countryFlagTable);
	}

	public function insertFlag(int $postUid, string $countryCode): void {
		// first flag per post wins
		$this->from()->ignore()->insert(['post_uid' => $postUid, 'country' => $countryCode]);
	}
}
