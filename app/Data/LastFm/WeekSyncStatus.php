<?php

declare(strict_types=1);

namespace App\Data\LastFm;

enum WeekSyncStatus: string
{
    case AlreadySynced = 'already_synced';
    case Empty = 'empty';
    case Failed = 'failed';
    case Synced = 'synced';
}
