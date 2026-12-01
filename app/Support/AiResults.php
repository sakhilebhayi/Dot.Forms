<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Hand-off of a queued AI result back to the page that asked (EA-6, P-06). The page holds
 * only an unguessable token; the result sits in the cache for ten minutes, tied to the
 * asking user, and is read only by that user.
 */
final class AiResults
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Whether a provider key is set: only then is AI work slow enough to queue. */
    public static function shouldQueue(): bool
    {
        return (string) config('services.openai.key') !== '';
    }

    public static function open(int $userId): string
    {
        $token = (string) Str::uuid();
        Cache::put(self::key($token), ['user' => $userId, 'status' => self::PENDING, 'result' => null], 600);

        return $token;
    }

    /** @param  array<string, mixed>  $result */
    public static function finish(string $token, array $result): void
    {
        $entry = Cache::get(self::key($token));

        if (is_array($entry)) {
            Cache::put(self::key($token), ['status' => self::DONE, 'result' => $result] + $entry, 600);
        }
    }

    public static function fail(string $token): void
    {
        $entry = Cache::get(self::key($token));

        if (is_array($entry)) {
            Cache::put(self::key($token), ['status' => self::FAILED] + $entry, 600);
        }
    }

    /** @return array{status: string, result: ?array<string, mixed>}|null null when unknown, expired or someone else's */
    public static function read(string $token, int $userId): ?array
    {
        $entry = Cache::get(self::key($token));

        if (! is_array($entry) || (int) ($entry['user'] ?? 0) !== $userId) {
            return null;
        }

        return ['status' => (string) $entry['status'], 'result' => $entry['result'] ?? null];
    }

    private static function key(string $token): string
    {
        return 'ai-result:'.$token;
    }
}
