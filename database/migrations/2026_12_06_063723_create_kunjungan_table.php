<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kunjungan', function (Blueprint $t) {
            $t->date('tanggal')->primary();
            $t->unsignedBigInteger('jumlah')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kunjungan');
    }
};