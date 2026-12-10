<?php

declare(strict_types=1);

namespace App\Enums\LastFm;

enum ChartSyncStatus: string
{
    case AlreadySynced = 'already_synced';
    case Empty = 'empty';
    case Failed = 'failed';
    case Synced = 'synced';
}
