<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Jobs\ScanAsset;
use App\Matching\WordPressMatcher;
use App\Models\Asset;
use App\Models\Component;
use App\Models\Finding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class Inventory
{
    public function createSite(array $data): Asset
    {
        return Asset::create([
            'type' => 'wordpress_site', 'name' => $data['name'], 'url' => $data['url'],
            'last_scan_reason' => 'no components',
        ]);
    }

    /** Edits and scans share a lock, including the final database commit. */
    public function locked(int $assetId, callable $callback): mixed
    {
        return Cache::lock('candler:asset:'.$assetId, 300)->block(5, function () use ($assetId, $callback) {
            return DB::transaction(function () use ($assetId, $callback) {
                return $callback(Asset::query()->lockForUpdate()->findOrFail($assetId));
            });
        });
    }

    public function component(int $assetId, array $data, ?int $componentId = null): Component
    {
        $data = self::validateComponent($data);

        return $this->locked($assetId, function (Asset $asset) use ($data, $componentId) {
            abort_unless($asset->type === 'wordpress_site', 422);
            $component = $this->saveComponent($asset, $data, $componentId);
            $this->pending($asset);

            return $component;
        });
    }

    /** Call while holding the asset lock. Pending checks are never counted as clean. */
    public function pending(Asset $asset, bool $durable = false): void
    {
        $asset->increment('inventory_revision');
        $asset->update([
            'last_scan_status' => 'pending', 'last_scan_error' => null, 'last_scan_reason' => 'scan queued',
        ]);
        $asset->activeComponents()->update(['check_status' => 'pending', 'check_error' => null]);
        Finding::whereIn('component_id', $asset->components()->select('id'))
            ->where('affects_current_version', true)->update(['affects_current_version' => null]);
        $job = ScanAsset::dispatch((int) $asset->team_id, (int) $asset->id, (int) $asset->inventory_revision, $durable);
        if ($durable) {
            $job->beforeCommit();
        } else {
            $job->afterCommit();
        }
    }

    public function removeComponent(int $assetId, int $componentId): void
    {
        $this->locked($assetId, function (Asset $asset) use ($componentId) {
            abort_unless($asset->type === 'wordpress_site', 422);
            $component = $asset->activeComponents()->findOrFail($componentId);
            $component->update(['removed_at' => now()]);
            app(FindingReconciler::class)->retire($component);
            $this->pending($asset);
        });
    }

    public function removeAsset(int $assetId): void
    {
        $this->locked($assetId, function (Asset $asset) {
            foreach ($asset->activeComponents()->get() as $component) {
                $component->update(['removed_at' => now()]);
                app(FindingReconciler::class)->retire($component);
            }
            $asset->delete();
        });
    }

    /** Validate the entire CSV before writing. Unknown site names never create guessed URLs. */
    public function importCsv(string $path): array
    {
        [$plan, $results] = $this->readCsv($path);
        $locks = [];
        try {
            // A consistent order avoids deadlocks between simultaneous multi-site imports.
            $ids = array_unique(array_column($plan, 0));
            sort($ids);
            foreach ($ids as $id) {
                $lock = Cache::lock('candler:asset:'.$id, 300);
                $lock->block(5);
                $locks[] = $lock;
            }
            DB::transaction(function () use ($plan, $ids, &$results) {
                foreach ($plan as [$id, $data, $case]) {
                    $asset = Asset::lockForUpdate()->findOrFail($id);
                    $component = $this->saveComponent($asset, $data);
                    $results[] = ['case_id' => $case, 'status' => 'IMPORTED', 'component_id' => $component->id];
                }
                foreach ($ids as $id) {
                    $this->pending(Asset::findOrFail($id));
                }
            });
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }

        return $results;
    }

    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if (! $handle) {
            throw ValidationException::withMessages(['csv' => 'Cannot read CSV.']);
        }
        $plan = $results = $seen = [];
        try {
            $header = fgetcsv($handle, escape: '');
            if ($header !== ['case_id', 'asset', 'ecosystem', 'slug', 'version', 'notes']) {
                throw ValidationException::withMessages(['csv' => 'Use the fixture columns: case_id,asset,ecosystem,slug,version,notes.']);
            }
            $line = 1;
            while (($values = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                if ($values === [null]) {
                    continue;
                }
                if ($line > 1001 || count($values) !== count($header)) {
                    throw ValidationException::withMessages(['csv' => "Invalid CSV row $line or more than 1,000 rows."]);
                }
                $row = array_combine($header, $values);
                $placeholder = $row['version'] === 'REPLACE_WITH_LAST_5.3.x';
                if ($placeholder || ! in_array($row['ecosystem'], ['wp-plugin', 'wp-theme', 'wp-core'], true)) {
                    $results[] = [
                        'case_id' => $row['case_id'], 'status' => 'SKIPPED',
                        'reason' => $placeholder ? 'placeholder version' : 'not a WordPress component',
                    ];

                    continue;
                }
                $data = self::validateComponent([
                    'ecosystem' => $row['ecosystem'], 'name' => $row['slug'], 'version' => $row['version'],
                ]);
                $sites = Asset::where('type', 'wordpress_site')->where('name', $row['asset'])->get();
                if ($sites->count() !== 1) {
                    throw ValidationException::withMessages(['csv' => "Row $line needs exactly one existing site named ".$row['asset'].'.']);
                }
                $id = $sites->first()->id;
                $key = $id.'|'.$data['ecosystem'].'|'.$data['name'];
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(['csv' => "Duplicate component at row $line."]);
                }
                $seen[$key] = true;
                $plan[] = [$id, $data, $row['case_id']];
            }
        } finally {
            fclose($handle);
        }

        return [$plan, $results];
    }

    /** Both forms and CSV preserve a component's identity across version changes. */
    private function saveComponent(Asset $asset, array $data, ?int $componentId = null): Component
    {
        $component = $componentId === null
            ? $asset->components()->where('ecosystem', $data['ecosystem'])->where('name', $data['name'])->first()
            : $asset->activeComponents()->findOrFail($componentId);
        if ($componentId !== null && ($component->name !== $data['name'] || $component->ecosystem !== $data['ecosystem'])) {
            throw ValidationException::withMessages(['name' => 'Remove the old component before changing its slug or type.']);
        }
        $component ??= new Component(['asset_id' => $asset->id]);
        $reason = null;
        try {
            app(WordPressMatcher::class)->normalizeVersion($data['version']);
        } catch (InvalidArgumentException $error) {
            $reason = $error->getMessage();
        }
        $component->fill($data + [
            'removed_at' => null, 'check_status' => 'pending', 'check_error' => null,
            'status' => $reason ? 'unmatchable' : 'matchable', 'unmatchable_reason' => $reason,
        ]);
        $component->save();

        return $component;
    }

    private static function validateComponent(array $data): array
    {
        $data = validator($data, self::componentRules())->validate();
        if ($data['ecosystem'] === 'wp-core' && $data['name'] !== 'wordpress') {
            throw ValidationException::withMessages(['name' => 'WordPress core must use the slug wordpress.']);
        }

        return $data;
    }

    public static function componentRules(): array
    {
        return [
            'ecosystem' => 'required|in:wp-core,wp-plugin,wp-theme',
            'name' => ['required', 'string', 'max:191', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'version' => 'required|string|max:191',
        ];
    }
}
