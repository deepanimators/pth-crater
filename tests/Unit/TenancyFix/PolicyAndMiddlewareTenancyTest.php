<?php

namespace Tests\Unit\TenancyFix;

use Crater\Http\Middleware\CompanyMiddleware;
use Crater\Models\Customer;
use Crater\Models\Note;
use Crater\Policies\CustomerPolicy;
use Crater\Policies\NotePolicy;
use Crater\Policies\RolePolicy;
use Illuminate\Http\Request;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Silber\Bouncer\Database\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** F4 / P1-2 (Customer, Note, Role policies) and P2-3 (CompanyMiddleware header swap). */
class PolicyAndMiddlewareTenancyTest extends TenancyTestCase
{
    public function test_customer_policy_requires_company_membership(): void
    {
        $owner = $this->user($this->ua);
        \Auth::setUser($owner);
        foreach (['view-customer', 'edit-customer', 'delete-customer'] as $a) {
            Bouncer::allow($owner)->to($a, Customer::class);
        }
        Bouncer::refresh();

        $mine = new Customer(['company_id' => $this->ca]);
        $foreign = new Customer(['company_id' => $this->cb]);
        $p = new CustomerPolicy();

        $this->assertTrue($p->view($owner, $mine));
        $this->assertTrue($p->update($owner, $mine));
        $this->assertTrue($p->delete($owner, $mine));
        foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $m) {
            $this->assertFalse($p->$m($owner, $foreign), "$m on foreign customer");
        }
    }

    public function test_note_policy_requires_company_membership(): void
    {
        $owner = $this->user($this->ua);
        \Auth::setUser($owner);
        Bouncer::allow($owner)->to('view-all-notes', Note::class);
        Bouncer::allow($owner)->to('manage-all-notes', Note::class);
        Bouncer::refresh();

        $mine = new Note(['company_id' => $this->ca]);
        $foreign = new Note(['company_id' => $this->cb]);
        $p = new NotePolicy();

        $this->assertTrue($p->view($owner, $mine));
        $this->assertTrue($p->update($owner, $mine));
        $this->assertTrue($p->delete($owner, $mine));
        $this->assertFalse($p->view($owner, $foreign));
        $this->assertFalse($p->update($owner, $foreign));
        $this->assertFalse($p->delete($owner, $foreign));
    }

    public function test_role_policy_only_allows_roles_of_the_current_company(): void
    {
        $owner = $this->user($this->ua);
        $mine = new Role(['name' => 'r']);
        $mine->scope = $this->ca;
        $foreign = new Role(['name' => 'r']);
        $foreign->scope = $this->cb;
        $p = new RolePolicy();

        foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $m) {
            $this->assertTrue($p->$m($owner, $mine), "$m own role");
            $this->assertFalse($p->$m($owner, $foreign), "$m foreign role");
        }
    }

    private function runMiddleware(?string $header, int $userId): Request
    {
        $req = Request::create('/x');
        if ($header !== null) {
            $req->headers->set('company', $header);
        }
        $req->setUserResolver(fn () => $this->user($userId));
        (new CompanyMiddleware())->handle($req, fn ($r) => $r);

        return $req;
    }

    public function test_middleware_rejects_mismatched_company_header(): void
    {
        $this->expectException(HttpException::class);
        try {
            $this->runMiddleware((string) $this->cb, $this->ua);
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            throw $e;
        }
    }

    public function test_middleware_keeps_valid_header_and_defaults_when_missing(): void
    {
        $this->assertSame((string) $this->ca, $this->runMiddleware((string) $this->ca, $this->ua)->header('company'));
        $this->assertSame((string) $this->ca, $this->runMiddleware(null, $this->ua)->header('company'));
    }
}
