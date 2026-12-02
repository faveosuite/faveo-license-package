<?php

declare(strict_types=1);

use Faveo\LicenseClient\Http\Network;
use Faveo\LicenseClient\Http\Response;
use Faveo\LicenseClient\Laravel\LicenseManager;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('license-client.mode', 'DATABASE');
    config()->set('license-client.root_url', 'https://helpdesk.test');
    config()->set('license-client.updates.current_version', '4.9');
    config()->set('license-client.addons.calendar', ['product_id' => 12, 'version' => '1.0']);
    $this->app->instance(Network::class, $this->billing);
    $this->features = ['sla'];
    $this->expires = [];
    $reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['features' => $this->features, 'expires' => $this->expires]));
    $this->billing->on('/api/licenseInstall', $reply);
    $this->billing->on('/api/licenseVerify', $reply);
    $this->data = ['v' => 1, 'products' => [], 'plugins' => []];
    $this->list = fn (): array => $this->data + ['issued_at' => gmdate(DATE_ATOM, $this->billing->now)];
    $this->billing->on('/api/updates', function (array $f) {
        $list = (string) json_encode(($this->list)());

        return new Response([], (string) json_encode([
            'v' => 1, 'data' => $list, 'signature' => $this->billing->sign($f['product_id'].'|'.$f['license_code'].'|'.$f['root_url'].'|'.$list),
        ]));
    });
    $this->manager = $this->app->make(LicenseManager::class);
    $this->manager->install('a@b.test', 'MAIN-1');
    $this->updateCalls = fn (): array => array_values(array_filter($this->billing->requests, fn ($r) => str_ends_with($r['url'], '/api/updates')));
});

it('asks billing once a day for every add-on with its version, and serves the cached list in between', function () {
    expect($this->manager->updates())->toBe(($this->list)())
        ->and($this->manager->updates())->not->toBeNull()
        ->and(($this->updateCalls)())->toHaveCount(1); // the second came from the cache

    expect(($this->updateCalls)()[0]['fields']['installed'])->toBe([12 => '1.0']);

    $this->manager->updates(fresh: true); // the "check for updates" button
    expect(($this->updateCalls)())->toHaveCount(2);

    $this->travel(25)->hours();
    $this->manager->updates();
    expect(($this->updateCalls)())->toHaveCount(3);
});

it('keeps the last good list while billing is down, asking again at most once an hour', function () {
    $this->manager->updates();
    $this->billing->down = true;
    $this->travel(2)->days();

    expect($this->manager->updates())->toBe(($this->list)())
        ->and($this->manager->updates())->toBe(($this->list)())
        ->and(($this->updateCalls)())->toHaveCount(2); // the failure is remembered: no second call

    $this->travel(61)->minutes();
    $this->manager->updates();
    expect(($this->updateCalls)())->toHaveCount(3);
});

it('never serves one licence\'s list to another', function () {
    $this->data['plugins'] = [['product_id' => 12]];
    $this->manager->updates();
    $this->manager->uninstall();
    expect($this->manager->updates())->toBeNull();

    $this->data['plugins'] = [];
    $this->manager->install('a@b.test', 'MAIN-2');
    expect($this->manager->updates()['plugins'] ?? null)->toBe([])
        ->and(($this->updateCalls)())->toHaveCount(2);
});

it('sends the one installed-version key as version_number, report_version only as the old fallback', function () {
    config()->set('license-client.addons.calendar.report_version', 'v9');
    $this->manager->install('a@b.test', 'CAL-1', 'calendar');
    $sent = array_column(array_column(array_filter($this->billing->requests, fn ($r) => str_ends_with($r['url'], '/api/licenseInstall')), 'fields'), 'version_number');
    expect($sent)->toBe(['4.9', '1.0']);

    config()->set('license-client.updates.current_version', null);
    config()->set('license-client.report_version', '4.8');
    $this->manager->uninstall();
    $this->app->forgetScopedInstances();
    $this->app->make(LicenseManager::class)->install('a@b.test', 'MAIN-1');
    expect(end($this->billing->requests)['fields']['version_number'])->toBe('4.8');
});

