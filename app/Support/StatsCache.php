<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/** Cache statistik yang otomatis kedaluwarsa ketika data operasional berubah. */
final class StatsCache
{
    private const VERSION = 'stats:version';

    public static function remember(string $key, Closure $callback, int $ttl = 300): mixed
    {
        $version = Cache::get(self::VERSION, 0);

        return Cache::remember("stats:{$version}:".today()->toDateString().":{$key}", $ttl,
            // Disimpan sebagai array murni: cache tidak memulihkan objek (serializable_classes = false).
            fn () => json_decode(json_encode($callback(), JSON_THROW_ON_ERROR), true));
    }

    public static function flush(): void
    {
        Cache::add(self::VERSION, 0);
        Cache::increment(self::VERSION);
    }
}
