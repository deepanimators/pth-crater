<?php

namespace Modules\Approvals\Http;

use Crater\Http\Controllers\Controller;
use Crater\Support\Rbac\Rbac;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Approvals\Services\ApprovalException;
use Modules\Approvals\Services\ApprovalService;

/**
 * /api/v1/approvals/* (module:approvals). Rules need the `<action>-approvals` ability (owner always passes);
 * viewing and deciding requests is open to the people involved (requester / approvers / delegates / owner) and
 * enforced by ApprovalService, always inside the company of the `company` header.
 */
class ApprovalsController extends Controller
{
    protected $svc;

    public function __construct(ApprovalService $svc)
    {
        $this->svc = $svc;
    }

    protected function company(): int
    {
        return (int) request()->header('company');
    }

    protected function user(): int
    {
        return (int) request()->user()->id;
    }

    // -- rules (owner) ------------------------------------------------------------------------

    public function rules()
    {
        Rbac::authorize(request()->user(), 'approvals', Rbac::actionFor(request()));

        return $this->respond(function () {
            return ['data' => $this->svc->rules($this->company())];
        });
    }

    public function storeRule(Request $request)
    {
        Rbac::authorize(request()->user(), 'approvals', Rbac::actionFor(request()));
        $this->validateRule($request);

        return $this->respond(function () use ($request) {
            return $this->svc->saveRule($this->company(), $this->user(), $request->all());
        }, 201);
    }

    public function updateRule(Request $request, $rule)
    {
        Rbac::authorize(request()->user(), 'approvals', Rbac::actionFor(request()));
        $this->validateRule($request);

        return $this->respond(function () use ($request, $rule) {
            return $this->svc->saveRule($this->company(), $this->user(), $request->all(), (int) $rule);
        });
    }

    public function destroyRule($rule)
    {
        Rbac::authorize(request()->user(), 'approvals', Rbac::actionFor(request()));

        return $this->respond(function () use ($rule) {
            $this->svc->deleteRule($this->company(), (int) $rule);

            return ['success' => true];
        });
    }

    protected function validateRule(Request $request): void
    {
        $request->validate([
            'name' => 'nullable|string|max:255', 'document_type' => 'required|string', 'min_amount' => 'nullable|integer|min:0', 'max_amount' => 'nullable|integer|min:0',
            'mode' => 'nullable|in:sequential,any_of', 'allow_self_approval' => 'nullable|boolean', 'is_active' => 'nullable|boolean',
            'steps' => 'required|array|min:1|max:10', 'steps.*.type' => 'required|in:user,role', 'steps.*.ref' => 'required|string|max:100',
        ]);
    }

    // -- requests -----------------------------------------------------------------------------

    public function requests(Request $request)
    {
        return $this->respond(function () use ($request) {
            return ['data' => $this->svc->visibleTo($this->company(), $this->user(), $request->query('status'))];
        });
    }

    public function showRequest($id)
    {
        return $this->respond(function () use ($id) {
            $req = $this->svc->find($this->company(), (int) $id);
            if (! in_array($req->id, array_map(function ($r) {
                return $r->id;
            }, $this->svc->visibleTo($this->company(), $this->user())), true)) {
                throw new ApprovalException('Approval request not found.', 404);   // not visible = not found
            }

            return ['request' => $req, 'trail' => $this->svc->trail($this->company(), (int) $id)];
        });
    }

    /** Submit (or resubmit after a rejection) an existing bill / expense / vendor payment. */
    public function submitDocument(Request $request)
    {
        $request->validate(['document_type' => 'required|in:bill,expense,bill_payment', 'document_id' => 'required|integer']);

        return $this->respond(function () use ($request) {
            $type = $request->input('document_type');
            $table = ['bill' => 'bills', 'expense' => 'expenses', 'bill_payment' => 'bill_payments'][$type];
            $column = $type === 'bill' ? 'total' : 'amount';
            $doc = DB::table($table)->where('company_id', $this->company())->where('id', (int) $request->input('document_id'))->first();
            if (! $doc) {
                throw new ApprovalException('Document not found.', 404);
            }

            $req = $this->svc->submit($this->company(), $type, (int) $doc->id, (int) $doc->{$column}, $this->user());

            return $req ? ['required' => true, 'request' => $req] : ['required' => false];
        }, 201);
    }

    public function approve(Request $request, $id)
    {
        return $this->respond(function () use ($request, $id) {
            return ['request' => $this->svc->approve($this->company(), (int) $id, $this->user(), $request->input('comment'))];
        });
    }

    public function reject(Request $request, $id)
    {
        return $this->respond(function () use ($request, $id) {
            return ['request' => $this->svc->reject($this->company(), (int) $id, $this->user(), $request->input('comment'))];
        });
    }

    public function comment(Request $request, $id)
    {
        $request->validate(['comment' => 'required|string|max:2000']);

        return $this->respond(function () use ($request, $id) {
            $this->svc->comment($this->company(), (int) $id, $this->user(), (string) $request->input('comment'));

            return ['trail' => $this->svc->trail($this->company(), (int) $id)];
        });
    }

    public function cancel($id)
    {
        return $this->respond(function () use ($id) {
            return ['request' => $this->svc->cancel($this->company(), (int) $id, $this->user())];
        });
    }

    // -- delegation ---------------------------------------------------------------------------

    public function delegations()
    {
        return $this->respond(function () {
            return ['data' => $this->svc->delegations($this->company(), $this->user())];
        });
    }

    public function storeDelegation(Request $request)
    {
        $request->validate(['to_user_id' => 'required|integer', 'from_user_id' => 'nullable|integer', 'starts_at' => 'required|date', 'ends_at' => 'required|date']);

        return $this->respond(function () use ($request) {
            $id = $this->svc->delegate($this->company(), $this->user(), (int) ($request->input('from_user_id') ?: $this->user()), (int) $request->input('to_user_id'),
                date('Y-m-d H:i:s', strtotime($request->input('starts_at'))), date('Y-m-d H:i:s', strtotime($request->input('ends_at'))));

            return ['id' => $id];
        }, 201);
    }

    public function destroyDelegation($id)
    {
        return $this->respond(function () use ($id) {
            $this->svc->revokeDelegation($this->company(), $this->user(), (int) $id);

            return ['success' => true];
        });
    }

    protected function respond(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (ApprovalException $e) {
            $code = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

            return response()->json(['success' => false, 'error' => 'approval_failed', 'message' => $e->getMessage()], $code);
        }
    }
}
