<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Products the admin adds himself, and the orders for them (never sent to Mart).
        Schema::table('products', fn (Blueprint $table) => $table->boolean('is_own')->default(false));
        Schema::table('orders', fn (Blueprint $table) => $table->boolean('is_own')->default(false));
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('is_own'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('is_own'));
    }
};
