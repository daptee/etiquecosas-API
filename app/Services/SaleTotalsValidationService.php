<?php

namespace App\Services;

use App\Models\AbandonedCartLog;
use App\Models\Client;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShippingConfig;
use App\Models\ShippingOption;
use App\Models\ShippingZone;

/**
 * Valida contra el admin los importes de la venta que calcula el front y que
 * no son el precio de los productos: descuentos de cupones y costo de envío.
 * Los precios los valida SaleCartValidationService.
 */
class SaleTotalsValidationService
{
    public const COUPON_ERROR_CODE = 'COUPON_INVALID';
    public const SHIPPING_ERROR_CODE = 'SHIPPING_OUT_OF_DATE';
    public const RECOVERY_COUPON_CODE = 'ETIQUECARRITO';

    private const TOLERANCE = 1.0;
    private const PICKUP_METHOD_ID = 1;
    private const ACTIVE_STATUS_ID = 1;

    // Cancelado, Pendiente de pago y Pago rechazado no cuentan como usos.
    private const NOT_COUNTED_STATUSES = [5, 8, 9];

    public function __construct(private SaleCartValidationService $cart)
    {
    }

    /**
     * Valida los cupones y que ningún descuento supere el que corresponde.
     * Un descuento menor se acepta. Devuelve el mensaje de error o null.
     *
     * @param array $applied lista de ['coupon_code' => ..., 'discount_amount' => ...]
     */
    public function validateCoupons(
        array $applied,
        array $lines,
        float $subtotal,
        float $shippingCost,
        ?Client $client,
        ?int $recoveredSaleId
    ): ?string {
        if (empty($applied)) {
            return null;
        }

        $discountLines = $this->discountLines($lines, $subtotal);
        $seen = [];

        foreach ($applied as $item) {
            $code = $item['coupon_code'];
            $coupon = Coupon::with('products:id', 'categories:id')->where('code', $code)->first();

            if (!$coupon) {
                return "El cupón {$code} no es válido";
            }
            if (isset($seen[$coupon->id])) {
                return "El cupón {$coupon->code} está aplicado más de una vez";
            }
            $seen[$coupon->id] = true;

            $error = $this->couponAvailabilityError($coupon, $client, $recoveredSaleId);
            if ($error) {
                return $error;
            }

            if ($subtotal + $shippingCost < (float) $coupon->min_amount) {
                return "La compra no alcanza el monto mínimo del cupón {$coupon->code}";
            }

            $max = $this->maxDiscount($coupon, $discountLines, $shippingCost);
            if ((float) ($item['discount_amount'] ?? 0) > $max + self::TOLERANCE) {
                return "El descuento del cupón {$coupon->code} no es correcto. Quitalo y volvé a aplicarlo.";
            }
        }

        return null;
    }

    private function couponAvailabilityError(Coupon $coupon, ?Client $client, ?int $recoveredSaleId): ?string
    {
        if (now()->lt($coupon->date_from) || now()->gt($coupon->date_to)) {
            return "El cupón {$coupon->code} está vencido o aún no está vigente";
        }

        // Exclusivo del carrito (y del cliente) al que se le mandó por mail.
        if (strcasecmp($coupon->code, self::RECOVERY_COUPON_CODE) === 0) {
            $offered = $recoveredSaleId && $client
                && Sale::whereKey($recoveredSaleId)->where('client_id', $client->id)->exists()
                && AbandonedCartLog::where('sale_id', $recoveredSaleId)->whereNotNull('impact_2_sent_at')->exists();
            if (!$offered) {
                return "El cupón {$coupon->code} no está disponible para esta compra";
            }
        }

        if ($coupon->max_use_per_code > 0 && $this->couponUses($coupon) >= $coupon->max_use_per_code) {
            return "El cupón {$coupon->code} alcanzó el máximo de usos permitidos";
        }

        if ($client && $coupon->max_use_per_user > 0
            && $this->couponUses($coupon, $client->id) >= $coupon->max_use_per_user) {
            return "Ya usaste el cupón {$coupon->code} el máximo de veces permitidas";
        }

        return null;
    }

    public function couponUses(Coupon $coupon, ?int $clientId = null): int
    {
        return $coupon->salesMany()
            ->when($clientId, fn($q) => $q->where('client_id', $clientId))
            ->whereNotIn('sale_status_id', self::NOT_COUNTED_STATUSES)
            ->count();
    }

    private function discountLines(array $lines, float $subtotal): array
    {
        $products = Product::with(['variants', 'categories:id'])
            ->whereIn('id', collect($lines)->pluck('product_id')->unique())
            ->get()
            ->keyBy('id');

        $sum = collect($lines)->sum(fn($l) => (float) $l['unit_price'] * (int) $l['quantity']);
        // En mayoristas el subtotal puede traer IVA y el descuento se calcula sobre eso.
        $factor = $sum > 0 ? min(SaleCartValidationService::IVA_FACTOR, max(1, $subtotal / $sum)) : 1;

        return collect($lines)->map(function ($line) use ($products, $factor) {
            $product = $products->get($line['product_id']);
            $variant = $product && !empty($line['variant_id'])
                ? $product->variants->firstWhere('id', (int) $line['variant_id'])
                : null;

            return [
                'product_id' => (int) $line['product_id'],
                'category_ids' => $product ? $product->categories->pluck('id')->all() : [],
                'unit_price' => (float) $line['unit_price'] * $factor,
                'quantity' => (int) $line['quantity'],
                'on_sale' => $product && $this->cart->isOnSale($product, $variant),
            ];
        })->all();
    }

