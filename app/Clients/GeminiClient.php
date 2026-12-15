<?php

declare(strict_types=1);

namespace App\Clients;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use App\Data\Gemini\TrackNormalizationSuggestionData;
use App\Data\LastFm\CatalogReviewCandidateData;
use App\Exceptions\GeminiApiException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use JsonException;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_rtrim;
use function sprintf;
use function str_contains;
use function str_replace;

final class GeminiClient
{
    private const string INTERACTIONS_ENDPOINT = 'interactions';

    private const array TRANSIENT_BACKOFF_SECONDS = [2, 5, 10];

    private const int TRANSIENT_MAX_RETRIES = 3;

    /** @var array<int, string> */
    private array $apiKeys;

    private string $baseUrl;

    /** @var array<int, array{endpoint: string, model: string, candidate_count: int, key_index: int}> */
    private array $callLog = [];

    private int $currentKeyIndex = 0;

    private string $model;

    private int $timeout;

    public function __construct()
    {
        $rawUrl = config('services.gemini.url', 'https://generativelanguage.googleapis.com/v1');
        $rawModel = config('services.gemini.model', 'gemini-4-hydrogen');
        $rawTimeout = config('services.gemini.timeout', 60);

        $this->baseUrl = is_string($rawUrl) && mb_trim($rawUrl) !== ''
            ? mb_rtrim(mb_trim($rawUrl), '/')
            : 'https://generativelanguage.googleapis.com/v1';

        $this->model = is_string($rawModel) && mb_trim($rawModel) !== ''
            ? mb_trim($rawModel)
            : 'gemini-4-hydrogen';

        $this->timeout = is_int($rawTimeout) && $rawTimeout > 0
            ? $rawTimeout
            : (int) $rawTimeout;

        if ($this->timeout <= 0) {
            $this->timeout = 60;
        }

        $primaryKey = config('services.gemini.api_key');
        $backupKeys = config('services.gemini.backup_api_keys', []);

        $rawKeys = [];

        if (is_string($primaryKey)) {
            $rawKeys[] = $primaryKey;
        }

        if (is_array($backupKeys)) {
            foreach ($backupKeys as $backupKey) {
                if (is_string($backupKey)) {
                    $rawKeys[] = $backupKey;
                }
            }
        }

        $this->apiKeys = array_values(array_unique(array_filter(
            array_map(mb_trim(...), $rawKeys),
            static fn (string $key): bool => $key !== '',
        )));
    }

    public function getCallCount(): int
    {
        return count($this->callLog);
    }

    /**
     * @return Collection<int, array{endpoint: string, model: string, candidate_count: int, key_index: int}>
     */
    public function getCallLog(): Collection
    {
        return Collection::make($this->callLog);
    }

    public function getCurrentKeyIndex(): int
    {
        return $this->currentKeyIndex;
    }

    /**
     * @param  array<int, CatalogReviewCandidateData>  $candidates
     * @param  ?Closure(string): void  $onRetry
     * @return Collection<int, TrackNormalizationSuggestionData>
     */
    public function normalizeTracksBatch(array $candidates, ?Closure $onRetry = null): Collection
    {
        if ($candidates === []) {
            return collect();
        }

        if ($this->apiKeys === []) {
            throw new GeminiApiException(
                message: 'Gemini API key is not configured.',
                endpoint: self::INTERACTIONS_ENDPOINT,
            );
        }

        $payload = $this->buildInteractionsPayload($candidates);
        $totalKeys = count($this->apiKeys);
        $keyAttempts = 0;
        $transientAttempts = 0;

        while (true) {
            $keyIndex = $this->currentKeyIndex;
            $apiKey = $this->apiKeys[$keyIndex];

            $this->callLog[] = [
                'endpoint' => self::INTERACTIONS_ENDPOINT,
                'model' => $this->model,
                'candidate_count' => count($candidates),
                'key_index' => $keyIndex,
            ];

            try {
                $response = Http::baseUrl($this->baseUrl)
                    ->withHeaders([
                        'x-goog-api-key' => $apiKey,
                    ])
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(10)
                    ->timeout($this->timeout)
                    ->post(self::INTERACTIONS_ENDPOINT, $payload);
            } catch (ConnectionException $connectionException) {
                $connectionApiException = new GeminiApiException(
                    message: $this->redactApiKeys(sprintf(
                        'Gemini connection error on %s: %s',
                        self::INTERACTIONS_ENDPOINT,
                        $connectionException->getMessage(),
                    )),
                    endpoint: self::INTERACTIONS_ENDPOINT,
                    previous: $connectionException,
                );

                if ($transientAttempts < self::TRANSIENT_MAX_RETRIES) {
                    $delay = self::TRANSIENT_BACKOFF_SECONDS[$transientAttempts] ?? 10;
                    $transientAttempts++;

                    if ($onRetry instanceof Closure) {
                        $onRetry(sprintf('conexión · reintento %d/%d en %ds', $transientAttempts, self::TRANSIENT_MAX_RETRIES, $delay));
                    }

                    Sleep::for($delay)->seconds();

                    continue;
                }

                throw $connectionApiException;
            }

            try {
                return $this->parseInteractionsResponse($response);
            } catch (GeminiApiException $exception) {
                if ($exception->isRetryableWithAnotherKey() && $keyAttempts < ($totalKeys - 1)) {
                    $keyAttempts++;
                    $this->currentKeyIndex = ($this->currentKeyIndex + 1) % $totalKeys;

                    if ($onRetry instanceof Closure) {
                        $onRetry(sprintf('rotando key #%d', $this->currentKeyIndex + 1));
                    }

                    continue;
                }

                if ($exception->isTransientServerError() && $transientAttempts < self::TRANSIENT_MAX_RETRIES) {
                    $delay = self::TRANSIENT_BACKOFF_SECONDS[$transientAttempts] ?? 10;
                    $transientAttempts++;

                    if ($onRetry instanceof Closure) {
                        $onRetry(sprintf('HTTP %d · reintento %d/%d en %ds', $exception->statusCode ?? 503, $transientAttempts, self::TRANSIENT_MAX_RETRIES, $delay));
                    }

                    Sleep::for($delay)->seconds();

                    continue;
                }

                throw $exception;
            }
        }
    }

