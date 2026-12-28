<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Product;
use App\Models\PersonalizationColor;
use App\Models\PersonalizationIcon;

class ProductCustomization extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_id',
        'customization',
    ];

    protected $casts = [
        'customization' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    // 🔹 Colors relacionados
    public function getColorsAttribute()
    {
        $ids = $this->customization['colors'] ?? [];
        return PersonalizationColor::whereIn('id', $ids)->get();
    }

    // 🔹 Icons relacionados
    public function getIconsAttribute()
    {
        $ids = $this->customization['icons'] ?? [];
        return PersonalizationIcon::whereIn('id', $ids)->orderBy('name', 'asc')->get();
    }

    public function toArray()
    {
        $array = parent::toArray();

        // Un máximo vacío ("") se devuelve como null: el front lo toma como
        // límite 0 y bloquea el botón de agregar al carrito.
        $array['customization'] = [
            'is_details_active' => $this->customization['is_details_active'] ?? 0,
            'is_colors_active' => $this->customization['is_colors_active'] ?? 0,
            'is_icons_active' => $this->customization['is_icons_active'] ?? 0,
            'is_name_active' => $this->customization['is_name_active'] ?? 0,
            'is_last_name_active' => $this->customization['is_last_name_active'] ?? 0,
            'is_text_active' => $this->customization['is_text_active'] ?? 0,
            'is_list_active' => $this->customization['is_list_active'] ?? 0,
            'text' => $this->customization['text'] ?? null,
            'name_max_characters' => ($this->customization['name_max_characters'] ?? null) ?: null,
            'is_name_mandatory' => $this->customization['is_name_mandatory'] ?? 0,
            'last_name_max_characters' => ($this->customization['last_name_max_characters'] ?? null) ?: null,
            'is_last_name_mandatory' => $this->customization['is_last_name_mandatory'] ?? 0,
            'text_max_characters' => ($this->customization['text_max_characters'] ?? null) ?: null,
            'is_text_mandatory' => $this->customization['is_text_mandatory'] ?? 0,
            'is_list_mandatory' => $this->customization['is_list_mandatory'] ?? 0,
            'colors' => $this->colors, // 👈 trae objetos PersonalizationColor
            'icons' => $this->icons,  // 👈 trae objetos PersonalizationIcon
        ];

        return $array;
    }
}
