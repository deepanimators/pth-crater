<?php

namespace Crater\Console\Commands;

use Crater\Support\Modules\TestKeys;
use Illuminate\Console\Command;

/**
 * Starts a local stand-in for tucnow.in (PHP built-in server) that accepts the dummy install token and issues
 * licences signed with the throwaway test key. Never runs in production.
 */
class ModulesTestMarketplace extends Command
{
    protected $signature = 'modules:test-marketplace
        {--port=8899 : Port to listen on}
        {--modules=all : Modules granted by default (comma separated, "none" or "all")}
        {--status=active : active|trial|grace|expired|suspended}
        {--days=30 : Licence length in days}
        {--plan=pro}';

    protected $description = 'Run a dummy marketplace on 127.0.0.1 for testing module connect/enable (never in production)';

    public function handle()
    {
        if (app()->environment('production') && ! filter_var(env('MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION'), FILTER_VALIDATE_BOOLEAN)) {
            $this->error('Refusing to start the dummy marketplace in production.');

            return 1;
        }

        if (! config('marketplace.test_keys_enabled')) {
            $this->error('Test mode is off. Set MARKETPLACE_TEST_MODE=true.');

            return 1;
        }

        if (! TestKeys::privateKey()) {
            $this->error('Private test key not found (MARKETPLACE_TEST_PRIVATE_KEY_PATH).');

            return 1;
        }

        $port = (int) $this->option('port');
        $all = ['accounting', 'banking', 'purchases', 'audit-log', 'ai-assistant'];
        $modules = $this->option('modules') === 'all' ? $all : ($this->option('modules') === 'none' ? [] : array_map('trim', explode(',', $this->option('modules'))));

        $env = array_merge(getenv(), $_ENV, [
            'TEST_MP_MODULES' => implode(',', $modules),
            'TEST_MP_STATUS' => (string) $this->option('status'),
            'TEST_MP_DAYS' => (string) $this->option('days'),
            'TEST_MP_PLAN' => (string) $this->option('plan'),
            'TEST_MP_BASE' => "http://127.0.0.1:{$port}",
        ]);
        $env = array_filter($env, 'is_scalar');

        $router = app_path('Support/Modules/TestMarketplace/router.php');
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router];

        $this->info("Dummy marketplace on http://127.0.0.1:{$port}  (modules: ".($modules ? implode(', ', $modules) : 'none').', status: '.$this->option('status').')');
        $this->line('Use it with: MARKETPLACE_URL=http://127.0.0.1:'.$port.' MARKETPLACE_ALLOW_INSECURE=true (APP_ENV=local|testing)');
        $this->line('Token to paste in Settings → Modules → Connect: '.(env('MARKETPLACE_TEST_INSTALL_TOKEN') ?: 'any tnk_test_… token'));
        $this->line('Ctrl+C to stop.');

        $proc = proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, base_path(), $env);

        if (! is_resource($proc)) {
            $this->error('Could not start the PHP built-in server.');

            return 1;
        }

        return proc_close($proc);
    }
}
