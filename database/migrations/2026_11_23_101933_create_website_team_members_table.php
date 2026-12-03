<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 50)->default('member'); // owner, admin, member, editor, viewer
            $table->json('permissions')->nullable(); // e.g., ["pages:edit", "blogs:create", "settings:view"]
            $table->boolean('can_create_websites')->default(false);
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['website_id', 'user_id'], 'website_team_members_website_id_user_id_unique');
            $table->index(['user_id', 'website_id'], 'website_team_members_user_id_website_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_team_members');
    }
};
