<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Planilla de Google Sheets a la que se vuelcan ventas: la interna (pestañas
 * Textil / Vinilo / propias de producto) o la de un proveedor (solo pestañas
 * propias de producto).
 */
class SheetDestination extends Model
{
    public const TYPE_INTERNAL = 'internal';
    public const TYPE_SUPPLIER = 'supplier';

    protected $fillable = [
        'name',
        'type',
        'spreadsheet_id',
        'textil_tab',
        'vinilo_tab',
        'retention_months',
        'is_active',
    ];

    protected $casts = [
        'retention_months' => 'integer',
        'is_active' => 'boolean',
    ];

    protected $appends = ['url'];

    public function productConfigs()
    {
        return $this->hasMany(ProductSheetConfig::class);
    }

    public function isInternal(): bool
    {
        return $this->type === self::TYPE_INTERNAL;
    }

    public function getUrlAttribute(): string
    {
        return "https://docs.google.com/spreadsheets/d/{$this->spreadsheet_id}/edit";
    }

    /**
     * Acepta tanto el ID como la URL completa que copian del navegador
     * (https://docs.google.com/spreadsheets/d/{ID}/edit#gid=0).
     */
    public static function extractSpreadsheetId(string $value): string
    {
        $value = trim($value);
        if (preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $value, $m)) {
            return $m[1];
        }
        return $value;
    }
}
