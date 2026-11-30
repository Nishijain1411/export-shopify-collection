<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShopifyCollection extends Model
{
    use HasFactory;

    protected $table = 'shopify_collections';

    protected $fillable = [
        'shopify_id',
        'title',
        'handle',
        'description_html',
        'updated_at_shopify',
        'sort_order',
        'seo_title',
        'seo_description',
        'image_url',
        'image_alt',
        'rule_set',
    ];

    protected function casts(): array
    {
        return [
            'updated_at_shopify' => 'datetime',
            'rule_set' => 'array',
        ];
    }

    public function products(): HasMany
    {
        return $this->hasMany(ShopifyCollectionProduct::class, 'shopify_collection_id', 'shopify_id');
    }
}