it('allows an add-on by the main record\'s features, else by a licence of its own', function () {
    config()->set('license-client.addons.calendar.features', ['calendar']);
    config()->set('license-client.addons.chat', ['product_id' => 13]); // no features: its own licence decides
    $m = $this->manager;

    expect($m->addonAllowed('calendar'))->toBeFalse()
        ->and($m->addonAllowed('chat'))->toBeFalse()
        ->and($m->addonAllowed('nope'))->toBeFalse();

    $m->install('a@b.test', 'MAIN-1', 'calendar'); // old installs registered plugins with the main code
    $m->install('a@b.test', 'CHAT-1', 'chat');
    expect($m->addonAllowed('calendar'))->toBeFalse()
        ->and($m->addonAllowed('chat'))->toBeTrue();

    $m->uninstall('calendar');
    $m->install('a@b.test', 'CAL-1', 'calendar'); // bought on its own order
    expect($m->addonAllowed('calendar'))->toBeTrue();

    $m->uninstall('calendar');
    $this->features = ['sla', 'calendar'];
    $m->refresh();
    expect($m->addonAllowed('calendar'))->toBeTrue();
});

it('allows updates while the update period runs; an add-on without its own licence follows the main one', function () {
    $this->expires = ['updates' => '2000-01-01'];
    $this->manager->uninstall();
    $this->manager->install('a@b.test', 'MAIN-1');

    expect($this->manager->updatesAllowed())->toBeFalse()
        ->and($this->manager->updatesAllowed('calendar'))->toBeFalse()
        ->and($this->manager->addonLicenseCode('calendar'))->toBe('MAIN-1');

    $this->expires = [];
    $this->manager->install('a@b.test', 'CAL-1', 'calendar');
    expect($this->manager->updatesAllowed('calendar'))->toBeTrue()
        ->and($this->manager->updatesAllowed())->toBeFalse()
        ->and($this->manager->addonLicenseCode('calendar'))->toBe('CAL-1');
});

it('lists newer public releases per channel, oldest first', function () {
    $row = fn (string $v, string $type = 'official', bool $private = false): array => ['version' => $v, 'release_type' => $type, 'is_private' => $private];
    $this->data['products'] = [
        ['product_id' => 7, 'versions' => [$row('v4.12.0', 'beta'), $row('v4.10.0'), $row('v4.13.0', private: true), $row('v4.11.0', 'pre_release'), $row('v4.8.0')]],
        ['product_id' => 12, 'versions' => [$row('1.1')]],
    ];
    $versions = fn (array $rows): array => array_column($rows, 'version');

    expect($versions($this->manager->newer('', 'v4.9')))->toBe(['v4.10.0'])
        ->and($versions($this->manager->newer('', '4.9', 'pre_release')))->toBe(['v4.10.0', 'v4.11.0'])
        ->and($versions($this->manager->newer('', '4.9', 'beta')))->toBe(['v4.10.0', 'v4.11.0', 'v4.12.0'])
        ->and($versions($this->manager->newer('calendar', '1.0')))->toBe(['1.1']);

    $this->artisan('license:update-check')->expectsOutputToContain('v4.12.0')->assertSuccessful();
    expect(array_filter($this->billing->requests, fn ($r) => str_ends_with($r['url'], '/api/getAllVersions')))->toBe([]);
});

it('falls back to the old versions call on billing without /api/updates', function () {
    config()->set('license-client.updates.product_key', 'KEY');
    config()->set('license-client.updates.install_dir', tempDir());
    $this->billing->on('/api/updates', fn () => new Response([], '', 'HTTP 404'));
    $this->billing->on('/api/getAllVersions', fn () => $this->billing->updateReply('KEY', 7, data: ['product_versions' => [['version' => 'v5.0.0']]]));

    expect(array_column($this->manager->newer('', '4.9'), 'version'))->toBe(['v5.0.0']);
});

it('lists the add-ons to install, and the ones to buy with http(s) links only', function () {
    expect($this->manager->purchasableAddons())->toBeNull(); // billing sent no purchasable list

    $this->data['plugins'] = [['product_id' => 12, 'product_name' => 'Calendar'], 'junk'];
    $this->data['purchasable'] = [
        ['product_id' => 13, 'buy_url' => 'https://billing.test/buy/13'],
        ['product_id' => 14, 'buy_url' => 'javascript:alert(1)'],
        ['product_id' => 15, 'buy_url' => 'ftp://billing.test/15'],
        ['product_id' => 16],
    ];

    expect($this->manager->installableAddons(fresh: true))->toBe([['product_id' => 12, 'product_name' => 'Calendar']])
        ->and(array_column((array) $this->manager->purchasableAddons(), 'product_id'))->toBe([13]);
});
