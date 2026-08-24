<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Process-wide state for the shared test tenant database.
 *
 * This lives in its own class rather than as static properties on
 * SetUpsTenantDatabase because PHP gives each class that uses a trait its own
 * copy of the trait's static properties. Provisioning must happen once per test
 * process, not once per test class.
 */
final class SharedTenantDatabase
{
    /**
     * Whether the shared tenant database has been created and migrated.
     */
    public static bool $provisioned = false;

    /**
     * Tenant databases that already existed when the suite started.
     *
     * The test suite shares a PostgreSQL instance with local development, so
     * these must never be dropped - they belong to the developer's own tenants.
     *
     * @var array<int, string>
     */
    public static array $preexisting = [];

    /**
     * Reset the recorded state. Intended for use by tests of this helper.
     */
    public static function reset(): void
    {
        self::$provisioned = false;
        self::$preexisting = [];
    }
}
