<?php

use Crater\Services\Audit\AuditService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seals each audit chain head with an HMAC (APP_KEY-derived key) so the anchor row cannot be rewritten to match a truncated chain.
 * Additive; existing head rows are signed in place. Take a backup first (CLAUDE.md), apply on the unpooled host.
 */
class AddHmacToAuditLogHeads extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('audit_log_heads') || Schema::hasColumn('audit_log_heads', 'hmac')) {
            return;
        }

        Schema::table('audit_log_heads', function (Blueprint $table) {
            $table->char('hmac', 64)->nullable();
        });

        foreach (DB::table('audit_log_heads')->get() as $head) {
            DB::table('audit_log_heads')->where('chain', $head->chain)->update([
                'hmac' => AuditService::headSignature($head->chain, (int) $head->last_id, (string) $head->last_hash, $head->updated_at),
            ]);
        }
    }

    public function down()
    {
        if (Schema::hasColumn('audit_log_heads', 'hmac')) {
            Schema::table('audit_log_heads', function (Blueprint $table) {
                $table->dropColumn('hmac');
            });
        }
    }
}
