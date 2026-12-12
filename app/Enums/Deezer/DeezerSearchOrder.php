<?php

declare(strict_types=1);

namespace App\Enums\Deezer;

enum DeezerSearchOrder: string
{
    case ALBUM_ASC = 'ALBUM_ASC';
    case ALBUM_DESC = 'ALBUM_DESC';
    case ARTIST_ASC = 'ARTIST_ASC';
    case ARTIST_DESC = 'ARTIST_DESC';
    case DURATION_ASC = 'DURATION_ASC';
    case DURATION_DESC = 'DURATION_DESC';
    case RANKING = 'RANKING';
    case RATING_ASC = 'RATING_ASC';
    case RATING_DESC = 'RATING_DESC';
    case TRACK_ASC = 'TRACK_ASC';
    case TRACK_DESC = 'TRACK_DESC';
}
