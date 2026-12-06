<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crash_hints', function (Blueprint $table) {
            // Who sent it, as a hash of the IP address that changes every day and cannot be turned
            // back into it: only to tell how many people a mod's public report rests on.
            $table->string('reporter', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crash_hints', function (Blueprint $table) {
            $table->dropColumn('reporter');
        });
    }
};
