<?php

namespace App\Feeds;

use Carbon\CarbonImmutable;
use RuntimeException;

final class FeedData
{
    public static function date(mixed $value): ?string
    {
        $key = self::timeKey($value);

        // SQL dates display microseconds; freshness comparisons use the full key.
        return $key === null ? null : substr($key, 0, 26);
    }

    public static function timeKey(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2}(?:\.(\d{1,9}))?(?:Z|[+-]\d{2}:\d{2})?)?$/D', $value, $parts)) {
            throw new RuntimeException('Invalid source timestamp.');
        }
        $date = CarbonImmutable::parse($value, 'UTC');
        if ($date->format('Y-m-d') !== substr($value, 0, 10)) {
            throw new RuntimeException('Invalid source date.');
        }
        if (strlen($value) >= 19 && $date->format('Y-m-d H:i:s') !== str_replace('T', ' ', substr($value, 0, 19))) {
            throw new RuntimeException('Invalid source time.');
        }

        return $date->utc()->format('Y-m-d H:i:s').'.'.str_pad($parts[1] ?? '', 9, '0');
    }

    public static function cves(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                preg_match_all('/\bCVE-\d{4}-\d{4,}\b/i', $value, $matches);
                $ids = array_merge($ids, array_map('strtoupper', $matches[0]));
            }
        }

        return array_values(array_unique($ids));
    }

    public static function writeJson(string $path, array $data): void
    {
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create feed cache directory.');
        }
        $temp = tempnam(dirname($path), '.feed-');
        try {
            if ($temp === false || file_put_contents($temp, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
                throw new RuntimeException('Cannot save feed cache.');
            }
            DurableFeedCache::publish($temp, $path);
            if (!rename($temp, $path)) {
                throw new RuntimeException('Cannot save feed cache.');
            }
        } finally {
            if (is_string($temp) && is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
