<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['last_fm_chart_id', 'last_fm_track_id', 'playcount', 'rank'])]
#[Hidden(['created_at', 'updated_at'])]
final class LastFmTrackPlaycounts extends Model
{
    public function chart(): BelongsTo
    {
        return $this->belongsTo(LastFmChart::class, 'last_fm_chart_id');
    }

    public function track(): BelongsTo
    {
        return $this->belongsTo(LastFmTrack::class, 'last_fm_track_id');
    }
}
