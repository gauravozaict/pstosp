<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrestashopConnection extends Model
{
    protected $fillable = [
        'shop_id',
        'api_url',
        'api_key',
        'debug_mode',
        'language_config',
        'prestashop_shop_id',
        'prestashop_shop_name',
    ];

    protected $casts = [
        'api_key' => 'encrypted',
        'debug_mode' => 'boolean',
        'language_config' => 'array',
    ];

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }
}
