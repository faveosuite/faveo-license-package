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
    $this->billing->on('/api/licenseInstall', fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok'));
    $this->list = (string) json_encode(['v' => 1, 'products' => [], 'plugins' => []]);
    $this->billing->on('/api/updates', fn (array $f) => new Response([], (string) json_encode([
        'v' => 1, 'data' => $this->list, 'signature' => $this->billing->sign($f['product_id'].'|'.$f['license_code'].'|'.$f['root_url'].'|'.$this->list),
    ])));
    $this->manager = $this->app->make(LicenseManager::class);
    $this->manager->install('a@b.test', 'MAIN-1');
    $this->updateCalls = fn (): array => array_values(array_filter($this->billing->requests, fn ($r) => str_ends_with($r['url'], '/api/updates')));
});

it('asks billing once a day for every add-on with its version, and serves the cached list in between', function () {
    expect($this->manager->updates())->toBe(['v' => 1, 'products' => [], 'plugins' => []])
        ->and($this->manager->updates())->not->toBeNull()
        ->and(($this->updateCalls)())->toHaveCount(1); // the second came from the cache

    expect(($this->updateCalls)()[0]['fields']['installed'])->toBe([12 => '1.0']);

    $this->manager->updates(fresh: true); // the "check for updates" button
    expect(($this->updateCalls)())->toHaveCount(2);
});

it('keeps the last good list while billing is down', function () {
    $this->manager->updates();
    $this->billing->down = true;

    expect($this->manager->updates(fresh: true))->toBe(['v' => 1, 'products' => [], 'plugins' => []]);
});
