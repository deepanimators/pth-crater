<?php

namespace Crater\Http\Controllers\V1\Admin\Mobile;

use Crater\Http\Controllers\Controller;
use Crater\Models\Expense;
use Crater\Services\Audit\AuditService;
use Crater\Services\Uploads\UploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Silber\Bouncer\BouncerFacade;

/** Presigned upload of expense receipts above the 64 KB body limit (see UploadService). */
class UploadsController extends Controller
{
    public function presign(Request $request, UploadService $uploads)
    {
        if (! BouncerFacade::can('create-expense', Expense::class) && ! BouncerFacade::can('edit-expense', Expense::class)) {
            return $this->deny();
        }

        $data = $request->validate([
            'purpose' => 'required|in:'.UploadService::PURPOSE_EXPENSE_RECEIPT,
            'content_type' => 'required|string|in:'.implode(',', array_keys($uploads->allowedTypes())),
            'size' => 'required|integer|min:1|max:'.$uploads->maxBytes(),
            'filename' => 'nullable|string|max:120',
        ]);

        try {
            $out = $uploads->presign((int) $request->header('company'), (int) $request->user()->id, $data['purpose'], $data['content_type'], (int) $data['size'], $data['filename'] ?? null);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'error' => 'uploads_unavailable', 'message' => $e->getMessage()], 503);
        }

        return response()->json(['data' => $out], 201);
    }

    /** Idempotent: confirming an upload that is already attached to the same expense answers 200 with the same media. */
    public function confirm(Request $request, UploadService $uploads)
    {
        $data = $request->validate([
            'upload_id' => 'required|string|max:36',
            'expense_id' => 'required|integer',
            'mode' => 'nullable|in:add,replace',
        ]);

        $companyId = (int) $request->header('company');
        $intent = $uploads->intent($data['upload_id'], $companyId, (int) $request->user()->id);
        $expense = Expense::where('company_id', $companyId)->find($data['expense_id']);

        if (! $intent || ! $expense) {
            return response()->json(['success' => false, 'error' => 'not_found', 'message' => 'Upload or expense not found.'], 404);
        }

        $this->authorize('update', $expense);

        if ($intent->status === 'confirmed') {
            if ((int) $intent->expense_id !== (int) $expense->id) {
                return response()->json(['success' => false, 'error' => 'upload_already_used', 'message' => 'This upload is attached to another expense.'], 409);
            }

            return response()->json(['data' => $this->payload($intent->media_id, $expense->id)]);
        }
        if ($intent->status === 'rejected') {
            return response()->json(['success' => false, 'error' => 'upload_rejected', 'message' => 'This upload was rejected. Request a new upload.'], 422);
        }
        if (strtotime($intent->expires_at) + (int) config('mobile.uploads.confirm_grace_seconds', 600) < now()->timestamp) {
            return response()->json(['success' => false, 'error' => 'upload_expired', 'message' => 'The upload window has closed. Request a new upload.'], 410);
        }

        if ($error = $uploads->validateObject($intent)) {
            return response()->json(['success' => false, 'error' => $error, 'message' => 'The uploaded file did not pass the server checks.'], 422);
        }

        $media = $uploads->attachToExpense($intent, $expense, ($data['mode'] ?? 'add') === 'replace');

        try {
            AuditService::event('receipt_uploaded', $companyId, 'Expense', $expense->id, null, null, ['media_id' => $media->id, 'bytes' => (int) $intent->size]);
        } catch (\Throwable $e) {
            // never block the upload on the audit trail
        }

        return response()->json(['data' => $this->payload($media->id, $expense->id)]);
    }

    /** Local/dev PUT target (signed URL, no session): only used when the upload disk is not S3/R2. */
    public function putLocal(Request $request, string $upload, UploadService $uploads)
    {
        $intent = DB::table('upload_intents')->where('id', $upload)->first();

        if (! $uploads->localDriverAllowed() || ! $intent || $intent->status !== 'pending') {
            abort(404);
        }
        if ($request->header('Content-Type') !== $intent->content_type) {
            return response()->json(['error' => 'content_type_mismatch'], 415);
        }

        Storage::disk($intent->disk)->put($intent->object_key, $request->getContent());

        return response('', 200);
    }

    private function payload($mediaId, $expenseId): array
    {
        $media = $mediaId ? DB::table('media')->where('id', $mediaId)->first(['id', 'file_name', 'size', 'mime_type']) : null;

        return ['expense_id' => (int) $expenseId, 'media_id' => $media ? (int) $media->id : null, 'file_name' => $media->file_name ?? null,
            'size' => $media ? (int) $media->size : null, 'mime_type' => $media->mime_type ?? null];
    }

    private function deny()
    {
        return response()->json(['success' => false, 'error' => 'forbidden', 'message' => 'You are not allowed to upload receipts.'], 403);
    }
}
