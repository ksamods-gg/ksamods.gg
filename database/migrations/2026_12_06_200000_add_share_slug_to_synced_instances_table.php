<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('synced_instances', function (Blueprint $table) {
            // The address of the instance's public page while its player shares it; null otherwise.
            $table->string('share_slug', 32)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('synced_instances', function (Blueprint $table) {
            $table->dropColumn('share_slug');
        });
    }
};
