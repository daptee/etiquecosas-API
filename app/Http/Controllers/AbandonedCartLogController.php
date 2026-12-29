<?php

namespace App\Http\Controllers;

use App\Models\AbandonedCartLog;
use App\Services\SaleTotalsValidationService;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;

class AbandonedCartLogController extends Controller
{
    use ApiResponse;

    // 📌 Detalle público del carrito para el link "Ir a mi carrito" de los mails (usado por el front)
    public function showByUid($uid)
    {
        $log = AbandonedCartLog::where('uid', $uid)->first();

        if (!$log) {
            return $this->error('Carrito no encontrado', 404);
        }

        $sale = $log->sale;

        if (!$sale) {
            return $this->error('Carrito no encontrado', 404);
        }

        if ($sale->sale_status_id != 8) {
            return $this->error('Este carrito ya no está disponible', 410);
        }

        $sale->load(['products.product.images', 'products.variant', 'shippingMethod', 'client', 'coupons']);

        // El envío pudo cambiar desde que se abandonó: se informa el vigente,
        // que es el que va a exigir POST /sales.
        $shippingCost = (float) $sale->shipping_cost;
        if ($sale->channel_id != 4) {
            $shippingCost = app(SaleTotalsValidationService::class)->correctShippingCost(
                (int) $sale->shipping_method_id,
                $sale->postal_code,
                (float) $sale->subtotal - (float) $sale->discount_amount,
                $shippingCost
            ) ?? $shippingCost;
        }
        $total = (float) $sale->total - (float) $sale->shipping_cost + $shippingCost;

        $data = [
            'sale_id' => $sale->id,
            // Valor real de la columna: null salvo que ESTA venta sea a su vez
            // una recuperación de otra (caso encadenado, poco común). No es el
            // valor a mandar en el POST — para eso se usa "sale_id" de acá
            // arriba (ver CARRITO_ABANDONADO.md).
            'recovered_sale_id' => $sale->recovered_sale_id,
            'subtotal' => $sale->subtotal,
            'shipping_cost' => number_format($shippingCost, 2, '.', ''),
            'shipping_method' => $sale->shippingMethod,
            'total' => number_format($total, 2, '.', ''),
            'products' => $sale->products,
            // Cupones que el cliente ya tenía aplicados en el carrito antes de abandonarlo.
            'coupons' => $sale->coupons,
            // Cupón exclusivo de recuperación (ETIQUECARRITO) ofrecido en el Impacto 2, si corresponde.
            'coupon' => $log->coupon,

            // Datos para que el front pueda recrear la venta (POST /sales) sin
            // volver a pedirle el formulario de checkout al cliente.
            'client_mail' => $sale->client->email ?? null,
            'client_name' => $sale->client->name ?? null,
            'client_lastname' => $sale->client->lastName ?? null,
            'client_phone' => $sale->client->phone ?? null,
            'channel_id' => $sale->channel_id,
            'shipping_address' => $sale->address,
            'shipping_locality_id' => $sale->locality_id,
            'shipping_postal_code' => $sale->postal_code,
            'customer_notes' => $sale->customer_notes,
        ];

        return $this->success($data, 'Carrito obtenido correctamente');
    }

    // 📌 Listar carritos abandonados (con filtros de fecha, conversión y mail de origen)
    public function index(Request $request)
    {
        $perPage = $request->query('quantity');
        $page = $request->query('page', 1);

        $query = AbandonedCartLog::query()
            ->with(['sale.client', 'coupon'])
            ->orderBy('abandoned_at', 'desc');

        if ($request->has('from_date')) {
            $fromDate = Carbon::parse($request->query('from_date'), 'America/Argentina/Buenos_Aires')
                ->startOfDay()
                ->setTimezone('UTC');
            $query->where('abandoned_at', '>=', $fromDate);
        }

        if ($request->has('to_date')) {
            $toDate = Carbon::parse($request->query('to_date'), 'America/Argentina/Buenos_Aires')
                ->endOfDay()
                ->setTimezone('UTC');
            $query->where('abandoned_at', '<=', $toDate);
        }

        if ($request->has('converted')) {
            $converted = $request->query('converted');
            if ($converted == 'true' || $converted == '1') {
                $query->whereNotNull('converted_at');
            } else {
                $query->whereNull('converted_at');
            }
        }

        if ($request->has('converted_via')) {
            $query->where('converted_via', $request->query('converted_via'));
        }

        if (!$perPage) {
            $logs = $query->get();
            return $this->success($logs, 'Carritos abandonados obtenidos');
        }

        $logs = $query->paginate($perPage, ['*'], 'page', $page);

        $metaData = [
            'current_page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
            'per_page' => $logs->perPage(),
            'total' => $logs->total(),
            'from' => $logs->firstItem(),
            'to' => $logs->lastItem(),
        ];

        return $this->success($logs->items(), 'Carritos abandonados obtenidos', $metaData);
    }
}
