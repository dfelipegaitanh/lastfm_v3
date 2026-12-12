<?php

declare(strict_types=1);

use App\Data\LastFm\ChartTrackEntryData;
use App\Data\LastFm\ChartWindowData;
use App\Data\LastFm\EnrichedChartTrackData;
use App\Data\LastFm\SyncRunSummaryData;
use App\Data\LastFm\SyncTelemetrySnapshotData;
use App\Data\LastFm\TrackMetadataData;
use App\Data\LastFm\UserChartWindowsData;
use App\Data\LastFm\UserProfileData;
use App\Enums\LastFm\ChartPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\Support\LastFmTestHelper;

it('hydrates UserProfileData from API payload, validates numeric registeredAt, and falls back to provided username when missing', function (): void {
    $fixture = LastFmTestHelper::fixture('user_getinfo');

    $profile = UserProfileData::fromApi($fixture['user'], 'fallbackuser');

    expect($profile->username)->toBe('testuser')
        ->and($profile->registeredAt)->toBe(1704067200);

    $withoutName = $fixture['user'];
    unset($withoutName['name']);

    $fallbackProfile = UserProfileData::fromApi($withoutName, 'fallbackuser');

    expect($fallbackProfile->username)->toBe('fallbackuser')
        ->and($fallbackProfile->registeredAt)->toBe(1704067200);

    $nonNumericDate = UserProfileData::fromApi([
        'name' => 'testuser',
        'registered' => [
            'unixtime' => 'invalid',
            '#text' => '2006-03-04',
        ],
    ], 'fallbackuser');

    expect($nonNumericDate->registeredAt)->toBe(0);

    $numericTextFallback = UserProfileData::fromApi([
        'name' => 'testuser',
        'registered' => [
            'unixtime' => 'invalid',
            '#text' => '1704067200',
        ],
    ], 'fallbackuser');

    expect($numericTextFallback->registeredAt)->toBe(1704067200);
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

it('hydrates ChartTrackEntryData, normalizes blank mbids to null, and generates deterministic lookup keys separated by null byte', function (): void {
    $fixture = LastFmTestHelper::fixture('user_getweeklytrackchart');
    $entry = ChartTrackEntryData::fromApi($fixture['weeklytrackchart']['track'][0]);

    expect($entry->artist)->toBe('Radiohead')
        ->and($entry->artistMbid)->toBe('a74b1b7f-71a5-4011-9441-d0b5e4122711')
        ->and($entry->track)->toBe('Creep')
        ->and($entry->trackMbid)->toBe('d11fcceb-dfc5-4d19-b45d-f4e8f6d3eaa6')
        ->and($entry->playcount)->toBe(14)
        ->and($entry->rank)->toBe(1)
        ->and($entry->lookupKey())->toBe("Radiohead\0Creep");

    $blankMbids = ChartTrackEntryData::fromApi([
        'artist' => ['#text' => 'Portishead', 'mbid' => '   '],
        'name' => 'Glory Box',
        'mbid' => '',
        'playcount' => '5',
        '@attr' => ['rank' => '2'],
    ]);

    expect($blankMbids->artistMbid)->toBeNull()
        ->and($blankMbids->trackMbid)->toBeNull();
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
        ->and($unknown->tags)->toBe([])
        ->and($unknown->needsReview)->toBeFalse();

    $unknownNeedsReview = TrackMetadataData::unknown(needsReview: true);

    expect($unknownNeedsReview->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($unknownNeedsReview->needsReview)->toBeTrue();

    $fromFallbackPayload = TrackMetadataData::fromApi([
        'name' => 'Missing Song',
        'artist' => ['name' => 'Radiohead'],
        '_needs_review' => true,
    ]);

    expect($fromFallbackPayload->album)->toBe(TrackMetadataData::UNKNOWN_ALBUM)
        ->and($fromFallbackPayload->needsReview)->toBeTrue()
        ->and($full->needsReview)->toBeFalse()
        ->and($withoutAlbum->needsReview)->toBeFalse();
});

it('composes EnrichedChartTrackData with entry and metadata without presentation helpers', function (): void {
    $entry = ChartTrackEntryData::fromApi(LastFmTestHelper::fixture('user_getweeklytrackchart')['weeklytrackchart']['track'][0]);
    $metadata = TrackMetadataData::fromApi(LastFmTestHelper::fixture('track_getinfo')['track']);

    $enriched = new EnrichedChartTrackData($entry, $metadata);

    expect($enriched->entry)->toBe($entry)
        ->and($enriched->metadata)->toBe($metadata)
        ->and(method_exists($enriched, 'toTableRow'))->toBeFalse();
});

it('exposes ChartPeriod values and defaults UserChartWindowsData and SyncRunSummaryData period to weekly while supporting monthly', function (): void {
    expect(ChartPeriod::Weekly->value)->toBe('weekly')
        ->and(ChartPeriod::Monthly->value)->toBe('monthly')
        ->and(ChartPeriod::Yearly->value)->toBe('yearly')
        ->and(ChartPeriod::cases())->toBe([ChartPeriod::Monthly, ChartPeriod::Weekly, ChartPeriod::Yearly]);

    $profile = new UserProfileData('testuser', 1704067200);
    $windows = new Collection([new ChartWindowData(1704067200, 1704672000)]);

    $defaultWindows = new UserChartWindowsData($profile, $windows);
    $monthlyWindows = new UserChartWindowsData($profile, $windows, ChartPeriod::Monthly);

    expect($defaultWindows->period)->toBe(ChartPeriod::Weekly)
        ->and($monthlyWindows->period)->toBe(ChartPeriod::Monthly);

    $telemetry = new SyncTelemetrySnapshotData(
        apiCalls: 2,
        cacheHits: 1,
        apiCallsByMethod: ['user.getinfo' => 1],
        dbQueries: 5,
        dbQueriesByType: ['select' => 5],
    );

    $defaultSummary = new SyncRunSummaryData(
        user: 'testuser',
        limit: 20,
        registeredAt: 1704067200,
        totalCharts: 1,
        syncedCount: 1,
        skippedCount: 0,
        emptyCount: 0,
        failedCount: 0,
        elapsedSeconds: 0.25,
        telemetry: $telemetry,
    );

    $monthlySummary = new SyncRunSummaryData(
        user: 'testuser',
        limit: 20,
        registeredAt: 1704067200,
        totalCharts: 1,
        syncedCount: 1,
        skippedCount: 0,
        emptyCount: 0,
        failedCount: 0,
        elapsedSeconds: 0.25,
        telemetry: $telemetry,
        period: ChartPeriod::Monthly,
    );

    expect($defaultSummary->period)->toBe(ChartPeriod::Weekly)
        ->and($monthlySummary->period)->toBe(ChartPeriod::Monthly);
});
