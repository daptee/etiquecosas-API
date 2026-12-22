<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Valida el carrito que llega al crear una venta (SaleController::store)
 * contra los datos reales cargados en el admin. El carrito puede haberse
 * armado días antes y en el medio el producto pudo cambiar (precio, estado,
 * variantes, atributos o personalización): si algo no coincide, la venta no
 * se crea y el front tiene que actualizar el carrito.
 *
 * Solo aplica a ventas minoristas: el precio mayorista lo calcula el front
 * con reglas que el backend todavía no replica.
 */
class SaleCartValidationService
{
    public const ERROR_CODE = 'CART_OUT_OF_DATE';

    private const PUBLISHED_STATUS_ID = 2;
    private const VARIABLE_PRODUCT_TYPE_ID = 2;

    // El front a veces redondea a pesos enteros (ej. cobra 33354 por un
    // precio de 33354.23): se tolera hasta $1 de diferencia por unidad.
    private const PRICE_TOLERANCE = 1.0;
    private const SUBTOTAL_TOLERANCE = 1.0;

    /**
     * Campos de texto de la personalización: clave en customization_data.form
     * => [flag de activo, flag de obligatorio, máximo de caracteres, etiqueta].
     */
    private const FORM_FIELDS = [
        'name' => ['is_name_active', 'is_name_mandatory', 'name_max_characters', 'nombre'],
        'lastName' => ['is_last_name_active', 'is_last_name_mandatory', 'last_name_max_characters', 'apellido'],
        'text' => ['is_text_active', 'is_text_mandatory', 'text_max_characters', 'texto'],
        'list' => ['is_list_active', 'is_list_mandatory', null, 'listado'],
    ];

    /**
     * Devuelve los errores encontrados, con la misma forma que los de
     * validación de Laravel ("products.N.campo" => [mensajes]), o null si
     * el carrito coincide con el admin.
     */
    public function validate(array $lines, float $subtotal): ?array
    {
        $products = Product::with(['customization', 'variants'])
            ->whereIn('id', collect($lines)->pluck('product_id')->unique())
            ->get()
            ->keyBy('id');

        $errors = [];
        $computedSubtotal = 0.0;

        foreach ($lines as $index => $line) {
            $computedSubtotal += (float) $line['unit_price'] * (int) $line['quantity'];

            $product = $products->get($line['product_id']);
            $lineErrors = $product
                ? $this->validateLine($product, $line)
                : ['product_id' => ['El producto ya no está disponible.']];

            foreach ($lineErrors as $field => $messages) {
                $errors["products.$index.$field"] = $messages;
            }
        }

        if (abs($computedSubtotal - $subtotal) > self::SUBTOTAL_TOLERANCE) {
            $errors['subtotal'] = [sprintf(
                'El subtotal (%s) no coincide con la suma de los productos (%s).',
                $this->formatPrice($subtotal),
                $this->formatPrice($computedSubtotal)
            )];
        }

        return empty($errors) ? null : $errors;
    }

    private function validateLine(Product $product, array $line): array
    {
        if ((int) $product->product_status_id !== self::PUBLISHED_STATUS_ID) {
            return ['product_id' => ["El producto \"{$product->name}\" ya no está disponible."]];
        }

        $variant = null;
        $variantId = $line['variant_id'] ?? null;

        if ((int) $product->product_type_id === self::VARIABLE_PRODUCT_TYPE_ID) {
            // Que venga variant_id ya lo valida validateVariantSelection().
            // variants excluye las borradas (soft delete).
            $variant = $variantId ? $product->variants->firstWhere('id', (int) $variantId) : null;
            if ($variantId && !$variant) {
                return ['variant_id' => ["La variante elegida de \"{$product->name}\" ya no está disponible."]];
            }
        } elseif ($variantId) {
            return ['variant_id' => ["El producto \"{$product->name}\" ya no tiene variantes."]];
        }

        $errors = [];

        if ($variant) {
            $attributeErrors = $this->validateSelectedAttributes($product, $variant, $line['selected_attributes'] ?? []);
            if ($attributeErrors) {
                $errors['selected_attributes'] = $attributeErrors;
            }
        }

        $expectedPrice = $this->currentPrice($product, $variant);
        if (abs((float) $line['unit_price'] - $expectedPrice) > self::PRICE_TOLERANCE) {
            $errors['unit_price'] = [sprintf(
                'El precio de "%s" cambió: ahora es %s.',
                $product->name,
                $this->formatPrice($expectedPrice)
            )];
        }

        $customizationErrors = $this->validateCustomization($product, $line['customization_data'] ?? null);
        if ($customizationErrors) {
            $errors['customization_data'] = $customizationErrors;
        }

        return $errors;
    }

