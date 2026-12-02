<?php

namespace App\Feeds;

use RuntimeException;
use stdClass;

/** Counts the received body even when the HTTP client rewinds its caller-owned sink. */
final class FeedWriteFilter extends \php_user_filter
{
    private const NAME = 'candler.feed-write-budget';

    /** @param resource $stream */
    public static function attach(mixed $stream, ?int $maximum): stdClass
    {
        if (! in_array(self::NAME, stream_get_filters(), true) && ! stream_filter_register(self::NAME, self::class)) {
            throw new RuntimeException('Cannot register the feed write budget.');
        }
        $counter = (object) ['bytes' => 0, 'maximum' => $maximum, 'hash' => hash_init('sha256')];
        if (stream_filter_append($stream, self::NAME, STREAM_FILTER_WRITE, $counter) === false) {
            throw new RuntimeException('Cannot attach the feed write budget.');
        }

        return $counter;
    }

    public function filter(mixed $in, mixed $out, mixed &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            if ($this->params->maximum !== null && $bucket->datalen > $this->params->maximum - $this->params->bytes) {
                throw new RuntimeException('Feed exceeds the temporary disk budget.');
            }
            $this->params->bytes += $bucket->datalen;
            hash_update($this->params->hash, $bucket->data);
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
