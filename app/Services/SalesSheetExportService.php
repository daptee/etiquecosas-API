<?php

namespace App\Services;

use App\Models\ProductSheetConfig;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SheetDestination;
use App\Models\SheetExportLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Vuelca a Google Sheets las líneas de venta de los productos configurados.
 *
 * Toma las ventas APROBADAS (primera vez que pasaron a "Aprobado") en la
 * fecha pedida, y que hoy no estén Canceladas / Pendientes de pago / con
 * Pago rechazado. Cada línea se escribe una sola vez por configuración
 * (sheet_export_logs); las que fallaron se reintentan en la corrida siguiente.
 */
class SalesSheetExportService
{
    /** Cancelado, Pendiente de pago, Pago rechazado (mismo criterio que cupones). */
    public const EXCLUDED_STATUSES = [5, 8, 9];

    public const COL_DATE = 'Fecha';
    public const COL_ORDER = 'Pedido';
    public const COL_PRODUCT = 'Producto';
    public const COL_QUANTITY = 'Cantidad';

    /** customization_data.form → encabezado, en este orden. */
    private const FORM_LABELS = [
        'name' => 'Nombre',
        'lastName' => 'Apellido',
        'text' => 'Texto',
        'list' => 'Lista',
    ];

    private const MAX_ROWS_PER_LINE = 500;

    /** Las fechas se guardan en UTC; los días de la planilla son en hora Argentina. */
    public const TZ = 'America/Argentina/Buenos_Aires';

    public function __construct(private GoogleSheetsService $sheets)
    {
    }

    /**
     * @return array resumen: filas escritas por pestaña, errores, etc.
     */
    public function export(Carbon $date, bool $dryRun = false): array
    {
        $summary = ['date' => $date->toDateString(), 'dry_run' => $dryRun, 'tabs' => [], 'errors' => [], 'lines' => 0];

        $configs = ProductSheetConfig::with(['destination', 'product'])
            ->where('enabled', true)
            ->whereHas('destination', fn ($q) => $q->where('is_active', true))
            ->get();

        if ($configs->isEmpty()) {
            $summary['message'] = 'No hay productos con exportación a Google Sheets activa.';
            return $summary;
        }

        // product_id de la línea de venta => configuraciones que alimenta
        $configsBySourceProduct = [];
        foreach ($configs as $config) {
            foreach ($config->sourceProductIds() as $productId) {
                $configsBySourceProduct[$productId][] = $config;
            }
        }

        [$lines, $exported] = $this->linesToExport($date, array_keys($configsBySourceProduct), $configs->pluck('id')->all());
        $summary['lines'] = $lines->count();

        // Agrupar filas por planilla + pestaña para escribir cada una en un solo llamado.
        $groups = [];
        $approvalDates = [];
        foreach ($lines as $line) {
            $sale = $line->sale;
            $approvalDates[$sale->id] ??= $sale->fechaAprobacionOCreacion();

            foreach ($configsBySourceProduct[$line->product_id] ?? [] as $config) {
                if (isset($exported[$line->id][$config->id])) {
                    continue;
                }

                $tab = $config->resolveTabName();
                $key = $config->sheet_destination_id . '|' . $tab;

                $groups[$key] ??= ['destination' => $config->destination, 'tab' => $tab, 'columns' => [[], [], []], 'rows' => [], 'items' => []];
                $built = $this->buildRows($line, $config, $approvalDates[$sale->id]);

                // Se unen por bloque (fijas / personalización / atributos) para
                // que un atributo no quede intercalado entre Nombre y Apellido.
                foreach ($built['columns'] as $block => $cols) {
                    $groups[$key]['columns'][$block] = self::mergeColumns($groups[$key]['columns'][$block], $cols);
                }
                array_push($groups[$key]['rows'], ...$built['rows']);
                $groups[$key]['items'][] = ['line' => $line, 'config' => $config, 'rows' => count($built['rows'])];
            }
        }

        foreach ($groups as $group) {
            $group['columns'] = self::orderedColumns($group['columns']);
            /** @var SheetDestination $destination */
            $destination = $group['destination'];
            $label = "{$destination->name} / {$group['tab']}";

            if ($dryRun) {
                $summary['tabs'][$label] = ['columns' => $group['columns'], 'rows' => $group['rows']];
                continue;
            }

            try {
                $this->sheets->ensureTab($destination->spreadsheet_id, $group['tab']);
                $headers = $this->sheets->ensureHeaders($destination->spreadsheet_id, $group['tab'], $group['columns']);
                $this->sheets->appendRows($destination->spreadsheet_id, $group['tab'], $headers, $group['rows']);

                $this->log($group['items'], $destination, $group['tab'], 'success');
                $summary['tabs'][$label] = count($group['rows']);
            } catch (\Throwable $e) {
                $message = self::googleError($e);
                Log::error("Sheets export: error en {$label}: {$message}");
                $this->log($group['items'], $destination, $group['tab'], 'error', $message);
                $summary['errors'][$label] = $message;
            }
        }

        return $summary;
    }

