<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aset_file_operations', function (Blueprint $table) {
            $table->id();
            $table->string('operation', 20);
            $table->string('status', 24)->default('pending');
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('source_path')->nullable();
            $table->string('target_path')->nullable();
            $table->char('source_sha256', 64)->nullable();
            $table->unsignedBigInteger('source_size')->nullable();
            $table->char('target_sha256', 64)->nullable();
            $table->unsignedBigInteger('target_size')->nullable();
            $table->json('document_snapshot')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index(['operation', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aset_file_operations');
    }
};