    /**
     * Precio vigente: el de la variante si tiene uno propio (> 0), si no el
     * del producto; en ambos casos el precio de oferta si está vigente.
     */
    public function currentPrice(Product $product, ?ProductVariant $variant): float
    {
        $variantData = $variant ? ($variant->variant ?? []) : [];

        if ((float) ($variantData['price'] ?? 0) > 0) {
            return $this->priceWithDiscount(
                (float) $variantData['price'],
                $variantData['discounted_price'] ?? null,
                $variantData['discounted_start'] ?? null,
                $variantData['discounted_end'] ?? null
            );
        }

        return $this->priceWithDiscount(
            (float) $product->price,
            $product->discounted_price,
            $product->discounted_start,
            $product->discounted_end
        );
    }

    private function priceWithDiscount(float $price, $discounted, $start, $end): float
    {
        $discounted = (float) ($discounted ?? 0);
        if ($discounted <= 0 || $discounted >= $price) {
            return $price;
        }

        $today = Carbon::today();
        if ($start && $today->lt(Carbon::parse($start)->startOfDay())) {
            return $price;
        }
        if ($end && $today->gt(Carbon::parse($end)->startOfDay())) {
            return $price;
        }

        return $discounted;
    }

    /**
     * Atributos "Todos" (comodín) de la variante: por cada uno el cliente
     * tiene que haber elegido un valor que siga habilitado, y no puede
     * mandar selecciones de atributos que la variante ya no tiene.
     */
    private function validateSelectedAttributes(Product $product, ProductVariant $variant, ?array $selected): array
    {
        $available = collect($variant->variant['available_attributes'] ?? [])
            ->keyBy(fn($entry) => (int) $entry['attribute_id']);
        $selections = collect($selected ?? [])
            ->filter(fn($s) => !empty($s['attribute_id']))
            ->keyBy(fn($s) => (int) $s['attribute_id']);

        $errors = [];

        foreach ($available as $attributeId => $entry) {
            $selection = $selections->get($attributeId);
            $valueId = $selection['attribute_value_id'] ?? null;
            $allowed = collect($entry['available_value_ids'] ?? [])->map(fn($id) => (int) $id);

            if (!$valueId) {
                $errors[] = "Falta elegir una opción para \"{$product->name}\".";
            } elseif (!$allowed->contains((int) $valueId)) {
                $errors[] = "Una de las opciones elegidas para \"{$product->name}\" ya no está disponible.";
            }
        }

        if ($selections->keys()->diff($available->keys())->isNotEmpty()) {
            $errors[] = "Las opciones de \"{$product->name}\" cambiaron.";
        }

        return array_values(array_unique($errors));
    }

    private function validateCustomization(Product $product, $rawData): array
    {
        $data = $this->decodeCustomization($rawData);
        $form = is_array($data['form'] ?? null) ? $data['form'] : [];
        $config = $product->is_customizable ? ($product->customization->customization ?? null) : null;

        $errors = [];

        foreach (self::FORM_FIELDS as $key => [$activeFlag, $mandatoryFlag, $maxKey, $label]) {
            $value = trim((string) ($form[$key] ?? ''));
            $active = $config && !empty($config[$activeFlag]);

            if (!$active) {
                if ($value !== '') {
                    $errors[] = "\"{$product->name}\" ya no lleva {$label} en la personalización.";
                }
                continue;
            }

            if ($value === '' && !empty($config[$mandatoryFlag])) {
                $errors[] = "Falta completar el {$label} de \"{$product->name}\".";
            }

            $max = $maxKey ? (int) ($config[$maxKey] ?? 0) : 0;
            if ($max > 0 && mb_strlen($value) > $max) {
                $errors[] = "El {$label} de \"{$product->name}\" admite hasta {$max} caracteres.";
            }
        }

        foreach (['color' => ['is_colors_active', 'colors', 'color'], 'icon' => ['is_icons_active', 'icons', 'ícono']] as $key => [$activeFlag, $listKey, $label]) {
            $chosen = $data[$key] ?? null;
            if (empty($chosen)) {
                continue;
            }

            // Si la opción está desactivada no se valida: el front manda
            // igual el color/ícono en productos que no lo usan.
            if (!$config || empty($config[$activeFlag])) {
                continue;
            }

            // Lista vacía = el admin no restringió las opciones.
            $allowed = collect($config[$listKey] ?? [])->map(fn($id) => (int) $id);
            $chosenId = is_array($chosen) ? ($chosen['id'] ?? null) : $chosen;
            if ($allowed->isNotEmpty() && !$allowed->contains((int) $chosenId)) {
                $errors[] = "El {$label} elegido para \"{$product->name}\" ya no está disponible.";
            }
        }

        return $errors;
    }

    /**
     * customization_data llega como JSON (a veces doblemente codificado).
     */
    private function decodeCustomization($raw): array
    {
        for ($i = 0; $i < 2 && is_string($raw); $i++) {
            $raw = json_decode($raw, true);
        }

        return is_array($raw) ? $raw : [];
    }

    private function formatPrice(float $value): string
    {
        return '$' . number_format($value, 2, ',', '.');
    }
}
