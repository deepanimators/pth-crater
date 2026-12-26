<?php

namespace Tests\Unit\Generated;

use Crater\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\SqliteTestCase;

/** Company slug: unique at model level and by a dedupe-safe, idempotent unique index. */
class CompanySlugUniqueTest extends SqliteTestCase
{
    protected function migration()
    {
        require_once base_path('database/migrations/2026_12_28_100000_add_unique_index_on_companies_slug.php');

        return new \AddUniqueIndexOnCompaniesSlug();
    }

    protected function indexExists(): bool
    {
        return count(DB::select("select 1 from sqlite_master where type = 'index' and name = 'companies_slug_unique'")) === 1;
    }

    public function test_model_refuses_a_colliding_slug_but_allows_resaving_itself(): void
    {
        $a = Company::create(['name' => 'Acme Ltd', 'slug' => 'acme-ltd']);
        $a->name = 'Acme Limited';
        $a->save();                                                   // slug unchanged: fine

        try {
            Company::create(['name' => 'Acme, Ltd', 'slug' => 'acme-ltd']);
            $this->fail('duplicate slug accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
        $this->assertSame(1, Company::where('slug', 'acme-ltd')->count());

        $b = Company::create(['name' => 'Other', 'slug' => 'other']);
        $b->slug = 'acme-ltd';
        $this->expectException(ValidationException::class);
        $b->save();
    }

    public function test_migration_creates_the_unique_index_idempotently_and_the_db_enforces_it(): void
    {
        DB::statement('DROP INDEX IF EXISTS companies_slug_unique');
        DB::table('companies')->insert([['name' => 'A', 'slug' => 'a'], ['name' => 'B', 'slug' => null], ['name' => 'C', 'slug' => null]]);

        $this->migration()->up();
        $this->migration()->up();                                     // idempotent
        $this->assertTrue($this->indexExists());

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('companies')->insert(['name' => 'A2', 'slug' => 'a']);
    }

    public function test_migration_skips_the_index_when_duplicates_exist(): void
    {
        DB::statement('DROP INDEX IF EXISTS companies_slug_unique');
        DB::table('companies')->insert([['name' => 'A', 'slug' => 'dup'], ['name' => 'B', 'slug' => 'dup']]);

        $this->migration()->up();                                     // must not throw, must not delete data
        $this->assertFalse($this->indexExists());
        $this->assertSame(2, DB::table('companies')->where('slug', 'dup')->count());
    }
}
