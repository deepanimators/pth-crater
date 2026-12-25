<?php

namespace Crater\Http\Controllers\V1\Admin\Audit;

use Crater\Http\Controllers\Controller;
use Crater\Http\Resources\AuditLogResource;
use Crater\Models\AuditLog;
use Crater\Services\Audit\AuditService;
use Illuminate\Http\Request;

/**
 * Read-only access to the audit trail (owner only). Rows cannot be created, edited or deleted through the API.
 */
class AuditLogsController extends Controller
{
    protected const EXPORT_LIMIT = 50000;

    public function index(Request $request)
    {
        $this->authorize('view audit log');

        $logs = AuditLog::whereCompany()
            ->applyFilters($request->all())
            ->orderByDesc('audit_logs.id')
            ->paginateData($request->has('limit') ? $request->limit : 25);

        return AuditLogResource::collection($logs);
    }

    public function show($id)
    {
        $this->authorize('view audit log');

        return new AuditLogResource(AuditLog::whereCompany()->findOrFail($id));
    }

    /** Timeline ("History" panel) of one record, e.g. /audit-logs/for/Invoice/257 */
    public function forModel(Request $request, string $type, string $id)
    {
        $this->authorize('view audit log');

        $logs = AuditLog::whereCompany()
            ->where('audit_logs.auditable_type', class_basename($type))
            ->where('audit_logs.auditable_id', $id)
            ->orderByDesc('audit_logs.id')
            ->paginateData($request->has('limit') ? $request->limit : 25);

        return AuditLogResource::collection($logs);
    }

    /** Recomputes the hash chain of this company and reports the first row that breaks it. */
    public function verify(Request $request)
    {
        $this->authorize('view audit log');

        $request->validate([
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d',
        ]);

        $result = AuditService::verify((int) $request->header('company'), $request->from_date, $request->to_date);

        return response()->json($result);
    }

    public function export(Request $request)
    {
        $this->authorize('export audit log');

        $query = AuditLog::whereCompany()
            ->applyFilters($request->all())
            ->orderBy('audit_logs.id')
            ->limit(self::EXPORT_LIMIT);

        $filename = 'audit-log-'.now()->format('Ymd-His').'.csv';

        AuditService::event('exported', (int) $request->header('company'), 'AuditLog', null, 'Audit log exported (csv)', null, $request->only(['from_date', 'to_date', 'event', 'user_id', 'auditable_type', 'auditable_id', 'search']), ['export']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['id', 'created_at_utc', 'user_id', 'user', 'event', 'type', 'record_id', 'record', 'changed_fields', 'old_values', 'new_values', 'ip', 'method', 'url', 'request_id', 'prev_hash', 'hash']);

            $query->select('audit_logs.*', \DB::raw('audit_logs.changed_fields::text AS changed_fields_text'))->get()->each(function ($r) use ($out) {
                fputcsv($out, [
                    $r->id,
                    $r->created_at,
                    $r->user_id,
                    $r->user_name,
                    $r->event,
                    $r->auditable_type,
                    $r->auditable_id,
                    $r->auditable_label,
                    implode(',', AuditLog::parsePgArray($r->changed_fields_text)),
                    $r->getRawOriginal('old_values'),
                    $r->getRawOriginal('new_values'),
                    $r->ip,
                    $r->method,
                    $r->url,
                    $r->request_id,
                    $r->prev_hash,
                    $r->hash,
                ]);
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
