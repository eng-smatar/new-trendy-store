<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Products the admin chose to show in the Facebook shop.
        Schema::table('products', fn (Blueprint $table) => $table->boolean('facebook')->default(false)->index());
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('facebook'));
    }
};