    /**
     * Descuento máximo que puede dar el cupón. $lines: product_id,
     * category_ids, unit_price, quantity y on_sale.
     */
    public function maxDiscount(Coupon $coupon, array $lines, float $shippingCost): float
    {
        $eligible = collect($lines)->filter(function ($line) use ($coupon) {
            if ($line['on_sale'] && !$coupon->applies_to_sale_price) {
                return false;
            }

            return $coupon->applies_to_all_products
                || $coupon->products->contains('id', $line['product_id'])
                || $coupon->categories->pluck('id')->intersect($line['category_ids'])->isNotEmpty();
        });

        $base = $eligible->sum(fn($l) => $l['unit_price'] * $l['quantity']);
        $quantity = $eligible->sum('quantity');
        if ($coupon->applies_to_shipping) {
            $base += $shippingCost;
        }

        $rules = [[
            'type' => $coupon->type,
            'value' => $coupon->value,
            'nxn_buy' => $coupon->nxn_buy,
            'nxn_pay' => $coupon->nxn_pay,
        ]];
        if ($coupon->tiered_discounts_enabled) {
            foreach ($coupon->tiered_discounts ?? [] as $tier) {
                if ($quantity >= (int) ($tier['min_quantity'] ?? 0)) {
                    $rules[] = $tier;
                }
            }
        }

        return (float) collect($rules)->max(fn($rule) => match ($rule['type'] ?? null) {
            'Porcentaje' => $base * min(100, (float) ($rule['value'] ?? 0)) / 100,
            'Fijo' => min($base, (float) ($rule['value'] ?? 0)),
            'NxN' => $this->nxnDiscount($eligible, (int) ($rule['nxn_buy'] ?? 0), (int) ($rule['nxn_pay'] ?? 0)),
            default => 0.0,
        });
    }

    /** Tope para "llevá N, pagá M": las unidades bonificadas son las más caras. */
    private function nxnDiscount($lines, int $buy, int $pay): float
    {
        if ($buy < 1 || $pay >= $buy) {
            return 0.0;
        }

        $free = intdiv((int) $lines->sum('quantity'), $buy) * ($buy - $pay);
        $discount = 0.0;
        foreach ($lines->sortByDesc('unit_price') as $line) {
            $units = min($free, $line['quantity']);
            $discount += $units * $line['unit_price'];
            $free -= $units;
        }

        return $discount;
    }

    /**
     * Costo de envío vigente si el recibido no corresponde, o null si está
     * bien. $netSubtotal: subtotal menos descuentos.
     */
    public function correctShippingCost(int $methodId, ?string $postalCode, float $netSubtotal, float $cost): ?float
    {
        if ($methodId === self::PICKUP_METHOD_ID) {
            return null;
        }

        $freeFrom = (float) (ShippingConfig::first()?->data['free_shipping_min'] ?? 0);
        $isFree = $freeFrom > 0 && $netSubtotal >= $freeFrom - self::TOLERANCE;

        $prices = $this->shippingPrices($postalCode);
        // Sin tarifas cargadas no hay contra qué comparar: no se frena la venta.
        if (empty($prices)) {
            return null;
        }

        foreach ($isFree ? [0.0, ...$prices] : $prices as $price) {
            if (abs($cost - $price) <= self::TOLERANCE) {
                return null;
            }
        }

        return $isFree ? 0.0 : $prices[0];
    }

    /**
     * Tarifas activas de las zonas del código postal, y al final la de la zona
     * sin códigos ("todo el país"), que la web usa cuando no reconoce el CP.
     */
    private function shippingPrices(?string $postalCode): array
    {
        // "C1428ABC" y "B1636" se buscan por sus 4 dígitos.
        $code = preg_match('/\d{4}/', (string) $postalCode, $m) ? $m[0] : null;
        $zones = ShippingZone::where('status_id', self::ACTIVE_STATUS_ID)->get();

        $matching = $code
            ? $zones->filter(fn($z) => in_array($code, array_map('strval', $z->postal_codes ?? []), true))
            : collect();
        $default = $zones->filter(fn($z) => empty($z->postal_codes));

        $options = ShippingOption::where('status_id', self::ACTIVE_STATUS_ID)
            ->where('is_shipping_free', 0)
            ->orderBy('options_order')
            ->get()
            ->groupBy('zone_id');

        return $matching->concat($default)
            ->flatMap(fn($zone) => $options->get($zone->id, collect())->pluck('price'))
            ->map(fn($price) => (float) $price)
            ->unique()
            ->values()
            ->all();
    }
}
