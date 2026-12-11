<?php

namespace App\Http\Controllers;

use App\Models\AbandonedCartLog;
use App\Models\Coupon;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Traits\FindObject;
use App\Traits\ApiResponse;
use App\Traits\Auditable;

class CouponController extends Controller
{
    use FindObject, ApiResponse, Auditable;

    public function index(Request $request)
    {
        $perPage = $request->query('quantity');
        $page = $request->query('page', 1);
        $search = $request->query('search');
        $statusId = $request->query('status');
        $tieredEnabled = $request->query('tiered_discounts_enabled');
        $flashEnabled = $request->query('flash_enabled');
        $appliesToWeb = $request->query('applies_to_web');
        $appliesToSalePrice = $request->query('applies_to_sale_price');

        $query = Coupon::query()
            ->select(
                'id',
                'name',
                'code',
                'date_from',
                'date_to',
                'min_amount',
                'type',
                'applies_to_shipping',
                'applies_to_web',
                'applies_to_sale_price',
                'max_use_per_user',
                'max_use_per_code',
                'coupon_status_id',
                'applies_to_all_products',
                'value',
                'nxn_buy',
                'nxn_pay',
                'tiered_discounts_enabled',
                'tiered_discounts',
                'flash_enabled',
                'allows_free_checkout'
            )
            ->with('status', 'categories:id', 'products:id');

        $period = $this->metricsPeriod($request);
        if ($period instanceof \Illuminate\Http\JsonResponse) {
            return $period;
        }
        $this->withPeriodCount($query, $period);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($statusId) {
            $query->where('coupon_status_id', $statusId);
        }

        if (!is_null($tieredEnabled)) {
            $query->where('tiered_discounts_enabled', filter_var($tieredEnabled, FILTER_VALIDATE_BOOLEAN));
        }

        if (!is_null($flashEnabled)) {
            $query->where('flash_enabled', filter_var($flashEnabled, FILTER_VALIDATE_BOOLEAN));
        }

        if (!is_null($appliesToWeb)) {
            $query->where('applies_to_web', filter_var($appliesToWeb, FILTER_VALIDATE_BOOLEAN));
        }

        if (!is_null($appliesToSalePrice)) {
            $query->where('applies_to_sale_price', filter_var($appliesToSalePrice, FILTER_VALIDATE_BOOLEAN));
        }

        $query->orderBy('name', 'asc');

        if (!$perPage) {
            $coupons = $query->get();
            return $this->success($coupons, 'Cupones obtenidos');
        }

        $coupons = $query->paginate($perPage, ['*'], 'page', $page);

        $metaData = [
            'current_page' => $coupons->currentPage(),
            'last_page' => $coupons->lastPage(),
            'per_page' => $coupons->perPage(),
            'total' => $coupons->total(),
            'from' => $coupons->firstItem(),
            'to' => $coupons->lastItem(),
        ];

        return $this->success($coupons->items(), 'Cupones obtenidos', $metaData);
    }

    public function show(Request $request, $id)
    {
        $period = $this->metricsPeriod($request);
        if ($period instanceof \Illuminate\Http\JsonResponse) {
            return $period;
        }

        $coupon = $this->findObject(Coupon::class, $id, [
            'id',
            'name',
            'code',
            'date_from',
            'date_to',
            'min_amount',
            'type',
            'applies_to_shipping',
            'applies_to_web',
            'applies_to_sale_price',
            'max_use_per_user',
            'max_use_per_code',
            'coupon_status_id',
            'applies_to_all_products',
            'value',
            'nxn_buy',
            'nxn_pay',
            'tiered_discounts_enabled',
            'tiered_discounts',
            'flash_enabled',
            'allows_free_checkout',
        ]);

        $coupon->load('categories:id', 'products:id');
        $coupon->loadCount(['salesMany as sales_count' => function ($q) use ($period) {
            $this->applyPeriod($q, $period);
        }]);
        $this->logAudit(Auth::user(), 'Get Coupon Details', $id, $coupon);

        return $this->success($coupon, 'Cupon obtenido');
    }

