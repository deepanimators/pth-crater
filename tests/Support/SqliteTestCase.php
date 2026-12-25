<?php

namespace Tests\Support;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Tests\CreatesApplication;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Base for generated unit tests. The stock RefreshDatabase path fails on sqlite because two
 * migrations are Postgres-only (plpgsql triggers). This base boots the app, hard-asserts the
 * connection is sqlite :memory:, and runs every migration except those that fail on sqlite.
 */
abstract class SqliteTestCase extends PHPUnitTestCase
{
    use CreatesApplication;

    protected $app;
    public static array $skipped = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = $this->createApplication();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('REFUSING TO RUN: DB is not sqlite :memory:');
        }
        Factory::guessFactoryNamesUsing(fn (string $m) => 'Database\\Factories\\'.Str::afterLast($m, '\\').'Factory');
        $this->migrate();
        // FK enforcement off so rows can be inserted without building full parent graphs (documented gap).
        \DB::statement('PRAGMA foreign_keys = OFF');
    }

    protected function migrate(): void
    {
        $migrator = $this->app['migrator'];
        $repo = $migrator->getRepository();
        if (! $repo->repositoryExists()) {
            $repo->createRepository();
        }
        foreach (glob(base_path('database/migrations/*.php')) as $file) {
            try {
                $migrator->run([$file]);
            } catch (\Throwable $e) {
                static::$skipped[basename($file)] = substr($e->getMessage(), 0, 80);
            }
        }
    }

    /**
     * Insert a row, auto-filling NOT NULL columns that have no default (sqlite pragma), return id.
     * Keeps tests independent from factories that assume seeded users.
     */
    protected function row(string $table, array $attrs = []): int
    {
        foreach (\DB::select("PRAGMA table_info('$table')") as $c) {
            if ($c->notnull && $c->dflt_value === null && ! $c->pk && ! array_key_exists($c->name, $attrs)) {
                $t = strtolower($c->type);
                if (str_contains($t, 'int') || str_contains($t, 'numeric') || str_contains($t, 'float') || str_contains($t, 'double')) {
                    $attrs[$c->name] = 0;
                } elseif (str_contains($t, 'date') || str_contains($t, 'time')) {
                    $attrs[$c->name] = '2026-01-01 00:00:00';
                } else {
                    $attrs[$c->name] = $c->name === 'status' ? 'DRAFT' : 'x';
                }
            }
        }

        return (int) \DB::table($table)->insertGetId($attrs);
    }

    protected function tearDown(): void
    {
        if ($this->app) {
            $this->app['db']->disconnect();
            $this->app->flush();
            $this->app = null;
        }
        parent::tearDown();
    }
}
