<?php

declare(strict_types=1);

namespace Faveo\LicenseClient\Laravel\Facades;

use Faveo\LicenseClient\Laravel\LicenseManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Faveo\LicenseClient\Status status(string $addon = '')
 * @method static \Faveo\LicenseClient\Status for(string $addon)
 * @method static \Faveo\LicenseClient\Status verify(bool $force = false, string $addon = '')
 * @method static \Faveo\LicenseClient\Status refresh(string $addon = '')
 * @method static \Faveo\LicenseClient\Status accept(string $licenseCode, string $rootUrl, string $json, string $signature, string $addon = '')
 * @method static \Faveo\LicenseClient\Status install(string $email, string $licenseCode, string $addon = '', ?string $rootUrl = null)
 * @method static string activationCode(string $licenseCode, string $addon = '', ?string $rootUrl = null)
 * @method static \Faveo\LicenseClient\Status import(string $contents, string $addon = '', ?string $rootUrl = null)
 * @method static array<string, \Faveo\LicenseClient\Status> importLegacy(string $table = 'faveo_license', string $pluginTable = 'plugin_license')
 * @method static void uninstall(string $addon = '')
 * @method static bool ok(string $addon = '')
 * @method static bool allows(string $feature, string $addon = '')
 * @method static int|null limit(string $name, string $addon = '')
 * @method static string|null value(string $name, string $addon = '')
 * @method static bool withinLimit(string $name, int $count, string $addon = '')
 * @method static \DateTimeImmutable|null expiresAt(string $name, string $addon = '')
 * @method static string message(\Faveo\LicenseClient\Status $status)
 * @method static string text(string $key)
 * @method static \Faveo\LicenseClient\License license(string $addon = '')
 * @method static \Faveo\LicenseClient\Updater\Updater updater(string $addon = '', array<string, mixed> $with = [])
 * @method static array<string, mixed>|null updates(bool $fresh = false)
 * @method static bool addonAllowed(string $addon)
 * @method static bool updatesAllowed(string $addon = '')
 * @method static string|null addonLicenseCode(string $addon)
 * @method static list<array<string, mixed>> newer(string $addon, string $current, string $channel = 'official')
 * @method static list<array<string, mixed>> installableAddons(bool $fresh = false)
 * @method static list<array<string, mixed>>|null purchasableAddons(bool $fresh = false)
 * @method static string|null addonForProduct(int $productId)
 * @method static string|null installedVersion(string $addon = '')
 *
 * @see LicenseManager
 */
final class License extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return LicenseManager::class;
    }
}
