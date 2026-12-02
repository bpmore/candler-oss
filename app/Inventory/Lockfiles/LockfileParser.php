<?php

declare(strict_types=1);

namespace App\Inventory\Lockfiles;

use App\Matching\ResolvedVersion;
use RuntimeException;
use stdClass;

/** Data only. Never runs Composer, npm, scripts, or code from a repository. */
final class LockfileParser
{
    public function parse(?string $composer, ?string $npm): array
    {
        $components = [];
        if ($composer !== null) {
            $data = $this->object($composer, 'composer.lock');
            if (!isset($data->packages) || !is_array($data->packages)
                || (isset($data->{'packages-dev'}) && !is_array($data->{'packages-dev'}))) {
                throw new RuntimeException('composer.lock needs package lists. Existing inventory was kept.');
            }
            foreach (['packages' => false, 'packages-dev' => true] as $field => $dev) {
                foreach ($data->$field ?? [] as $package) {
                    if (!$package instanceof stdClass || !is_string($package->name ?? null)
                        || !preg_match('~^[a-z0-9_.-]+/[a-z0-9_.-]+$~D', $package->name)) {
                        throw new RuntimeException('composer.lock contains an invalid package entry. Existing inventory was kept.');
                    }
                    $this->add($components, 'Packagist', $package->name, $package->version ?? null, $dev);
                }
            }
        }
        if ($npm !== null) {
            $data = $this->object($npm, 'package-lock.json');
            if (!in_array($data->lockfileVersion ?? null, [1, 2, 3], true)) {
                throw new RuntimeException('Only package-lock.json versions 1, 2, and 3 are supported. Existing inventory was kept.');
            }
            if ($data->lockfileVersion === 1) {
                if (!($data->dependencies ?? null) instanceof stdClass) {
                    throw new RuntimeException('package-lock.json needs a dependencies object. Existing inventory was kept.');
                }
                $this->dependencies($components, $data->dependencies);
            } else {
                if (!($data->packages ?? null) instanceof stdClass) {
                    throw new RuntimeException('package-lock.json needs a packages object. Existing inventory was kept.');
                }
                foreach ($data->packages as $path => $package) {
                    if ($path === '') {
                        continue;
                    }
                    if (!$package instanceof stdClass) {
                        throw new RuntimeException('package-lock.json contains an invalid package entry. Existing inventory was kept.');
                    }
                    $installedName = null;
                    if (preg_match('~(?:^|/)node_modules/(@[^/]+/[^/]+|[^/]+)$~D', $path, $match)) {
                        $installedName = $match[1];
                    }
                    $name = $package->name ?? $installedName;
                    if (!$this->packageName($name)) {
                        throw new RuntimeException('package-lock.json contains an invalid package name. Existing inventory was kept.');
                    }
                    $reason = ($package->link ?? false) || $installedName === null ? 'local workspace or linked dependency' : null;
                    $this->add($components, 'npm', $name, $package->version ?? null, $this->dev($package), $this->sourceReason($package) ?? $reason);
                }
            }
        }

        return ['has_lockfile' => $composer !== null || $npm !== null, 'components' => array_values($components)];
    }

    private function dependencies(array &$components, stdClass $dependencies, bool $parentDev = false): void
    {
        foreach ($dependencies as $name => $package) {
            if (!$package instanceof stdClass || !$this->packageName($name)) {
                throw new RuntimeException('package-lock.json contains an invalid dependency. Existing inventory was kept.');
            }
            $version = $package->version ?? null;
            // npm v1 aliases retain the real package identity inside their version field.
            if (is_string($version) && preg_match('~^npm:(@[^/]+/[^@]+|[^@]+)@(.+)$~D', $version, $alias)) {
                $name = $alias[1];
                $version = $alias[2];
            }
            if (!$this->packageName($name)) {
                throw new RuntimeException('Invalid npm alias name. Existing inventory was kept.');
            }
            $dev = $this->dev($package, $parentDev);
            $this->add($components, 'npm', $name, $version, $dev, $this->sourceReason($package));
            if (isset($package->dependencies)) {
                if (!$package->dependencies instanceof stdClass) {
                    throw new RuntimeException('Invalid nested dependency list. Existing inventory was kept.');
                }
                $this->dependencies($components, $package->dependencies, $dev);
            }
        }
    }

    private function object(string $json, string $file): stdClass
    {
        if (strlen($json) > 10 * 1024 * 1024) {
            throw new RuntimeException($file.' exceeds the 10 MB limit. Existing inventory was kept.');
        }
        try {
            $data = json_decode($json, false, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException($file.' is not valid JSON. Existing inventory was kept.');
        }
        if (!$data instanceof stdClass) {
            throw new RuntimeException($file.' must contain an object. Existing inventory was kept.');
        }

        return $data;
    }

    private function add(array &$components, string $ecosystem, string $name, mixed $version, bool $dev, ?string $reason = null): void
    {
        if (!is_string($version) || $version === '') {
            $version = '(unresolved)';
        }
        $reason ??= ResolvedVersion::valid($version) ? null : 'no comparable exact resolved version';
        $key = $ecosystem.'|'.$name.'|'.$version;
        $item = [
            'ecosystem' => $ecosystem, 'name' => $name, 'version' => $version, 'is_dev' => $dev,
            'status' => $reason ? 'unmatchable' : 'matchable', 'unmatchable_reason' => $reason,
        ];
        if (isset($components[$key])) {
            $item['is_dev'] = $dev && $components[$key]['is_dev'];
            if ($components[$key]['status'] === 'unmatchable') {
                $item['status'] = 'unmatchable';
                $item['unmatchable_reason'] = $components[$key]['unmatchable_reason'];
            }
        }
        $components[$key] = $item;
        if (count($components) > 50000 || strlen($name) > 191 || strlen($version) > 191) {
            throw new RuntimeException('Lockfile inventory exceeds supported limits. Existing inventory was kept.');
        }
    }

    private function sourceReason(stdClass $package): ?string
    {
        return is_string($package->resolved ?? null) && preg_match('~^(?:git|github:|gitlab:|bitbucket:|file:|link:|workspace:)~i', $package->resolved)
            ? 'dependency resolved from git or a local source' : null;
    }

    private function dev(stdClass $package, bool $fallback = false): bool
    {
        if (isset($package->dev) && !is_bool($package->dev)) {
            throw new RuntimeException('Lockfile dev flag must be true or false. Existing inventory was kept.');
        }

        return $package->dev ?? $fallback;
    }

    private function packageName(mixed $name): bool
    {
        return is_string($name) && preg_match('~^(?:@[a-z0-9_.-]+/)?[a-z0-9_.-]+$~iD', $name);
    }
}
