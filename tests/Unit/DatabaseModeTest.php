<?php

declare(strict_types=1);

use Faveo\LicenseClient\Http\Response;
use Faveo\LicenseClient\License;
use Faveo\LicenseClient\State;
use Faveo\LicenseClient\Store\FileStore;
use Faveo\LicenseClient\Tests\Support\FakeBilling;

const DAY = 86400;

beforeEach(function () {
    $this->billing = new FakeBilling;
    $this->store = new FileStore(tempDir().'/cache.json');
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok');
    $this->billing->on('/api/licenseInstall', fn (array $f) => ($this->reply)($f));
    $this->billing->on('/api/licenseVerify', fn (array $f) => ($this->reply)($f));
    $this->license = fn (array $over = []): License => new License(...$over + [
        'serverUrl' => 'https://billing.test',
        'productId' => 7,
        'salt' => 'a-long-random-salt-value',
        'store' => $this->store,
        'mode' => License::DATABASE,
        'publicKey' => $this->billing->publicKey,
        'rootUrl' => 'https://app.test',
        'network' => $this->billing,
        'clock' => $this->billing->clock(),
    ]);
    $this->verifyCalls = fn (): int => count(array_filter($this->billing->requests, fn ($r) => str_ends_with($r['url'], '/api/licenseVerify')));
});

it('installs online and verifies again only after `days`', function () {
    $license = ($this->license)();
    expect($license->install('a@b.test', 'CODE-1')->ok())->toBeTrue();

    $this->billing->now += 4 * DAY;
    expect($license->verify()->cached)->toBeTrue()->and(($this->verifyCalls)())->toBe(0);

    $this->billing->now += 2 * DAY;
    expect($license->verify()->cached)->toBeFalse()->and(($this->verifyCalls)())->toBe(1);
});

it('refuses a reply that is not signed by billing', function () {
    $this->reply = fn (array $f) => new Response(['notification_case' => 'notification_license_ok', 'notification_server_signature' => 'forged']);

    expect(($this->license)()->install('a@b.test', 'CODE-1')->case)->toBe('notification_invalid_response');
});

it('keeps working through an outage for grace_days, retrying at most every retry_minutes', function () {
    $license = ($this->license)();
    $license->install('a@b.test', 'CODE-1');
    $this->billing->now += 6 * DAY;
    $this->billing->down = true;

    $first = $license->verify();
    expect($first->state)->toBe(State::Grace)
        ->and($first->graceStarted)->toBeTrue()
        ->and($first->graceEndsAt?->getTimestamp())->toBe($this->billing->now + 7 * DAY);

    $calls = count($this->billing->requests);
    $this->billing->now += 30 * 60;
    $again = $license->verify();
    expect($again->state)->toBe(State::Grace)
        ->and($again->graceStarted)->toBeFalse()
        ->and(count($this->billing->requests))->toBe($calls); // throttled: no request

    $this->billing->now += 31 * 60;
    expect($license->verify()->state)->toBe(State::Grace)
        ->and(count($this->billing->requests))->toBe($calls + 1);

    $this->billing->now += 7 * DAY;
    expect($license->verify()->state)->toBe(State::Unreachable);

    // Grace used up: still at most one call per retry_minutes, never one per request.
    $calls = count($this->billing->requests);
    $this->billing->now += 30 * 60;
    expect($license->verify()->state)->toBe(State::Unreachable)
        ->and($license->verify()->cached)->toBeTrue()
        ->and(count($this->billing->requests))->toBe($calls);

    $this->billing->down = false;
    $this->billing->now += 31 * 60;
    expect($license->verify()->state)->toBe(State::Active);
});

it('never covers a definite refusal with grace, and caches it', function () {
    $license = ($this->license)();
    $license->install('a@b.test', 'CODE-1');
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_suspended');

    expect($license->verify(force: true)->state)->toBe(State::Suspended);
    $calls = ($this->verifyCalls)();
    expect($license->verify()->state)->toBe(State::Suspended)->and(($this->verifyCalls)())->toBe($calls);

    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok');
    $this->billing->now += 61 * 60;
    expect($license->verify()->state)->toBe(State::Active);
});

it('grace can be switched off', function () {
    $license = ($this->license)(['graceDays' => 0]);
    $license->install('a@b.test', 'CODE-1');
    $this->billing->down = true;

    expect($license->verify(force: true)->state)->toBe(State::Unreachable);
});