    /**
     * Borra de cada planilla las filas más viejas que su retención. Solo toca
     * las pestañas que maneja el sistema (Textil, Vinilo y las propias de los
     * productos configurados), nunca otras pestañas que tengan ellas.
     */
    public function cleanup(bool $dryRun = false): array
    {
        $summary = [];

        $destinations = SheetDestination::where('is_active', true)->with('productConfigs.product', 'productConfigs.destination')->get();

        foreach ($destinations as $destination) {
            $cutoff = Carbon::parse(now(self::TZ)->toDateString())->subMonthsNoOverflow(max(1, $destination->retention_months));

            $tabs = $destination->productConfigs->map(fn (ProductSheetConfig $c) => $c->resolveTabName());
            if ($destination->isInternal()) {
                $tabs->push($destination->textil_tab, $destination->vinilo_tab);
            }

            foreach ($tabs->unique()->values() as $tab) {
                $label = "{$destination->name} / {$tab}";
                if ($dryRun) {
                    $summary[$label] = 'borraría filas con fecha anterior a ' . $cutoff->toDateString();
                    continue;
                }
                try {
                    $summary[$label] = $this->sheets->deleteRowsOlderThan($destination->spreadsheet_id, $tab, self::COL_DATE, $cutoff);
                } catch (\Throwable $e) {
                    $message = self::googleError($e);
                    Log::error("Sheets cleanup: error en {$label}: {$message}");
                    $summary[$label] = 'error: ' . $message;
                }
            }
        }

        return $summary;
    }

    /**
     * Líneas a exportar: las de ventas aprobadas por primera vez en $date, más
     * las que fallaron en corridas anteriores (reintento).
     *
     * @return array{0: Collection, 1: array<int, array<int, true>>} líneas y
     *         [sale_product_id][product_sheet_config_id] ya exportados
     */
    private function linesToExport(Carbon $date, array $productIds, array $configIds): array
    {
        $from = Carbon::parse($date->toDateString(), self::TZ)->setTimezone('UTC');
        $to = Carbon::parse($date->toDateString(), self::TZ)->endOfDay()->setTimezone('UTC');

        $approvedOnDate = DB::table('sales_status_history')
            ->select('sale_id')
            ->where('sale_status_id', 1)
            ->groupBy('sale_id')
            ->havingRaw('MIN(date) BETWEEN ? AND ?', [$from->toDateTimeString(), $to->toDateTimeString()]);

        $failedLineIds = SheetExportLog::where('status', 'error')->pluck('sale_product_id');

        $lines = SaleProduct::with(['sale', 'product', 'variant'])
            ->whereIn('product_id', $productIds)
            ->where(function ($q) use ($approvedOnDate, $failedLineIds) {
                $q->whereIn('sale_id', $approvedOnDate)
                  ->orWhereIn('id', $failedLineIds);
            })
            ->whereHas('sale', fn ($q) => $q->whereNotIn('sale_status_id', self::EXCLUDED_STATUSES))
            ->orderBy('sale_id')
            ->orderBy('id')
            ->get();

        $exported = [];
        SheetExportLog::where('status', 'success')
            ->whereIn('sale_product_id', $lines->pluck('id'))
            ->whereIn('product_sheet_config_id', $configIds)
            ->get(['sale_product_id', 'product_sheet_config_id'])
            ->each(function ($log) use (&$exported) {
                $exported[$log->sale_product_id][$log->product_sheet_config_id] = true;
            });

        return [$lines, $exported];
    }

    /**
     * Filas de una línea de venta para una configuración.
     *
     * @return array{columns: array{0: string[], 1: string[], 2: string[]}, rows: array<int, array<string, mixed>>}
     *         columns por bloque: [fijas, personalización, atributos]
     */
    public function buildRows(SaleProduct $line, ProductSheetConfig $config, Carbon $approvalDate): array
    {
        $columns = [self::COL_DATE, self::COL_ORDER];
        $personalColumns = [];
        $attributeColumns = [];
        $base = [
            self::COL_DATE => $approvalDate->copy()->setTimezone(self::TZ)->toDateString(),
            self::COL_ORDER => (int) $line->sale_id,
        ];

        // "Producto" va en las pestañas por material. En la pestaña propia
        // solo hace falta si también recibe ventas de combos.
        if ($config->isSharedTab() || $config->apply_to_combos) {
            $columns[] = self::COL_PRODUCT;
            $base[self::COL_PRODUCT] = $line->product->name ?? '';
        }

        $quantity = max(1, (int) $line->quantity);
        $byColumn = $config->quantity_mode !== ProductSheetConfig::QUANTITY_ROWS;
        if ($byColumn) {
            $columns[] = self::COL_QUANTITY;
            $base[self::COL_QUANTITY] = $quantity;
        }

        foreach ($this->personalization($line) as $header => $value) {
            $personalColumns[] = $header;
            $base[$header] = $value;
        }

        foreach ($this->attributes($line) as $header => $value) {
            // Si un atributo se llama igual que un dato fijo o de personalización
            // (ej. "Color"), se distingue para no pisarlo.
            if (array_key_exists($header, $base)) {
                $header .= ' (atributo)';
            }
            $attributeColumns[] = $header;
            $base[$header] = $value;
        }

        $rows = $byColumn ? [$base] : array_fill(0, min($quantity, self::MAX_ROWS_PER_LINE), $base);

        return ['columns' => [$columns, $personalColumns, $attributeColumns], 'rows' => $rows];
    }

