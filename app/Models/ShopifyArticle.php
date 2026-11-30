<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyArticle extends Model
{
    use HasFactory;

    protected $table = 'shopify_articles';

    protected $fillable = [
        'shopify_id',
        'shopify_blog_id',
        'title',
        'handle',
        'body',
        'summary',
        'tags',
        'published_at',
        'is_published',
        'author_name',
        'image_url',
        'image_alt',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'published_at' => 'datetime',
            'is_published' => 'boolean',
        ];
    }

    public function blog(): BelongsTo
    {
        return $this->belongsTo(ShopifyBlog::class, 'shopify_blog_id', 'shopify_id');
    }
}
