<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductSheetConfig;
use App\Models\SheetDestination;
use App\Models\SheetExportLog;
use App\Services\GoogleSheetsService;
use App\Services\SalesSheetExportService;
use App\Traits\ApiResponse;
use App\Traits\Auditable;
use App\Traits\FindObject;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Exportación de ventas a Google Sheets: planillas destino, configuración por
 * producto, ejecución (cron y manual) y log. Ver GOOGLE_SHEETS_EXPORT.md.
 */
class SheetExportController extends Controller
{
    use FindObject, ApiResponse, Auditable;

    public function __construct(private GoogleSheetsService $sheets)
    {
    }

    // ------------------------------------------------------------------
    // Cron (público, lo llama el panel de cron del hosting cada mañana)
    // ------------------------------------------------------------------

    public function cron(Request $request)
    {
        $token = config('services.google_sheets.cron_token');
        if ($token && !hash_equals((string) $token, (string) $request->query('token'))) {
            return $this->error('No autorizado', 401);
        }

        try {
            $exitCode = Artisan::call('sheets:export-sales');
            $output = Artisan::output();

            $this->logAudit(null, $exitCode === 0 ? 'Export Sales Sheets' : 'Export Sales Sheets Failed', [], ['output' => $output]);

            return $exitCode === 0
                ? $this->success(['output' => $output], 'Exportación a Google Sheets completada')
                : $this->error('La exportación terminó con errores: ' . $output, 500);
        } catch (\Throwable $e) {
            $this->logAudit(null, 'Export Sales Sheets Error', [], $e->getMessage());
            return $this->error('Error al exportar a Google Sheets: ' . $e->getMessage(), 500);
        }
    }

    // ------------------------------------------------------------------
    // Ejecución manual y log
    // ------------------------------------------------------------------

    /** Correr la exportación para una fecha (por defecto ayer). dryRun=1 no escribe. */
    public function run(Request $request, SalesSheetExportService $service)
    {
        $validator = Validator::make($request->all(), [
            'date' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'dryRun' => 'nullable|boolean',
            'cleanup' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $date = $request->date ? Carbon::createFromFormat('Y-m-d', $request->date)->startOfDay() : now(SalesSheetExportService::TZ)->subDay()->startOfDay();
        $dryRun = $request->boolean('dryRun');

        try {
            $result = ['export' => $service->export($date, $dryRun)];
            if ($request->boolean('cleanup')) {
                $result['cleanup'] = $service->cleanup($dryRun);
            }
        } catch (\Throwable $e) {
            $this->logAudit(Auth::user(), 'Run Sales Sheets Export Error', $request->all(), $e->getMessage());
            return $this->error('Error al exportar: ' . $e->getMessage(), 500);
        }

        $this->logAudit(Auth::user(), 'Run Sales Sheets Export', $request->all(), $result);
        return $this->success($result, $dryRun ? 'Vista previa de la exportación' : 'Exportación ejecutada');
    }

    public function logs(Request $request)
    {
        $perPage = (int) $request->query('quantity', 50);
        $query = SheetExportLog::with(['destination:id,name', 'config.product:id,name'])->orderByDesc('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($saleId = $request->query('saleId')) {
            $query->where('sale_id', $saleId);
        }
        if ($destinationId = $request->query('destinationId')) {
            $query->where('sheet_destination_id', $destinationId);
        }

        $logs = $query->paginate($perPage);
        return $this->success($logs->items(), 'Log de exportación obtenido', [
            'current_page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
            'per_page' => $logs->perPage(),
            'total' => $logs->total(),
        ]);
    }

    // ------------------------------------------------------------------
    // Planillas destino
    // ------------------------------------------------------------------

    /** Email con el que hay que compartir cada planilla (como Editor). */
    public function serviceAccount()
    {
        return $this->success([
            'configured' => $this->sheets->isConfigured(),
            'email' => $this->sheets->serviceAccountEmail(),
        ], 'Cuenta de servicio de Google');
    }

    public function indexDestinations(Request $request)
    {
        $query = SheetDestination::withCount('productConfigs')->orderBy('type')->orderBy('name');
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        return $this->success($query->get(), 'Planillas obtenidas');
    }

    public function showDestination($id)
    {
        $destination = $this->findObject(SheetDestination::class, $id);
        $destination->load('productConfigs.product:id,name');
        return $this->success($destination, 'Planilla obtenida');
    }

    public function storeDestination(Request $request)
    {
        $validator = Validator::make($request->all(), $this->destinationRules());
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Store Sheet Destination', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $destination = SheetDestination::create($this->destinationData($request));
        $this->logAudit(Auth::user(), 'Store Sheet Destination', $request->all(), $destination);

        return $this->success($destination, 'Planilla creada');
    }

    public function updateDestination(Request $request, $id)
    {
        $destination = $this->findObject(SheetDestination::class, $id);

        $validator = Validator::make($request->all(), $this->destinationRules());
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Update Sheet Destination', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $destination->update($this->destinationData($request, $destination));
        $this->logAudit(Auth::user(), 'Update Sheet Destination', $request->all(), $destination);

        return $this->success($destination, 'Planilla actualizada');
    }

    public function deleteDestination($id)
    {
        $destination = $this->findObject(SheetDestination::class, $id);
        $destination->delete();
        $this->logAudit(Auth::user(), 'Delete Sheet Destination', $id, $destination);

        return $this->success(null, 'Planilla eliminada');
    }

    /** Prueba que la service account pueda abrir la planilla. */
    public function testDestination($id)
    {
        $destination = $this->findObject(SheetDestination::class, $id);

        try {
            $info = $this->sheets->spreadsheetInfo($destination->spreadsheet_id);
            return $this->success($info, 'Acceso a la planilla correcto');
        } catch (\Throwable $e) {
            $email = $this->sheets->serviceAccountEmail();
            return $this->error(
                'No se pudo abrir la planilla. Verificá que esté compartida como Editor con ' . ($email ?: 'la cuenta de servicio') . '.',
                422,
                ['error' => $e->getMessage()]
            );
        }
    }

    private function destinationRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'type' => ['required', Rule::in([SheetDestination::TYPE_INTERNAL, SheetDestination::TYPE_SUPPLIER])],
            'spreadsheet' => 'required|string|max:500',
            'textilTab' => 'nullable|string|max:100',
            'viniloTab' => 'nullable|string|max:100',
            'retentionMonths' => 'nullable|integer|min:1|max:36',
            'isActive' => 'nullable|boolean',
        ];
    }

