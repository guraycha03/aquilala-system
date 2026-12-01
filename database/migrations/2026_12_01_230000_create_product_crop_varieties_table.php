<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_crop_varieties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('crop_type');
            $table->string('variety_key', 60);
            $table->timestamps();

            $table->unique(['product_id', 'crop_type', 'variety_key']);
            $table->index(['crop_type', 'variety_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_crop_varieties');
    }
};
