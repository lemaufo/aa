<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Última vez que un administrador entró desde el dispositivo. Sirve para no quitarle el acceso al último equipo
| de administrador: sin él nadie podría volver a entrar a Dispositivos autorizados a generar códigos.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispositivos', function (Blueprint $table) {
            $table->timestamp('uso_admin_at')->nullable()->after('ultimo_uso_at');
        });
    }

    public function down(): void
    {
        Schema::table('dispositivos', function (Blueprint $table) {
            $table->dropColumn('uso_admin_at');
        });
    }
};
