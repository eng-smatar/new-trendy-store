<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Categories the admin created while importing; Mart's come from the sync.
        Schema::table('categories', fn (Blueprint $table) => $table->boolean('is_own')->default(false));
    }

    public function down(): void
    {
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('is_own'));
    }
};
