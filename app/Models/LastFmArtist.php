<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'mbid'])]
#[Hidden(['created_at', 'updated_at'])]
final class LastFmArtist extends Model
{
    public function albums(): HasMany
    {
        return $this->hasMany(LastFmAlbum::class, 'last_fm_artist_id');
    }

    public function tracks(): HasMany
    {
        return $this->hasMany(LastFmTrack::class, 'last_fm_artist_id');
    }
}
