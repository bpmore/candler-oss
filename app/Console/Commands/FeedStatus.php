<?php

namespace App\Console\Commands;

use App\Feeds\FeedCache;
use App\Models\FeedSync;
use Illuminate\Console\Command;

class FeedStatus extends Command
{
    protected $signature = 'candler:feed-status';
    protected $description = 'Show feed attempts, errors, actual data ages, and the next allowed download';

    public function handle(): int
    {
        $rows = [];
        foreach (['wordfence', 'kev', 'osv'] as $source) {
            $last = FeedSync::where('source', $source)->orderByDesc('id')->first();
            $complete = FeedSync::where('source', $source)->where('status', 'success')
                ->whereIn('mode', $source === 'osv' ? ['query'] : ['cache', 'download'])
                ->orderByDesc('data_as_of')->first();
            $asOf = $complete?->data_as_of;
            $next = $source !== 'osv' ? (new FeedCache)->nextDownloadAt($source) : null;
            $rows[] = [
                $source, $last?->mode ?? '-', $last?->status ?? 'not synced',
                $complete?->records ?? '-', $asOf ? $asOf->format('Y-m-d H:i:s').' UTC' : 'not available',
                $next ? ($next->isFuture() ? $next->format('Y-m-d H:i:s').' UTC' : 'allowed now') : 'query cache: 24 hours',
            ];
        }
        $this->table(['Source', 'Last mode', 'Last status', 'Records/queries', 'Complete data as of', 'Next full download'], $rows);
        foreach (['wordfence', 'kev', 'osv'] as $source) {
            $last = FeedSync::where('source', $source)->orderByDesc('id')->first();
            if ($last?->error) {
                $this->line($source.': '.$last->error);
            }
            $download = FeedSync::where('source', $source)->where('mode', 'download')
                ->whereIn('status', ['success', 'failed', 'rate_limited'])->orderByDesc('id')->first();
            if ($download?->error && $download->id !== $last?->id) {
                $this->line($source.' last download attempt '.$download->status.': '.$download->error);
            }
        }
        $this->line('OSV reports package-query freshness. Webhook receipts do not replace the full Wordfence snapshot age.');

        return self::SUCCESS;
    }
}