    public function store(Request $request)
{
    $validator = Validator::make($request->all(), [
        'name' => 'required|string|max:255',
        'code' => 'required|string|max:255|unique:coupons,code',
        'date_from' => 'required|date',
        'date_to' => 'required|date|after_or_equal:date_from',
        'min_amount' => 'required|numeric|min:0',
        'type' => 'required|in:Fijo,Porcentaje,NxN',
        'applies_to_shipping' => 'boolean',
        'applies_to_web' => 'boolean',
        'applies_to_sale_price' => 'boolean',
        'max_use_per_user' => 'required|integer|min:0',
        'max_use_per_code' => 'required|integer|min:0',
        'coupon_status_id' => 'required|exists:coupon_statuses,id',
        'categories' => 'nullable|array',
        'categories.*' => 'integer|exists:categories,id',
        'products' => 'nullable|array',
        'products.*' => [
            'integer',
            'distinct',
            Rule::in(Product::pluck('id')->toArray()),
        ],
        'products_all' => 'nullable|boolean',
        'value' => 'required_unless:type,NxN|nullable|numeric|min:0',
        'nxn_buy' => 'required_if:type,NxN|nullable|integer|min:2',
        'nxn_pay' => 'required_if:type,NxN|nullable|integer|min:1|lt:nxn_buy',
        'tiered_discounts_enabled' => 'boolean',
        'tiered_discounts' => 'nullable|array',
        'tiered_discounts.*.min_quantity' => 'required_with:tiered_discounts|integer|min:1',
        'tiered_discounts.*.type' => 'required_with:tiered_discounts|in:Fijo,Porcentaje,NxN',
        'tiered_discounts.*.value' => 'required_unless:tiered_discounts.*.type,NxN|nullable|numeric|min:0',
        'tiered_discounts.*.nxn_buy' => 'required_if:tiered_discounts.*.type,NxN|nullable|integer|min:2',
        'tiered_discounts.*.nxn_pay' => 'required_if:tiered_discounts.*.type,NxN|nullable|integer|min:1|lt:tiered_discounts.*.nxn_buy',
        'flash_enabled' => 'boolean',
        'allows_free_checkout' => 'boolean',
    ]);

    if ($validator->fails()) {
        $this->logAudit(Auth::user(), 'Store Coupon', $request->all(), $validator->errors());
        return $this->validationError($validator->errors());
    }

    $appliesToAllProducts = $request->input('products_all', false);
    if ($appliesToAllProducts || (is_array($request->products) && in_array('all', $request->products))) {
        $appliesToAllProducts = true;
        $productIds = [];
    } else {
        $productIds = $request->products ?? [];
    }

    $coupon = Coupon::create([
        'name' => $request->name,
        'code' => $request->code,
        'date_from' => $request->date_from,
        'date_to' => $request->date_to,
        'min_amount' => $request->min_amount,
        'type' => $request->type,
        'applies_to_shipping' => $request->applies_to_shipping ?? false,
        'applies_to_web' => $request->applies_to_web ?? false,
        'applies_to_sale_price' => $request->applies_to_sale_price ?? false,
        'max_use_per_user' => $request->max_use_per_user,
        'max_use_per_code' => $request->max_use_per_code,
        'coupon_status_id' => $request->coupon_status_id,
        'applies_to_all_products' => $appliesToAllProducts,
        'value' => $request->type === 'NxN' ? 0 : $request->value,
        'nxn_buy' => $request->type === 'NxN' ? $request->nxn_buy : null,
        'nxn_pay' => $request->type === 'NxN' ? $request->nxn_pay : null,
        'tiered_discounts_enabled' => $request->tiered_discounts_enabled ?? false,
        'tiered_discounts' => $request->tiered_discounts ?? null,
        'flash_enabled' => $request->flash_enabled ?? false,
        'allows_free_checkout' => $request->allows_free_checkout ?? false,
    ]);

    if (!empty($request->categories)) {
        $coupon->categories()->attach($request->categories);
    }

    if (!$appliesToAllProducts && !empty($productIds)) {
        $coupon->products()->attach($productIds);
    }

    $coupon->load('categories:id', 'products:id');
    $coupon->loadCount('salesMany as sales_count');
    $this->logAudit(Auth::user(), 'Store Coupon', $request->all(), $coupon);

    return $this->success($coupon, 'Cupon creado', 201);
}


