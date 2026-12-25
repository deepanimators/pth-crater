<?php

namespace Tests\Unit\TenancyFix;

use Crater\Models\User;
use Tests\Support\SqliteTestCase;

/** Two tenants: owner A of company A, owner B of company B. Ids are sequential so they can collide across tables. */
abstract class TenancyTestCase extends SqliteTestCase
{
    protected int $ua;
    protected int $ub;
    protected int $ca;
    protected int $cb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ua = $this->row('users', ['name' => 'Owner A', 'email' => 'a@x.com', 'password' => 'x']);
        $this->ub = $this->row('users', ['name' => 'Owner B', 'email' => 'b@x.com', 'password' => 'x']);
        $this->ca = $this->row('companies', ['name' => 'A', 'slug' => 'a', 'owner_id' => $this->ua]);
        $this->cb = $this->row('companies', ['name' => 'B', 'slug' => 'b', 'owner_id' => $this->ub]);
        $this->row('user_company', ['user_id' => $this->ua, 'company_id' => $this->ca]);
        $this->row('user_company', ['user_id' => $this->ub, 'company_id' => $this->cb]);
        $this->actingAsCompany($this->ca);
    }

    protected function actingAsCompany(int $companyId): void
    {
        request()->headers->set('company', (string) $companyId);
    }

    protected function user(int $id): User
    {
        return User::find($id);
    }

    protected function exists(string $table, int $id): bool
    {
        return \DB::table($table)->where('id', $id)->exists();
    }
}
