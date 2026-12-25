<?php

namespace Tests\Unit\Generated;

use Crater\Rules\Base64Mime;
use Crater\Rules\EmailList;
use Crater\Rules\EmailListOptional;
use Crater\Rules\GstinRule;
use Crater\Rules\RelationNotExist;
use Crater\Rules\StrongPassword;
use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\Http;
use Tests\Support\SqliteTestCase;

/** Covers app/Rules/*.php */
class RulesTest extends SqliteTestCase
{
    public function test_email_list(): void
    {
        $r = new EmailList();
        $this->assertTrue($r->passes('to', 'a@x.com, b@y.com'));
        $this->assertFalse($r->passes('to', ''));
        $this->assertSame('At least one valid email address is required.', $r->message());
        $this->assertFalse($r->passes('to', 'a@x.com, bad'));
        $this->assertStringContainsString('bad', $r->message());
    }

    public function test_email_list_optional(): void
    {
        $r = new EmailListOptional();
        $this->assertTrue($r->passes('cc', ''));
        $this->assertTrue($r->passes('cc', null));
        $this->assertFalse($r->passes('cc', 'nope'));
        $this->assertStringContainsString('nope', $r->message());
    }

    public function test_gstin_rule(): void
    {
        $r = new GstinRule();
        $this->assertTrue($r->passes('g', null));
        $this->assertTrue($r->passes('g', ''));
        $body = '33ABCDE1234F1Z';
        $good = $body.Gstin::checkChar($body);
        $this->assertTrue($r->passes('g', $good));
        $this->assertTrue($r->passes('g', strtolower($good)));
        $bad = $body.($good[14] === 'A' ? 'B' : 'A');
        $this->assertFalse($r->passes('g', $bad));
        $this->assertFalse($r->passes('g', 'short'));
        $this->assertNotEmpty($r->message());
    }

    public function test_strong_password(): void
    {
        config(['security.password.check_compromised' => false]);
        $r = new StrongPassword();
        $this->assertFalse($r->passes('p', 'short'));
        $this->assertStringContainsString('at least 12', $r->message());
        $this->assertFalse($r->passes('p', 'Password1234'));
        $this->assertStringContainsString('too common', $r->message());
        $this->assertFalse($r->passes('p', 'aaaaaaaaaaaaaa'));
        $this->assertTrue($r->passes('p', 'c0rrect-Horse-battery'));
    }

    public function test_strong_password_hibp_hit_miss_and_fail_open(): void
    {
        config(['security.password.check_compromised' => true]);
        $pw = 'c0rrect-Horse-battery';
        $sha = strtoupper(sha1($pw));
        $body = substr($sha, 5).":42\nAAAA:1";
        $status = 200;
        Http::fake(function () use (&$body, &$status) {
            return Http::response($body, $status);
        });
        $r = new StrongPassword();
        $this->assertFalse($r->passes('p', $pw));
        $this->assertStringContainsString('data breach', $r->message());

        $body = '0000000000000000000000000000000000A:1';
        $this->assertTrue((new StrongPassword())->passes('p', $pw));

        $body = '';
        $status = 500;
        $this->assertTrue((new StrongPassword())->passes('p', $pw), 'fails open on API error');
    }

    public function test_base64_mime(): void
    {
        $png = base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $json = json_encode(['data' => 'data:image/png;base64,'.$png]);
        $r = new Base64Mime(['png']);
        $this->assertTrue($r->passes('logo', $json));
        $this->assertFalse((new Base64Mime(['pdf']))->passes('logo', $json));
        $this->assertFalse($r->passes('logo', 'not json'));
        $this->assertFalse($r->passes('logo', json_encode(['data' => 'garbage'])));
        $this->assertStringContainsString('png', $r->message());
    }

    public function test_relation_not_exist(): void
    {
        $cid = \DB::table('customers')->insertGetId(['name' => 'C', 'company_id' => 1]);
        $r = new RelationNotExist(\Crater\Models\Customer::class, 'invoices');
        $this->assertTrue($r->passes('id', $cid));
        $this->row('invoices', ['customer_id' => $cid, 'company_id' => 1, 'invoice_number' => 'INV-1']);
        $this->assertFalse($r->passes('id', $cid));
        $this->assertSame('Relation invoices exists.', $r->message());
    }
}
