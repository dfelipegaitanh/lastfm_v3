<?php

declare(strict_types=1);

use App\Data\Deezer\DeezerAlbumData;
use App\Data\Deezer\DeezerArtistData;
use App\Data\Deezer\DeezerOAuthTokenData;
use App\Data\Deezer\DeezerPaginatedResultData;
use App\Data\Deezer\DeezerPlaylistData;
use App\Data\Deezer\DeezerTrackData;
use App\Enums\Deezer\DeezerSearchOrder;
use App\Exceptions\DeezerApiException;
use Tests\Support\DeezerTestHelper;

it('hydrates DeezerArtistData from API payload', function (): void {
    $artist = DeezerArtistData::fromApi(DeezerTestHelper::fixture('artist'));

    expect($artist->id)->toBe(27)
        ->and($artist->name)->toBe('Daft Punk')
        ->and($artist->link)->toBe('https://www.deezer.com/artist/27')
        ->and($artist->nbAlbum)->toBe(32)
        ->and($artist->nbFan)->toBe(4512340)
        ->and($artist->radio)->toBeTrue()
        ->and($artist->pictureMedium)->not->toBeNull()
        ->and($artist->pictureBig)->not->toBeNull();
});

it('hydrates DeezerAlbumData including nested artist and tracks list', function (): void {
    $album = DeezerAlbumData::fromApi(DeezerTestHelper::fixture('album'));

    expect($album->id)->toBe(302127)
        ->and($album->title)->toBe('Discovery')
        ->and($album->upc)->toBe('724384960650')
        ->and($album->genreId)->toBe(113)
        ->and($album->nbTracks)->toBe(14)
        ->and($album->duration)->toBe(3660)
        ->and($album->fans)->toBe(254100)
        ->and($album->releaseDate)->toBe('2001-03-07')
        ->and($album->recordType)->toBe('album')
        ->and($album->explicitLyrics)->toBeFalse()
        ->and($album->artist)->toBeInstanceOf(DeezerArtistData::class)
        ->and($album->artist?->name)->toBe('Daft Punk')
        ->and($album->tracks)->toHaveCount(2)
        ->and($album->tracks[0])->toBeInstanceOf(DeezerTrackData::class)
        ->and($album->tracks[0]->title)->toBe('One More Time');
});

it('hydrates DeezerTrackData including nested artist and album', function (): void {
    $track = DeezerTrackData::fromApi(DeezerTestHelper::fixture('track'));

    expect($track->id)->toBe(3135556)
        ->and($track->title)->toBe('Harder, Better, Faster, Stronger')
        ->and($track->duration)->toBe(224)
        ->and($track->rank)->toBe(943120)
        ->and($track->explicitLyrics)->toBeFalse()
        ->and($track->isrc)->toBe('GBDUW0000059')
        ->and($track->trackPosition)->toBe(4)
        ->and($track->diskNumber)->toBe(1)
        ->and($track->releaseDate)->toBe('2001-03-07')
        ->and($track->artist)->toBeInstanceOf(DeezerArtistData::class)
        ->and($track->artist?->id)->toBe(27)
        ->and($track->album)->toBeInstanceOf(DeezerAlbumData::class)
        ->and($track->album?->title)->toBe('Discovery');
});

it('hydrates DeezerPlaylistData supporting both creator and user keys and nested tracks', function (): void {
    $playlist = DeezerPlaylistData::fromApi(DeezerTestHelper::fixture('playlist'));
    $searchResult = DeezerPlaylistData::fromApi(DeezerTestHelper::fixture('search_playlists')['data'][0]);

    expect($playlist->id)->toBe(908622995)
        ->and($playlist->title)->toBe('Weekly Last.fm Favorites')
        ->and($playlist->description)->toBe('Synced from weekly charts')
        ->and($playlist->public)->toBeTrue()
        ->and($playlist->collaborative)->toBeFalse()
        ->and($playlist->nbTracks)->toBe(2)
        ->and($playlist->creatorId)->toBe(778899)
        ->and($playlist->creatorName)->toBe('Felipe')
        ->and($playlist->tracks)->toHaveCount(2)
        ->and($playlist->tracks[1]->title)->toBe('One More Time')
        ->and($searchResult->creatorId)->toBe(51234)
        ->and($searchResult->creatorName)->toBe('Editorial Rock')
        ->and($searchResult->tracks)->toBe([]);
});

