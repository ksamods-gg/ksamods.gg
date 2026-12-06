<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * For the ksamods-desktop app: instances a player keeps on their account to set up on another
     * computer, and the anonymous crash hints it sends when a launch fails.
     */
    public function up(): void
    {
        Schema::create('synced_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // The app's instance export (mods, versions, profiles, loader) and its settings.toml.
            $table->json('data');
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });

        // No account, IP address or device: only which mod the app blamed and what ran with it.
        Schema::create('crash_hints', function (Blueprint $table) {
            $table->id();
            $table->string('listing_id');
            $table->string('version', 64);
            $table->string('game_version', 64)->nullable();
            // The other enabled mods, as ["id@version", ...].
            $table->json('alongside');
            $table->timestamp('created_at')->index();
            $table->index(['listing_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crash_hints');
        Schema::dropIfExists('synced_instances');
    }
};
