<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShopifyBlog extends Model
{
    use HasFactory;

    protected $table = 'shopify_blogs';

    protected $fillable = [
        'shopify_id',
        'title',
        'handle',
        'comment_policy',
        'tags',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
        ];
    }

    public function articles(): HasMany
    {
        return $this->hasMany(ShopifyArticle::class, 'shopify_blog_id', 'shopify_id');
    }
}
