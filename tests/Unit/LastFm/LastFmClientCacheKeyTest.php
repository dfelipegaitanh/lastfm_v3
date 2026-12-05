<?php

declare(strict_types=1);

use App\Clients\LastFmClient;

it('generates deterministic v2 cache keys independent of parameter order and isolated from legacy lfm prefix', function (): void {
    $first = LastFmClient::v2CacheKey('track.getinfo', [
        'track' => 'Creep',
        'artist' => 'Radiohead',
    ]);

    $second = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    $expectedHash = hash('sha256', json_encode([
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ], JSON_THROW_ON_ERROR));

    expect($first)->toBe($second)
        ->and($first)->toBe('lastfm:v2:track.getinfo:'.$expectedHash)
        ->and(str_starts_with($first, LastFmClient::V2_CACHE_PREFIX))->toBeTrue()
        ->and(str_starts_with($first, 'lfm.'))->toBeFalse();
});

it('produces distinct v2 cache keys across different methods and parameter values', function (): void {
    $trackKey = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    $albumKey = LastFmClient::v2CacheKey('album.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    $differentTrackKey = LastFmClient::v2CacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Karma Police',
    ]);

    expect($trackKey)->not->toBe($albumKey)
        ->and($trackKey)->not->toBe($differentTrackKey)
        ->and($albumKey)->not->toBe($differentTrackKey);
});
