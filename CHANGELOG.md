# Release Notes

## [v2.0.0 - Unreleased](https://github.com/sadhasivam-ladybirdweb/faveo-license-client/compare/v1.0.0...development)

Breaking: see **Removed** and **Changed**. Requires PHP 8.3.

### Added

- `License::updates()` / `License::updates(fresh: true)`: one signed call (`POST /api/updates`) lists newer releases for the product and every add-on, the add-ons to install and the ones to buy. Signed over `product_id|license_code|root_url|data`; refused when `issued_at` is more than a day off or `v` is newer than this client reads. The last good list is kept for good, fresh for a day; a failed call is remembered for an hour. Cached per product and licence code, cleared on install/uninstall.
- `License::newer($addon, $current, $channel)`, `installableAddons()`, `purchasableAddons()` (http/https `buy_url` only): read from `updates()`; the first two fall back to the old calls on older billing.
- `License::addonAllowed($addon)`, `updatesAllowed($addon)`, `addonLicenseCode($addon)`: the plugin rules every product needed.
- `License::refresh()`: ask billing now, at most once a minute.
- CLOUD mode: `License::accept()` stores the records billing pushes; the app never calls billing.
- Billing's record: `renew_after` / `valid_until` decide renewal and how long it holds offline; `version` refuses older (replayed) records; `kid` + `previous_public_keys` allow a key change (records, update lists, archives and update files).
- Billing's signed `status` (`active` | `suspended` | `cancelled` | `expired`; absent = `active`) sets the state in every mode, also from the cache and never covered by grace.
- `Updater::available($current, $releaseType)`: public versions newer than `$current` on the release channel (now deprecated, see below).
- `Updater::plugins($licenseCode)`: the add-ons the licence's customer can install, from `/api/licensedPlugins` (now deprecated, see below).
- `license:uninstall`; `license:install` replaces a tampered licence instead of refusing with "already installed".
- Upgrading from the old licence scripts: `migrate` activates the licences left in `faveo_license` / `plugin_license` once; `license:import-legacy` retries it.
- `Reply::ok()`: billing answered `notification_operation_ok`.

### Changed

- A licence answer, licence file or push without a valid signed entitlements block is never trusted (online: treated like a bad signature, so grace on the cached record; a file without one is refused). No more "allow everything" when billing sends no block.
- `public_key` is required in every mode.
- `root_ip` / `nameservers` DNS checks run only before a billing call, never on a cached `verify()`; `configErrors()` does no I/O.
- Once grace is used up, `verify()` still asks billing at most every `retry_minutes`.
- The licence expiry date is checked on cached answers too.
- The installed version comes from `updates.current_version` (add-ons: their `version`) and is sent as `version_number` on every check; `report_version` is deprecated and read only when that is unset.
- `license:update-check` lists the newer versions from `updates()`.
- `FileStore` locks the file around each write, so two rows saved at once never drop each other.
- `Updater::versions()`, `available()`, `version()` and `plugins()` are deprecated in favour of `updates()`; kept as the fallback for older billing. Their replies are not Ed25519-signed (the docs said they were).

### Removed

- `Entitlements::unrestricted()` and `Entitlements::present()`: every record is billing's signed block.
- `License::name()`.
- `Updater::queries()` and `UpdateApplied::$queries`: billing has no `/api/fetchQuery`; database changes ship as Laravel migrations.

### Fixed

- Update API replies read the data from the body when billing sends no `notification_data` header, so `versions()` and `version()` return billing's data.
- When billing refuses a download (e.g. `notification_version_not_found`), `apply()` now reports billing's reason instead of `archive_unsigned`.
- Billing's licence refusals (`notification_domain_in_use`, `notification_domain_required`, `notification_invalid_ip`, `notification_host_banned`, `notification_license_not_found`, `notification_license_limit`, `notification_installation_not_found`, `notification_invalid_signature`, `notification_product_not_found`, `notification_product_inactive`, `notification_unknown_error`) now have their own message instead of the generic "not valid for this installation".
- The package loads its migrations, so a plain `php artisan migrate` creates `license_cache` as documented.

## v1.0.0 - 2026-09-25

First release. Replaces the `apl_*` / `aus_*` scripts and `newScript`, and speaks billing's existing API.

- FILE (signed `license.json`) and DATABASE (online) licensing with a sealed cache row.
- DATABASE mode grace period with a retry throttle; refusals are cached and never covered by grace.
- Entitlements: features, limits and expiry dates, signed by billing; deny-by-default once billing sends them.
- Safe updates: Ed25519-signed archives, zip inspection, backup + automatic rollback, self-protection in vendor/, update lock.
- Product identity file: billing stamps server_url / product_id / product_key / public_key / mode at a path each application configures (`identity_file`); explicit config wins, salt is never read from it. `license_file` has no default either.
- Offline activation: `License::activationCode()` / `license:request` builds the code for billing's "Activate offline" page; `License::import()` / `license:import` installs an uploaded licence file only after fully verifying it.
- Offline updates: `license:update --file=` installs billing's signed update file (checks signature, product, licence, update period, downgrade) through the same backup/rollback pipeline. Online update commands refuse in FILE mode, and FILE mode makes no DNS lookups.
- `Status::needsActivation()`: true when a new licence file is needed (not activated, server or domain changed); clearer re-activation messages.
- Updates clear only the framework caches (config, route, view, event), never the application cache or cache-backed sessions.
- Plugins: discovered from billing's per-plugin identity files (`addons_discover`), installed and updated separately with their own backups (`--addon`), never inheriting the product's `replace_dirs`, one shared update lock.
- Laravel integration: facade, `license` / `license.feature` middleware, `@licensed`, artisan commands, events, migration, translations.
