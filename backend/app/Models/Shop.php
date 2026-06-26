<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Shop extends Model
{
    protected $fillable = [
        'shop_domain',
        'access_token',
        'scopes',
        'location_gid',
        'installed_at',
        'uninstalled_at',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'installed_at' => 'datetime',
        'uninstalled_at' => 'datetime',
    ];

    public function prestashopConnection()
    {
        return $this->hasOne(PrestashopConnection::class);
    }
}
