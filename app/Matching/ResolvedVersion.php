<?php

declare(strict_types=1);

namespace App\Matching;

/** Validation for lockfile-resolved Composer/npm versions sent to OSV. */
final class ResolvedVersion
{
    public static function valid(mixed $version): bool
    {
        return is_string($version)
            && preg_match('/^v?\d+(?:[._-]\d+)*(?:-?[a-zA-Z][0-9a-zA-Z.-]*)?(?:\+[0-9a-zA-Z.-]+)?$/D', $version)
            && !preg_match('/^(?:(?=.*[a-f])[0-9a-f]{7,40}|[0-9a-f]{40,64})$/iD', $version);
    }
}
