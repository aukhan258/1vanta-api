<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('website_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 200);
            $table->string('slug', 160);
            $table->string('excerpt', 600)->nullable();
            $table->json('content');
            $table->string('status', 20)->default('draft');
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->string('featured_image', 2048)->nullable();
            $table->boolean('allow_comments')->default(true);
            $table->string('seo_title', 200)->nullable();
            $table->string('meta_description', 1000)->nullable();
            $table->timestamps();
            $table->unique(['website_id', 'slug']);
            $table->index(['website_id', 'status', 'published_at']);
        });

        Schema::create('website_post_terms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('website_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('name', 120);
            $table->string('slug', 140);
            $table->timestamps();
            $table->unique(['website_id', 'kind', 'slug']);
        });

        Schema::create('website_post_term', function (Blueprint $table): void {
            $table->foreignId('post_id')->constrained('website_posts')->cascadeOnDelete();
            $table->foreignId('term_id')->constrained('website_post_terms')->cascadeOnDelete();
            $table->primary(['post_id', 'term_id']);
        });

        Schema::create('website_post_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->constrained('website_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('snapshot');
            $table->timestamps();
            $table->index(['post_id', 'created_at']);
        });

        Schema::create('website_post_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->constrained('website_posts')->cascadeOnDelete();
            $table->string('author_name', 120);
            $table->string('author_email', 254);
            $table->text('body');
            $table->string('status', 20)->default('pending');
            $table->timestamps();
            $table->index(['post_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_post_comments');
        Schema::dropIfExists('website_post_revisions');
        Schema::dropIfExists('website_post_term');
        Schema::dropIfExists('website_post_terms');
        Schema::dropIfExists('website_posts');
    }
};
