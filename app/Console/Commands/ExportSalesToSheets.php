<?php

namespace App\Console\Commands;

use App\Services\SalesSheetExportService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Vuelca a Google Sheets las ventas del día anterior y borra las filas que
 * superan la retención de cada planilla. Lo dispara el cron del hosting por
 * HTTP (GET /export-sales-sheets), una vez por día a la mañana.
 */
class ExportSalesToSheets extends Command
{
    protected $signature = 'sheets:export-sales
        {--date= : Fecha de aprobación a exportar (Y-m-d). Por defecto, ayer}
        {--dry-run : Muestra lo que escribiría, sin tocar las planillas}
        {--skip-cleanup : No borra filas viejas}';

    protected $description = 'Exporta a Google Sheets las ventas aprobadas del día anterior y limpia filas viejas';

    public function handle(SalesSheetExportService $service): int
    {
        $date = $this->option('date')
            ? Carbon::createFromFormat('Y-m-d', $this->option('date'))->startOfDay()
            : now(SalesSheetExportService::TZ)->subDay()->startOfDay();
        $dryRun = (bool) $this->option('dry-run');

        $export = $service->export($date, $dryRun);
        $this->line(json_encode(['export' => $export], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if (!$this->option('skip-cleanup')) {
            $cleanup = $service->cleanup($dryRun);
            $this->line(json_encode(['cleanup' => $cleanup], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return empty($export['errors']) ? self::SUCCESS : self::FAILURE;
    }
}
