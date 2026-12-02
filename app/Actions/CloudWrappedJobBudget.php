<?php

namespace App\Actions;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;

/** Producer-only inspection. Never loads classes, opens payloads or runs inner jobs. */
class CloudWrappedJobBudget
{
    public function seconds(object $job, mixed $mappings, mixed $maximum): ?int
    {
        $kind = match (get_class($job)) {
            SendQueuedNotifications::class => 'notifications',
            SendQueuedMailable::class => 'mailables',
            CallQueuedListener::class => 'listeners',
            default => null,
        };
        if ($kind === null || ! is_array($mappings) || ! is_int($maximum) || $maximum < 1 || $maximum >= 3600) {
            return null;
        }
        $fields = get_object_vars($job);
        if (! array_key_exists('timeout', $fields) || $fields['timeout'] !== null) {
            return null;
        }
        $entries = $mappings[$kind] ?? null;
        if (! is_array($entries)) {
            return null;
        }
        if ($kind === 'notifications') {
            $inner = $fields['notification'] ?? null;
            if (! $inner instanceof Notification) {
                return null;
            }
            $key = get_class($inner);
        } elseif ($kind === 'mailables') {
            $inner = $fields['mailable'] ?? null;
            if (! $inner instanceof Mailable) {
                return null;
            }
            $key = get_class($inner);
        } else {
            $class = $fields['class'] ?? null;
            $method = $fields['method'] ?? null;
            $data = $fields['data'] ?? null;
            if (! is_string($class) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/D', $class)
                || ! is_string($method) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $method) || ! is_array($data)) {
                return null;
            }
            $key = $class.'@'.$method;
        }
        $budget = $entries[$key] ?? null;
        if (! is_int($budget) || $budget < 1 || $budget > $maximum) {
            return null;
        }

        return $budget;
    }
}
