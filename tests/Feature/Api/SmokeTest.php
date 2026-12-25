<?php

namespace Tests\Feature\Api;

use Crater\Models\User;

class SmokeTest extends ApiTestCase
{
    public function test_boot_and_seed(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $u = User::find(1);
        $this->assertNotNull($u);
        $this->actAs($u, $u->companies()->first())->getJson('api/v1/me')->assertOk();
    }
}
