<?php

namespace Tests\Feature\Feeds;

use App\Feeds\FeedWriteFilter;
use RuntimeException;
use Tests\TestCase;

class FeedWriteFilterTest extends TestCase
{
    public function test_body_count_survives_client_rewinds_and_removes_reserved_padding(): void
    {
        $stream = tmpfile();
        ftruncate($stream, 100);
        $counter = FeedWriteFilter::attach($stream, 100);
        try {
            fwrite($stream, 'hello');
            rewind($stream);
            ftruncate($stream, $counter->bytes);

            self::assertSame(5, $counter->bytes);
            self::assertSame('hello', stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
    }

    public function test_excess_body_bytes_are_rejected_before_the_file_grows(): void
    {
        $stream = tmpfile();
        ftruncate($stream, 8);
        $counter = FeedWriteFilter::attach($stream, 8);
        try {
            fwrite($stream, '12345678');
            try {
                fwrite($stream, '9');
                self::fail('Excess body was accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('Feed exceeds the temporary disk budget.', $error->getMessage());
            }
            self::assertSame(8, $counter->bytes);
            self::assertSame(8, fstat($stream)['size']);
        } finally {
            fclose($stream);
        }
    }
}
