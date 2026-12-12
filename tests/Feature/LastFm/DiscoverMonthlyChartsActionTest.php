<?php

declare(strict_types=1);

use App\Actions\LastFm\DiscoverMonthlyChartsAction;
use App\Clients\LastFmClient;
use App\Data\LastFm\ChartWindowData;
use App\Enums\LastFm\ChartPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\LastFmTestHelper;

beforeEach(function (): void {
    Http::preventStrayRequests();
    LastFmTestHelper::resetStaticState();
    LastFmTestHelper::configure();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('discovers completed monthly UTC windows across year rollover, 29/30/31-day months, and mid-month registration while omitting the current month', function (): void {
    $registeredAt = CarbonImmutable::create(2023, 11, 15, 14, 35, 20, 'UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::create(2024, 5, 10, 8, 0, 0, 'UTC'));

    $fixture = LastFmTestHelper::fixture('user_getinfo');
    $fixture['user']['registered']['unixtime'] = (string) $registeredAt->timestamp;

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => function (Request $request) use ($fixture) {
            return match ($request['method']) {
                'user.getinfo' => Http::response($fixture),
                default => Http::response([], 404),
            };
        },
    ]);

    $result = (new DiscoverMonthlyChartsAction(new LastFmClient))->execute('testuser');

    expect($result->period)->toBe(ChartPeriod::Monthly)
        ->and($result->profile->username)->toBe('testuser')
        ->and($result->profile->registeredAt)->toBe($registeredAt->timestamp)
        ->and($result->windows)->toHaveCount(6);

    $formattedWindows = $result->windows->map(
        static fn (ChartWindowData $window): array => [
            'from' => CarbonImmutable::createFromTimestampUTC($window->from)->format('Y-m-d H:i:s'),
            'to' => CarbonImmutable::createFromTimestampUTC($window->to)->format('Y-m-d H:i:s'),
        ],
    )->all();

    expect($formattedWindows)->toBe([
        ['from' => '2023-11-01 00:00:00', 'to' => '2023-11-30 23:59:59'],
        ['from' => '2023-12-01 00:00:00', 'to' => '2023-12-31 23:59:59'],
        ['from' => '2024-01-01 00:00:00', 'to' => '2024-01-31 23:59:59'],
        ['from' => '2024-02-01 00:00:00', 'to' => '2024-02-29 23:59:59'],
        ['from' => '2024-03-01 00:00:00', 'to' => '2024-03-31 23:59:59'],
        ['from' => '2024-04-01 00:00:00', 'to' => '2024-04-30 23:59:59'],
    ]);
});

it('handles non-leap 28-day February windows accurately in UTC', function (): void {
    $registeredAt = CarbonImmutable::create(2023, 2, 10, 12, 0, 0, 'UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::create(2023, 3, 1, 0, 0, 0, 'UTC'));

    $fixture = LastFmTestHelper::fixture('user_getinfo');
    $fixture['user']['registered']['unixtime'] = (string) $registeredAt->timestamp;

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response($fixture),
    ]);

    $result = (new DiscoverMonthlyChartsAction(new LastFmClient))->execute('testuser');

    expect($result->period)->toBe(ChartPeriod::Monthly)
        ->and($result->windows)->toHaveCount(1)
        ->and(CarbonImmutable::createFromTimestampUTC($result->windows[0]->from)->format('Y-m-d H:i:s'))
        ->toBe('2023-02-01 00:00:00')
        ->and(CarbonImmutable::createFromTimestampUTC($result->windows[0]->to)->format('Y-m-d H:i:s'))
        ->toBe('2023-02-28 23:59:59');
});

it('returns empty windows when the user registered during the current incomplete month', function (): void {
    $registeredAt = CarbonImmutable::create(2024, 5, 1, 0, 0, 0, 'UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::create(2024, 5, 20, 10, 0, 0, 'UTC'));

    $fixture = LastFmTestHelper::fixture('user_getinfo');
    $fixture['user']['registered']['unixtime'] = (string) $registeredAt->timestamp;

    Http::fake([
        'ws.audioscrobbler.com/2.0/*' => Http::response($fixture),
    ]);

    $result = (new DiscoverMonthlyChartsAction(new LastFmClient))->execute('testuser');

    expect($result->period)->toBe(ChartPeriod::Monthly)
        ->and($result->windows)->toBeEmpty();
});
