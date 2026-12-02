<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class MigrationOrderTest extends TestCase
{
    public function test_fresh_install_creates_every_parent_before_adding_its_foreign_key(): void
    {
        $connection = DB::connection();
        // Exercise the full migration sequence only in this disposable in-memory database.
        self::assertSame('sqlite', $connection->getDriverName());
        self::assertSame(':memory:', $connection->getDatabaseName());
        $checked = 0;
        $connection->beforeExecuting(function ($sql) use (&$checked) {
            if (!preg_match('/^\s*(?:create|alter)\s+table\b/i', $sql)) return;
            preg_match_all('/\breferences\s+["`]?([a-z_]+)["`]?/i', $sql, $matches);
            foreach ($matches[1] as $parent) {
                self::assertTrue(Schema::hasTable($parent), "Referenced parent [$parent] must exist before executing: $sql");
                $checked++;
            }
        });
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        self::assertGreaterThan(10, $checked);
        self::assertTrue(Schema::hasForeignKey('findings', ['advisory_id']));
        $foreign = collect(Schema::getForeignKeys('findings'))->first(fn ($key) => $key['columns'] === ['advisory_id']);
        self::assertSame('advisories', $foreign['foreign_table']);
        // The additive fix must also accept an already-installed constraint unchanged.
        $count = count(Schema::getForeignKeys('findings'));
        $migration = require database_path('migrations/2026_10_29_040000_add_findings_advisory_foreign_key.php');
        $migration->up();
        self::assertCount($count, Schema::getForeignKeys('findings'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }
}
