<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderStatusMapping extends Model
{
    protected $table = 'order_status_mappings';

    protected $fillable = [
        'shop_id',
        'prestashop_state_id',
        'prestashop_state_name',
        'shopify_financial_status',
        'shopify_fulfillment_status',
        'shopify_order_status',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
