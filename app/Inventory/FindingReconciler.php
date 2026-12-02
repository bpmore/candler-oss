<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Models\Advisory;
use App\Models\CloudWorkItem;
use App\Models\Component;
use App\Models\Finding;
use App\Models\FindingEvent;
use App\Models\KevEntry;

/** Shared WordPress/OSV lifecycle. Call inside the asset lock and transaction. */
final class FindingReconciler
{
    /** @param array<array{advisory:Advisory,ranges:array}> $matches */
    public function apply(Component $component, array $matches, bool $durable = false): void
    {
        $durable = $durable || (bool) config('cloud-trial.durable_work');
        if ($durable) {
            CloudWorkItem::requireDatabaseQueue('alerts');
        }
        $ids = [];
        foreach ($matches as $match) {
            $advisory = $match['advisory'];
            $ids[] = $advisory->id;
            $kev = KevEntry::whereIn('cve_id', $advisory->cve_ids)->exists();
            $finding = $component->findings()->firstOrNew(['advisory_id' => $advisory->id]);
            $event = ! $finding->exists ? 'detected' : ($finding->status === 'resolved' ? 'reopened' : null);
            $becameKev = $kev && (! $finding->kev || $finding->kev_alert_pending);
            $finding->fill(['detected_version' => $component->version, 'matched_ranges' => $match['ranges'],
                'last_seen_at' => now(), 'affects_current_version' => true, 'kev' => $kev, 'kev_alert_pending' => false]);
            if (! $finding->exists) {
                $finding->first_seen_at = now();
                $finding->status = 'open';
            }
            if ($finding->status === 'resolved') {
                $finding->status = 'open';
                $finding->resolved_at = null;
            }
            $finding->save();
            if ($event) {
                $this->event($finding, $event, $durable);
            } elseif ($becameKev) {
                $this->event($finding, 'became_kev', $durable);
            }
        }
        foreach ($component->findings()->whereNotIn('advisory_id', $ids)->get() as $finding) {
            $this->resolve($finding, $durable);
        }
    }

    public function error(Component $component, string $reason): void
    {
        $component->update(['check_status' => 'error', 'check_error' => $reason, 'last_checked_at' => now()]);
        $component->findings()->where('affects_current_version', true)->update(['affects_current_version' => null]);
    }

    public function retire(Component $component): void
    {
        foreach ($component->findings()->get() as $finding) {
            $this->resolve($finding);
        }
    }

    private function resolve(Finding $finding, bool $durable = false): void
    {
        $resolve = in_array($finding->status, ['open', 'acknowledged'], true);
        $finding->affects_current_version = false;
        $finding->kev_alert_pending = false;
        if ($resolve) {
            $finding->status = 'resolved';
            $finding->resolved_at = now();
        }
        $finding->save();
        if ($resolve) {
            $this->event($finding, 'resolved', $durable);
        }
    }

    public function event(Finding $finding, string $event, bool $durable = false): void
    {
        $durable = $durable || (bool) config('cloud-trial.durable_work');
        if ($durable) {
            CloudWorkItem::requireDatabaseQueue('alerts');
        }
        $model = new FindingEvent(['finding_id' => $finding->id, 'event' => $event, 'details' => ['version' => $finding->detected_version, 'kev' => $finding->kev], 'created_at' => now()]);
        $model->cloudDurable = $durable;
        $model->save();
    }
}
