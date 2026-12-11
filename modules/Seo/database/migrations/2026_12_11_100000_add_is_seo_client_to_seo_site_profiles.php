<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A profile is no longer the same thing as an SEO client. Every existing
 * profile stays one (default true); a profile made from a site's client
 * report settings is stored with false and only syncs Google data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seo_site_profiles', function (Blueprint $table) {
            $table->boolean('is_seo_client')->default(true)->after('is_enabled')->index();
        });
    }

    public function down(): void
    {
        Schema::table('seo_site_profiles', function (Blueprint $table) {
            $table->dropIndex(['is_seo_client']);
            $table->dropColumn('is_seo_client');
        });
    }
};
