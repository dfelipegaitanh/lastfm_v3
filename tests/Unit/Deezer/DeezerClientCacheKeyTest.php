<?php

declare(strict_types=1);

use App\Clients\DeezerClient;

it('generates deterministic cache keys normalizing endpoint slashes and ignoring parameter order', function (): void {
    $first = DeezerClient::cacheKey('/search/track/', [
        'limit' => 25,
        'q' => 'artist:"Radiohead" track:"Creep"',
    ]);

    $second = DeezerClient::cacheKey('search/track', [
        'q' => 'artist:"Radiohead" track:"Creep"',
        'limit' => 25,
    ]);

    $expectedHash = hash('sha256', json_encode([
        'limit' => 25,
        'q' => 'artist:"Radiohead" track:"Creep"',
    ], JSON_THROW_ON_ERROR));

    expect($first)->toBe($second)
        ->and($first)->toBe('deezer:search/track:'.$expectedHash)
        ->and(str_starts_with($first, DeezerClient::CACHE_PREFIX))->toBeTrue();
});

it('strips sensitive secrets before computing cache keys', function (): void {
    $withSecrets = DeezerClient::cacheKey('user/me/playlists', [
        'limit' => 25,
        'access_token' => 'secret-token',
        'secret' => 'app-secret',
        'code' => 'oauth-code',
    ]);

    $withoutSecrets = DeezerClient::cacheKey('user/me/playlists', [
        'limit' => 25,
    ]);

    expect($withSecrets)->toBe($withoutSecrets);
});

it('produces distinct cache keys across different endpoints and parameter values', function (): void {
    $trackKey = DeezerClient::cacheKey('search/track', ['q' => 'Creep']);
    $albumKey = DeezerClient::cacheKey('search/album', ['q' => 'Creep']);
    $otherQueryKey = DeezerClient::cacheKey('search/track', ['q' => 'Karma Police']);

    expect($trackKey)->not->toBe($albumKey)
        ->and($trackKey)->not->toBe($otherQueryKey)
        ->and($albumKey)->not->toBe($otherQueryKey);
});

it('builds sanitized Deezer search queries stripping internal double quotes and blank parts', function (): void {
    expect(DeezerClient::buildSearchQuery('  "Radiohead"  ', 'Creep "Live"', null))
        ->toBe('artist:"Radiohead" track:"Creep Live"')
        ->and(DeezerClient::buildSearchQuery('Daft Punk', 'One More Time', 'Discovery'))
        ->toBe('artist:"Daft Punk" track:"One More Time" album:"Discovery"')
        ->and(DeezerClient::buildSearchQuery(null, '   ', '""'))
        ->toBe('');
});
