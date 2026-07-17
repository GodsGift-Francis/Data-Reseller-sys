<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('networks', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();          // mtn, telecel, airteltigo
            $table->string('name');
            $table->string('brand_color', 7)->nullable();
            $table->string('logo_path')->nullable();
            $table->json('msisdn_prefixes');               // ["24","54","55","59"]
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('networks');
    }
};
