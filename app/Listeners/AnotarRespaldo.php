<?php

namespace App\Listeners;

use App\Models\Respaldo;
use Illuminate\Support\Facades\Context;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Throwable;

/**
 * Bitácora de respaldos (pantalla Respaldos): una línea por destino con el resultado. Si lo pidió alguien con
 * "Respaldar ahora" queda su usuario; si fue el programador, sin usuario. Anotar nunca rompe el respaldo.
 */
class AnotarRespaldo
{
    public function handleExito(BackupWasSuccessful $evento): void
    {
        $this->anotar(function () use ($evento) {
            $destino = $evento->backupDestination;
            $ultimo = $destino->newestBackup();

            Respaldo::create([
                'estado' => 'ok',
                'disco' => $destino->diskName(),
                'archivo' => $ultimo ? basename($ultimo->path()) : null,
                'tamano' => $ultimo ? (int) $ultimo->sizeInBytes() : null,
                'user_id' => Context::get('respaldo_user_id'),
            ]);
        });
    }

    public function handleFalla(BackupHasFailed $evento): void
    {
        $this->anotar(fn () => Respaldo::create([
            'estado' => 'error',
            'disco' => $evento->backupDestination?->diskName(),
            'mensaje' => $evento->exception->getMessage(),
            'user_id' => Context::get('respaldo_user_id'),
        ]));
    }

    private function anotar(callable $paso): void
    {
        try {
            $paso();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
