<?php

namespace Modules\PublicApi\Http\Controllers\Management;

use Crater\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\PublicApi\Models\WebhookDelivery;
use Modules\PublicApi\Models\WebhookEndpoint;
use Modules\PublicApi\Support\Ssrf;
use Modules\PublicApi\Support\WebhookCatalog;
use Modules\PublicApi\Support\WebhookDispatcher;

/**
 * Admin (Sanctum, owner only): webhook endpoint registry, delivery log and replay under /api/v1/public-api/webhooks.
 * The signing secret is returned ONCE (create / rotate) and stored encrypted.
 */
class WebhooksController extends Controller
{
    use OwnerOnly;

    public function events(Request $request)
    {
        $this->owner($request);

        return response()->json(['data' => collect(WebhookCatalog::EVENTS)->map(function ($description, $type) {
            return ['type' => $type, 'description' => $description];
        })->values()]);
    }

    public function index(Request $request)
    {
        $this->owner($request);

        return response()->json(['data' => WebhookEndpoint::where('company_id', $this->companyId($request))->orderByDesc('id')->get()->map->toManagementArray()->values()]);
    }

    public function store(Request $request)
    {
        $this->owner($request);
        $companyId = $this->companyId($request);

        $data = $request->validate([
            'url' => ['required', 'string', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'description' => ['nullable', 'string', 'max:191'],
        ]);

        if (WebhookEndpoint::where('company_id', $companyId)->count() >= (int) config('public_api.max_endpoints_per_company', 10)) {
            throw ValidationException::withMessages(['url' => ['Webhook endpoint limit reached.']]);
        }

        $events = $this->events_($data['events']);
        $this->checkUrl($data['url']);
        [$secret, $encrypted] = WebhookEndpoint::newSecret();

        $endpoint = WebhookEndpoint::create([
            'company_id' => $companyId, 'url' => $data['url'], 'description' => $data['description'] ?? null,
            'events' => json_encode($events), 'secret_encrypted' => $encrypted, 'status' => 'active',
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'data' => $endpoint->toManagementArray(),
            'secret' => $secret,
            'notice' => 'Copy this signing secret now. It can never be shown again; rotate it if lost.',
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $this->owner($request);
        $endpoint = $this->endpoint($request, $id);

        $data = $request->validate([
            'url' => ['sometimes', 'string', 'max:500'],
            'events' => ['sometimes', 'array', 'min:1'],
            'description' => ['nullable', 'string', 'max:191'],
            'status' => ['sometimes', 'in:active,disabled'],
        ]);

        $update = [];
        if (isset($data['url'])) {
            $this->checkUrl($data['url']);
            $update['url'] = $data['url'];
        }
        if (isset($data['events'])) {
            $update['events'] = json_encode($this->events_($data['events']));
        }
        if (array_key_exists('description', $data)) {
            $update['description'] = $data['description'];
        }
        if (isset($data['status'])) {
            $update['status'] = $data['status'];
            $update['consecutive_failures'] = 0;
            $update['disabled_reason'] = $data['status'] === 'disabled' ? 'disabled_by_owner' : null;
        }

        $endpoint->update($update);

        return response()->json(['data' => $endpoint->fresh()->toManagementArray()]);
    }

    public function destroy(Request $request, $id)
    {
        $this->owner($request);
        $endpoint = $this->endpoint($request, $id);

        $ids = WebhookDelivery::where('endpoint_id', $endpoint->id)->pluck('id');
        DB::table('public_api_webhook_attempts')->whereIn('delivery_id', $ids)->delete();
        WebhookDelivery::where('endpoint_id', $endpoint->id)->delete();
        $endpoint->delete();

        return response()->json(['success' => true]);
    }

    public function rotateSecret(Request $request, $id)
    {
        $this->owner($request);
        $endpoint = $this->endpoint($request, $id);

        [$secret, $encrypted] = WebhookEndpoint::newSecret();
        $endpoint->update(['secret_encrypted' => $encrypted]);

        return response()->json(['data' => $endpoint->fresh()->toManagementArray(), 'secret' => $secret,
            'notice' => 'The previous secret stopped working immediately.']);
    }

    public function test(Request $request, $id)
    {
        $this->owner($request);
        $delivery = WebhookDispatcher::ping($this->endpoint($request, $id));

        return response()->json(['data' => $delivery->toManagementArray()], 202);
    }

    public function deliveries(Request $request)
    {
        $this->owner($request);

        $query = WebhookDelivery::where('company_id', $this->companyId($request))->orderByDesc('id');
        foreach (['endpoint_id', 'status', 'event_type'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->query($filter));
            }
        }

        $page = $query->paginate(min(100, max(1, (int) $request->query('limit', 25))));

        return response()->json([
            'data' => collect($page->items())->map->toManagementArray()->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function replay(Request $request, $id)
    {
        $this->owner($request);

        $original = WebhookDelivery::where('company_id', $this->companyId($request))->findOrFail($id);
        $endpoint = $this->endpoint($request, $original->endpoint_id);

        if ($endpoint->status !== 'active') {
            throw ValidationException::withMessages(['endpoint' => ['Enable the endpoint before replaying.']]);
        }

        return response()->json(['data' => WebhookDispatcher::replay($original)->toManagementArray()], 202);
    }

    // -- helpers -------------------------------------------------------------------------------------

    protected function endpoint(Request $request, $id): WebhookEndpoint
    {
        return WebhookEndpoint::where('company_id', $this->companyId($request))->findOrFail($id);
    }

    protected function events_(array $events): array
    {
        $clean = WebhookCatalog::normalise($events);

        if ($clean === null) {
            throw ValidationException::withMessages(['events' => ['Unknown or empty event list. Allowed: * or '.implode(', ', WebhookCatalog::types())]]);
        }

        return $clean;
    }

    protected function checkUrl(string $url): void
    {
        try {
            Ssrf::validate($url);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['url' => ['This URL is not allowed: '.$e->getMessage()]]);
        }
    }
}
