<?php
/** Read-only scheduler and Supervisor checks. Run as root through the approved server account. */
if (PHP_SAPI !== 'cli') exit(1);
$failures = 0;
function report(string $level, string $name, string $detail): void {
    global $failures;
    if ($level === 'FAIL') $failures++;
    echo $level.' | '.$name.' | '.$detail.PHP_EOL;
}
$cron = is_readable('/etc/crontab') ? file_get_contents('/etc/crontab') : '';
$entries = array_values(array_filter(explode("\n", $cron), fn ($line) => !str_starts_with(ltrim($line), '#') && str_contains($line, '/home/candler/candler.app/current/artisan schedule:run')));
$correct = count($entries) === 1 && preg_match('/^\s*\*\s+\*\s+\*\s+\*\s+\*\s+candler\s+\/usr\/bin\/php8\.4\s/', $entries[0]);
report($correct ? 'PASS' : 'FAIL', 'Scheduler entry', $correct ? 'Exactly one every-minute app-user schedule entry exists.' : 'The expected single app-user schedule entry could not be verified.');
if ($entries && preg_match('/>\s*(\/home\/candler\/\.forge\/scheduled-[0-9]+\.log)/', $entries[0], $match)) {
    $log = $match[1];
    $age = is_file($log) ? time() - filemtime($log) : PHP_INT_MAX;
    $recent = $age <= 180;
    $body = is_readable($log) ? file_get_contents($log, false, null, 0, 20000) : '';
    $error = preg_match('/Fatal error|production\.ERROR|\bFAIL\b|Permission denied|Could not open input file/', $body);
    report($recent && !$error && $body !== '' ? 'PASS' : 'WARN', 'Scheduler recent execution', $recent && !$error && $body !== '' ? 'Scheduler output was updated within three minutes and contains no detected failure marker.' : 'Recent successful scheduler output could not be confirmed; raw logs are not printed.');
    report('WARN', 'Hourly/daily execution history', 'The current redirected log is not a durable history of each scheduled task. This does not prove every hourly/daily action has executed.');
}
$status = function_exists('shell_exec') ? shell_exec('supervisorctl status 2>/dev/null') : null;
$workers = [];
foreach (glob('/etc/supervisor/conf.d/*.conf') as $file) {
    $body = @file_get_contents($file);
    if (!is_string($body) || !str_contains($body, '/home/candler/candler.app/')) continue;
    preg_match_all('/^\[program:([^\]]+)\]\s*\n(.*?)(?=^\[|\z)/ms', $body, $sections, PREG_SET_ORDER);
    foreach ($sections as $section) {
        $value = function (string $key) use ($section): ?string {
            return preg_match('/^'.preg_quote($key, '/').'\s*=\s*(.*)$/m', $section[2], $m) ? trim($m[1], " \t\r\n\"'") : null;
        };
        $command = $value('command') ?? '';
        if (!str_contains($command, 'queue:work') || !str_contains($command, '/home/candler/candler.app/')) continue;
        preg_match('/--queue(?:=|\s+)[\x22\x27]?([a-z_,]+)/', $command, $q);
        $queue = $q[1] ?? '(unspecified)';
        $workers[] = $queue;
        $user = $value('user');
        $grace = $value('stopwaitsecs');
        $restart = strtolower($value('autorestart') ?? '');
        $running = is_string($status) && preg_match('/^'.preg_quote($section[1], '/').'(?::|\s).*\bRUNNING\b/m', $status);
        report($running ? 'PASS' : 'FAIL', 'Supervisor '.$queue, $running ? 'Configured worker is RUNNING.' : 'The configured worker is not confirmed RUNNING.');
        report($user === 'candler' ? 'PASS' : 'FAIL', 'Worker user '.$queue, $user === 'candler' ? 'Runs as the isolated app user.' : 'Does not explicitly run as candler.');
        report($restart === 'true' ? 'PASS' : 'FAIL', 'Worker autorestart '.$queue, $restart === 'true' ? 'Automatic restart is enabled.' : 'Automatic restart is not explicitly true.');
        report($grace !== null && ctype_digit($grace) && (int) $grace > 1800 ? 'PASS' : 'FAIL', 'Worker shutdown grace '.$queue, $grace !== null && ctype_digit($grace) ? 'stopwaitsecs='.$grace.'; required greater than 1800 seconds.' : 'No explicit shutdown grace greater than the longest job is verified.');
    }
}
sort($workers);
$expected = ['alerts','default','feeds','inventory'];
report($workers === $expected ? 'PASS' : 'FAIL', 'Worker queue coverage', $workers === $expected ? 'Exactly the four expected app queues are configured.' : 'The expected four separate app queues could not be confirmed.');
foreach (glob('/etc/nginx/sites-available/*candler*') as $siteFile) {
    $siteConfig = @file_get_contents($siteFile);
    if (is_string($siteConfig) && preg_match('/^\s*add_header\s+X-Frame-Options\s+[\x22\x27]?SAMEORIGIN\b/mi', $siteConfig)) {
        report('WARN', 'Nginx frame header overlap', 'The Candler site config adds SAMEORIGIN while the application adds DENY; consolidate the header policy after review.');
    }
}
report('WARN', 'Backup configuration', 'Host/Forge backup configuration and an isolated restore are not verified by filesystem/cron inspection.');
if (is_file('/home/forge/candler-feed-upload/app-private-key.pem')) {
    report('WARN', 'Temporary key staging copy', 'The old transfer copy still exists. The installed production key must be retained; cleanup of the staging copy is a separate action.');
}
echo 'PLATFORM SUMMARY | '.$failures.' FAIL'.PHP_EOL;
exit($failures > 0 ? 1 : 0);
