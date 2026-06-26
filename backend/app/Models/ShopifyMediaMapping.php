<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShopifyMediaMapping extends Model
{
    protected $fillable = [
        'shop_id',
        'source_type',
        'prestashop_product_id',
        'prestashop_image_id',
        'prestashop_variant_id',
        'shopify_media_id',
        'shopify_product_id',
        'alt_text',
        'position',
        'status',
        'error_message',
        'retry_count',
        'last_attempt_at',
    ];

    protected $casts = [
        'position' => 'integer',
        'retry_count' => 'integer',
        'last_attempt_at' => 'datetime',
    ];

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }
}
