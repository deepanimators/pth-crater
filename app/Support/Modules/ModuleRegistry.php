<?php

namespace Crater\Support\Modules;

/**
 * Discovers the modules bundled with the platform (Modules/<Name>/module.json), validates their
 * manifests and orders them by dependency. Modules are bundled at build time — nothing is ever
 * downloaded or unpacked at runtime (Vercel has a read-only filesystem and remote-code installs are an
 * RCE risk).
 *
 * Manifest = superset of nwidart's module.json. Everything TUC Book specific lives under "tucbook".
 */
class ModuleRegistry
{
    /** @var string */
    protected $path;

    /** @var array<string,array>|null */
    protected $modules;

    /** @var array<int,array{path:string,error:string}> */
    protected $errors = [];

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? base_path('Modules');
    }

    /** @return array<string,array> slug => normalised manifest, in dependency order */
    public function all(): array
    {
        if ($this->modules === null) {
            $this->discover();
        }

        return $this->modules;
    }

    public function get(string $slug): ?array
    {
        return $this->all()[$slug] ?? null;
    }

    public function has(string $slug): bool
    {
        return isset($this->all()[$slug]);
    }

    /** @return array<int,array{path:string,error:string}> */
    public function errors(): array
    {
        $this->all();

        return $this->errors;
    }

    /** Slugs of modules `$slug` depends on, transitively (not including itself). */
    public function dependenciesOf(string $slug): array
    {
        $seen = [];
        $walk = function ($s) use (&$walk, &$seen) {
            foreach ($this->get($s)['depends_on'] ?? [] as $dep) {
                if (! in_array($dep, $seen, true)) {
                    $seen[] = $dep;
                    $walk($dep);
                }
            }
        };
        $walk($slug);

        return $seen;
    }

    /** Slugs of modules that depend on `$slug` (direct). */
    public function dependentsOf(string $slug): array
    {
        return array_values(array_keys(array_filter($this->all(), function ($m) use ($slug) {
            return in_array($slug, $m['depends_on'], true);
        })));
    }

    /** Sidebar entries declared by a module's manifest. */
    public function menu(string $slug): array
    {
        return $this->get($slug)['menu'] ?? [];
    }

    // ---------------------------------------------------------------------------------------------

    protected function discover(): void
    {
        $this->modules = [];
        $this->errors = [];
        $found = [];

        foreach (glob(rtrim($this->path, '/').'/*/module.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $json = $raw === false ? null : json_decode($raw, true);

            if (! is_array($json)) {
                $this->errors[] = ['path' => $file, 'error' => 'invalid_json'];

                continue;
            }

            try {
                $manifest = $this->normalise($json, dirname($file), $raw);
            } catch (LicenceException $e) {
                $this->errors[] = ['path' => $file, 'error' => $e->reason];

                continue;
            }

            if (isset($found[$manifest['slug']])) {
                $this->errors[] = ['path' => $file, 'error' => 'duplicate_slug'];

                continue;
            }

            $found[$manifest['slug']] = $manifest;
        }

        $this->modules = $this->order($found);
    }

    protected function normalise(array $json, string $dir, string $raw): array
    {
        $tb = is_array($json['tucbook'] ?? null) ? $json['tucbook'] : [];
        $slug = (string) ($json['slug'] ?? $json['alias'] ?? '');

        if (! preg_match('/^[a-z][a-z0-9-]{1,40}$/', $slug)) {
            throw new LicenceException('invalid_slug');
        }

        $version = (string) ($json['version'] ?? '');
        if (! preg_match('/^\d+\.\d+\.\d+([\-+][0-9A-Za-z.\-]+)?$/', $version)) {
            throw new LicenceException('invalid_version');
        }

        $requires = $tb['requires_platform'] ?? null;
        if ($requires && ! self::satisfies((string) config('marketplace.platform_version', '1.0.0'), (string) $requires)) {
            throw new LicenceException('platform_version_unsupported');
        }

        $onDisable = $tb['on_disable'] ?? 'readonly';
        if (! in_array($onDisable, ['readonly', 'hidden'], true)) {
            throw new LicenceException('invalid_on_disable');
        }

        $menu = [];
        foreach ((array) ($tb['menu'] ?? []) as $item) {
            if (is_array($item) && ! empty($item['title']) && ! empty($item['route'])) {
                $menu[] = [
                    'group' => $item['group'] ?? null,
                    'order' => (int) ($item['order'] ?? 100),
                    'title' => $item['title'],
                    'route' => $item['route'],
                    'icon' => $item['icon'] ?? null,
                    'ability' => $item['ability'] ?? null,
                    'name' => $item['name'] ?? $slug.'.'.md5($item['route']),
                ];
            }
        }

        return [
            'slug' => $slug,
            'name' => (string) ($json['name'] ?? ucfirst($slug)),
            'version' => $version,
            'description' => (string) ($json['description'] ?? ''),
            'priority' => (int) ($json['priority'] ?? 100),
            'providers' => array_values((array) ($json['providers'] ?? [])),
            'category' => $tb['category'] ?? null,
            'scope' => in_array($tb['scope'] ?? 'company', ['company', 'installation'], true) ? ($tb['scope'] ?? 'company') : 'company',
            'requires_platform' => $requires,
            'depends_on' => array_values(array_unique(array_map('strval', (array) ($tb['depends_on'] ?? [])))),
            'optional' => array_values((array) ($tb['optional'] ?? [])),
            'abilities' => array_values((array) ($tb['abilities'] ?? [])),
            'menu' => $menu,
            'settings_tabs' => array_values((array) ($tb['settings_tabs'] ?? [])),
            'frontend' => (array) ($tb['frontend'] ?? []),
            'migrations' => (array) ($tb['migrations'] ?? []),
            'feature_flags' => array_values((array) ($tb['feature_flags'] ?? [])),
            'commerce' => (array) ($tb['commerce'] ?? []),
            'on_disable' => $onDisable,
            'export_always' => (bool) ($tb['export_always'] ?? false),
            'path' => $dir,
            'manifest_hash' => hash('sha256', $raw),
        ];
    }

    /** Topological order (dependencies first). Modules in a cycle or with missing deps are dropped + reported. */
    protected function order(array $found): array
    {
        $ordered = [];
        $state = []; // 1 = visiting, 2 = done

        $visit = function ($slug) use (&$visit, &$ordered, &$state, $found) {
            if (($state[$slug] ?? 0) === 2) {
                return true;
            }
            if (($state[$slug] ?? 0) === 1) {
                $this->errors[] = ['path' => $slug, 'error' => 'dependency_cycle'];

                return false;
            }
            $state[$slug] = 1;

            foreach ($found[$slug]['depends_on'] as $dep) {
                if (! isset($found[$dep])) {
                    $this->errors[] = ['path' => $slug, 'error' => 'missing_dependency:'.$dep];
                    $state[$slug] = 2;

                    return false;
                }
                if (! $visit($dep)) {
                    $state[$slug] = 2;

                    return false;
                }
            }

            $state[$slug] = 2;
            $ordered[$slug] = $found[$slug];

            return true;
        };

        $slugs = array_keys($found);
        usort($slugs, function ($a, $b) use ($found) {
            return [$found[$a]['priority'], $a] <=> [$found[$b]['priority'], $b];
        });

        foreach ($slugs as $slug) {
            $visit($slug);
        }

        return $ordered;
    }

    /** Minimal semver constraint check: *, exact, ^x.y.z, ~x.y.z, >=x.y.z, >x, <=x, <x. */
    public static function satisfies(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        foreach (preg_split('/\s*\|\|\s*/', $constraint) as $alt) {
            $ok = true;
            foreach (preg_split('/\s+/', trim($alt)) as $part) {
                if (! self::satisfiesOne($version, $part)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    protected static function satisfiesOne(string $version, string $part): bool
    {
        if (! preg_match('/^(\^|~|>=|<=|>|<|=)?v?(\d+(?:\.\d+){0,2})/', $part, $m)) {
            return false;
        }

        $op = $m[1] ?: '=';
        $target = implode('.', array_pad(explode('.', $m[2]), 3, '0'));
        $segments = count(explode('.', $m[2]));
        $version = implode('.', array_pad(explode('.', preg_replace('/[^0-9.].*$/', '', $version)), 3, '0'));

        switch ($op) {
            case '^':
                $parts = explode('.', $target);
                $upper = $parts[0] > 0
                    ? ($parts[0] + 1).'.0.0'
                    : ($parts[1] > 0 ? '0.'.($parts[1] + 1).'.0' : '0.0.'.($parts[2] + 1));

                return version_compare($version, $target, '>=') && version_compare($version, $upper, '<');
            case '~':
                $parts = explode('.', $target);
                $upper = $segments >= 2 ? $parts[0].'.'.($parts[1] + 1).'.0' : ($parts[0] + 1).'.0.0';

                return version_compare($version, $target, '>=') && version_compare($version, $upper, '<');
            case '>=':
                return version_compare($version, $target, '>=');
            case '<=':
                return version_compare($version, $target, '<=');
            case '>':
                return version_compare($version, $target, '>');
            case '<':
                return version_compare($version, $target, '<');
            default:
                return version_compare($version, $target, '==');
        }
    }
}
