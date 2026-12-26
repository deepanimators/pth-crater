<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Unique company slug. Idempotent (IF NOT EXISTS, portable Postgres/sqlite) and dedupe-safe: existing duplicates are
 * never rewritten here; if any exist the index is skipped and the colliding slugs are logged for the owner to resolve,
 * then re-run the migration. NULL slugs stay allowed (legacy rows). Run on the unpooled host after a backup.
 */
class AddUniqueIndexOnCompaniesSlug extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('companies') || ! Schema::hasColumn('companies', 'slug')) {
            return;
        }

        $dupes = DB::table('companies')->whereNotNull('slug')->groupBy('slug')->havingRaw('count(*) > 1')->pluck('slug')->all();
        if ($dupes) {
            Log::warning('companies.slug unique index NOT created: duplicate slugs exist, fix them and re-run the migration', ['slugs' => $dupes]);

            return;
        }

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS companies_slug_unique ON companies (slug)');
    }

    public function down()
    {
        DB::statement('DROP INDEX IF EXISTS companies_slug_unique');
    }
}
