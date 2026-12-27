<?php

namespace Crater\Services\Push;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Expo push service (https://docs.expo.dev/push-notifications/sending-notifications/).
 *
 *  - messages go out in batches of config('mobile.push.batch_size') (Expo's limit is 100) with a short timeout;
 *  - an `ok` ticket is stored in push_tickets so receipts can be read >= 15 minutes later (processReceipts);
 *  - `DeviceNotRegistered` (ticket or receipt) deletes the token, so dead installs stop being addressed;
 *  - tenant rule: only users that are members of the company receive anything; tokens belong to a user, never to a company's data;
 *  - every failure is logged without tokens and swallowed.
 */
class ExpoPushNotifier implements PushNotifier
{
    public function enabled(): bool
    {
        return true;
    }

    public function notifyUsers(int $companyId, array $userIds, string $title, string $body, array $data = []): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'skipped' => 0];

        try {
            $userIds = array_values(array_unique(array_map('intval', $userIds)));
            if (! $userIds) {
                return $result;
            }

            $members = DB::table('user_company')->where('company_id', $companyId)->whereIn('user_id', $userIds)->pluck('user_id')->all();
            $result['skipped'] = count($userIds) - count($members);
            if (! $members) {
                return $result;
            }

            $tokens = DB::table('device_tokens')->whereIn('user_id', $members)->pluck('token')->all();
            $payload = $data + ['company_id' => $companyId];

            foreach (array_chunk($tokens, max(1, (int) config('mobile.push.batch_size', 100))) as $batch) {
                $messages = array_map(function ($token) use ($title, $body, $payload) {
                    return ['to' => $token, 'title' => $title, 'body' => $body, 'data' => $payload, 'sound' => 'default', 'priority' => 'high'];
                }, $batch);

                $result = $this->sendBatch($batch, $messages, $result);
            }
        } catch (\Throwable $e) {
            Log::warning('push: send failed ('.get_class($e).')');
            $result['failed']++;
        }

        return $result;
    }

    protected function sendBatch(array $tokens, array $messages, array $result): array
    {
        $response = $this->client()->post(config('mobile.push.endpoint'), $messages);
        if (! $response->successful()) {
            Log::warning('push: Expo answered HTTP '.$response->status());
            $result['failed'] += count($tokens);

            return $result;
        }

        $tickets = (array) $response->json('data', []);
        foreach ($tokens as $i => $token) {
            $ticket = (array) ($tickets[$i] ?? []);
            if (($ticket['status'] ?? '') === 'ok') {
                $result['sent']++;
                if (! empty($ticket['id'])) {
                    $this->storeTicket((string) $ticket['id'], $token);
                }
                continue;
            }
            $result['failed']++;
            if (($ticket['details']['error'] ?? '') === 'DeviceNotRegistered') {
                $result['removed'] += DB::table('device_tokens')->where('token', $token)->delete();
            }
        }

        return $result;
    }

    public function processReceipts(): array
    {
        $out = ['checked' => 0, 'removed' => 0];

        try {
            $cutoff = now()->subMinutes(15);
            // tickets Expo has certainly finished with; very old ones are dropped without a lookup (Expo keeps receipts 24 h)
            DB::table('push_tickets')->where('created_at', '<', now()->subHours(24))->delete();

            $rows = DB::table('push_tickets')->where('created_at', '<=', $cutoff)->limit(1000)->get(['ticket_id', 'token']);
            if ($rows->isEmpty()) {
                return $out;
            }

            $map = $rows->pluck('token', 'ticket_id')->all();
            $response = $this->client()->post(config('mobile.push.receipts_endpoint'), ['ids' => array_keys($map)]);
            if (! $response->successful()) {
                Log::warning('push: Expo receipts answered HTTP '.$response->status());

                return $out;
            }

            $receipts = (array) $response->json('data', []);
            foreach ($receipts as $ticketId => $receipt) {
                if (! isset($map[$ticketId])) {
                    continue;
                }
                $out['checked']++;
                if (($receipt['status'] ?? '') === 'error' && ($receipt['details']['error'] ?? '') === 'DeviceNotRegistered') {
                    $out['removed'] += DB::table('device_tokens')->where('token', $map[$ticketId])->delete();
                }
                DB::table('push_tickets')->where('ticket_id', $ticketId)->delete();
            }
        } catch (\Throwable $e) {
            Log::warning('push: receipts failed ('.get_class($e).')');
        }

        return $out;
    }

    protected function storeTicket(string $ticketId, string $token): void
    {
        try {
            DB::table('push_tickets')->insert(['ticket_id' => mb_substr($ticketId, 0, 100), 'token' => $token, 'created_at' => now()]);
        } catch (\Throwable $e) {
            // duplicate ticket id: nothing to do
        }
    }

    protected function client()
    {
        $client = Http::timeout((int) config('mobile.push.timeout', 5))->acceptJson()->asJson()->withHeaders(['Accept-Encoding' => 'gzip, deflate']);
        if ($token = config('mobile.push.access_token')) {
            $client = $client->withToken($token);
        }

        return $client;
    }
}
