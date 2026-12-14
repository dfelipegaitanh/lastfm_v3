<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'mbid', 'needs_review', 'last_fm_artist_id', 'last_fm_album_id'])]
#[Hidden(['created_at', 'updated_at'])]
final class LastFmTrack extends Model
{
    public function album(): BelongsTo
    {
        return $this->belongsTo(LastFmAlbum::class, 'last_fm_album_id');
    }

    public function artist(): BelongsTo
    {
        return $this->belongsTo(LastFmArtist::class, 'last_fm_artist_id');
    }

    public function playcounts(): HasMany
    {
        return $this->hasMany(LastFmTrackPlaycounts::class, 'last_fm_track_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(LastFmTrackReview::class, 'last_fm_track_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            LastFmTag::class,
            'last_fm_tag_last_fm_track',
            'last_fm_track_id',
            'last_fm_tag_id',
        );
    }

    #[Scope]
    protected function byArtistName(Builder $query, string $artistName): void
    {
        $query->whereHas('artist', function (Builder $artistQuery) use ($artistName): void {
            $artistQuery->where('name', $artistName);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'needs_review' => 'boolean',
        ];
    }
}
