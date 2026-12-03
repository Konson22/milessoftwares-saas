<?php

namespace App\Http\Controllers;

use App\Logbook\Imports;
use App\Logbook\Member;
use App\Logbook\Models\ImportBatch;
use App\Logbook\Models\ImportRow;
use App\Logbook\Tasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Import and export of records (ADR-0039 E1, RFP brief §26): staged
 * imports with their history, templates and error files.
 */
class ImportController extends Controller
{
    public function index(): Response
    {
        $kinds = array_values(array_filter(array_keys(ImportBatch::KINDS), fn ($k) => Imports::may($k)));
        abort_if($kinds === [], 403);

        return Inertia::render('imports/index', [
            'kinds' => array_map(fn ($k) => ['value' => $k, 'label' => ImportBatch::KINDS[$k]], $kinds),
            'batches' => ImportBatch::query()->whereIn('kind', $kinds)->latest()->paginate(25)->through(fn (ImportBatch $b) => self::row($b)),
            'maxRows' => Imports::MAX_ROWS,
        ]);
    }

    public function template(string $kind): HttpResponse
    {
        abort_unless(array_key_exists($kind, ImportBatch::KINDS) && Imports::may($kind), 404);

        return response(Imports::template($kind), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"import-{$kind}-template.csv\"",
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(ImportBatch::KINDS))],
            'file' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx'],
        ]);
        $batch = Imports::upload($data['kind'], $request->file('file'), $this->user());

        return to_route('imports.show', $batch->id)->with('success', "{$batch->reference}: {$batch->total_rows} rows read. Check the column mapping, then check the file.");
    }

    public function show(string $batch): Response
    {
        $batch = $this->batch($batch);

        return Inertia::render('imports/show', [
            'batch' => self::row($batch),
            'headers' => $batch->headers,
            'mapping' => (object) ($batch->mapping ?? []),
            'fields' => array_map(fn ($key, $f) => ['key' => $key, 'label' => $f[0], 'required' => $f[1], 'hint' => $f[2]],
                array_keys(Imports::FIELDS[$batch->kind]), Imports::FIELDS[$batch->kind]),
            'rows' => $batch->rows()->limit(500)->get()->map(fn (ImportRow $r) => [
                'id' => $r->id, 'line' => $r->line, 'values' => $r->values, 'status' => $r->status,
                'errors' => $r->errors ?? [], 'warnings' => $r->warnings ?? [], 'result' => $r->result_label,
            ])->all(),
        ]);
    }

    /** Saves the mapping and checks every row (a dry run, nothing kept). */
    public function check(Request $request, string $batch): RedirectResponse
    {
        $batch = $this->batch($batch);
        $data = $request->validate(['mapping' => ['nullable', 'array'], 'mapping.*' => ['nullable', 'string', 'max:200']]);
        Imports::map($batch, $data['mapping'] ?? [], $this->user());
        $batch = Imports::check($batch, $this->user());

        return back()->with('success', "{$batch->valid_rows} rows ready, {$batch->error_rows} with errors, {$batch->warning_rows} with warnings.");
    }

    public function execute(string $batch): RedirectResponse
    {
        $batch = Imports::execute($this->batch($batch), $this->user());

        return back()->with('success', "{$batch->reference}: {$batch->imported_rows} rows imported.");
    }

    public function cancel(string $batch): RedirectResponse
    {
        Imports::cancel($this->batch($batch), $this->user());

        return to_route('imports.index')->with('success', 'Import cancelled. Nothing was imported.');
    }

    public function errors(string $batch): HttpResponse
    {
        $batch = $this->batch($batch);

        return response(Imports::errorFile($batch), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$batch->reference}-errors.csv\"",
        ]);
    }

    private function batch(string $id): ImportBatch
    {
        $batch = ImportBatch::query()->findOrFail($id);
        abort_unless(Imports::may($batch->kind, Member::current()), 404);

        return $batch;
    }

    /** @return array<string, mixed> */
    private static function row(ImportBatch $b): array
    {
        return [
            'id' => $b->id, 'reference' => $b->reference, 'kind' => $b->kind, 'kindLabel' => ImportBatch::KINDS[$b->kind] ?? $b->kind,
            'status' => $b->status, 'statusLabel' => ImportBatch::STATUSES[$b->status] ?? $b->status, 'file' => $b->file_name,
            'total' => $b->total_rows, 'valid' => $b->valid_rows, 'errors' => $b->error_rows, 'warnings' => $b->warning_rows, 'imported' => $b->imported_rows,
            'createdBy' => Tasks::name($b->created_by), 'createdAt' => $b->created_at?->toIso8601String(),
            'executedBy' => $b->executed_by !== null ? Tasks::name($b->executed_by) : null, 'executedAt' => $b->executed_at?->toIso8601String(),
        ];
    }
}