    public function update(Request $request, $id)
{
    $coupon = $this->findObject(Coupon::class, $id);

    $validator = Validator::make($request->all(), [
        'name' => 'required|string|max:255',
        'code' => [
            'required',
            'string',
            'max:255',
            Rule::unique('coupons', 'code')->ignore($coupon->id),
        ],
        'date_from' => 'required|date',
        'date_to' => 'required|date|after_or_equal:date_from',
        'min_amount' => 'required|numeric|min:0',
        'type' => 'required|in:Fijo,Porcentaje,NxN',
        'applies_to_shipping' => 'boolean',
        'applies_to_web' => 'boolean',
        'applies_to_sale_price' => 'boolean',
        'max_use_per_user' => 'required|integer|min:0',
        'max_use_per_code' => 'required|integer|min:0',
        'coupon_status_id' => 'required|exists:coupon_statuses,id',
        'categories' => 'nullable|array',
        'categories.*' => 'integer|exists:categories,id',
        'products' => 'nullable|array',
        'products.*' => [
            'integer',
            'distinct',
            'exists:products,id',
        ],
        'products_all' => 'nullable|boolean',
        'value' => 'required_unless:type,NxN|nullable|numeric|min:0',
        'nxn_buy' => 'required_if:type,NxN|nullable|integer|min:2',
        'nxn_pay' => 'required_if:type,NxN|nullable|integer|min:1|lt:nxn_buy',
        'tiered_discounts_enabled' => 'boolean',
        'tiered_discounts' => 'nullable|array',
        'tiered_discounts.*.min_quantity' => 'required_with:tiered_discounts|integer|min:1',
        'tiered_discounts.*.type' => 'required_with:tiered_discounts|in:Fijo,Porcentaje,NxN',
        'tiered_discounts.*.value' => 'required_unless:tiered_discounts.*.type,NxN|nullable|numeric|min:0',
        'tiered_discounts.*.nxn_buy' => 'required_if:tiered_discounts.*.type,NxN|nullable|integer|min:2',
        'tiered_discounts.*.nxn_pay' => 'required_if:tiered_discounts.*.type,NxN|nullable|integer|min:1|lt:tiered_discounts.*.nxn_buy',
        'flash_enabled' => 'boolean',
        'allows_free_checkout' => 'boolean',
    ]);

    if ($validator->fails()) {
        $this->logAudit(Auth::user(), 'Update Coupon', $request->all(), $validator->errors());
        return $this->validationError($validator->errors());
    }

    $appliesToAllProducts = $request->input('products_all', false);
    if ($appliesToAllProducts || (is_array($request->products) && in_array('all', $request->products))) {
        $appliesToAllProducts = true;
        $productIdsToSync = [];
    } else {
        $productIdsToSync = $request->products ?? [];
    }

    $coupon->update([
        'name' => $request->name,
        'code' => $request->code,
        'date_from' => $request->date_from,
        'date_to' => $request->date_to,
        'min_amount' => $request->min_amount,
        'type' => $request->type,
        'applies_to_shipping' => $request->applies_to_shipping ?? false,
        'applies_to_web' => $request->applies_to_web ?? false,
        'applies_to_sale_price' => $request->applies_to_sale_price ?? false,
        'max_use_per_user' => $request->max_use_per_user,
        'max_use_per_code' => $request->max_use_per_code,
        'coupon_status_id' => $request->coupon_status_id,
        'applies_to_all_products' => $appliesToAllProducts,
        'value' => $request->type === 'NxN' ? 0 : $request->value,
        'nxn_buy' => $request->type === 'NxN' ? $request->nxn_buy : null,
        'nxn_pay' => $request->type === 'NxN' ? $request->nxn_pay : null,
        'tiered_discounts_enabled' => $request->tiered_discounts_enabled ?? false,
        'tiered_discounts' => $request->tiered_discounts ?? null,
        'flash_enabled' => $request->flash_enabled ?? false,
        'allows_free_checkout' => $request->allows_free_checkout ?? false,
    ]);

    $coupon->categories()->sync($request->categories ?? []);

    if ($appliesToAllProducts) {
        $coupon->products()->detach();
    } else {
        $coupon->products()->sync($productIdsToSync);
    }

    $coupon->load('categories:id', 'products:id');
    $coupon->loadCount('salesMany as sales_count');
    $this->logAudit(Auth::user(), 'Update Coupon', $request->all(), $coupon);

    return $this->success($coupon, 'Cupon actualizado');
}


    public function delete($id)
    {
        $coupon = $this->findObject(Coupon::class, $id);
        $coupon->delete();
        $this->logAudit(Auth::user(), 'Delete Coupon', $id, $coupon);
        return $this->success($coupon, 'Cupon eliminado');
    }

    public function validateCoupon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'code' => 'required|string',
            'client_id' => 'nullable|integer|exists:clients,id',
            'sale_id' => 'nullable|integer|exists:sales,id',
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $code = $request->code;
        $clientId = $request->client_id;
        $saleId = $request->sale_id;

        $coupon = Coupon::with('categories:id,name', 'products:id,name')
            ->where('code', $code)
            ->first();

