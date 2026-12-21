<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\ProductType;
use App\Models\ProductStatus;
use App\Models\ProductStockStatus;
use App\Models\ProductWholesale;
use App\Models\ConfigurationTag;
use App\Models\Category;
use App\Models\Cost;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\ProductVariant;
use App\Models\ProductCustomization;
use App\Models\ProductImage;
use App\Models\Client;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'sku',
        'slug',
        'name',
        'product_type_id',
        'product_status_id',
        'price',
        'profit_percentage',
        'discounted_price',
        'discount_percentage',
        'discounted_start',
        'discounted_end',
        'product_stock_status_id',
        'stock_quantity',
        'stock_alert',
        'stock_channels',
        'wholesale_price',
        'wholesale_min_amount',
        'tag_id',
        'theme_id',
        'description',
        'shortDescription',
        'shipping_text',
        'shipping_time_text',
        'notifications_text',
        'tutorial_link',
        'is_feature',
        'is_customizable',
        'is_sale',
        'is_wholesale',
        'wholesale_hidden',
        'meta_data',
    ];

    protected $casts = [
        'meta_data' => 'array',
        'is_feature' => 'integer',
        'is_customizable' => 'integer',
        'price' => 'float',
        'profit_percentage' => 'float',
        'discounted_price' => 'float',
        'discount_percentage' => 'float',
        'wholesale_price' => 'float',
        'wholesale_min_amount' => 'integer',
        'stock_quantity' => 'integer',
        'stock_alert' => 'integer',
        'stock_channels' => 'array',
        'wholesale_hidden' => 'boolean',
    ];

    public function toArray()
    {
        $array = parent::toArray();
        if (!empty($array['stock_channels'])) {
            $array['stock_channels'] = array_map(function ($ch) {
                if (isset($ch['is_heritable'])) {
                    $ch['is_heritable'] = (int) $ch['is_heritable'];
                }
                return $ch;
            }, $array['stock_channels']);
        }
        return $array;
    }

    public function type()
    {
        return $this->belongsTo(ProductType::class, 'product_type_id');
    }

    public function status()
    {
        return $this->belongsTo(ProductStatus::class, 'product_status_id');
    }

    public function stockStatus()
    {
        return $this->belongsTo(ProductStockStatus::class, 'product_stock_status_id');
    }

    public function tag()
    {
        return $this->belongsTo(ConfigurationTag::class, 'tag_id');
    }

    /**
     * Temática de PDF sugerida para este producto a nivel general (ver
     * PdfTheme) — opcional, y de menor prioridad que la de una variante
     * puntual (ProductVariant::theme()) si ambas están seteadas.
     */
    public function theme()
    {
        return $this->belongsTo(PdfTheme::class, 'theme_id');
    }

    public function wholesales()
    {
        return $this->hasMany(ProductWholesale::class);
    }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    public function costs()
    {
        return $this->belongsToMany(Cost::class);
    }    

    public function attributes()
    {
        return $this->belongsToMany(Attribute::class)->withPivot('order')->orderByPivot('order');
    }

    public function attributeValues()
    {
        return $this->belongsToMany(AttributeValue::class)->withPivot('metadata_override');
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function customization()
    {
        return $this->hasOne(ProductCustomization::class);
    }

    public function sheetConfig()
    {
        return $this->hasOne(ProductSheetConfig::class);
    }

    public function images()
    {
        return $this->hasMany(ProductImage::class)->orderBy('position');
    }

    /**
     * Diseños de PDF del editor vinculados a este producto (solo los
     * publicados y activos: son los únicos que realmente se usan para
     * generar/previsualizar una etiqueta real). pivot.themeKey indica a
     * qué variante corresponde cada uno.
     */
    public function pdfDesigns()
    {
        return $this->belongsToMany(ProductPdfDesign::class, 'product_pdf_design_products')
            ->withPivot('id', 'theme_key', 'page_id', 'sort_order')
            ->withTimestamps()
            ->where('product_pdf_designs.is_published', true)
            ->where('product_pdf_designs.status_id', 1);
    }

    public function relatedProducts()
    {
        return $this->belongsToMany(Product::class, 'product_related_product', 'product_id', 'related_product_id');
    }

    public function excludedClients()
    {
        return $this->belongsToMany(Client::class, 'product_client_exclusions');
    }
}
