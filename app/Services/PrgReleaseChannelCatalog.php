<?php

namespace App\Services;

/**
 * Satu katalog aplikasi yang bisa dirilis dari Project — Release Checklist.
 * Kunci diselaraskan dengan menu Programmer Admin Panel (Release *) + website.
 */
final class PrgReleaseChannelCatalog
{
    public const GROUPS = [
        'internal' => 'Aplikasi internal',
        'ppi' => 'Portal Pelanggan (PPI)',
        'portal_web' => 'Portal',
        'field' => 'Apps lapangan',
        'ops' => 'Attendance & lab',
        'marker' => 'Penanda (belum ada pipeline rilis)',
        'skip' => 'Tanpa rilis aplikasi',
    ];

    /**
     * @return array<string, array{label:string,group:string,icon:string,legacy:string,deploy:?array{0:string,1:string}}>
     */
    public static function all(): array
    {
        return [
            'frontend' => [
                'label' => 'Frontend React (internal)',
                'group' => 'internal',
                'icon' => 'fa-desktop',
                'legacy' => 'Release Frontend',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseUiController', 'frontend'],
            ],
            'backend' => [
                'label' => 'Backend Lumen (v3)',
                'group' => 'internal',
                'icon' => 'fa-server',
                'legacy' => 'Release Backend',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseBackendController', 'backend'],
            ],
            'frontend_ppi' => [
                'label' => 'Frontend PPI',
                'group' => 'ppi',
                'icon' => 'fa-window-restore',
                'legacy' => 'Release Frontend Portal Pelanggan Intilab (PPI)',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleasePortalCustomerController', 'releaseFrontendPpi'],
            ],
            'backend_ppi' => [
                'label' => 'Backend PPI',
                'group' => 'ppi',
                'icon' => 'fa-database',
                'legacy' => 'Release Backend Portal Pelanggan Intilab (PPI)',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleasePortalCustomerController', 'releaseBackendPpi'],
            ],
            'mobile_ppi' => [
                'label' => 'Mobile PPI',
                'group' => 'ppi',
                'icon' => 'fa-mobile-alt',
                'legacy' => 'Release Mobile Portal Pelanggan Intilab (PPI)',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleasePortalCustomerController', 'releaseMobilePpi'],
            ],
            'portal' => [
                'label' => 'Portal Customer',
                'group' => 'portal_web',
                'icon' => 'fa-building',
                'legacy' => 'Release Portal Customer',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleasePortalCustomerController', 'portalCustomer'],
            ],
            'website' => [
                'label' => 'Website',
                'group' => 'marker',
                'icon' => 'fa-flag',
                'legacy' => '',
                'deploy' => null,
                'marker_only' => true,
            ],
            'fdl' => [
                'label' => 'Apps FDL',
                'group' => 'field',
                'icon' => 'fa-clipboard-list',
                'legacy' => 'Release Apps Fdl',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseAppsFdlController', 'appsFdl'],
            ],
            'tc_app' => [
                'label' => 'Apps TC',
                'group' => 'field',
                'icon' => 'fa-flask',
                'legacy' => 'Release Apps TC',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseAppsTcController', 'appsTc'],
            ],
            'tc_verifikasi' => [
                'label' => 'Apps TC Verifikasi',
                'group' => 'field',
                'icon' => 'fa-check-double',
                'legacy' => 'Release Apps TC Verifikasi',
                'deploy' => null,
            ],
            'analyst_app' => [
                'label' => 'Apps Analyst',
                'group' => 'field',
                'icon' => 'fa-chart-bar',
                'legacy' => 'Release Apps Analyst',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseAppsAnalystController', 'appsAnalyst'],
            ],
            'sar' => [
                'label' => 'Apps SAR',
                'group' => 'field',
                'icon' => 'fa-bolt',
                'legacy' => 'Release Apps Sar',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseAppsSarController', 'appsSar'],
            ],
            'attendance' => [
                'label' => 'Attendance',
                'group' => 'ops',
                'icon' => 'fa-user-clock',
                'legacy' => 'Release Attendance',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseAttendanceController', 'attendance'],
            ],
            'backend_att' => [
                'label' => 'Backend Attendance',
                'group' => 'ops',
                'icon' => 'fa-hdd',
                'legacy' => 'Release Backend Attendance',
                'deploy' => ['App\\Http\\Controllers\\api\\ReleaseBackendAttendanceController', 'backend'],
            ],
            'verifikasi_lab' => [
                'label' => 'Verifikasi Lab',
                'group' => 'ops',
                'icon' => 'fa-microscope',
                'legacy' => 'Release Verifikasi Lab',
                'deploy' => null,
            ],
            'none' => [
                'label' => 'Tidak merilis aplikasi',
                'group' => 'skip',
                'icon' => 'fa-ban',
                'legacy' => '',
                'deploy' => null,
            ],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function normalizeKey(string $channel): string
    {
        $aliases = ['mobile' => 'mobile_ppi'];

        return $aliases[$channel] ?? $channel;
    }

    public static function get(string $channel): ?array
    {
        return self::all()[self::normalizeKey($channel)] ?? null;
    }

    public static function label(string $channel): string
    {
        return self::get($channel)['label'] ?? $channel;
    }

    public static function isValid(string $channel): bool
    {
        return isset(self::all()[self::normalizeKey($channel)]);
    }

    public static function isMarkerOnly(string $channel): bool
    {
        $meta = self::get($channel);

        return !empty($meta['marker_only']);
    }

    public static function isDeployable(string $channel): bool
    {
        $meta = self::get($channel);
        if (!$meta || empty($meta['deploy']) || !is_array($meta['deploy'])) {
            return false;
        }
        [$class, $method] = $meta['deploy'];

        return class_exists($class) && method_exists($class, $method);
    }

    public static function deployTarget(string $channel): ?array
    {
        if (!self::isDeployable($channel)) {
            return null;
        }

        return self::get($channel)['deploy'];
    }

    /**
     * @param mixed $raw
     * @return string[]
     */
    public static function sanitize($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = preg_split('/[,\s]+/', $raw) ?: [];
            }
        }
        if (!is_array($raw)) {
            $raw = [];
        }

        $keys = [];
        foreach ($raw as $item) {
            $key = self::normalizeKey(trim((string) $item));
            if ($key === '' || !isset(self::all()[$key])) {
                continue;
            }
            $keys[$key] = $key;
        }

        $keys = array_values($keys);
        if (in_array('none', $keys, true)) {
            return ['none'];
        }

        return $keys;
    }

    public static function skipsRelease(array $channels): bool
    {
        return count($channels) === 1 && ($channels[0] ?? null) === 'none';
    }
}
