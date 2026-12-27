<?php

namespace Crater\Http\Controllers\V1\Admin\Mobile;

use Crater\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Push device tokens. A token belongs to one user (it moves to the new user when a phone is handed over); company_id records the company
 * that was active at registration (header `company`, already checked against the user's memberships by the `company` middleware).
 * Users only ever see or remove their own tokens.
 */
class DeviceController extends Controller
{
    private const TOKEN_PATTERN = '/^Expo(nent)?PushToken\[[A-Za-z0-9_\-]{8,200}\]$/';

    public function index(Request $request)
    {
        $rows = DB::table('device_tokens')->where('user_id', $request->user()->id)->orderByDesc('last_seen')
            ->get(['id', 'platform', 'app_version', 'company_id', 'last_seen'])->map(function ($r) {
                return (array) $r;
            });

        return response()->json(['data' => $rows]);
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255', 'regex:'.self::TOKEN_PATTERN],
            'platform' => 'required|in:ios,android',
            'app_version' => 'nullable|string|max:32',
        ]);

        $userId = (int) $request->user()->id;
        $companyId = (int) $request->header('company') ?: null;
        $now = now();

        $existing = DB::table('device_tokens')->where('token', $data['token'])->first();
        $fields = [
            'user_id' => $userId, 'company_id' => $companyId, 'platform' => $data['platform'],
            'app_version' => $data['app_version'] ?? null, 'last_seen' => $now, 'updated_at' => $now,
        ];

        if ($existing) {
            DB::table('device_tokens')->where('id', $existing->id)->update($fields);
            $id = $existing->id;
        } else {
            $id = DB::table('device_tokens')->insertGetId($fields + ['token' => $data['token'], 'created_at' => $now]);
            $this->pruneOldest($userId);
        }

        return response()->json(['data' => [
            'id' => (int) $id, 'platform' => $data['platform'], 'app_version' => $data['app_version'] ?? null,
            'company_id' => $companyId, 'last_seen' => $now->toIso8601String(),
        ]], $existing ? 200 : 201);
    }

    /** Idempotent: removing a token that is not yours (or does not exist) deletes nothing and says so. */
    public function unregister(Request $request)
    {
        $data = $request->validate(['token' => 'required|string|max:255']);

        $deleted = DB::table('device_tokens')->where('user_id', $request->user()->id)->where('token', $data['token'])->delete();

        return response()->json(['success' => true, 'deleted' => $deleted]);
    }

    private function pruneOldest(int $userId): void
    {
        $max = max(1, (int) config('mobile.push.max_devices_per_user', 20));
        $ids = DB::table('device_tokens')->where('user_id', $userId)->orderByDesc('last_seen')->orderByDesc('id')->pluck('id')->all();
        if (count($ids) > $max) {
            DB::table('device_tokens')->whereIn('id', array_slice($ids, $max))->delete();
        }
    }
}