        if (!$coupon) {
            return $this->error('Código de cupón inválido', 404);
        }

        // El cupón exclusivo de recuperación de carrito abandonado (ETIQUECARRITO)
        // solo se puede usar en la venta a la que efectivamente se le ofreció por
        // mail (Impacto 2) — no es un cupón de uso general.
        if (strcasecmp($coupon->code, 'ETIQUECARRITO') === 0) {
            if (!$saleId) {
                return $this->error('Este cupón solo puede usarse al recuperar el carrito desde el mail correspondiente', 400);
            }

            $eligible = AbandonedCartLog::where('sale_id', $saleId)
                ->whereNotNull('impact_2_sent_at')
                ->exists();

            if (!$eligible) {
                return $this->error('Este cupón no está disponible para esta venta', 400);
            }
        }

        // Validaciones de vigencia
        $today = now();
        if ($today->lt($coupon->date_from) || $today->gt($coupon->date_to)) {
            return $this->error('Cupón vencido o aún no vigente', 400);
        }

        // Validación de usos por código
        if (
            $coupon->max_use_per_code > 0 &&
            $coupon->sales()->whereNotIn('sale_status_id', [5, 8, 9])->count() >= $coupon->max_use_per_code
        ) {
            return $this->error('Este cupón alcanzó el máximo de usos permitidos', 400);
        }

        // Validación de usos por usuario
        if ($clientId && $coupon->max_use_per_user > 0) {
            $usesByClient = $coupon->sales()
                ->where('client_id', $clientId)
                ->whereNotIn('sale_status_id', [5, 8, 9])
                ->count();

            if ($usesByClient >= $coupon->max_use_per_user) {
                return $this->error('Ya has usado este cupón el máximo de veces permitidas', 400);
            }
        }

        // Si pasa todas las validaciones
        $response = [
            'id' => $coupon->id,
            'name' => $coupon->name,
            'code' => $coupon->code,
            'type' => $coupon->type,
            'value' => $coupon->value,
            'nxn_buy' => $coupon->nxn_buy,
            'nxn_pay' => $coupon->nxn_pay,
            'applies_to_shipping' => $coupon->applies_to_shipping,
            'applies_to_all_products' => $coupon->applies_to_all_products,
            'applies_to_web' => $coupon->applies_to_web,
            'applies_to_sale_price' => $coupon->applies_to_sale_price,
            'tiered_discounts_enabled' => $coupon->tiered_discounts_enabled,
            'tiered_discounts' => $coupon->tiered_discounts,
            'flash_enabled' => $coupon->flash_enabled,
            'allows_free_checkout' => $coupon->allows_free_checkout,
            'categories' => $coupon->categories,
            'products' => $coupon->products,
        ];

