<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LastFm\CatalogReviewStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'last_fm_track_id',
    'status',
    'suggested_artist_name',
    'suggested_album_name',
    'suggested_track_name',
    'reason',
    'confidence',
    'deezer_track_id',
    'deezer_artist_name',
    'deezer_album_name',
    'deezer_track_title',
    'deezer_verified',
])]
#[Hidden(['created_at', 'updated_at'])]
final class LastFmTrackReview extends Model
{
    public function track(): BelongsTo
    {
        return $this->belongsTo(LastFmTrack::class, 'last_fm_track_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CatalogReviewStatus::class,
            'confidence' => 'float',
            'deezer_verified' => 'boolean',
            'deezer_track_id' => 'integer',
        ];
    }
}