it('trusts only entitlements signed by billing for this licence', function () {
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['features' => ['sla'], 'limits' => ['agents' => 10]]));
    $license = ($this->license)();
    $status = $license->install('a@b.test', 'CODE-1');
    expect($status->allows('sla'))->toBeTrue()->and($status->limit('agents'))->toBe(10);

    // cached entitlements survive into grace
    $this->billing->down = true;
    expect($license->verify(force: true)->allows('sla'))->toBeTrue();
});

it('treats tampered or replayed entitlements as an invalid response', function (Closure $tamper) {
    $license = ($this->license)();
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['features' => ['sla']]));
    $license->install('a@b.test', 'CODE-1');
    $this->reply = function (array $f) use ($tamper) {
        return $this->billing->licenceReply($f, 'notification_license_ok', $tamper($this->billing->entitlements($f, ['features' => ['sla']]), $f));
    };

    $status = $license->verify(force: true);
    expect($status->state)->toBe(State::Grace)->and($status->allows('sla'))->toBeTrue() // only what was cached
        ->and($status->allows('everything'))->toBeFalse();
})->with([
    'edited block' => [fn (array $e) => ['entitlements' => str_replace('sla', 'everything', $e['entitlements'])] + $e],
    'no signature' => [fn (array $e) => ['entitlements' => $e['entitlements']]],
    'other licence' => [fn (array $e, array $f) => (new FakeBilling)->entitlements(['license_code' => 'OTHER'] + $f, ['features' => ['sla']])],
]);

it('refuses a stale (replayed) block even with a valid signature', function () {
    $license = ($this->license)();
    $license->install('a@b.test', 'CODE-1');
    $this->reply = function (array $f) {
        $now = $this->billing->now;
        $this->billing->now -= 3 * DAY;
        $block = $this->billing->entitlements($f, ['features' => ['everything']]);
        $this->billing->now = $now;

        return $this->billing->licenceReply($f, 'notification_license_ok', $block);
    };

    expect($license->verify(force: true)->state)->toBe(State::Grace);
});

it('sends the add-on name on install and keeps add-on rows apart', function () {
    $addon = ($this->license)(['pluginName' => 'Calendar', 'productId' => 12]);
    $addon->install('a@b.test', 'CAL-1');

    expect($this->billing->requests[0]['fields']['isPlugin'])->toBe('Calendar')
        ->and($this->store->get('Calendar'))->not->toBeNull()
        ->and($this->store->get(''))->toBeNull();
});

it('never trusts a licence-ok answer without a signed record (no "allow everything" fallback)', function () {
    $license = ($this->license)();
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', record: false);

    expect($license->install('a@b.test', 'CODE-1')->case)->toBe('notification_invalid_response');

    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['features' => ['sla']]));
    $license->install('a@b.test', 'CODE-1');
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', record: false);
    $status = $license->verify(force: true);
    expect($status->state)->toBe(State::Grace)->and($status->allows('reports'))->toBeFalse();
});

it('needs the public key in every mode', function () {
    expect(($this->license)(['publicKey' => null])->configErrors())->toContain('config_invalid_public_key');
});

it('follows the status billing signs into the record, also from the cache', function (string $signed, State $state) {
    $license = ($this->license)();
    $license->install('a@b.test', 'CODE-1');
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['features' => ['sla'], 'status' => $signed]));

    $status = $license->verify(force: true);
    expect($status->state)->toBe($state)->and($status->allows('sla'))->toBeFalse();

    $calls = ($this->verifyCalls)();
    expect($license->verify()->state)->toBe($state)->and(($this->verifyCalls)())->toBe($calls);

    $this->billing->down = true; // never covered by grace
    $this->billing->now += 30 * DAY;
    expect($license->verify()->state)->toBe($state);
})->with([
    'suspended' => ['suspended', State::Suspended],
    'cancelled' => ['cancelled', State::Cancelled],
    'expired' => ['expired', State::Expired],
]);

it('does not install a record billing signed as suspended', function () {
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['status' => 'suspended']));
    $license = ($this->license)();

    expect($license->install('a@b.test', 'CODE-1')->state)->toBe(State::Suspended)
        ->and($license->licenseCode())->toBeNull();
});

