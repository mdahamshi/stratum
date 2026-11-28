<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;

final class Breadcrumbs
{
    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, Crumb>
     */
    public static function resolve(mixed $routeOrName = null, array $params = []): Collection
    {
        if ($routeOrName instanceof Route) {
            $name = $routeOrName->getName();
            $params = $routeOrName->parameters();
        } elseif ($routeOrName === null) {
            try {
                $route = request()->route();
                $name = $route?->getName();
                $params = $route?->parameters() ?? [];
            } catch (\Throwable) {
                $name = null;
                $params = [];
            }
        } elseif (is_string($routeOrName)) {
            $name = $routeOrName;
        } else {
            $name = null;
            $params = [];
        }

        if (! is_string($name) || $name === '') {
            return collect();
        }

        $specs = self::definitionsMap()[$name] ?? self::defaultDefinition($name);

        $crumbs = [];
        foreach ($specs as $spec) {
            if (is_string($spec)) {
                $spec = ['label' => $spec];
            }
            if (! is_array($spec)) {
                continue;
            }

            $label = self::resolveLabel((string) ($spec['label'] ?? ''), $params);
            $routeName = $spec['route'] ?? null;
            $crumbParams = $spec['params'] ?? null;
            if ($crumbParams === null) {
                $crumbParams = $routeName !== null ? $params : [];
            }

            $url = null;
            if (is_string($routeName) && $routeName !== '') {
                try {
                    $url = route($routeName, self::routeParameters($crumbParams, $params));
                } catch (\Throwable) {
                    $url = null;
                }
            }

            $current = array_key_exists('current', $spec) ? (bool) $spec['current'] : ($routeName === null);

            $crumbs[] = new Crumb($label, $url, $current);
        }

        if ($crumbs === []) {
            return collect();
        }

        $lastIndex = array_key_last($crumbs);
        $crumbs[$lastIndex]->current = true;
        $crumbs[$lastIndex]->url = null;

        return collect($crumbs);
    }

    /** @return array<string, mixed> */
    protected static function definitionsMap(): array
    {
        return [
            'home' => [['label' => 'Home']],
            'dashboard' => [['label' => 'Dashboard']],
            'activity.index' => [['label' => 'Activity']],
            'servers.index' => [['label' => 'Servers']],
            'servers.create' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => 'Add Server'],
            ],
            'servers.show' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}'],
            ],
            'servers.edit' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Edit'],
            ],
            'servers.verification' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Verification'],
            ],
            'servers.classifications' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Classifications'],
            ],
            'servers.plan' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Backup plan'],
            ],
            'servers.report' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Verification', 'route' => 'servers.verification', 'params' => ['server' => '{server}']],
                ['label' => 'Report'],
            ],
            'servers.migrate' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Migrate'],
            ],
            'classifications.index' => [['label' => 'Classifications']],
            'alerts.index' => [['label' => 'Alerts']],
            'metrics.index' => [['label' => 'Metrics']],
            'plans.index' => [['label' => 'Backup Plans']],
            'backups.destinations' => [['label' => 'Backup Destinations']],
            'restores.create' => [['label' => 'Restore']],
            'recovery-kit.server' => [
                ['label' => 'Servers', 'route' => 'servers.index'],
                ['label' => '{server}', 'route' => 'servers.show', 'params' => ['server' => '{server}']],
                ['label' => 'Recovery Kit'],
            ],
            'recovery-kit.destination' => [
                ['label' => 'Backup Destinations', 'route' => 'backups.destinations'],
                ['label' => '{destination}'],
            ],
            'profile.edit' => [['label' => 'Settings']],
            'ssh-keys.index' => [
                ['label' => 'Settings', 'route' => 'profile.edit'],
                ['label' => 'SSH Keys'],
            ],
            'appearance.edit' => [
                ['label' => 'Settings', 'route' => 'profile.edit'],
                ['label' => 'Appearance'],
            ],
            'security.edit' => [
                ['label' => 'Settings', 'route' => 'profile.edit'],
                ['label' => 'Security'],
            ],
            'audit-log.index' => [
                ['label' => 'Settings', 'route' => 'profile.edit'],
                ['label' => 'Audit Log'],
            ],
            'well-known.passkeys' => [['label' => 'Well Known']],
        ];
    }

    /** @return array<int, mixed> */
    protected static function defaultDefinition(string $name): array
    {
        $segments = explode('.', $name);
        $last = end($segments) ?: $name;
        $label = str($last)->replace(['-', '_'], ' ')->title()->toString();

        return [['label' => $label]];
    }

    /** @param array<string, mixed> $params */
    protected static function resolveLabel(string $label, array $params): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $matches) use ($params): string {
            return (string) self::displayValue($matches[1], $params[$matches[1]] ?? null);
        }, $label);
    }

    protected static function displayValue(string $key, mixed $value): mixed
    {
        if ($value instanceof Model) {
            foreach (['name', 'title', 'label', 'display_name'] as $attr) {
                if (isset($value->{$attr}) && $value->{$attr} !== null && $value->{$attr} !== '') {
                    return $value->{$attr};
                }
            }

            return $value->getKey();
        }

        if (is_array($value)) {
            return implode(', ', $value);
        }

        if ($value === null) {
            return '';
        }

        if (is_scalar($value)) {
            return $value;
        }

        return (string) $value;
    }

    /**
     * @param  array<string, mixed>  $crumbParams
     * @param  array<string, mixed>  $allParams
     * @return array<string, mixed>
     */
    protected static function routeParameters(array $crumbParams, array $allParams): array
    {
        $result = [];
        foreach ($crumbParams as $key => $value) {
            if (is_string($value) && str_starts_with($value, '{') && str_ends_with($value, '}')) {
                $paramKey = trim($value, '{}');
                $value = $allParams[$paramKey] ?? $value;
            }
            $result[$key] = $value;
        }

        return $result;
    }
}

final class Crumb
{
    public function __construct(
        public string $label,
        public ?string $url = null,
        public bool $current = false,
    ) {}

    public function __toString(): string
    {
        return $this->label;
    }
}