it('hydrates DeezerPaginatedResultData and evaluates pagination cursors', function (): void {
    $withNext = DeezerPaginatedResultData::fromApi(
        DeezerTestHelper::fixture('album_tracks'),
        DeezerTrackData::fromApi(...),
    );
    $withPrevOnly = DeezerPaginatedResultData::fromApi(
        DeezerTestHelper::fixture('artist_albums'),
        DeezerAlbumData::fromApi(...),
    );

    expect($withNext->items)->toHaveCount(2)
        ->and($withNext->total)->toBe(14)
        ->and($withNext->nextUrl)->toBe('https://api.deezer.com/album/302127/tracks?index=2')
        ->and($withNext->prevUrl)->toBeNull()
        ->and($withNext->hasMore())->toBeTrue()
        ->and($withPrevOnly->items)->toHaveCount(2)
        ->and($withPrevOnly->prevUrl)->toBe('https://api.deezer.com/artist/27/albums?index=0')
        ->and($withPrevOnly->hasMore())->toBeFalse();
});

it('hydrates DeezerOAuthTokenData and detects permanent vs expiring tokens', function (): void {
    $permanent = DeezerOAuthTokenData::fromApi(DeezerTestHelper::fixture('oauth_token'));
    $temporary = DeezerOAuthTokenData::fromApi([
        'access_token' => 'temp-token',
        'expires' => 3600,
    ]);

    expect($permanent->accessToken)->toBe('fr1234567890abcdef1234567890abcdef')
        ->and($permanent->expires)->toBe(0)
        ->and($permanent->isPermanent())->toBeTrue()
        ->and($temporary->expires)->toBe(3600)
        ->and($temporary->isPermanent())->toBeFalse();
});

it('detects quota, not found, and auth errors on DeezerApiException and exposes all search order enum values', function (): void {
    $quotaByCode = new DeezerApiException('Quota', 'search/track', apiErrorCode: 4);
    $quotaByStatus = new DeezerApiException('Too Many Requests', 'search/track', httpStatus: 429);
    $notFoundByCode = new DeezerApiException('No data', 'track/999', apiErrorCode: 800);
    $notFoundByStatus = new DeezerApiException('Not found', 'track/999', httpStatus: 404);
    $authByCode200 = new DeezerApiException('Permissions', 'playlist/1', apiErrorCode: 200);
    $authByCode300 = new DeezerApiException('Invalid token', 'playlist/1', apiErrorCode: 300);
    $authByStatus = new DeezerApiException('Forbidden', 'playlist/1', httpStatus: 403);

    expect($quotaByCode->isQuotaExceeded())->toBeTrue()
        ->and($quotaByCode->isNotFound())->toBeFalse()
        ->and($quotaByStatus->isQuotaExceeded())->toBeTrue()
        ->and($notFoundByCode->isNotFound())->toBeTrue()
        ->and($notFoundByStatus->isNotFound())->toBeTrue()
        ->and($authByCode200->isAuthError())->toBeTrue()
        ->and($authByCode300->isAuthError())->toBeTrue()
        ->and($authByStatus->isAuthError())->toBeTrue()
        ->and(DeezerSearchOrder::cases())->toHaveCount(11)
        ->and(DeezerSearchOrder::RANKING->value)->toBe('RANKING')
        ->and(DeezerSearchOrder::DURATION_DESC->value)->toBe('DURATION_DESC');
});
