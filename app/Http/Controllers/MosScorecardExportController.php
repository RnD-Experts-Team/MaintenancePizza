<?php

namespace App\Http\Controllers;

use App\Http\Requests\MaintenanceReportsRequest;
use App\Services\MosScorecardExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /api/mos-scorecard/{issues,daily-updates,payments,coverage}/export/csv
 *
 * The facts behind the MOS scorecard workbook, one CSV per sheet of data.
 * Behind the X-Secret-Key header (auth.secret.key), not a user's token: Excel
 * (Power Query) reads them.
 */
class MosScorecardExportController extends Controller
{
    public function __construct(private MosScorecardExportService $exports)
    {
    }

    public function issues(MaintenanceReportsRequest $request): StreamedResponse
    {
        return $this->exports->issues($request->startDate(), $request->endDate());
    }

    public function dailyUpdates(MaintenanceReportsRequest $request): StreamedResponse
    {
        return $this->exports->dailyUpdates($request->startDate(), $request->endDate());
    }

    public function payments(MaintenanceReportsRequest $request): StreamedResponse
    {
        return $this->exports->payments($request->startDate(), $request->endDate());
    }

    public function coverage(): StreamedResponse
    {
        return $this->exports->coverage();
    }
}
