<?php

namespace App\Logbook;

use App\Logbook\Models\Logbook;
use App\Logbook\Models\LogResource;
use App\Logbook\Models\LogSheet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An asset type's package (ADR-0033 phase 1, ADR-0034 §5): the log sheets
 * its template suggests, set up in one step in a logbook. Applying it is
 * idempotent: a sheet made from the same starter in that logbook is
 * linked rather than copied, so the second generator joins the first
 * one's operation log, and applying twice changes nothing. Sheets are
 * made as drafts to review and publish, like a single starter.
 */
final class AssetPackages
{
    /**
     * @return array{created: list<string>, linked: list<string>, kept: list<string>, refused: array<string, string>}
     */
    public static function apply(LogResource $resource, Logbook $logbook, User $by): array
    {
        $starters = StarterTemplates::all();
        $keys = array_values(array_filter((array) ($resource->template['suggested_sheets'] ?? []), fn ($key) => is_string($key) && isset($starters[$key])));
        $out = ['created' => [], 'linked' => [], 'kept' => [], 'refused' => []];

        DB::transaction(function () use ($resource, $logbook, $by, $starters, $keys, &$out) {
            $linked = LogSheet::query()->whereIn('id', DB::table('log_sheet_resources')->where('log_resource_id', $resource->id)->select('log_sheet_id'))
                ->whereNotNull('starter_key')->pluck('starter_key')->all();
            foreach ($keys as $key) {
                if (in_array($key, $linked, true)) {
                    $out['kept'][] = $key;

                    continue;
                }
                $sheet = LogSheet::query()->where('logbook_id', $logbook->id)->where('starter_key', $key)
                    ->where('status', '!=', 'archived')->oldest()->first();
                if ($sheet !== null) {
                    $refusal = SheetAssets::refusal($sheet, $resource);
                    if ($refusal !== null) {
                        $out['refused'][$sheet->code] = $refusal;

                        continue;
                    }
                    SheetAssets::link($sheet->fresh(['draftVersion', 'publishedVersion']), $resource, $by);
                    $out['linked'][] = $sheet->code;

                    continue;
                }
                $sheet = self::create($logbook, $key, $starters[$key], $resource, $by);
                SheetAssets::link($sheet->fresh(['draftVersion', 'publishedVersion']), $resource, $by);
                $out['created'][] = $sheet->code;
            }
            AuditTrail::record('resource.package_applied', $resource, $by, ['logbook' => $logbook->name, ...$out]);
        });

        return $out;
    }

    /**
     * One starter as a draft sheet in the logbook, remembered by its key.
     *
     * @param  array<string, mixed>  $template
     */
    public static function create(Logbook $logbook, string $key, array $template, LogResource $resource, User $by, ?string $name = null, ?string $code = null): LogSheet
    {
        $sheet = Sheets::create($logbook, [
            'name' => $name ?? $template['name'], 'code' => $code ?? self::freeCode((string) $template['code']),
            'description' => $template['description'], 'review_required' => $template['review_required'],
        ], $template['fields'], $by, 'starter '.$key.' for '.$resource->code);
        if (isset($template['recording']) || isset($template['location'])) {
            Sheets::saveDraft($sheet, $template['fields'], $by, $template['location'] ?? null, isset($template['location']), $template['recording'] ?? null, isset($template['recording']));
        }
        $sheet->forceFill(['starter_key' => $key])->save();

        return $sheet;
    }

    /** The starter's code, or the first free one after it (GEN, GEN2, GEN3…). */
    private static function freeCode(string $code): string
    {
        $code = strtoupper($code);
        $taken = array_map('strtoupper', LogSheet::query()->whereRaw('upper(code) like ?', [$code.'%'])->pluck('code')->all());
        if (! in_array($code, $taken, true)) {
            return $code;
        }
        for ($n = 2; ; $n++) {
            $candidate = substr($code, 0, 12 - strlen((string) $n)).$n;
            if (! in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }
    }
}
