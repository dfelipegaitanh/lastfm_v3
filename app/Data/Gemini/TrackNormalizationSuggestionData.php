<?php

declare(strict_types=1);

namespace App\Data\Gemini;

use function is_numeric;
use function is_string;

final readonly class TrackNormalizationSuggestionData
{
    public function __construct(
        public int $trackId,
        public string $action,
        public ?string $suggestedArtist,
        public ?string $suggestedAlbum,
        public ?string $suggestedTrack,
        public string $reason,
        public float $confidence,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawTrackId = $data['track_id'] ?? $data['trackId'] ?? 0;
        $rawAction = $data['action'] ?? 'uncertain';
        $rawReason = $data['reason'] ?? '';
        $rawConfidence = $data['confidence'] ?? 0.0;

        $action = is_string($rawAction) && mb_trim($rawAction) !== ''
            ? mb_strtolower(mb_trim($rawAction))
            : 'uncertain';

        return new self(
            trackId: is_numeric($rawTrackId) ? (int) $rawTrackId : 0,
            action: $action,
            suggestedArtist: self::nullableString($data['suggested_artist'] ?? $data['suggestedArtist'] ?? null),
            suggestedAlbum: self::nullableString($data['suggested_album'] ?? $data['suggestedAlbum'] ?? null),
            suggestedTrack: self::nullableString($data['suggested_track'] ?? $data['suggestedTrack'] ?? null),
            reason: is_string($rawReason) ? mb_trim($rawReason) : '',
            confidence: is_numeric($rawConfidence) ? (float) $rawConfidence : 0.0,
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = mb_trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
