<?php

namespace Tests\Feature\ServiceApi;

use Illuminate\Support\Facades\DB;

/**
 * Two real PHP processes create invoices at the same moment through InvoiceService. Numbers must never repeat or skip
 * (the allocation runs under the `companies` row lock, in the same transaction as the insert), and a writer that holds
 * the company lock must make a creation WAIT instead of reading the same "next" sequence.
 */
class ServiceApiConcurrencyTest extends ServiceApiTestCase
{
    protected function spawn(string $customerRef, float $startAt, int $count, string $tag)
    {
        $cmd = [PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'display_errors=0', base_path('tests/Support/create_invoices.php'), (string) static::$companyId, $customerRef, (string) $startAt, (string) $count, $tag];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        stream_set_blocking($pipes[1], false);

        return [$proc, $pipes];
    }

    protected function finish(array $p): array
    {
        [$proc, $pipes] = $p;
        stream_set_blocking($pipes[1], true);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        $this->assertSame(0, $code, 'helper process failed: '.substr($err, 0, 500));

        return json_decode($out, true);
    }

    public function test_two_processes_never_get_the_same_invoice_number()
    {
        $cust = $this->customer();
        $startAt = microtime(true) + 6; // both processes boot, then start together
        $a = $this->spawn($cust, $startAt, 3, 'a');
        $b = $this->spawn($cust, $startAt, 3, 'b');
        $numbers = array_merge($this->finish($a), $this->finish($b));

        $this->assertCount(6, $numbers);
        $this->assertCount(6, array_unique($numbers), 'duplicate invoice number: '.implode(', ', $numbers));

        $seq = array_map(function ($n) {
            return (int) substr($n, 4, 6);
        }, $numbers);
        sort($seq);
        $this->assertSame(range($seq[0], $seq[0] + 5), $seq, 'sequence has gaps or repeats');
    }

    public function test_a_held_company_lock_makes_creation_wait_for_it()
    {
        $cust = $this->customer();

        // second connection = the "other writer": opens a transaction and holds the company row lock
        $other = DB::connection()->getPdo();
        $cfg = config('database.connections.pgsql');
        $pdo = new \PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $cfg['host'], $cfg['port'], $cfg['database'], $cfg['sslmode'] ?? 'require'), $cfg['username'], $cfg['password']);
        $pdo->beginTransaction();
        $pdo->query('select id from companies where id = '.(int) static::$companyId.' for update');

        $proc = $this->spawn($cust, microtime(true), 1, 'lock');
        sleep(10); // boot time of the helper is a few seconds; it must now be blocked on the lock
        $status = proc_get_status($proc[0]);
        $this->assertTrue($status['running'], 'creation did not wait for the company row lock');

        $pdo->commit();
        $numbers = $this->finish($proc);
        $this->assertCount(1, $numbers);
        $this->assertNotNull($other);
    }
}
