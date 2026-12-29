<?php

namespace App\Services;

use App\Models\Sale;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Consulta pagos en Mercado Pago. Un pago solo se da por bueno si lo confirma
 * su API: nunca por lo que diga el front.
 */
class MercadoPagoPaymentService
{
    private const TOLERANCE = 1.0;

    /** Pago por id, o null si no existe o no se pudo consultar. */
    public function find($paymentId): ?array
    {
        // El id viene de afuera y va en la URL: solo números.
        if (!is_scalar($paymentId) || !ctype_digit((string) $paymentId)) {
            return null;
        }

        return $this->get("https://api.mercadopago.com/v1/payments/{$paymentId}");
    }

    public function belongsTo(array $payment, Sale $sale): bool
    {
        return (string) ($payment['external_reference'] ?? '') === (string) $sale->id;
    }

    /** Lo que se le cobra a la venta (mismo cálculo que la preferencia). */
    public function expectedAmount(Sale $sale): float
    {
        $products = $sale->products->sum(fn($p) => (float) $p->unit_price * (int) $p->quantity);

        return round($products + (float) $sale->shipping_cost - (float) $sale->discount_amount, 2);
    }

    /**
     * Si el pago cubre el total. Con dos medios de pago Mercado Pago genera un
     * pago por cada uno, así que si uno no alcanza se suman los aprobados.
     */
    public function covers(array $payment, Sale $sale): bool
    {
        $expected = $this->expectedAmount($sale) - self::TOLERANCE;
        if ((float) ($payment['transaction_amount'] ?? 0) >= $expected) {
            return true;
        }

        $search = $this->get('https://api.mercadopago.com/v1/payments/search', [
            'external_reference' => (string) $sale->id,
            'status' => 'approved',
        ]);

        $paid = collect($search['results'] ?? [])
            ->push($payment)
            ->filter(fn($p) => ($p['status'] ?? null) === 'approved' && $this->belongsTo($p, $sale))
            ->unique('id')
            ->sum(fn($p) => (float) ($p['transaction_amount'] ?? 0));

        return $paid >= $expected;
    }

    private function get(string $url, array $query = []): ?array
    {
        try {
            $response = Http::withToken(config('services.mercadopago.token'))->timeout(15)->get($url, $query);
        } catch (\Throwable $e) {
            Log::error('Error consultando Mercado Pago', ['url' => $url, 'error' => $e->getMessage()]);
            return null;
        }

        if (!$response->successful()) {
            Log::error('Error consultando Mercado Pago', ['url' => $url, 'status' => $response->status()]);
            return null;
        }

        return $response->json();
    }
}
