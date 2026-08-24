<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Tenancy\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Drop tenant databases that have no corresponding record in the central
 * tenants table.
 *
 * This complements tenant:wipe, which iterates Tenant::all() and therefore
 * cannot see a database whose tenant record is already gone. Orphans
 * accumulate when a process creates a tenant database and the record is later
 * rolled back or deleted - notably from test runs, since CREATE DATABASE is
 * not transactional in PostgreSQL and survives a rollback.
 */
class TenantPurgeOrphanDatabasesCommand extends Command
{
    protected $signature = 'tenant:purge-orphans
                            {--dry-run : List orphaned databases without dropping them}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Drop tenant databases with no matching record in the central tenants table';

    public function __construct(
        private readonly TenantConnectionManager $connectionManager,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $orphans = $this->orphanedDatabases();

        if ($orphans === []) {
            $this->info('No orphaned tenant databases found.');

            return self::SUCCESS;
        }

        $this->warn(sprintf('Found %d orphaned tenant database(s):', count($orphans)));

        foreach ($orphans as $database) {
            $this->line("  {$database}");
        }

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('Dry run - nothing was dropped.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirmWithWarning(count($orphans))) {
            $this->error('Operation cancelled.');

            return self::FAILURE;
        }

        $dropped = 0;
        $failed = 0;

        foreach ($orphans as $database) {
            try {
                $this->dropDatabase($database);
                $dropped++;
            } catch (Throwable $e) {
                $failed++;
                $this->warn("Failed to drop {$database}: {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->info("Dropped {$dropped} orphaned tenant database(s).");

        if ($failed > 0) {
            $this->warn("{$failed} database(s) could not be dropped.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Tenant databases present in the cluster but absent from the tenants table.
     *
     * @return array<int, string>
     */
    private function orphanedDatabases(): array
    {
        $known = Tenant::withTrashed()
            ->get()
            ->map(fn (Tenant $tenant): string => $this->connectionManager->getTenantDatabaseName($tenant))
            ->all();

        return array_values(array_diff($this->tenantDatabaseNames(), $known));
    }

    /**
     * Every database in the cluster whose name looks like a tenant database.
     *
     * @return array<int, string>
     */
    private function tenantDatabaseNames(): array
    {
        $rows = DB::connection('central')->select(
            "SELECT datname FROM pg_database WHERE datname LIKE 'tenant%' ORDER BY datname"
        );

        return array_map(static fn (object $row): string => $row->datname, $rows);
    }

    /**
     * Drop a single tenant database, terminating any open connections to it.
     *
     * @throws RuntimeException if the name does not look like a tenant database
     */
    private function dropDatabase(string $database): void
    {
        if (preg_match('/^tenant[A-Za-z0-9_-]*$/', $database) !== 1) {
            throw new RuntimeException("Refusing to drop unexpected database name: {$database}");
        }

        DB::connection('central')->statement(
            sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', $database)
        );
    }

    /**
     * Show a destructive-action confirmation prompt.
     */
    private function confirmWithWarning(int $count): bool
    {
        $this->newLine();
        $this->warn(sprintf('WARNING: this permanently deletes %d database(s).', $count));
        $this->warn('This action CANNOT be undone.');
        $this->newLine();

        return $this->confirm('Are you absolutely sure you want to continue?', false);
    }
}