        return $this->success($response, 'Cupón válido');
    }

    /** Cancelado, Pendiente de pago y Pago rechazado: no son usos reales (igual que en validateCoupon). */
    private const NOT_COUNTED_STATUSES = [5, 8, 9];

    /**
     * Métricas de uso de un cupón separadas por período (ver CUPONES_METRICAS_POR_PERIODO.md).
     * Un mismo código se reutiliza año a año (Hot Sale, Black Friday, Cyber...),
     * así que las métricas se filtran por rango y se desglosan por año o mes.
     */
    public function metrics(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'group_by' => 'nullable|in:year,month,none',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        $period = $this->metricsPeriod($request);
        if ($period instanceof \Illuminate\Http\JsonResponse) {
            return $period;
        }

        $coupon = $this->findObject(Coupon::class, $id, ['id', 'name', 'code', 'date_from', 'date_to']);

        // "current" = la vigencia cargada hoy en el cupón.
        if ($period && $period['mode'] === 'current') {
            $period = ['mode' => 'range', 'from' => $coupon->date_from, 'to' => $coupon->date_to];
        }

        $base = function () use ($coupon, $period) {
            $q = DB::table('coupon_sale as cs')
                ->join('sales as s', 's.id', '=', 'cs.sale_id')
                ->where('cs.coupon_id', $coupon->id);
            $this->applyPeriod($q, $period, 's.created_at');
            return $q;
        };

        $aggregates = 'COUNT(DISTINCT s.id) as uses,
            COALESCE(SUM(cs.discount_amount), 0) as discount_total,
            COALESCE(SUM(s.total), 0) as sales_total,
            COUNT(DISTINCT s.client_id) as unique_clients,
            MIN(s.created_at) as first_use_at,
            MAX(s.created_at) as last_use_at';

        $totals = $base()->whereNotIn('s.sale_status_id', self::NOT_COUNTED_STATUSES)
            ->selectRaw($aggregates)->first();
        $excluded = $base()->whereIn('s.sale_status_id', self::NOT_COUNTED_STATUSES)
            ->distinct()->count('s.id');

        $groupBy = $request->query('group_by', 'year');
        $periods = [];
        if ($groupBy !== 'none') {
            $format = $groupBy === 'month' ? '%Y-%m' : '%Y';
            // Las fechas se guardan en UTC; Argentina no tiene horario de verano (-03:00 fijo).
            $key = "DATE_FORMAT(DATE_SUB(s.created_at, INTERVAL 3 HOUR), '{$format}')";
            $periods = $base()->whereNotIn('s.sale_status_id', self::NOT_COUNTED_STATUSES)
                ->selectRaw("{$key} as period, {$aggregates}")
                ->groupBy(DB::raw($key))
                ->orderBy('period')
                ->get()
                ->map(fn($row) => ['period' => $row->period] + $this->formatMetrics($row))
                ->all();
        }

        $toAr = fn($d) => $d ? Carbon::parse($d, 'UTC')->setTimezone('America/Argentina/Buenos_Aires')->toIso8601String() : null;

        return $this->success([
            'coupon' => [
                'id' => $coupon->id,
                'name' => $coupon->name,
                'code' => $coupon->code,
                'date_from' => $coupon->date_from,
                'date_to' => $coupon->date_to,
            ],
            'range' => [
                'from' => $toAr($period['from'] ?? null),
                'to' => $toAr($period['to'] ?? null),
            ],
            'group_by' => $groupBy,
            'totals' => $this->formatMetrics($totals) + ['excluded_count' => $excluded],
            'periods' => $periods,
        ], 'Métricas del cupón obtenidas');
    }

    /**
     * Período pedido: ?period=current (vigencia actual del cupón) o
     * ?from_date / ?to_date (YYYY-MM-DD, hora Argentina). Null = histórico completo.
     *
     * @return array|null|\Illuminate\Http\JsonResponse
     */
    private function metricsPeriod(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'period' => 'nullable|in:current,all',
            'from_date' => 'nullable|date',
            'to_date' => 'nullable|date' . ($request->query('from_date') ? '|after_or_equal:from_date' : ''),
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors());
        }

        if ($request->query('period') === 'current') {
            return ['mode' => 'current'];
        }

        $tz = 'America/Argentina/Buenos_Aires';
        $from = $request->query('from_date')
            ? Carbon::parse($request->query('from_date'), $tz)->startOfDay()->setTimezone('UTC') : null;
        $to = $request->query('to_date')
            ? Carbon::parse($request->query('to_date'), $tz)->endOfDay()->setTimezone('UTC') : null;

        return ($from || $to) ? ['mode' => 'range', 'from' => $from, 'to' => $to] : null;
    }

    /** Filtra las ventas por fecha de compra (sales.created_at) según el período. */
    private function applyPeriod($query, ?array $period, string $column = 'sales.created_at'): void
    {
        if (!$period) {
            return;
        }
        if ($period['mode'] === 'current') {
            // Subconsulta correlacionada con la fila del cupón (listado / detalle).
            $query->whereColumn($column, '>=', 'coupons.date_from')
                ->whereColumn($column, '<=', 'coupons.date_to');
            return;
        }
        if ($period['from']) {
            $query->where($column, '>=', $period['from']);
        }
        if ($period['to']) {
            $query->where($column, '<=', $period['to']);
        }
    }

    private function withPeriodCount($query, ?array $period): void
    {
        $query->withCount(['salesMany as sales_count' => function ($q) use ($period) {
            $this->applyPeriod($q, $period);
        }]);
    }

    private function formatMetrics($row): array
    {
        $uses = (int) ($row->uses ?? 0);
        $salesTotal = round((float) ($row->sales_total ?? 0), 2);
        $toAr = fn($d) => $d ? Carbon::parse($d, 'UTC')->setTimezone('America/Argentina/Buenos_Aires')->toIso8601String() : null;

        return [
            'uses' => $uses,
            'discount_total' => round((float) ($row->discount_total ?? 0), 2),
            'sales_total' => $salesTotal,
            'average_ticket' => $uses > 0 ? round($salesTotal / $uses, 2) : 0,
            'unique_clients' => (int) ($row->unique_clients ?? 0),
            'first_use_at' => $toAr($row->first_use_at ?? null),
            'last_use_at' => $toAr($row->last_use_at ?? null),
        ];
    }
}
