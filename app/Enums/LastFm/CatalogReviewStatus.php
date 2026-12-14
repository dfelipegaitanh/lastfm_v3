<?php

declare(strict_types=1);

namespace App\Enums\LastFm;

enum CatalogReviewStatus: string
{
    case Approved = 'approved';
    case Dismissed = 'dismissed';
    case Pending = 'pending';
}