    /** Un dato personalizado por columna. Los vacíos no generan columna. */
    private function personalization(SaleProduct $line): array
    {
        $data = self::decodeCustomization($line->getRawOriginal('customization_data'));
        $result = [];

        $form = is_array($data['form'] ?? null) ? $data['form'] : [];
        $known = array_intersect_key(self::FORM_LABELS, $form);
        $keys = array_merge(array_keys($known), array_keys(array_diff_key($form, self::FORM_LABELS)));
        foreach ($keys as $key) {
            $value = $form[$key] ?? null;
            if (is_array($value)) {
                $value = implode(', ', array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $value)));
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            $header = self::FORM_LABELS[$key] ?? ucfirst(trim(preg_replace('/([a-z])([A-Z])/', '$1 $2', str_replace('_', ' ', $key))));
            $result[$header] = $value;
        }

        if (!empty($data['color']['name'])) {
            $result['Color'] = $data['color']['name'];
        }
        if (!empty($data['icon']['name'])) {
            $result['Ícono'] = $data['icon']['name'];
        }

        return $result;
    }

    /** Un atributo por columna: [nombre del atributo => valor elegido]. */
    private function attributes(SaleProduct $line): array
    {
        $result = [];
        foreach ($line->resolved_attributes_values as $attr) {
            $name = trim((string) ($attr['attribute']['name'] ?? ''));
            if ($name === '' || isset($result[$name])) {
                continue;
            }
            $result[$name] = (string) ($attr['value'] ?? '');
        }
        return $result;
    }

    private function log(array $items, SheetDestination $destination, string $tab, string $status, ?string $error = null): void
    {
        foreach ($items as $item) {
            SheetExportLog::updateOrCreate(
                ['sale_product_id' => $item['line']->id, 'product_sheet_config_id' => $item['config']->id],
                [
                    'sale_id' => $item['line']->sale_id,
                    'sheet_destination_id' => $destination->id,
                    'tab' => $tab,
                    'rows_written' => $status === 'success' ? $item['rows'] : 0,
                    'status' => $status,
                    'error' => $error,
                    'exported_at' => $status === 'success' ? now() : null,
                ]
            );
        }
    }

    /** customization_data viene JSON doblemente codificado en la mayoría de las ventas. */
    private static function decodeCustomization($raw): array
    {
        $data = $raw;
        for ($i = 0; $i < 2 && is_string($data); $i++) {
            $data = json_decode($data, true);
        }
        return is_array($data) ? $data : [];
    }

    /**
     * Columnas finales de una pestaña a partir de los bloques [fijas,
     * personalización, atributos]. Los datos de personalización van siempre
     * en el mismo orden (Nombre, Apellido, Texto, Lista, Color, Ícono), aunque
     * la primera venta del día no los traiga todos; los desconocidos, al final.
     */
    public static function orderedColumns(array $blocks): array
    {
        [$fixed, $personal, $attributes] = $blocks + [[], [], []];

        $canonical = array_merge(array_values(self::FORM_LABELS), ['Color', 'Ícono']);
        usort($personal, function ($a, $b) use ($canonical) {
            $ia = array_search($a, $canonical, true);
            $ib = array_search($b, $canonical, true);
            return ($ia === false ? PHP_INT_MAX : $ia) <=> ($ib === false ? PHP_INT_MAX : $ib);
        });

        return array_merge($fixed, $personal, $attributes);
    }

    /** Une listas de columnas conservando el orden de aparición. */
    private static function mergeColumns(array $current, array $new): array
    {
        foreach ($new as $column) {
            if (!in_array($column, $current, true)) {
                $current[] = $column;
            }
        }
        return $current;
    }

    /** Mensaje legible de un error de la API de Google. */
    private static function googleError(\Throwable $e): string
    {
        $message = $e->getMessage();
        $json = json_decode($message, true);
        $message = $json['error']['message'] ?? $message;

        if (str_contains($message, 'The caller does not have permission') || $e->getCode() === 403) {
            $message .= ' — compartí la planilla como Editor con la cuenta de servicio.';
        }

        return mb_substr($message, 0, 1000);
    }
}
