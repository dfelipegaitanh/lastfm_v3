<?php

declare(strict_types=1);

namespace App\Data\LastFm;

final readonly class CatalogAuditSummaryData
{
    public function __construct(
        public int $candidatesInspected,
        public int $skippedByDeezer,
        public int $sentToGemini,
        public int $keptByGemini,
        public int $reviewsCreated,
        public int $deezerVerifiedCount,
        public bool $dryRun,
    ) {}
}
