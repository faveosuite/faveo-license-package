# Updates

Every update, online or offline, goes through the same safe steps:

1. Verify the licence.
2. Verify Faveo Invoicing's **signature** on the update.
3. Inspect the zip. It refuses `../` paths, absolute paths, symlinks and archives over `max_archive_mb`.
4. Check free disk space and file permissions.
5. **Back up** the files it will overwrite, and move each `replace_dirs` directory aside.
6. Run `artisan down`, then extract.
7. Run `migrate --force`, clear the config, route, view and event caches, then `artisan up`. The application cache is not touched.

## When something fails

- **Extraction fails:** the backup is restored automatically and the app comes back up.
- **A migration fails:** the files are *not* rolled back, because the database may already be half migrated. The app stays in maintenance mode. Fix the problem, or run `php artisan license:rollback`.
- **The database is never backed up by the package.** Back it up yourself before updating, for example in your update screen or in the command that runs the update.
- **Two updates can't run at once**, and this package's own directory is never removed by `replace_dirs`.

## Offline licence: update from a file

The customer downloads the update file from Faveo Invoicing and installs it:

```bash
php artisan license:update --file=myproduct-v9.2.0-offline.zip
```

It is refused unless:

- it is signed by Faveo Invoicing,
- it is for this product and made for **this customer's licence**,
- the version was released within the licence's update period (versions released before the period ended still install after it ends),
- it isn't older than `updates.current_version` (use `--force` to downgrade on purpose).

## Online licence: update from Faveo Invoicing

```bash
php artisan license:update-check    # newer versions, and the update period
php artisan license:update v9.2.0   # download and install
```

### Showing "update available" in your app

One call covers the product and every add-on, so every screen should read it:

```php
$updates = License::updates();            // cached for a day; License::updates(fresh: true) asks now
// null = never got an answer. Otherwise:
// products: one row per product/add-on your licence unlocks — installed, latest, and versions[]
//           (only the ones newer than what you run, highest first: version, title, description,
//           release_type, is_private, dependencies, released_at)
// plugins:  add-ons the licence may still install (product_id, name, key, version, path, dependency)
```

It sends each configured add-on's installed version and the product's own (`version_number`), and
trusts only an answer signed by billing's key, issued within a day, in a format it knows. The last
good list is kept for good and served while billing can't be reached; after a failed call billing
isn't asked again for an hour (unless `fresh`). The cache is per licence code. `DATABASE` mode only.

For one product or add-on:

```php
$newer = License::newer('', config('app.version'), 'official'); // or 'pre_release', 'beta'; 'calendar' for an add-on
// [] = up to date. Otherwise the public versions newer than yours, oldest first.

$allowed = License::updatesAllowed();   // valid licence and the update period hasn't ended
```

On billing without `/api/updates`, `newer()` and `installableAddons()` fall back to the old
`Updater::available()` / `plugins()` calls (deprecated, kept only for that). In `FILE` mode, updates
come from the update file.

## After an update

Database changes ship as normal Laravel migrations in the update. `migrate --force` runs them (`updates.run_migrations`). `UpdateApplied` fires when everything is done, with the new `$version`. See [Events](events.md).

## Updating from your own code

Run updates from a queued job or the command line, **not** inside a web request: large archives take time, and the app goes into maintenance mode partway through.

The artisan commands are thin wrappers around `UpdateRunner`, which does the licence gate, maintenance mode, migrations, cache clearing and events:

```php
use Faveo\LicenseClient\Laravel\UpdateRunner;
use Faveo\LicenseClient\Updater\UpdateException;

class InstallUpdate implements ShouldQueue
{
    public function __construct(public string $version) {}

    public function handle(UpdateRunner $runner): void
    {
        try {
            $runner->run($this->version);                  // online: download and install
            // $runner->runFile($path, force: false);      // offline: install an uploaded update file
        } catch (UpdateException $e) {
            report($e);   // $e->rolledBack tells you if the files were restored
        }
    }
}
```

- `$runner->rollback()` restores the latest backup.
- `License::updater()->backups()` lists the backups, newest first.
- `UpdateApplied` and `UpdateFailed` fire either way, so one listener covers both the command line and queued updates.