    private function destinationData(Request $request, ?SheetDestination $current = null): array
    {
        $internal = $request->type === SheetDestination::TYPE_INTERNAL;

        return [
            'name' => $request->name,
            'type' => $request->type,
            // Acepta el ID o la URL completa de la planilla.
            'spreadsheet_id' => SheetDestination::extractSpreadsheetId($request->spreadsheet),
            'textil_tab' => $request->textilTab ?: ($current->textil_tab ?? 'Textil'),
            'vinilo_tab' => $request->viniloTab ?: ($current->vinilo_tab ?? 'Vinilo'),
            // Por defecto: 2 meses la interna, 3 meses las de proveedor.
            'retention_months' => $request->retentionMonths ?: ($current->retention_months ?? ($internal ? 2 : 3)),
            'is_active' => $request->has('isActive') ? $request->boolean('isActive') : ($current->is_active ?? true),
        ];
    }

    // ------------------------------------------------------------------
    // Configuración por producto
    // ------------------------------------------------------------------

    public function showProductConfig($productId)
    {
        $this->findObject(Product::class, $productId);

        $config = ProductSheetConfig::with('destination')->firstWhere('product_id', $productId);

        return $this->success($config ?? $this->defaultConfig((int) $productId), 'Configuración de Google Sheets del producto');
    }

    public function updateProductConfig(Request $request, $productId)
    {
        $this->findObject(Product::class, $productId);

        $validator = Validator::make($request->all(), [
            'enabled' => 'required|boolean',
            'sheetDestinationId' => 'nullable|required_if:enabled,true,1|exists:sheet_destinations,id',
            'tab' => ['nullable', Rule::in([ProductSheetConfig::TAB_TEXTIL, ProductSheetConfig::TAB_VINILO, ProductSheetConfig::TAB_OWN])],
            'ownTabName' => 'nullable|string|max:100',
            'quantityMode' => ['nullable', Rule::in([ProductSheetConfig::QUANTITY_COLUMN, ProductSheetConfig::QUANTITY_ROWS])],
            'applyToCombos' => 'nullable|boolean',
            'comboProductIds' => 'nullable|array',
            'comboProductIds.*' => ['integer', 'distinct', 'exists:products,id', Rule::notIn([(int) $productId])],
        ]);
        if ($validator->fails()) {
            $this->logAudit(Auth::user(), 'Update Product Sheet Config', $request->all(), $validator->errors());
            return $this->validationError($validator->errors());
        }

        $destination = $request->sheetDestinationId ? SheetDestination::find($request->sheetDestinationId) : null;

        // En planillas de proveedor la pestaña es siempre la propia del producto.
        $tab = $request->tab ?: ProductSheetConfig::TAB_OWN;
        if (!$destination || !$destination->isInternal()) {
            $tab = ProductSheetConfig::TAB_OWN;
        }

        $config = ProductSheetConfig::updateOrCreate(
            ['product_id' => (int) $productId],
            [
                'enabled' => $request->boolean('enabled'),
                'sheet_destination_id' => $destination?->id,
                'tab' => $tab,
                'own_tab_name' => $request->ownTabName ?: null,
                'quantity_mode' => $request->quantityMode ?: ProductSheetConfig::QUANTITY_COLUMN,
                'apply_to_combos' => $request->boolean('applyToCombos'),
                'combo_product_ids' => array_values(array_map('intval', $request->comboProductIds ?? [])),
            ]
        );

        $config->load('destination');
        $this->logAudit(Auth::user(), 'Update Product Sheet Config', $request->all(), $config);

        return $this->success($config, 'Configuración de Google Sheets guardada');
    }

    private function defaultConfig(int $productId): array
    {
        return [
            'product_id' => $productId,
            'enabled' => false,
            'sheet_destination_id' => null,
            'tab' => ProductSheetConfig::TAB_OWN,
            'own_tab_name' => null,
            'quantity_mode' => ProductSheetConfig::QUANTITY_COLUMN,
            'apply_to_combos' => false,
            'combo_product_ids' => [],
            'destination' => null,
        ];
    }
}
