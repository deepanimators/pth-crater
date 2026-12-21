<?php

namespace Crater\Support\Updates;

use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\MarketplaceSettings;

/**
 * Asks the TUC Now marketplace for the latest TUC Book release. Never throws: offline, not connected
 * or malformed answers become `is_available = false` with a friendly message.
 */
class ReleaseService
{
    protected $client;
    protected $settings;

    public function __construct(MarketplaceClient $client, MarketplaceSettings $settings)
    {
        $this->client = $client;
        $this->settings = $settings;
    }

    public function check(string $channel = 'stable'): array
    {
        $current = AppVersion::current();
        $base = [
            'is_available' => false,
            'current' => $current,
            'connected' => $this->settings->connected(),
            'marketplace_url' => (string) config('marketplace.url'),
            'release_notes_url' => $this->releaseNotesUrl(),
            'in_place_enabled' => UpdatesGuard::inPlaceAllowed(),
            'version' => null,
            'message' => null,
            'error' => null,
        ];

        if (! $base['connected']) {
            return array_merge($base, ['message' => 'connect_marketplace']);
        }

        $res = $this->client->latestRelease(AppVersion::PRODUCT, [
            'channel' => in_array($channel, ['stable', 'beta'], true) ? $channel : 'stable',
            'current' => $current,
            'platform' => AppVersion::platform(),
        ]);

        if (! $res['ok']) {
            $base['error'] = $res['error'] ?? 'unavailable';

            return array_merge($base, ['message' => $res['error'] === 'not_connected' ? 'connect_marketplace' : 'marketplace_unreachable']);
        }

        $release = self::normalize($res['data']['data'] ?? $res['data'] ?? []);

        if (! $release || ! AppVersion::valid($release['version'])) {
            return array_merge($base, ['message' => 'up_to_date']);
        }

        $available = AppVersion::compare($release['version'], $current) > 0;

        if (! $available) {
            return array_merge($base, ['message' => 'up_to_date', 'latest' => $release['version']]);
        }

        $release['mandatory'] = $release['mandatory']
            || ($release['min_supported'] && AppVersion::compare($current, $release['min_supported']) < 0);

        return array_merge($base, [
            'is_available' => true,
            'latest' => $release['version'],
            'version' => $release,
            'message' => 'update_available',
        ]);
    }

    /** Fresh signed download info for an explicit version (used by the local-only in-place updater). */
    public function downloadFor(string $version): ?array
    {
        $res = $this->client->latestRelease(AppVersion::PRODUCT, [
            'channel' => 'stable',
            'current' => AppVersion::current(),
            'platform' => AppVersion::platform(),
        ]);

        if (! $res['ok']) {
            return null;
        }

        $release = self::normalize($res['data']['data'] ?? $res['data'] ?? []);

        if (! $release || $release['version'] !== $version || empty($release['download']['url']) || empty($release['download']['sha256'])) {
            return null;
        }

        return $release['download'];
    }

    public function releaseNotesUrl(): string
    {
        return rtrim((string) config('marketplace.url'), '/').'/products/'.AppVersion::PRODUCT.'/changelog';
    }

    /** Whitelist + sanitise whatever the marketplace returned. */
    public static function normalize($raw): ?array
    {
        if (! is_array($raw) || empty($raw['version'])) {
            return null;
        }

        $markdown = (string) ($raw['changelog_markdown'] ?? $raw['changelog_md'] ?? $raw['description'] ?? '');
        $download = $raw['download'] ?? null;

        if (is_array($download) && ! empty($download['url'])) {
            $url = (string) $download['url'];
            $download = [
                'url' => stripos($url, 'https://') === 0 ? $url : null,
                'sha256' => preg_match('/^[a-f0-9]{64}$/i', (string) ($download['sha256'] ?? '')) ? strtolower($download['sha256']) : null,
                'size' => isset($download['size']) ? (int) $download['size'] : null,
                'expires_at' => $download['expires_at'] ?? null,
            ];
            if (! $download['url']) {
                $download = null;
            }
        } else {
            $download = null;
        }

        $requires = is_array($raw['requires'] ?? null) ? $raw['requires'] : [];

        return [
            'version' => (string) $raw['version'],
            'released_at' => isset($raw['released_at']) ? (string) $raw['released_at'] : null,
            'channel' => in_array($raw['channel'] ?? 'stable', ['stable', 'beta'], true) ? ($raw['channel'] ?? 'stable') : 'stable',
            'changelog_markdown' => mb_substr($markdown, 0, 20000),
            'changelog_html' => self::markdownToHtml($markdown),
            'min_supported' => AppVersion::valid($raw['min_supported'] ?? null) ? $raw['min_supported'] : null,
            'requires' => [
                'php' => isset($requires['php']) ? (string) $requires['php'] : null,
                'db' => isset($requires['db']) ? (string) $requires['db'] : null,
                'php_ok' => isset($requires['php']) ? version_compare(PHP_VERSION, ltrim((string) $requires['php'], '>=^~ '), '>=') : true,
            ],
            'mandatory' => (bool) ($raw['mandatory'] ?? false),
            'download' => $download,
            'deploy_notes' => isset($raw['deploy_notes']) ? mb_substr(strip_tags((string) $raw['deploy_notes']), 0, 4000) : null,
        ];
    }

    /** Markdown -> safe HTML (raw HTML stripped, unsafe links dropped). */
    public static function markdownToHtml(string $markdown): string
    {
        $markdown = mb_substr($markdown, 0, 20000);

        if (class_exists(\League\CommonMark\CommonMarkConverter::class)) {
            try {
                $converter = new \League\CommonMark\CommonMarkConverter([
                    'html_input' => 'strip',
                    'allow_unsafe_links' => false,
                ]);

                return trim((string) $converter->convertToHtml($markdown));
            } catch (\Throwable $e) {
                // fall through to the plain version
            }
        }

        return nl2br(e($markdown));
    }
}
