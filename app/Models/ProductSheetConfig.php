<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Configuración de exportación a Google Sheets de un producto.
 */
class ProductSheetConfig extends Model
{
    public const TAB_TEXTIL = 'textil';
    public const TAB_VINILO = 'vinilo';
    public const TAB_OWN = 'own';

    public const QUANTITY_COLUMN = 'column';
    public const QUANTITY_ROWS = 'rows';

    protected $fillable = [
        'product_id',
        'enabled',
        'sheet_destination_id',
        'tab',
        'own_tab_name',
        'quantity_mode',
        'apply_to_combos',
        'combo_product_ids',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'apply_to_combos' => 'boolean',
        'combo_product_ids' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function destination()
    {
        return $this->belongsTo(SheetDestination::class, 'sheet_destination_id');
    }

    /**
     * Pestaña que se usa de verdad: en planillas de proveedor siempre es la
     * propia del producto, aunque haya quedado otro valor guardado.
     */
    public function effectiveTab(): string
    {
        if (!$this->destination || !$this->destination->isInternal()) {
            return self::TAB_OWN;
        }
        return $this->tab ?: self::TAB_OWN;
    }

    /** Pestaña compartida por material (Textil / Vinilo): lleva columna "Producto". */
    public function isSharedTab(): bool
    {
        return $this->effectiveTab() !== self::TAB_OWN;
    }

    /** Nombre real de la pestaña en la planilla. */
    public function resolveTabName(): string
    {
        $tab = $this->effectiveTab();
        if ($tab === self::TAB_TEXTIL) {
            return $this->destination->textil_tab;
        }
        if ($tab === self::TAB_VINILO) {
            return $this->destination->vinilo_tab;
        }

        $name = trim($this->own_tab_name ?: ($this->product->name ?? "Producto {$this->product_id}"));

        // Google limita el nombre de pestaña a 100 caracteres.
        return mb_substr($name, 0, 100);
    }

    /** IDs de productos cuyas ventas alimentan esta configuración. */
    public function sourceProductIds(): array
    {
        $ids = [(int) $this->product_id];
        if ($this->apply_to_combos) {
            $ids = array_merge($ids, array_map('intval', $this->combo_product_ids ?? []));
        }
        return array_values(array_unique($ids));
    }
}