it('stops on the licence end date even between checks', function () {
    $end = gmdate('Y-m-d', $this->billing->now + DAY);
    $this->reply = fn (array $f) => $this->billing->licenceReply($f, 'notification_license_ok', $this->billing->entitlements($f, ['expires' => ['license' => $end]]));
    $license = ($this->license)();
    $license->install('a@b.test', 'CODE-1');

    $this->billing->now += 2 * DAY + 1; // before the next check (days = 5)
    $status = $license->verify();
    expect($status->cached)->toBeTrue()->and($status->state)->toBe(State::Expired);
});

it('checks the DNS pins only when it calls billing, never on a cached check', function () {
    ($this->license)()->install('a@b.test', 'CODE-1');
    $pinned = ($this->license)(['rootIp' => '198.51.100.1']);

    expect($pinned->configErrors())->toBe([])
        ->and($pinned->verify()->ok())->toBeTrue();

    $status = $pinned->verify(force: true);
    expect($status->state)->toBe(State::Misconfigured)->and($status->errors)->toBe(['config_ip_mismatch'])
        ->and(($this->verifyCalls)())->toBe(0);
});

it('sends the installed version with every check, and no separate version call', function () {
    $license = ($this->license)(['version' => '4.10.0']);
    $license->install('a@b.test', 'CODE-1');
    $license->verify(force: true);

    $checks = array_values(array_filter($this->billing->requests, fn ($r) => str_contains($r['url'], '/api/license')));
    expect(array_column(array_column($checks, 'fields'), 'version_number'))->toBe(['4.10.0', '4.10.0'])
        ->and(array_filter($this->billing->requests, fn ($r) => str_contains($r['url'], 'update-latest-version')))->toBe([]);
});

it('reads billing\'s signed update list and refuses a forged one', function () {
    $license = ($this->license)(['version' => '4.9']);
    $license->install('a@b.test', 'CODE-1');
    $list = (string) json_encode(['v' => 1, 'issued_at' => gmdate(DATE_ATOM, $this->billing->now), 'products' => [['product_id' => 7, 'installed' => '4.9', 'latest' => '4.10', 'versions' => [['version' => '4.10']]]], 'plugins' => []]);
    $signature = $this->billing->sign('7|CODE-1|https://app.test|'.$list);
    $this->billing->on('/api/updates', fn (array $f) => new Response([], (string) json_encode(['v' => 1, 'data' => $list, 'signature' => $signature])));

    $updates = $license->updates([12 => '1.0']);
    expect($updates['products'][0]['latest'])->toBe('4.10');
    $sent = end($this->billing->requests)['fields'];
    expect($sent['installed'])->toBe([12 => '1.0'])->and($sent['version_number'])->toBe('4.9');

    $this->billing->on('/api/updates', fn (array $f) => new Response([], (string) json_encode(['v' => 1, 'data' => $list, 'signature' => base64_encode(str_repeat('x', 64))])));
    expect($license->updates())->toBeNull(); // not signed by billing: never trusted
});

it('refuses a stale update list and one in a newer format', function (array $over) {
    $license = ($this->license)();
    $license->install('a@b.test', 'CODE-1');
    $list = (string) json_encode($over + ['v' => 1, 'issued_at' => gmdate(DATE_ATOM, $this->billing->now), 'products' => [], 'plugins' => []]);
    $this->billing->on('/api/updates', fn (array $f) => new Response([], (string) json_encode(['v' => 1, 'data' => $list, 'signature' => $this->billing->sign('7|CODE-1|https://app.test|'.$list)])));

    expect($license->updates())->toBeNull();
})->with([
    'issued 3 days ago' => [['issued_at' => gmdate(DATE_ATOM, time() - 3 * DAY)]],
    'issued 3 days ahead' => [['issued_at' => gmdate(DATE_ATOM, time() + 3 * DAY)]],
    'no issued_at' => [['issued_at' => null]],
    'newer format' => [['v' => 2]],
]);

it('asks for no updates outside DATABASE mode', function () {
    expect(($this->license)(['mode' => License::FILE, 'licenseFile' => tempDir().'/license.json'])->updates())->toBeNull()
        ->and(array_filter($this->billing->requests, fn ($r) => str_contains($r['url'], '/api/updates')))->toBe([]);
});
