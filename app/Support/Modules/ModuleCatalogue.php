<?php

namespace Crater\Support\Modules;

use Illuminate\Support\Str;

/**
 * Merges the bundled modules (local registry + licence state) with the marketplace catalogue and
 * presents them in the shape the existing Vue modules page already understands (legacy ModuleResource
 * fields) plus the new kernel fields (status, reason, entitled, allowed, expires_at, buy_url, plans …).
 */
class ModuleCatalogue
{
    protected $entitlements;
    protected $client;

    public function __construct(EntitlementService $entitlements, MarketplaceClient $client)
    {
        $this->entitlements = $entitlements;
        $this->client = $client;
    }

    /** @return array{data:array,meta:array} */
    public function list(?int $companyId): array
    {
        $remote = [];
        $meta = [
            'connected' => $this->entitlements->connected(),
            'marketplace_url' => config('marketplace.url'),
            'error' => null,
        ];

        if ($meta['connected']) {
            $response = $this->client->catalogue(['platform' => config('marketplace.platform_version')]);

            if ($response['ok']) {
                foreach ((array) ($response['data']['data'] ?? []) as $item) {
                    if (is_array($item) && ! empty($item['slug'])) {
                        $remote[$item['slug']] = $item;
                    }
                }
                $meta['bundles'] = $response['data']['meta']['bundles'] ?? [];
            } else {
                $meta['error'] = $response['error'];
            }
        }

        $items = [];
        $registry = $this->entitlements->registry();

        foreach ($registry->all() as $slug => $manifest) {
            $items[] = $this->item($slug, $manifest, $remote[$slug] ?? null, $companyId);
        }

        // Marketplace modules that are not part of this build: listed, not installable here.
        foreach ($remote as $slug => $item) {
            if (! $registry->has($slug)) {
                $items[] = $this->item($slug, null, $item, $companyId);
            }
        }

        $meta['licence'] = $this->entitlements->summary();

        return ['data' => $items, 'meta' => $meta];
    }

    public function show(string $slug, ?int $companyId): ?array
    {
        $manifest = $this->entitlements->registry()->get($slug);
        $remote = null;

        if ($this->entitlements->connected()) {
            $response = $this->client->module($slug);
            $remote = $response['ok'] ? ($response['data']['data'] ?? $response['data']) : null;
        }

        if (! $manifest && ! $remote) {
            return null;
        }

        return $this->item($slug, $manifest, is_array($remote) ? $remote : null, $companyId);
    }

    public function item(string $slug, ?array $manifest, ?array $remote, ?int $companyId): array
    {
        $state = $manifest ? $this->entitlements->state($slug, $companyId) : [
            'installed' => false, 'entitled' => false, 'enabled' => false, 'status' => 'not_installed', 'reason' => 'not_installed',
            'allowed' => false, 'writable' => false, 'read_only' => false, 'source' => null, 'plan' => null, 'limits' => [],
            'expires_at' => null, 'grace_until' => null, 'depends_on' => $remote['depends_on'] ?? [], 'buy_url' => $this->client->buyUrl($slug),
        ];

        $plans = (array) ($remote['plans'] ?? []);
        $monthly = null;
        $yearly = null;
        foreach ($plans as $plan) {
            $price = isset($plan['price']['INR']) ? $plan['price']['INR'] / 100 : null;
            if (($plan['interval'] ?? null) === 'month' && $monthly === null) {
                $monthly = $price;
            }
            if (($plan['interval'] ?? null) === 'year' && $yearly === null) {
                $yearly = $price;
            }
        }

        $latest = $remote['latest_version'] ?? ($manifest['version'] ?? null);
        $installedVersion = $manifest['version'] ?? null;

        return [
            // legacy fields (existing Vue cards)
            'id' => crc32($slug),
            'slug' => $slug,
            'module_name' => Str::studly($slug),
            'name' => $remote['name'] ?? ($manifest['name'] ?? $slug),
            'average_rating' => $remote['average_rating'] ?? 0,
            'cover' => $remote['cover'] ?? null,
            'faq' => $remote['faq'] ?? [],
            'highlights' => $remote['highlights'] ?? [],
            'installed_module_version' => $installedVersion,
            'installed_module_version_updated_at' => null,
            'latest_module_version' => $latest,
            'latest_module_version_updated_at' => $remote['released_at'] ?? null,
            'is_dev' => false,
            'license' => $remote['license'] ?? 'AGPL-3.0|commercial',
            'long_description' => $remote['long_description'] ?? ($manifest['description'] ?? ''),
            'short_description' => $remote['short_description'] ?? ($manifest['description'] ?? ''),
            'monthly_price' => $monthly,
            'yearly_price' => $yearly,
            'purchased' => $state['entitled'],
            'reviews' => $remote['reviews'] ?? [],
            'screenshots' => $remote['screenshots'] ?? [],
            'type' => 'module',
            'author_name' => $remote['author']['name'] ?? 'TUC Now Solutions',
            'author_avatar' => $remote['author']['avatar'] ?? null,
            'installed' => $state['installed'],
            'enabled' => $state['enabled'],
            'update_available' => $installedVersion && $latest ? version_compare($latest, $installedVersion, '>') : false,
            'video_link' => $remote['video_link'] ?? null,
            'video_thumbnail' => null,
            'links' => $remote['links'] ?? [],

            // kernel fields
            'bundled' => $state['installed'],
            'category' => $remote['category'] ?? ($manifest['category'] ?? null),
            'status' => $state['status'],
            'reason' => $state['reason'],
            'entitled' => $state['entitled'],
            'allowed' => $state['allowed'],
            'writable' => $state['writable'],
            'read_only' => $state['read_only'],
            'source' => $state['source'],
            'plan' => $state['plan'],
            'limits' => $state['limits'],
            'expires_at' => $state['expires_at'],
            'grace_until' => $state['grace_until'],
            'depends_on' => $state['depends_on'],
            'plans' => $plans,
            'buy_url' => $state['buy_url'],
            'on_disable' => $manifest['on_disable'] ?? 'readonly',
        ];
    }
}
