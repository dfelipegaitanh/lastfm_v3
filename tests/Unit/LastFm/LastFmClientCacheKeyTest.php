<?php

declare(strict_types=1);

use App\Clients\LastFmClient;

it('generates deterministic cache keys independent of parameter order under lastfm prefix', function (): void {
    $first = LastFmClient::cacheKey('track.getinfo', [
        'track' => 'Creep',
        'artist' => 'Radiohead',
    ]);

    $second = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    $expectedHash = hash('sha256', json_encode([
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ], JSON_THROW_ON_ERROR));

    expect($first)->toBe($second)
        ->and($first)->toBe('lastfm:track.getinfo:'.$expectedHash)
        ->and(str_starts_with($first, LastFmClient::CACHE_PREFIX))->toBeTrue();
});

it('produces distinct cache keys across different methods and parameter values', function (): void {
    $trackKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    $albumKey = LastFmClient::cacheKey('album.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Creep',
    ]);

    $differentTrackKey = LastFmClient::cacheKey('track.getinfo', [
        'artist' => 'Radiohead',
        'track' => 'Karma Police',
    ]);

    expect($trackKey)->not->toBe($albumKey)
        ->and($trackKey)->not->toBe($differentTrackKey)
        ->and($albumKey)->not->toBe($differentTrackKey);
});
