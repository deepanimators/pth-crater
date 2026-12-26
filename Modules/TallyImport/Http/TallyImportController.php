<?php

namespace Modules\TallyImport\Http;

use Crater\Http\Controllers\V1\Admin\Accounting\AccountingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\TallyImport\Services\ImportService;
use Modules\TallyImport\Support\ImportException;

/**
 * /api/v1/tally-import/*  (middleware module:tally-import, owner only). Every call is bound to the company of
 * the `company` header; batch ids of other companies answer 404.
 */
class TallyImportController extends AccountingController
{
    protected $service;

    public function __construct(ImportService $service)
    {
        $this->service = $service;
    }

    /** RBAC module (config/rbac.php): view/create/edit-tally-import; the owner always passes. */
    protected function module(): string
    {
        return 'tally-import';
    }

    public function index()
    {
        $this->guard();

        $rows = DB::table('tally_import_batches')->where('company_id', $this->companyId())->orderByDesc('id')->limit(50)
            ->get(['id', 'status', 'source_format', 'total_records', 'summary', 'created_at', 'updated_at']);

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request)
    {
        $this->guard();
        $request->validate(['format' => 'nullable|in:xml,json', 'content' => 'nullable|string|max:40000']);

        $id = $this->service->createBatch($this->companyId(), $request->user()->id, $request->input('format'), $request->input('content'));

        return response()->json(['id' => $id, 'status' => 'uploading', 'max_chunk_bytes' => ImportService::MAX_CHUNK_BYTES], 201);
    }

    public function show($batch)
    {
        $this->guard();

        return $this->respond(function () use ($batch) {
            $row = $this->service->batch($this->companyId(), (int) $batch);

            return ['id' => (int) $row->id, 'status' => $row->status, 'format' => $row->source_format, 'total_records' => (int) $row->total_records,
                'mapping' => json_decode($row->mapping ?: 'null', true), 'summary' => $this->service->summary($this->companyId(), (int) $batch)];
        });
    }

    public function chunk(Request $request, $batch)
    {
        $this->guard();
        $request->validate(['index' => 'required|integer|min:0', 'data' => 'required|string|max:40000']);

        return $this->respond(function () use ($request, $batch) {
            $this->service->addChunk($this->companyId(), (int) $batch, (int) $request->input('index'), (string) $request->input('data'));

            return ['ok' => true, 'index' => (int) $request->input('index')];
        });
    }

    public function parse($batch)
    {
        $this->guard();

        return $this->respond(function () use ($batch) {
            return ['status' => 'parsed', 'summary' => $this->service->parse($this->companyId(), (int) $batch)];
        });
    }

    public function mapping(Request $request, $batch)
    {
        $this->guard();
        $request->validate(['group_types' => 'nullable|array', 'party_kinds' => 'nullable|array', 'post_opening_balances' => 'nullable|boolean', 'opening_date' => 'nullable|date_format:Y-m-d', 'tax_map' => 'nullable|array']);

        return $this->respond(function () use ($request, $batch) {
            return ['mapping' => $this->service->setMapping($this->companyId(), (int) $batch, $request->only(['group_types', 'party_kinds', 'post_opening_balances', 'opening_date', 'tax_map']))];
        });
    }

    public function dryRun($batch)
    {
        $this->guard();

        return $this->respond(function () use ($batch) {
            return $this->service->run($this->companyId(), (int) $batch, true);
        });
    }

    public function run(Request $request, $batch)
    {
        $this->guard();
        $request->validate(['limit' => 'nullable|integer|min:1|max:1000', 'retry_errors' => 'nullable|boolean']);

        return $this->respond(function () use ($request, $batch) {
            return $this->service->run($this->companyId(), (int) $batch, false, (int) $request->input('limit', 200), (bool) $request->input('retry_errors', false));
        });
    }

    /** Trial-balance tie-out: Tally ledger balances vs what was imported, with the difference list. */
    public function tieOut($batch)
    {
        $this->guard();

        return $this->respond(function () use ($batch) {
            return $this->service->tieOut($this->companyId(), (int) $batch);
        });
    }

    public function errors(Request $request, $batch)
    {
        $this->guard();

        return $this->respond(function () use ($request, $batch) {
            $rows = $this->service->errorReport($this->companyId(), (int) $batch);

            if ($request->query('format') === 'csv') {
                $fh = fopen('php://temp', 'r+');
                fputcsv($fh, ['seq', 'kind', 'external_id', 'status', 'message']);
                foreach ($rows as $r) {
                    // neutralise spreadsheet formulas in user-supplied text
                    $r['external_id'] = preg_match('/^[=+\-@]/', $r['external_id']) ? "'".$r['external_id'] : $r['external_id'];
                    fputcsv($fh, $r);
                }
                rewind($fh);

                return response(stream_get_contents($fh), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="tally-import-errors-'.(int) $batch.'.csv"']);
            }

            return ['data' => $rows];
        });
    }

    protected function respond(callable $fn)
    {
        try {
            $out = $fn();

            return $out instanceof \Symfony\Component\HttpFoundation\Response ? $out : response()->json($out);
        } catch (ImportException $e) {
            return $this->fail($e->getMessage(), 'tally_import_failed', $e->getCode() === 404 ? 404 : 422);
        }
    }
}
