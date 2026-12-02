<?php

namespace App\Logging;

use Monolog\LogRecord;

final class RedactSecrets
{
    public function __construct(private array $knownSecrets = []) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->scrub($record->message),
            context: $this->scrub($record->context),
            extra: $this->scrub($record->extra),
        );
    }

    private function scrub(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = preg_match('/password|secret|token|authorization|webhook|cookie|api[-_]?key|recovery[-_]?codes?|^(?:code|state|verifier)$/i', (string) $key)
                    ? '[REDACTED]' : $this->scrub($item);
            }

            return $value;
        }
        if ($value instanceof \Throwable) {
            return $value::class.': '.$this->scrub($value->getMessage());
        }
        if (is_object($value)) {
            return $value::class.' [object omitted]';
        }
        if (!is_string($value)) {
            return $value;
        }
        $value = str_replace(array_values(array_filter($this->knownSecrets, fn ($secret) => is_string($secret) && $secret !== '')), '[REDACTED]', $value);
        $value = preg_replace('~https?://[^\s<>"\']*(?:hooks\.slack(?:-gov)?\.com|logic\.azure\.com|powerautomate|powerplatform)[^\s<>"\']*~i', '[WEBHOOK REDACTED]', $value);
        $value = preg_replace('~(Bearer|Basic)\s+[^\s<>"\']+~i', '$1 [REDACTED]', $value);
        $value = preg_replace('~((?:[?&]|&amp;)(?:token|signature|sig|api[-_]?key|invitation|code|state)=)[^&\s<>"\']+~i', '$1[REDACTED]', $value);
        $value = preg_replace('~(/reset-password/)[^/?\s<>"\']+~i', '$1[REDACTED]', $value);
        $value = preg_replace('~\b(?:gh[oprsu]_[A-Za-z0-9_.-]+|github_pat_[A-Za-z0-9_]+)\b~', '[REDACTED]', $value);

        return preg_replace('~-----BEGIN [^-]*PRIVATE KEY-----.*?-----END [^-]*PRIVATE KEY-----~s', '[PRIVATE KEY REDACTED]', $value);
    }
}
