<?php

namespace App\Modules\SalesCrm;

interface SalesCrmLeadSegmentProjection
{
    /**
     * @return array{data:list<array<string,mixed>>,meta:array{page:int,per_page:int,total:int,last_page:int}}
     */
    public function leads(string $sessionId, string $segmentId, int $page, int $perPage): array;
}
