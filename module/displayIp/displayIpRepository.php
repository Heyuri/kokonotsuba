<?php

namespace Kokonotsuba\Modules\displayIp;

use Kokonotsuba\database\baseRepository;
use Kokonotsuba\database\databaseConnection;

class displayIpRepository extends baseRepository {
    public function __construct(databaseConnection $databaseConnection, string $displayIpTable) {
        parent::__construct($databaseConnection, $displayIpTable);
    }

    public function insertIpPart(int $postUid, string $ipPart): void {
        // first ip part per post wins
        $this->from()->ignore()->insert(['post_uid' => $postUid, 'ip_part' => $ipPart]);
    }
}
