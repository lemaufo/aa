<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una línea de la bitácora de respaldos (ver App\Listeners\AnotarRespaldo y la pantalla Respaldos). */
class Respaldo extends Model
{
    public const DESTINOS = ['respaldos' => 'Servidor', 'google' => 'Google Drive'];

    protected $fillable = ['estado', 'disco', 'archivo', 'tamano', 'mensaje', 'user_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Tamaño legible sin depender de la extensión intl (puede no estar en el PHP del servidor). */
    public static function tamanoLegible(int|float|null $bytes): string
    {
        $bytes = (float) $bytes;
        $unidades = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($unidades) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $bytes : number_format($bytes, 1)).' '.$unidades[$i];
    }

    public function destino(): string
    {
        return self::DESTINOS[$this->disco] ?? (string) $this->disco;
    }
}
