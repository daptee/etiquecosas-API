<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{

    protected $table = 'sales';

    protected $fillable = [
        'client_id',
        'channel_id',
        'external_id',
        'address',
        'locality_id',
        'postal_code',
        'client_shipping_id',
        'subtotal',
        'discount_percent',
        'discount_amount',
        'total',
        'payment_method_id',
        'shipping_cost',
        'shipping_method_id',
        'customer_notes',
        'internal_comments',
        'sale_status_id',
        'sale_id',
        'recovered_sale_id',
        'is_recovered_cart',
        'user_id',
        'cadete_id',
        'receiver_name',
        'receiver_dni',
        'receiver_observations',
        'delivered_at',
        'fb_data',
    ];

    protected $casts = [
        'fb_data' => 'array',
        'is_recovered_cart' => 'boolean',
    ];

    // 🔹 Relaciones
    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function cadete()
    {
        return $this->belongsTo(User::class, 'cadete_id');
    }

    public function channel()
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    public function shippingMethod()
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_method_id');
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function status()
    {
        return $this->belongsTo(SaleStatus::class, 'sale_status_id');
    }

    public function parentSale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function childSales()
    {
        return $this->hasMany(Sale::class, 'sale_id');
    }

    // Venta original de la que ESTA venta es una recuperación de carrito
    // abandonado (distinto de parentSale/sale_id, que es la asociación manual).
    public function recoveredFromSale()
    {
        return $this->belongsTo(Sale::class, 'recovered_sale_id');
    }

    // Ventas que recuperaron el carrito de ESTA venta.
    public function cartRecoverySales()
    {
        return $this->hasMany(Sale::class, 'recovered_sale_id');
    }

    public function products()
    {
        return $this->hasMany(SaleProduct::class, 'sale_id');
    }

    public function statusHistory()
    {
        return $this->hasMany(SaleStatusHistory::class, 'sale_id');
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    public function abandonedCartLog()
    {
        return $this->hasOne(AbandonedCartLog::class);
    }

    public function coupons()
    {
        return $this->belongsToMany(Coupon::class, 'coupon_sale')
            ->withPivot('discount_amount')
            ->withTimestamps();
    }

    public function locality()
    {
        return $this->belongsTo(Locality::class, 'locality_id');
    }

    /**
     * Pasa la venta a Aprobado solo si sigue pendiente o rechazada. El webhook
     * y la vuelta de Mercado Pago llegan casi juntos: solo uno obtiene true,
     * y ese es el que manda los mails y descuenta stock.
     */
    public function claimApproval(): bool
    {
        $claimed = static::whereKey($this->id)
            ->whereIn('sale_status_id', [8, 9])
            ->update(['sale_status_id' => 1]) === 1;

        $this->refresh();

        return $claimed;
    }

    /**
     * Verifica si la venta ya fue aprobada (status 1) alguna vez en su historial
     *
     * @return bool
     */
    public function hasBeenApproved()
    {
        return $this->statusHistory()
            ->where('sale_status_id', 1)
            ->exists();
    }

    /**
     * Fecha a usar para "bucketear" los PDFs consolidados (Cinta Coser/Planchar,
     * Bandas, Sellos, diseños acumulables): la fecha en que la venta fue aprobada
     * (primera vez que pasó a sale_status_id = 1), o si todavía no fue aprobada,
     * la fecha de creación de la venta.
     */
    public function fechaAprobacionOCreacion(): \Carbon\Carbon
    {
        $aprobacion = $this->statusHistory()
            ->where('sale_status_id', 1)
            ->orderBy('date')
            ->first();

        return $aprobacion ? Carbon::parse($aprobacion->date) : Carbon::parse($this->created_at);
    }
}
