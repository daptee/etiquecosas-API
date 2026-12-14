<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Product;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'product_id',
        'variant',
        'stock_channels',
        'img',
        'theme_id',
    ];

    protected $casts = [
        'variant' => 'array',
        'stock_channels' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * Temática de PDF sugerida para ESTA variante puntual — tiene prioridad
     * sobre la del producto general (Product::theme()) si está seteada.
     */
    public function theme()
    {
        return $this->belongsTo(PdfTheme::class, 'theme_id');
    }

    public function getAttributesValuesAttribute()
    {
        $ids = collect($this->variant['attributesvalues'] ?? [])
            ->pluck('id')
            ->filter()
            ->toArray();

        return AttributeValue::whereIn('id', $ids)->with('attribute')->get();
    }

    /**
     * Atributos "Todos" (comodín) de esta variante: por cada uno, el atributo y la
     * lista completa de valores disponibles que el producto tiene asociados.
     */
    public function getAvailableAttributesResolvedAttribute()
    {
        $entries = collect($this->variant['available_attributes'] ?? []);
        if ($entries->isEmpty()) {
            return collect();
        }

        $attributeIds = $entries->pluck('attribute_id');
        $attributes = Attribute::whereIn('id', $attributeIds)->get()->keyBy('id');

        return $entries->map(function ($entry) use ($attributes) {
            $attribute = $attributes->get($entry['attribute_id']);
            $values = AttributeValue::whereIn('id', $entry['available_value_ids'] ?? [])->get();

            return [
                'attribute' => [
                    'id' => $entry['attribute_id'],
                    'name' => $attribute->name ?? null,
                ],
                'values' => $values->map(fn($v) => ['id' => $v->id, 'value' => $v->value])->values()->toArray(),
            ];
        })->values();
    }

    private static function normalizeStockChannels(?array $channels): ?array
    {
        if (!$channels) return $channels;
        return array_map(function ($ch) {
            if (isset($ch['is_heritable'])) {
                $ch['is_heritable'] = (int) $ch['is_heritable'];
            }
            return $ch;
        }, $channels);
    }

    /**
     * Extrae el id referenciado en el metadata, que puede venir como
     * {"value":4}, {"value":[4]} o doblemente codificado ("{\"value\":4}").
     */
    private static function idFromMetadata($metadata)
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        $value = is_array($metadata) ? ($metadata['value'] ?? null) : null;

        if (is_array($value)) {
            $value = reset($value) ?: null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private static function metadataIdsForType($attributesValues, string $type)
    {
        return $attributesValues
            ->filter(fn($attr) => ($attr->attribute->type ?? null) === $type)
            ->map(fn($attr) => self::idFromMetadata($attr->metadata))
            ->filter()
            ->unique();
    }

    /**
     * Para atributos de tipo "icon" o "typography", el metadata del valor trae
     * {"value": <id>} que apunta a personalization_icons o typographies;
     * devuelve el path del icono o del archivo de la fuente.
     * Público porque EtiquetaService lo usa también para los valores que el
     * cliente eligió en atributos "Todos" (SaleProduct::selected_attributes).
     */
    public static function formatAttributeValues($attributesValues): array
    {
        $iconIds = self::metadataIdsForType($attributesValues, 'icon');
        $icons = $iconIds->isEmpty()
            ? collect()
            : PersonalizationIcon::withTrashed()->whereIn('id', $iconIds)->pluck('icon', 'id');

        $typographyIds = self::metadataIdsForType($attributesValues, 'typography');
        $fonts = $typographyIds->isEmpty()
            ? collect()
            : TypographyFile::whereIn('typography_id', $typographyIds)
                // El más nuevo, igual que EtiquetaService para el PDF: si una
                // tipografía quedó con varios archivos, el último subido es
                // el que corrigió el admin.
                ->orderByDesc('id')
                ->get()
                ->groupBy('typography_id')
                ->map(fn($files) => $files->first()->file_path);

        return $attributesValues->map(function ($attr) use ($icons, $fonts) {
            $data = [
                'id' => $attr->id,
                'value' => $attr->value,
            ];

            $type = $attr->attribute->type ?? null;
            if ($type === 'icon') {
                $data['icon'] = $icons->get(self::idFromMetadata($attr->metadata));
            } elseif ($type === 'typography') {
                $data['font'] = $fonts->get(self::idFromMetadata($attr->metadata));
            }

            $data['attribute'] = [
                'id' => $attr->attribute->id ?? null,
                'name' => $attr->attribute->name ?? null,
                'type' => $attr->attribute->type ?? null,
            ];

            return $data;
        })->values()->toArray();
    }

    public function toArray()
    {
        $array = parent::toArray();
        $array['stock_channels'] = self::normalizeStockChannels($this->stock_channels);

        $array['variant'] = [
            'sku' => $this->variant['sku'] ?? null,
            'name' => $this->variant['name'] ?? null,
            'price' => $this->variant['price'] ?? null,
            'profit_percentage' => $this->variant['profit_percentage'] ?? null,
            'discounted_price' => $this->variant['discounted_price'] ?? null,
            'discount_percentage' => $this->variant['discount_percentage'] ?? null,
            'discounted_start' => $this->variant['discounted_start'] ?? null,
            'discounted_end' => $this->variant['discounted_end'] ?? null,
            'stock_status' => $this->variant['stock_status'] ?? null,
            'stock_quantity' => $this->variant['stock_quantity'] ?? null,
            'stock_alert' => $this->variant['stock_alert'] ?? null,
            'wholesale_price' => $this->variant['wholesale_price'] ?? null,
            'wholesale_min_amount' => $this->variant['wholesale_min_amount'] ?? null,
            'order' => $this->variant['order'] ?? null,
            'is_heritable' => isset($this->variant['is_heritable']) ? (int) $this->variant['is_heritable'] : null,
            // theme_id SÍ es una columna real (no vive en el JSON variant
            // como el resto de estos campos) — se repite acá, además de a
            // nivel raíz del array, para que aparezca donde se espera
            // encontrar cualquier otro dato de la variante.
            'theme_id' => $this->theme_id,
            'attributesvalues' => self::formatAttributeValues($this->attributes_values),
            'available_attributes' => $this->available_attributes_resolved->toArray(),
        ];

        return $array;
    }
}
