<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Solo la tabla demo de tickets: el cliente de la venta, como lo trae Microsip (CLIENTES.NOMBRE). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('demo_ventas', 'cliente')) {
            Schema::table('demo_ventas', fn (Blueprint $t) => $t->string('cliente')->nullable()->after('articulo'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('demo_ventas', 'cliente')) {
            Schema::table('demo_ventas', fn (Blueprint $t) => $t->dropColumn('cliente'));
        }
    }
};
