<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('websites')
            ->where('id', 1)
            ->update([
                'name' => 'Iron Zone',
                'domain' => 'pitchoptimizer.com',
                'url' => 'https://pitchoptimizer.com/',
                'category' => 'Fitness',
                'description' => "Pakistan's premium gym gear store. Original gym suits, equipment, water bottles, training shoes, fast delivery, and cash on delivery.",
                'status' => 'active',
                'updated_at' => now(),
            ]);

        DB::table('website_pages')
            ->updateOrInsert(
                [
                    'website_id' => 1,
                    'path' => '/',
                ],
                [
                    'title' => 'Home',
                    'slug' => 'home',
                    'content' => "IRON ZONE\n\nAbout Iron Zone\n\nIron Zone Pakistan ka #1 gym products store hai. Hum premium quality gym suits, equipment, water bottles aur training shoes provide karte hain.\n\n100% original products, fast delivery 2-5 din mein poore Pakistan mein. Cash on Delivery available hai.",
                    'status' => 'published',
                    'sort_order' => 0,
                    'seo_title' => 'Iron Zone | Premium Gym Products in Pakistan',
                    'meta_description' => 'Shop premium gym suits, dumbbells, tracksuits, training shoes and gym equipment across Pakistan. Fast delivery and Cash on Delivery.',
                    'primary_keyword' => 'gym products Pakistan',
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );

        Cache::forget('website:by-host:pitchoptimizer.com');
        Cache::forget('website:by-host:www.pitchoptimizer.com');
        Cache::forget('page:by-path:website:1:path='.md5('/'));
    }

    public function down(): void
    {
        DB::table('websites')
            ->where('id', 1)
            ->update([
                'name' => 'Global Study Grants',
                'domain' => 'pitchoptimizer.com',
                'url' => 'https://pitchoptimizer.com/',
                'category' => 'Other',
                'description' => 'Global Study Grants (globalstudygrants.com) is an informational scholarship directory helping international students find and compare study-abroad opportunities worldwide.',
                'status' => 'active',
                'updated_at' => now(),
            ]);

        Cache::forget('website:by-host:pitchoptimizer.com');
        Cache::forget('website:by-host:www.pitchoptimizer.com');
        Cache::forget('page:by-path:website:1:path='.md5('/'));
    }
};
