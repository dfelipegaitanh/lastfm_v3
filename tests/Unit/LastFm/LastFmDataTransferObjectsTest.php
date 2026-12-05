<?php

declare(strict_types=1);

use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\EnrichedWeeklyTrackData;
use App\Data\LastFm\LastFmUserProfileData;
use App\Data\LastFm\TrackMetadataData;
use App\Data\LastFm\WeeklyTrackEntryData;
use Carbon\CarbonImmutable;
use Tests\Support\LastFmTestHelper;

it('hydrates LastFmUserProfileData from API payload and falls back to provided username when missing', function (): void {
    $fixture = LastFmTestHelper::fixture('user_getinfo');

    $profile = LastFmUserProfileData::fromApi($fixture['user'], 'fallbackuser');

    expect($profile->username)->toBe('testuser')
        ->and($profile->registeredAt)->toBe(1704067200);

    $withoutName = $fixture['user'];
    unset($withoutName['name']);

    $fallbackProfile = LastFmUserProfileData::fromApi($withoutName, 'fallbackuser');

    expect($fallbackProfile->username)->toBe('fallbackuser')
        ->and($fallbackProfile->registeredAt)->toBe(1704067200);
});

it('hydrates ChartWindowData, checks registration boundary with numeric comparison, and formats period label', function (): void {
    $fixture = LastFmTestHelper::fixture('user_getweeklychartlist');
    $window = ChartWindowData::fromApi($fixture['weeklychartlist']['chart'][1]);

    $expectedLabel = CarbonImmutable::createFromTimestamp(1704067200)->format('Y-m-d')
        .' - '
        .CarbonImmutable::createFromTimestamp(1704672000)->format('Y-m-d');

    expect($window->from)->toBe(1704067200)
        ->and($window->to)->toBe(1704672000)
        ->and($window->isOnOrAfter(1704672000))->toBeTrue()
        ->and($window->isOnOrAfter(1704067200))->toBeTrue()
        ->and($window->isOnOrAfter(1704672001))->toBeFalse()
        ->and($window->periodLabel())->toContain(CarbonImmutable::createFromTimestamp(1704067200)->format('Y-m-d'))
        ->and($window->periodLabel())->toContain(CarbonImmutable::createFromTimestamp(1704672000)->format('Y-m-d'));

    // Also verify a chart strictly before registration is rejected.
    $beforeRegistration = ChartWindowData::fromApi($fixture['weeklychartlist']['chart'][0]);

    expect($beforeRegistration->isOnOrAfter(1704067200))->toBeFalse()
        ->and($expectedLabel)->toBeString();
});

it('hydrates WeeklyTrackEntryData and generates deterministic lookup keys separated by null byte', function (): void {
    $fixture = LastFmTestHelper::fixture('user_getweeklytrackchart');
    $entry = WeeklyTrackEntryData::fromApi($fixture['weeklytrackchart']['track'][0]);

    expect($entry->artist)->toBe('Radiohead')
        ->and($entry->artistMbid)->toBe('a74b1b7f-71a5-4011-9441-d0b5e4122711')
        ->and($entry->track)->toBe('Creep')
        ->and($entry->trackMbid)->toBe('d11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6')
        ->and($entry->playcount)->toBe(14)
        ->and($entry->rank)->toBe(1)
        ->and($entry->lookupKey())->toBe("Radiohead\0Creep");
});

it('hydrates TrackMetadataData for full track, missing album, single-tag quirk, and empty album fallback', function (): void {
    $full = TrackMetadataData::fromApi(LastFmTestHelper::fixture('track_getinfo')['track']);

    expect($full->album)->toBe('Pablo Honey')
        ->and($full->albumMbid)->toBe('6f7d2f0e-4a7e-3c3e-8d9f-1a2b3c4d5e6f')
        ->and($full->tags)->toBe(['alternative rock', '90s']);

    $withoutAlbum = TrackMetadataData::fromApi(LastFmTestHelper::fixture('track_getinfo_without_album')['track']);

    expect($withoutAlbum->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($withoutAlbum->albumMbid)->toBeNull()
        ->and($withoutAlbum->tags)->toBe([]);

    // Last.fm XML->JSON quirk: single tag returned as associative object instead of list.
    $singleTag = TrackMetadataData::fromApi(LastFmTestHelper::fixture('track_getinfo_single_tag')['track']);

    expect($singleTag->album)->toBe('Post')
        ->and($singleTag->albumMbid)->toBeNull()
        ->and($singleTag->tags)->toBe(['electronic']);

    // Empty/whitespace album title falls back to Unknown Album; tags are deduplicated and blanks stripped.
    $emptyAlbumTitle = TrackMetadataData::fromApi(LastFmTestHelper::fixture('track_getinfo_empty_album_title')['track']);

    expect($emptyAlbumTitle->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($emptyAlbumTitle->albumMbid)->toBeNull()
        ->and($emptyAlbumTitle->tags)->toBe(['alternative rock', 'indie']);

    $unknown = TrackMetadataData::unknown();

    expect($unknown->album)->toBe('Unknown Album')
        ->and($unknown->albumMbid)->toBeNull()
        ->and($unknown->tags)->toBe([]);
});

it('builds EnrichedWeeklyTrackData table rows with exact schema', function (): void {
    $entry = WeeklyTrackEntryData::fromApi(LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'][0]);
    $metadata = TrackMetadataData::fromApi(LastFmTestHelper::fixture('track_getinfo')['track']);

    $enriched = new EnrichedWeeklyTrackData($entry, $metadata);

    expect($enriched->toTableRow())->toBe([
        'artist' => 'Radiohead',
        'album' => 'Pablo Honey',
        'track' => 'Creep',
        'playcount' => 14,
    ]);
});
