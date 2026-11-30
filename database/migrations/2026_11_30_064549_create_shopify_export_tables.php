<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('shopify_collections', function (Blueprint $table) {
            $table->id();
            $table->string('shopify_id')->unique();
            $table->string('title');
            $table->string('handle')->nullable()->index();
            $table->longText('description_html')->nullable();
            $table->timestamp('updated_at_shopify')->nullable();
            $table->string('sort_order')->nullable();
            $table->string('seo_title')->nullable();
            $table->text('seo_description')->nullable();
            $table->text('image_url')->nullable();
            $table->text('image_alt')->nullable();
            $table->json('rule_set')->nullable();
            $table->timestamps();
        });

        Schema::create('shopify_collection_products', function (Blueprint $table) {
            $table->id();
            $table->string('shopify_collection_id')->index();
            $table->string('shopify_product_id')->index();
            $table->string('product_handle')->nullable();
            $table->string('product_title')->nullable();
            $table->timestamps();

            $table->unique(['shopify_collection_id', 'shopify_product_id'], 'shop_col_prod_unique');
        });

        Schema::create('shopify_blogs', function (Blueprint $table) {
            $table->id();
            $table->string('shopify_id')->unique();
            $table->string('title');
            $table->string('handle')->nullable()->index();
            $table->string('comment_policy')->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();
        });

        Schema::create('shopify_articles', function (Blueprint $table) {
            $table->id();
            $table->string('shopify_id')->unique();
            $table->string('shopify_blog_id')->index();
            $table->string('title');
            $table->string('handle')->nullable()->index();
            $table->longText('body')->nullable();
            $table->text('summary')->nullable();
            $table->json('tags')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->boolean('is_published')->default(false);
            $table->string('author_name')->nullable();
            $table->text('image_url')->nullable();
            $table->text('image_alt')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shopify_articles');
        Schema::dropIfExists('shopify_blogs');
        Schema::dropIfExists('shopify_collection_products');
        Schema::dropIfExists('shopify_collections');
    }
};
