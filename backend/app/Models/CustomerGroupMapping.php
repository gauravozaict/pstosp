<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerGroupMapping extends Model
{
    protected $table = 'customer_group_mappings';

    protected $fillable = [
        'shop_id',
        'prestashop_group_id',
        'prestashop_group_name',
        'shopify_tag',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
