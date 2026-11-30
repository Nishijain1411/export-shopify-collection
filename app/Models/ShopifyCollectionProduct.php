<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyCollectionProduct extends Model
{
    use HasFactory;

    protected $table = 'shopify_collection_products';

    protected $fillable = [
        'shopify_collection_id',
        'shopify_product_id',
        'product_handle',
        'product_title',
    ];

    public function collection(): BelongsTo
    {
        return $this->belongsTo(ShopifyCollection::class, 'shopify_collection_id', 'shopify_id');
    }
}
