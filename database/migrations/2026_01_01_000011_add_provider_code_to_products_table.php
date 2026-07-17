<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            /* The upstream's own code for this bundle. Ours is the SKU; theirs is
               whatever they call it. Without it, delivery cannot be automated. */
            $table->string('provider_code')->nullable()->after('sku');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('provider_code');
        });
    }
};
