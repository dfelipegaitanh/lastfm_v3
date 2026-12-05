<?php

declare(strict_types=1);

namespace Tests\Support;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_QUERY;

use App\Actions\LastFm\PersistWeeklyChartAction;
use App\Clients\LastFmClient;
use App\Facades\LastFm;
use Illuminate\Http\Client\Request;
use ReflectionClass;
use RuntimeException;

use function file_get_contents;
use function json_decode;
use function parse_str;
use function parse_url;

final class LastFmTestHelper
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function configure(array $overrides = []): void
    {
        $defaults = [
            'key' => 'test-api-key',
            'user' => 'testuser',
            'url' => 'http://ws.audioscrobbler.com/2.0/',
            'top_songs' => 20,
            'show_logs' => false,
        ];

        foreach (array_merge($defaults, $overrides) as $key => $value) {
            config()->set('services.lastfm.'.$key, $value);
        }

        app()->forgetInstance(LastFmClient::class);
        LastFm::clearResolvedInstance(LastFmClient::class);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fixture(string $name): array
    {
        $path = __DIR__.'/../Fixtures/LastFm/'.$name.'.json';
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Unable to read Last.fm fixture: '.$path);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @return array<int|string, array<mixed>|string>
     */
    public static function queryParams(Request $request): array
    {
        $query = parse_url($request->url(), PHP_URL_QUERY);
        $params = [];

        if (is_string($query)) {
            parse_str($query, $params);
        }

        return $params;
    }

    public static function resetPersistState(): void
    {
        $reflection = new ReflectionClass(PersistWeeklyChartAction::class);

        foreach (['albumIdMap', 'artistIdMap', 'tagIdMap', 'trackIdMap', 'trackTagsSyncedMap'] as $property) {
            $reflection->setStaticPropertyValue($property, []);
        }
    }

    public static function resetStaticState(): void
    {
        LastFmClient::resetCallLog();
        self::resetPersistState();
        app()->forgetInstance(LastFmClient::class);
        LastFm::clearResolvedInstance(LastFmClient::class);
    }
}