    public function resetTelemetry(): void
    {
        $this->callLog = [];
    }

    /**
     * @param  array<int, CatalogReviewCandidateData>  $candidates
     * @return array<string, mixed>
     */
    private function buildInteractionsPayload(array $candidates): array
    {
        $inputItems = array_map(
            static fn (CatalogReviewCandidateData $candidate): array => [
                'track_id' => $candidate->trackId,
                'artist' => $candidate->artistName,
                'album' => $candidate->albumName,
                'track' => $candidate->trackName,
                'needs_review' => $candidate->needsReview,
            ],
            array_values($candidates),
        );

        return [
            'model' => $this->model,
            'system_instruction' => $this->systemInstruction(),
            'input' => json_encode($inputItems, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'store' => false,
            'response_format' => [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => $this->responseSchema(),
            ],
        ];
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function extractApiErrorCode(array $payload): ?string
    {
        $candidates = [
            data_get($payload, 'error.status'),
            data_get($payload, 'error.details.0.reason'),
            data_get($payload, 'errors.0.code'),
            data_get($payload, 'code'),
            data_get($payload, 'error.code'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && mb_trim($candidate) !== '') {
                return mb_trim($candidate);
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function extractApiErrorMessage(array $payload, string $fallback): string
    {
        $candidates = [
            data_get($payload, 'error.message'),
            data_get($payload, 'errors.0.message'),
            data_get($payload, 'message'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && mb_trim($candidate) !== '') {
                return $this->redactApiKeys(mb_trim($candidate));
            }
        }

        return $this->redactApiKeys($fallback);
    }

    /**
     * @param  array<mixed>  $payload
     */
    private function extractModelOutputText(array $payload): ?string
    {
        $steps = $payload['steps'] ?? null;

        if (! is_array($steps)) {
            return null;
        }

        $text = '';

        foreach ($steps as $step) {
            if (! is_array($step) || ($step['type'] ?? null) !== 'model_output') {
                continue;
            }

            $contents = $step['content'] ?? null;

            if (! is_array($contents)) {
                continue;
            }

            foreach ($contents as $content) {
                if (! is_array($content) || ($content['type'] ?? null) !== 'text') {
                    continue;
                }

                if (is_string($content['text'] ?? null)) {
                    $text .= $content['text'];
                }
            }
        }

        $trimmed = mb_trim($text);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return Collection<int, TrackNormalizationSuggestionData>
     */
    private function parseInteractionsResponse(Response $response): Collection
    {
        $payload = $response->json();

        if (! $response->successful()) {
            $apiErrorCode = is_array($payload) ? $this->extractApiErrorCode($payload) : null;
            $apiMessage = is_array($payload)
                ? $this->extractApiErrorMessage($payload, $response->body())
                : $this->redactApiKeys($response->body());

            throw new GeminiApiException(
                message: sprintf('Gemini HTTP %d error on %s: %s', $response->status(), self::INTERACTIONS_ENDPOINT, $apiMessage),
                endpoint: self::INTERACTIONS_ENDPOINT,
                statusCode: $response->status(),
                apiErrorCode: $apiErrorCode,
            );
        }

        if (! is_array($payload)) {
            throw new GeminiApiException(
                message: sprintf('Gemini returned an invalid JSON payload on %s.', self::INTERACTIONS_ENDPOINT),
                endpoint: self::INTERACTIONS_ENDPOINT,
                statusCode: $response->status(),
            );
        }

        if (array_key_exists('error', $payload)) {
            $apiErrorCode = $this->extractApiErrorCode($payload);
            $apiMessage = $this->extractApiErrorMessage($payload, 'Unknown Gemini API error');

            throw new GeminiApiException(
                message: sprintf('Gemini API error on %s: %s', self::INTERACTIONS_ENDPOINT, $apiMessage),
                endpoint: self::INTERACTIONS_ENDPOINT,
                statusCode: $response->status(),
                apiErrorCode: $apiErrorCode,
            );
        }

        $outputText = $this->extractModelOutputText($payload);

        if ($outputText === null) {
            if (isset($payload['errors']) && is_array($payload['errors']) && $payload['errors'] !== []) {
                $apiErrorCode = $this->extractApiErrorCode($payload);
                $apiMessage = $this->extractApiErrorMessage($payload, 'Interaction failed with errors');

                throw new GeminiApiException(
                    message: sprintf('Gemini interaction error on %s: %s', self::INTERACTIONS_ENDPOINT, $apiMessage),
                    endpoint: self::INTERACTIONS_ENDPOINT,
                    statusCode: $response->status(),
                    apiErrorCode: $apiErrorCode,
                );
            }

            throw new GeminiApiException(
                message: sprintf('Gemini response on %s did not contain model_output text.', self::INTERACTIONS_ENDPOINT),
                endpoint: self::INTERACTIONS_ENDPOINT,
                statusCode: $response->status(),
            );
        }

        try {
            $decoded = json_decode($outputText, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new GeminiApiException(
                message: sprintf('Gemini model_output on %s was not valid JSON: %s', self::INTERACTIONS_ENDPOINT, $jsonException->getMessage()),
                endpoint: self::INTERACTIONS_ENDPOINT,
                statusCode: $response->status(),
                previous: $jsonException,
            );
        }

        if (! is_array($decoded) || ! isset($decoded['suggestions']) || ! is_array($decoded['suggestions'])) {
            throw new GeminiApiException(
                message: sprintf('Gemini model_output JSON on %s is missing the suggestions array.', self::INTERACTIONS_ENDPOINT),
                endpoint: self::INTERACTIONS_ENDPOINT,
                statusCode: $response->status(),
            );
        }

        return Collection::make($decoded['suggestions'])
            ->filter(static fn (mixed $item): bool => is_array($item))
            ->map(static fn (array $item): TrackNormalizationSuggestionData => TrackNormalizationSuggestionData::fromArray($item))
            ->values();
    }

    private function redactApiKeys(string $message): string
    {
        $sanitized = $message;

        foreach ($this->apiKeys as $apiKey) {
            if ($apiKey !== '' && str_contains($sanitized, $apiKey)) {
                $sanitized = str_replace($apiKey, '[REDACTED]', $sanitized);
            }
        }

        return $sanitized;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'suggestions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'track_id' => ['type' => 'integer'],
                            'action' => [
                                'type' => 'string',
                                'enum' => ['keep', 'fix', 'uncertain'],
                            ],
                            'suggested_artist' => ['type' => ['string', 'null']],
                            'suggested_album' => ['type' => ['string', 'null']],
                            'suggested_track' => ['type' => ['string', 'null']],
                            'reason' => ['type' => 'string'],
                            'confidence' => ['type' => 'number'],
                        ],
                        'required' => [
                            'track_id',
                            'action',
                            'suggested_artist',
                            'suggested_album',
                            'suggested_track',
                            'reason',
                            'confidence',
                        ],
                    ],
                ],
            ],
            'required' => ['suggestions'],
        ];
    }

    private function systemInstruction(): string
    {
        return <<<'PROMPT'
Eres un curador experto de catálogos musicales (Last.fm / Deezer / MusicBrainz). Recibirás un arreglo JSON de tracks candidatos con `track_id`, `artist`, `album`, `track` y `needs_review`. Debes devolver una sugerencia por cada `track_id` dentro de `suggestions`.

## Acciones permitidas (`action`)
- `keep`: los metadatos son legítimos y no necesitan cambios (`suggested_artist`, `suggested_album` y `suggested_track` deben ser `null`).
- `fix`: hay ruido de edición/remasterización, caracteres faltantes o inconsistencias claras que deben normalizarse.
- `uncertain`: detectas un posible problema (por ejemplo, `Unknown Album` o sufijo dudoso) pero no tienes certeza total del reemplazo.

## Reglas estrictas para TRACKS (`fix`)
- Elimina etiquetas de edición/catálogo innecesarias: `(Album Version)`, `(Remastered)`, `[Remaster XXXX]`, `(XXXX Digital Remaster)`, `(Bonus Track)`, `[Bonus Track]`, `[Explicit]`, `[Clean]`, `(LP Version)`, `(Single)`, así como dobles paréntesis redundantes.
- Restaura `&` o `+` perdidos por doble espacio o parseo sucio (ej. `Me  Madonna` -> `Me & Madonna`, `James Brown  The Famous Flames` -> `James Brown & The Famous Flames`).

## Reglas estrictas para ÁLBUMES (`fix`)
- Elimina sufijos de edición/formato: `(Deluxe Edition)`, `(Deluxe Version)`, `(Deluxe)`, `(Expanded Edition)`, `(Tour Edition)`, `(Bonus Track Version)`, `(Standard Version)`, `(re-issue)`, `(disc 1)`, `[Explicit]`, `[Clean]`, `[Clean] [Clean]`, `[Remastered]`, `(2011 Remastered Version)`, `- Single`, `- EP`.
- Si `album` es `Unknown Album` (o `null`), reemplázalo ÚNICAMENTE si conoces el álbum de estudio oficial con alta certeza; de lo contrario, deja `suggested_album` en `null`.

## Reglas estrictas para ARTISTAS (`fix`)
- Corrige alias/inconsistencias obvias o `&` faltantes (`Robi Draco Rosa` -> `Draco Rosa`, `James Brown  The Famous Flames` -> `James Brown & The Famous Flames`).

## Qué debes MANTENER intacto (`keep`)
- Títulos reales con paréntesis o corchetes que son parte del nombre oficial, títulos K-pop, bilingües o estilizados: `춤 (CHOOM)`, `I Am the Best (내가 제일 잘 나가)`, `[VirtuouS]`, `[RESCENE X ???]`, `The Beatles (The White Album)`.
- Versiones musicales legítimas distintas que cambian la grabación: `Remix`, `Live`, `En Vivo`, `MTV Unplugged`, `Acoustic`, `Acústica`, `Demo`, `Cover`, `Solo`, `Radio Edit`, `feat.`.

## Formato de campos sugeridos
- Cuando un campo no requiera cambio o no se conozca con certeza, devuelve `null` para ese campo (`suggested_artist`, `suggested_album`, `suggested_track`).
- `reason`: explicación breve y precisa en español.
- `confidence`: número entre `0.0` y `1.0`.

## Ejemplos Few-Shot
1. Input: `Robi Draco Rosa | Unknown Album | Tu Tren Se Va (Album Version)`
   Output: `action: "fix"`, `suggested_artist: "Draco Rosa"`, `suggested_album: null`, `suggested_track: "Tu Tren Se Va"`, `confidence: 0.96`
2. Input: `Black Strobe | Unknown Album | Me  Madonna (The Twelves Remix)`
   Output: `action: "fix"`, `suggested_artist: "Black Strobe"`, `suggested_album: null`, `suggested_track: "Me & Madonna (The Twelves Remix)"`, `confidence: 0.95`
3. Input: `Pink Floyd | Animals (2011 Remastered Version) | Pigs (Three Different Ones)`
   Output: `action: "fix"`, `suggested_artist: "Pink Floyd"`, `suggested_album: "Animals"`, `suggested_track: "Pigs (Three Different Ones)"`, `confidence: 0.99`
4. Input: `i-dle | HEAT [Clean] [Clean] | Eyes Roll`
   Output: `action: "fix"`, `suggested_artist: "i-dle"`, `suggested_album: "HEAT"`, `suggested_track: "Eyes Roll"`, `confidence: 0.99`
5. Input: `ABBA | Gold: Greatest Hits | Gimme! Gimme! Gimme! (A Man After Midnight)`
   Output: `action: "keep"`, `suggested_artist: null`, `suggested_album: null`, `suggested_track: null`, `confidence: 0.99`
6. Input: `BABYMONSTER | 춤 (CHOOM) | CHOOM`
   Output: `action: "keep"`, `suggested_artist: null`, `suggested_album: null`, `suggested_track: null`, `confidence: 0.99`
7. Input: `IVE | REVIVE+ | Odd (GAEUL Solo)`
   Output: `action: "keep"`, `suggested_artist: null`, `suggested_album: null`, `suggested_track: null`, `confidence: 0.99`
PROMPT;
    }
}
