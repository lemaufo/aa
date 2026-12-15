<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bitácora de respaldos: cada respaldo (o falla) por destino, y quién lo pidió si fue a mano. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('respaldos', function (Blueprint $table) {
            $table->id();
            $table->string('estado', 10);              // ok | error
            $table->string('disco', 30)->nullable();   // respaldos (servidor) | google
            $table->string('archivo')->nullable();
            $table->unsignedBigInteger('tamano')->nullable();
            $table->text('mensaje')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // null = programado
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('respaldos');
    }
};
