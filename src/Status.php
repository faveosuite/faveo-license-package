<?php

declare(strict_types=1);

namespace Faveo\LicenseClient;

use DateTimeImmutable;

/**
 * Result of License::install() / verify(). Check $state in code; show a message looked up by $case.
 */
final class Status
{
    /**
     * @param  string  $case  stable notification_* / config_* code (translation key)
     * @param  list<string>  $errors  config_* / input_* codes when state is Misconfigured or input was refused
     * @param  string  $serverText  billing's own human text, if it sent one
     * @param  array<mixed>  $data  diagnostics only, not a stable API: the signed licence file's fields
     *                              (FILE), billing's notification_data (DATABASE), or {error} when the
     *                              cache couldn't be written. Read licence facts from $entitlements.
     */
    public function __construct(
        public readonly State $state,
        public readonly string $case,
        public readonly Entitlements $entitlements,
        public readonly ?DateTimeImmutable $checkedAt = null,
        public readonly ?DateTimeImmutable $graceEndsAt = null,
        public readonly bool $graceStarted = false,   // true only on the check that entered grace
        public readonly bool $cached = false,         // answered from the cache row, no full check
        public readonly array $errors = [],
        public readonly string $serverText = '',
        public readonly array $data = [],
    ) {}

    public function ok(): bool
    {
        return $this->state->ok();
    }

    /**
     * True when the fix is a new licence file for this installation (offline licence): not
     * activated yet, the server changed, or the domain changed. Show the activation code then.
     */
    public function needsActivation(): bool
    {
        return $this->state === State::NotInstalled
            || in_array($this->case, ['notification_invalid_machine', 'notification_invalid_domain'], true);
    }

    public function allows(string $feature): bool
    {
        return $this->ok() && $this->entitlements->allows($feature);
    }

    /** 0 when the licence is not valid, null = unlimited. */
    public function limit(string $name): ?int
    {
        return $this->ok() ? $this->entitlements->limit($name) : 0;
    }

    /** A select / text choice; null when the licence is not valid or the value isn't set. */
    public function value(string $name): ?string
    {
        return $this->ok() ? $this->entitlements->value($name) : null;
    }

    public function withinLimit(string $name, int $count): bool
    {
        $limit = $this->limit($name);

        return $limit === null || $count <= $limit;
    }

    public function expiresAt(string $name): ?DateTimeImmutable
    {
        return $this->entitlements->expiresAt($name);
    }
}
