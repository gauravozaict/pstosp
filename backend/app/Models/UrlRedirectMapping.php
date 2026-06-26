<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UrlRedirectMapping extends Model
{
    protected $fillable = [
        'shop_id',
        'migration_run_id',
        'source_type',
        'prestashop_source_id',
        'old_url',
        'new_url',
        'shopify_redirect_id',
        'status',
        'error_message',
    ];

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }
}
