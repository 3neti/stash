<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Tenant;
use App\Services\Tenancy\TenancyService;
use App\Tenancy\TenantConnectionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\SharedTenantDatabase;

/**
 * Sets up a tenant database for multi-tenant tests.
 *
 * This trait:
 * - Uses RefreshDatabase to ensure clean state
 * - Configures both 'central' and 'tenant' connections to use transactions
 * - Provisions ONE shared tenant database per test process
 * - Initialises tenant context for every test
 *
 * Why one shared database rather than one per test: PostgreSQL cannot run
 * CREATE DATABASE inside a transaction, so createTenantDatabase() commits any
 * open transaction before issuing it. RefreshDatabase calls
 * afterRefreshingDatabase() on every test and *after* beginDatabaseTransaction(),
 * so creating a tenant database per test used to commit the wrapping
 * transaction. Each test therefore leaked a ~8 MB database, lost central
 * isolation, and reset RefreshDatabaseState::$migrated, forcing a full
 * migrate:fresh before the next test. Provisioning once in
 * beforeRefreshingDatabase() - which runs before the transaction opens -
 * removes all three problems.
 *
 * Usage:
 *   class MyTest extends TestCase
 *   {
 *       use SetUpsTenantDatabase;
 *
 *       test('example', function () {
 *           // Default tenant already initialized, can use tenant models directly
 *           $campaign = Campaign::factory()->create();
 *
 *           // Or create additional tenants
 *           $otherTenant = $this->createTenant(['slug' => 'other']);
 *           $this->inTenantContext($otherTenant, function () {
 *               // Test code using other tenant database
 *           });
 *       });
 *   }
 */
trait SetUpsTenantDatabase
{
    use RefreshDatabase;

    /**
     * Fixed tenant id shared by every test in the suite.
     *
     * Must remain exactly 26 Crockford base32 characters to match the
     * char(26) `tenants.id` column and the ULID format HasUlids produces.
     */
    public const TEST_TENANT_ID = '01TESTTENANT00000000000000';

    /**
     * Default tenant for tests.
     */
    protected ?Tenant $defaultTenant = null;

    /**
     * Define database connections to refresh and transact.
     *
     * Both central and tenant connections need transactional support
     * to ensure proper test isolation.
     *
     * @var array<string>
     */
    protected array $connectionsToTransact = ['central', 'tenant'];

    /**
     * Provision the shared tenant database before the per-test transaction opens.
     *
     * RefreshDatabase calls this before beginDatabaseTransaction(), which is the
     * only safe point for non-transactional DDL such as CREATE DATABASE and the
     * tenant migrations.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $this->provisionSharedTenantDatabase();
        $this->dropStrayTenantDatabases();
    }

    /**
     * Register the shared tenant and initialise context for the current test.
     *
     * The tenant row is inserted inside the RefreshDatabase transaction and is
     * rolled back with it. The physical database already exists, so
     * initializeTenant() performs no DDL and commits nothing.
     */
    protected function afterRefreshingDatabase(): void
    {
        $this->defaultTenant = $this->persistSharedTenant();

        app(TenancyService::class)->initializeTenant($this->defaultTenant);
    }

    /**
     * Create and migrate the shared tenant database once per test process.
     */
    protected function provisionSharedTenantDatabase(): void
    {
        if (SharedTenantDatabase::$provisioned) {
            return;
        }

        $manager = app(TenantConnectionManager::class);
        $tenant = $this->makeSharedTenant();
        $database = $manager->getTenantDatabaseName($tenant);

        SharedTenantDatabase::$preexisting = array_values(array_diff(
            $this->tenantDatabaseNames(),
            [$database]
        ));

        if (! $manager->tenantDatabaseExists($tenant)) {
            $manager->createTenantDatabase($tenant);
        }

        $this->useTenantConnection($database);

        Artisan::call('migrate', [
            '--database' => 'tenant',
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ]);

        DB::setDefaultConnection('central');

        SharedTenantDatabase::$provisioned = true;
    }

    /**
     * Drop tenant databases that appeared after the suite started.
     *
     * Individual tests may call createTenant() plus inTenantContext(), which
     * physically creates a database nothing else cleans up. Only databases
     * absent from the startup snapshot are dropped, so tenant databases
     * belonging to local development in the same PostgreSQL instance are never
     * touched.
     */
    protected function dropStrayTenantDatabases(): void
    {
        if (! app()->environment('testing')) {
            return;
        }

        $keep = array_merge(
            SharedTenantDatabase::$preexisting,
            ['tenant_'.static::TEST_TENANT_ID]
        );

        foreach (array_diff($this->tenantDatabaseNames(), $keep) as $database) {
            if (preg_match('/^tenant[A-Za-z0-9_-]*$/', $database) !== 1) {
                continue;
            }

            DB::connection('central')->statement(
                sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', $database)
            );
        }
    }

    /**
     * List every database in the instance whose name looks like a tenant database.
     *
     * @return array<int, string>
     */
    protected function tenantDatabaseNames(): array
    {
        $rows = DB::connection('central')->select(
            "SELECT datname FROM pg_database WHERE datname LIKE 'tenant%'"
        );

        return array_map(static fn (object $row): string => $row->datname, $rows);
    }

    /**
     * Point the 'tenant' connection at the given database.
     */
    protected function useTenantConnection(string $database): void
    {
        config([
            'database.connections.tenant' => array_merge(
                config('database.connections.central'),
                ['database' => $database]
            ),
        ]);

        DB::purge('tenant');
    }

    /**
     * Build an unsaved tenant carrying the fixed test id.
     *
     * Sufficient for database naming and existence checks. HasUlids only
     * generates an id when the attribute is empty, so the explicit id survives.
     */
    protected function makeSharedTenant(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setConnection('central');
        $tenant->id = static::TEST_TENANT_ID;

        return $tenant;
    }

    /**
     * Insert the shared tenant row for the current test.
     */
    protected function persistSharedTenant(): Tenant
    {
        $existing = Tenant::withTrashed()->find(static::TEST_TENANT_ID);

        if ($existing !== null) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            return $existing;
        }

        $tenant = $this->makeSharedTenant();
        $tenant->forceFill([
            'name' => 'Test Tenant',
            'slug' => 'test-tenant',
            'email' => 'test-tenant@example.test',
            'tier' => 'professional',
            'status' => 'active',
        ]);
        $tenant->save();

        return $tenant;
    }
}
