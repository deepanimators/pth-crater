<?php

namespace Tests\Feature\Api;

use Crater\Models\CompanySetting;
use Crater\Models\User;

/**
 * G5 on item save: a short HSN/SAC is a non-blocking warning (4 digits up to INR 5 crore turnover, 6 above).
 */
class ItemHsnWarningApiTest extends ApiTestCase
{
    private $user;
    private $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::find(1);
        $this->company = $this->user->companies()->first();
    }

    private function item(string $hsn): array
    {
        return ['name' => 'Widget '.uniqid(), 'price' => 1000, 'hsn_sac' => $hsn];
    }

    public function test_four_digits_are_fine_up_to_five_crore_and_a_short_code_warns_above_it(): void
    {
        $h = $this->actAs($this->user, $this->company);

        $h->postJson('api/v1/items', $this->item('8471'))->assertOk()->assertJsonPath('warnings', []);

        CompanySetting::setSettings(['gst_aggregate_turnover' => (string) 9000000000], $this->company->id);

        $r = $h->postJson('api/v1/items', $this->item('8471'))->assertOk()
            ->assertJsonPath('warnings.0.code', 'hsn_below_min_digits')
            ->assertJsonPath('warnings.0.message_key', 'gst.hsn_min_digits')
            ->assertJsonPath('warnings.0.params.digits', 6);
        $this->assertDatabaseHas('items', ['id' => $r->json('data.id'), 'hsn_sac' => '8471']); // saved regardless

        $h->postJson('api/v1/items', $this->item('847130'))->assertOk()->assertJsonPath('warnings', []);

        $id = $r->json('data.id');
        $h->putJson("api/v1/items/$id", $this->item('8471'))->assertOk()->assertJsonPath('warnings.0.params.digits', 6);
        $h->putJson("api/v1/items/$id", $this->item('847130'))->assertOk()->assertJsonPath('warnings', []);
    }
}
