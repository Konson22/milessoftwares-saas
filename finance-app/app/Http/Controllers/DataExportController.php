<?php

namespace App\Http\Controllers;

use App\Finance\Audit;
use App\Finance\DataExport;
use App\Finance\Payroll\StaffScope;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The organization's complete data, for portability and customer exit.
 */
class DataExportController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('data-export/index');
    }

    public function download(Request $request, DataExport $export, Audit $audit, StaffScope $scope): BinaryFileResponse
    {
        $withPayroll = $scope->organizationWide('finance.payroll.pay.view');
        $audit->record('data_export.downloaded', null, null, ['format_version' => DataExport::FORMAT_VERSION, 'payroll' => $withPayroll]);
        $path = $export->build($this->organizationId(), $withPayroll);

        return response()->download($path, 'finance-export-'.now()->format('Ymd-His').'.zip')->deleteFileAfterSend(true);
    }
}
