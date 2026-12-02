<?php

namespace Tests\Unit;

use App\Feeds\FeedData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FeedDataTest extends TestCase
{
    public static function validDates(): array
    {
        return [
            ['2026-10-01 12:00:00', '2026-10-01 12:00:00.000000'],
            ['2026-10-01T12:00:00.000002Z', '2026-10-01 12:00:00.000002'],
            ['2026-10-01T00:30:00+01:00', '2026-09-30 23:30:00.000000'],
        ];
    }

    #[DataProvider('validDates')]
    public function test_source_times_keep_microseconds_and_normalize_to_utc(string $input, string $expected): void
    {
        self::assertSame($expected, FeedData::date($input));
    }

    public static function invalidDates(): array
    {
        return [['2026-02-31'], ['not-a-date'], ['2026-10-01T12:00:00.0000000001Z'], [[]]];
    }

    #[DataProvider('invalidDates')]
    public function test_invalid_or_unsupported_dates_raise_errors_instead_of_losing_precision(mixed $input): void
    {
        $this->expectException(\Throwable::class);
        FeedData::date($input);
    }

    public function test_optional_null_source_dates_stay_null(): void
    {
        self::assertNull(FeedData::date(null));
    }

    public function test_nanoseconds_survive_in_the_source_version_key(): void
    {
        self::assertSame('2026-10-17 02:55:38.085813876', FeedData::timeKey('2026-10-17T02:55:38.085813876Z'));
        self::assertSame('2026-10-17 02:55:38.085813', FeedData::date('2026-10-17T02:55:38.085813876Z'));
    }
}
