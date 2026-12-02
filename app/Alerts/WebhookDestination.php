<?php
namespace App\Alerts;
use Illuminate\Validation\ValidationException;

final class WebhookDestination
{
    public static function validate(string $type, string $url): string
    {
        $parts=parse_url($url);
        $valid=is_array($parts) && ($parts['scheme']??null)==='https' && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['fragment']) && (!isset($parts['port']) || $parts['port']===443);
        $host=strtolower($parts['host']??''); $path=$parts['path']??'';
        if ($type==='slack') {
            $valid=$valid && in_array($host,['hooks.slack.com','hooks.slack-gov.com'],true)
                && preg_match('~^/services/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+/[A-Za-z0-9_-]+$~D',$path) && !isset($parts['query']);
        } elseif ($type==='teams') {
            parse_str($parts['query']??'',$query);
            $valid=$valid && preg_match('/^[a-z0-9.-]+\.(?:logic\.azure\.com|environment\.api\.powerplatform\.com)$/D',$host)
                && preg_match('~/workflows/[a-zA-Z0-9-]+/triggers/[^/]+/paths/invoke$~D',$path)
                && is_string($query['sig']??null) && $query['sig']!=='';
        } else $valid=false;
        if (!$valid) throw ValidationException::withMessages(['webhook_url'=>'Use an HTTPS Slack incoming webhook or Microsoft Teams Workflows URL for this channel.']);
        return $url;
    }
}
