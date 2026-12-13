<?php

namespace App\Support;

use App\Events\CatalogUpdated;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class CatalogEvents
{
    private static bool $suppressed = false;

    public static function suppress(): void
    {
        self::$suppressed = true;
    }

    public static function resume(): void
    {
        self::$suppressed = false;
    }

    public static function isSuppressed(): bool
    {
        return self::$suppressed;
    }

    public static function invalidateCache(): void
    {
        $previousVersion = Cache::get('catalog:version');

        Cache::forget('api:v1:home:payload');
        if (is_string($previousVersion) && $previousVersion !== '') {
            Cache::forget('api:v1:home:payload:'.$previousVersion);
        }

        Cache::forever('catalog:version', now()->format('YmdHis').'-'.Str::lower(Str::random(8)));
    }

    public static function broadcast(string $message = 'Catalog updated'): void
    {
        if (! self::$suppressed) {
            self::invalidateCache();

            try {
                event(new CatalogUpdated($message));
            } catch (Throwable $e) {
                Log::warning('CatalogUpdated broadcast failed (cache was still invalidated): '.$e->getMessage());
            }
        }
    }

    public static function version(): string
    {
        return Cache::rememberForever(
            'catalog:version',
            fn (): string => now()->format('YmdHis').'-'.Str::lower(Str::random(8)),
        );
    }
}
