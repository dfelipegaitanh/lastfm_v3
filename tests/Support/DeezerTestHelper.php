<?php

declare(strict_types=1);

namespace Tests\Support;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_QUERY;

use App\Clients\DeezerClient;
use Illuminate\Http\Client\Request;
use RuntimeException;

use function file_get_contents;
use function is_string;
use function json_decode;
use function parse_str;
use function parse_url;

final class DeezerTestHelper
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function configure(array $overrides = []): void
    {
        $defaults = [
            'url' => 'https://api.deezer.com',
            'oauth_url' => 'https://connect.deezer.com/oauth',
            'app_id' => '123456',
            'app_secret' => 'test-app-secret',
            'redirect_uri' => 'https://lastfm-v3.test/deezer/callback',
            'access_token' => 'test-access-token',
            'user_id' => 'me',
            'cache_ttl' => 86400,
        ];

        foreach (array_merge($defaults, $overrides) as $key => $value) {
            config()->set('services.deezer.'.$key, $value);
        }

        app()->forgetInstance(DeezerClient::class);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fixture(string $name): array
    {
        $path = __DIR__.'/../Fixtures/Deezer/'.$name.'.json';
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException('Unable to read Deezer fixture: '.$path);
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

    public static function resetStaticState(): void
    {
        app()->forgetInstance(DeezerClient::class);
    }
}
