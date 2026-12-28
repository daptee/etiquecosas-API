<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\ClientType;
use App\Models\GeneralStatus;
use App\Models\ClientWholesale;
use App\Models\ClientAddress;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tymon\JWTAuth\Contracts\JWTSubject;

class Client extends Authenticatable implements JWTSubject
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'client_type_id',
        'name',
        'lastName',
        'email',
        'password',
        'phone',
        'status_id',
        'cuit',
        'business_name',
    ];

    protected $hidden = [
        'password',
        'remember_token', // si lo usás
        'lastname', // Ocultar lastname
    ];

    protected $appends = ['lastName']; // Agregar lastName a la respuesta

    /**
     * Accessor: expone lastname como lastName en camelCase con formato capitalizado
     */
    public function getLastNameAttribute()
    {
        $value = $this->attributes['lastname'] ?? null;
        return $value ? ucwords(strtolower($value)) : null;
    }

    public function clientType()
    {
        return $this->belongsTo(ClientType::class, 'client_type_id');
    }

    public function generalStatus()
    {
        return $this->belongsTo(GeneralStatus::class);
    }

    public function wholesales()
    {
        return $this->hasMany(ClientWholesale::class);
    }

    public function addresses()
    {
        return $this->hasMany(ClientAddress::class);
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        $claims = [
            'id' => $this->id,
            'name' => $this->name,
            'lastName' => $this->lastname,
            'email' => $this->email,
            'photo' => $this->photo,
            'clientTypeId' => $this->client_type_id,
        ];

        if ($this->client_type_id === 2) {
            $claims['cuit'] = $this->cuit;
            $claims['businessName'] = $this->business_name;
        }

        return $claims;
    }

    /**
     * Un teléfono es válido si tiene entre 8 y 15 dígitos (se ignoran espacios,
     * guiones, paréntesis y +) y no es un mismo dígito repetido.
     */
    public static function isValidPhone(?string $phone): bool
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        return preg_match('/^\d{8,15}$/', $digits) === 1
            && preg_match('/^(\d)\1+$/', $digits) !== 1;
    }
}
