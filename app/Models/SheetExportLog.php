<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SheetExportLog extends Model
{
    protected $fillable = [
        'sale_product_id',
        'product_sheet_config_id',
        'sale_id',
        'sheet_destination_id',
        'tab',
        'rows_written',
        'status',
        'error',
        'exported_at',
    ];

    protected $casts = [
        'exported_at' => 'datetime',
    ];

    public function saleProduct()
    {
        return $this->belongsTo(SaleProduct::class);
    }

    public function config()
    {
        return $this->belongsTo(ProductSheetConfig::class, 'product_sheet_config_id');
    }

    public function destination()
    {
        return $this->belongsTo(SheetDestination::class, 'sheet_destination_id');
    }
}
