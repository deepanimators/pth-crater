<?php

namespace Modules\PublicApi\Http\Controllers\Management;

use Crater\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\PublicApi\Models\ApiKey;
use Modules\PublicApi\Support\Scopes;

/**
 * Admin (Sanctum, owner only) management of API keys: /api/v1/public-api/keys. The plaintext token is returned
 * ONCE by POST; afterwards only its prefix is visible.
 */
class KeysController extends Controller
{
    use OwnerOnly;

    public function index(Request $request)
    {
        $this->owner($request);

        $keys = ApiKey::where('company_id', $this->companyId($request))->orderByDesc('id')->get();

        return response()->json([
            'data' => $keys->map->toManagementArray()->values(),
            'available_scopes' => Scopes::all(),
        ]);
    }

    public function store(Request $request)
    {
        $this->owner($request);
        $companyId = $this->companyId($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(Scopes::all())],
            'rate_limit_per_minute' => ['nullable', 'integer', 'min:10', 'max:6000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $active = ApiKey::where('company_id', $companyId)->whereNull('revoked_at')->count();
        if ($active >= (int) config('public_api.max_keys_per_company', 25)) {
            return response()->json(['message' => 'API key limit reached. Revoke an unused key first.', 'error' => 'key_limit_reached'], 422);
        }

        [$token, $prefix] = ApiKey::generateToken();

        $key = ApiKey::create([
            'company_id' => $companyId, 'name' => $data['name'], 'prefix' => $prefix, 'key_hash' => ApiKey::hashToken($token),
            'scopes' => json_encode(array_values(array_unique($data['scopes']))),
            'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? 120,
            'expires_at' => $data['expires_at'] ?? null, 'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'data' => $key->toManagementArray(),
            'token' => $token,
            'notice' => 'Copy this token now. It is stored hashed and can never be shown again.',
        ], 201);
    }

    /** Revoke (soft): the row stays for the audit trail, the key stops working immediately. */
    public function destroy(Request $request, $id)
    {
        $this->owner($request);

        $key = ApiKey::where('company_id', $this->companyId($request))->findOrFail($id);

        if (! $key->revoked_at) {
            $key->update(['revoked_at' => now()]);
        }

        return response()->json(['data' => $key->fresh()->toManagementArray()]);
    }
}
