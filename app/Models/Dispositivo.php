<?php

namespace App\Models;

use App\Enums\EstatusDispositivo;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Dispositivo autorizado (PC, tablet, celular). El administrador lo da de alta con su nombre y MAC y le genera
 * un código de un solo uso; al escribirlo en el dispositivo se guarda una llave en una cookie (aquí solo vive su
 * hash). Solo opera con estatus Activo; Suspendido se reactiva, Baja es definitiva. Eliminar lo quita de la lista
 * (borrado lógico): no vuelve a operar, pero su llave se sigue reconociendo para bloquearla y anotarlo.
 */
class Dispositivo extends Model
{
    use SoftDeletes;

    protected $table = 'dispositivos';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'estatus' => EstatusDispositivo::class,
            'codigo_expira_at' => 'datetime',
            'activado_at' => 'datetime',
            'ultimo_uso_at' => 'datetime',
            'uso_admin_at' => 'datetime',
            'revocado_at' => 'datetime',
        ];
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(DispositivoEvento::class);
    }

    /**
     * MAC en formato AA:BB:CC:DD:EE:FF. Acepta separadores ":", "-", "." o ninguno (como la muestran Windows,
     * Linux o un switch). Null si no es una MAC de 12 dígitos hexadecimales o es la nula / la de difusión.
     */
    public static function normalizarMac(?string $mac): ?string
    {
        $hex = strtoupper(preg_replace('/[\s:.\-]/', '', (string) $mac));

        if (! preg_match('/^[0-9A-F]{12}$/', $hex) || in_array($hex, ['000000000000', 'FFFFFFFFFFFF'], true)) {
            return null;
        }

        return implode(':', str_split($hex, 2));
    }

    public function operable(): bool
    {
        return $this->estatus === EstatusDispositivo::Activo && ! $this->trashed();
    }

    /** Si ya se activó en el dispositivo o espera su código. */
    public function conexion(): string
    {
        return match (true) {
            $this->activado_at !== null => 'Vinculado',
            $this->codigo_hash !== null && $this->codigo_expira_at?->isPast() => 'Código vencido',
            $this->codigo_hash !== null => 'Esperando activación',
            default => 'Sin vincular',
        };
    }

    /**
     * Código nuevo para (re)vincular el dispositivo, p. ej. si se borró la cookie del navegador.
     * La llave anterior deja de servir.
     */
    /** Letras y números del código, sin los que se confunden al leerlos o teclearlos (0/O, 1/I/L). */
    public const ALFABETO = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * Como se guarda y compara el código: mayúsculas y XXXX-XXXX. Así "ab12cd34", "AB12 CD34" o "ab12-cd34"
     * (sin guion, con espacios, en minúsculas) son el mismo código.
     */
    public static function normalizarCodigo(string $codigo): string
    {
        $limpio = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codigo));

        return strlen($limpio) === 8 ? substr($limpio, 0, 4).'-'.substr($limpio, 4) : $limpio;
    }

    public function nuevoCodigo(): string
    {
        $letra = fn () => self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
        $codigo = implode('', array_map(fn () => $letra(), range(1, 4))).'-'.implode('', array_map(fn () => $letra(), range(1, 4)));

        $this->update([
            'codigo_hash' => hash('sha256', $codigo),
            'codigo_expira_at' => now()->addHours((int) config('aa.dispositivos.codigo_vigencia_horas', 24)),
            'token_hash' => null,
            'activado_at' => null,
        ]);

        return $codigo;
    }

    /** Dispositivo activo cuyo código vigente es este (sin canjearlo), o null. */
    public static function porCodigo(string $codigo): ?self
    {
        return static::query()
            ->where('codigo_hash', hash('sha256', self::normalizarCodigo($codigo)))
            ->where('estatus', EstatusDispositivo::Activo)
            ->whereNull('activado_at')
            ->where('codigo_expira_at', '>', now())
            ->first();
    }

    /** Canjea el código de un dispositivo activo. Devuelve la llave en claro para la cookie, o null si no sirve. */
    public static function activar(string $codigo): ?string
    {
        $codigo = self::normalizarCodigo($codigo);
        $dispositivo = self::porCodigo($codigo);

        if (! $dispositivo) {
            self::anotarRechazo($codigo);

            return null;
        }

        $token = Str::random(64);

        $dispositivo->update([
            'token_hash' => hash('sha256', $token),
            'codigo_hash' => null,
            'activado_at' => now(),
            'ultimo_uso_at' => now(),
        ]);

        DispositivoEvento::anotar($dispositivo, auth()->user(), 'Dispositivo vinculado', 'Se capturó el código en el dispositivo');

        return $token;
    }

    /**
     * Al usuario se le dice solo "no es válido o ya venció"; en la bitácora queda el motivo real para que el
     * administrador sepa qué pasó (mal tecleado, vencido, reemplazado por uno nuevo, dispositivo suspendido...).
     */
    private static function anotarRechazo(string $codigo): void
    {
        $usuario = auth()->user();
        $quien = $usuario ? "{$usuario->username} ({$usuario->rol->label()})" : 'Sin sesión';
        $d = static::withTrashed()->where('codigo_hash', hash('sha256', $codigo))->first();

        $motivo = match (true) {
            $d === null => 'no corresponde a ningún dispositivo: mal tecleado, o ya se generó otro código para ese dispositivo',
            $d->trashed() => "es de «{$d->nombre}», que fue eliminado",
            $d->estatus !== EstatusDispositivo::Activo => "es de «{$d->nombre}», que está {$d->estatus->label()}",
            $d->activado_at !== null => "es de «{$d->nombre}», que ya se activó",
            default => "es de «{$d->nombre}» y venció el ".$d->codigo_expira_at?->translatedFormat('j M Y, H:i'),
        };

        DispositivoEvento::anotar($d, $usuario, 'Código rechazado', "{$quien} capturó un código que {$motivo}");
    }

    /** Mensaje para el dispositivo que no puede operar. */
    public function avisoBloqueo(): string
    {
        return $this->trashed()
            ? 'Este dispositivo fue eliminado de la lista de autorizados y ya no puede usar el sistema.'
            : $this->estatus->avisoBloqueo();
    }

    /** Cómo se anota en la bitácora un intento de uso bloqueado. */
    public function motivoBloqueo(): string
    {
        return 'Intento de uso con dispositivo '.($this->trashed() ? 'eliminado' : mb_strtolower($this->estatus->label()));
    }

    /** La MAC ya está en otro dispositivo que puede operar (activo o suspendido, sin eliminar). */
    public static function macOcupada(string $mac, ?int $salvo = null): bool
    {
        return static::query()->where('mac', $mac)->where('estatus', '!=', EstatusDispositivo::Baja->value)
            ->when($salvo, fn ($q) => $q->whereKeyNot($salvo))->exists();
    }

    /**
     * El dispositivo de esa llave, con cualquier estatus e incluso eliminado (quien llama decide si opera).
     * Null si la llave no existe.
     */
    public static function porLlave(?string $token): ?self
    {
        if (! $token || strlen($token) !== 64) {
            return null;
        }

        return static::withTrashed()->where('token_hash', hash('sha256', $token))->first();
    }

    public function marcarUso(?User $usuario = null): void
    {
        $cambios = [];

        if ($this->ultimo_uso_at === null || $this->ultimo_uso_at->diffInMinutes(now()) >= 5) {
            $cambios['ultimo_uso_at'] = now();
        }

        if ($usuario?->rol === Rol::Admin && ($this->uso_admin_at === null || $this->uso_admin_at->diffInMinutes(now()) >= 5)) {
            $cambios['uso_admin_at'] = now();
        }

        if ($cambios !== []) {
            $this->forceFill($cambios)->save();
        }
    }

    /** El primer equipo, autorizado por SYSDBA con el código inicial. */
    public function esDeSysdba(): bool
    {
        return $this->codigo_inicial_hash !== null;
    }

    /** Dispositivos que operan y desde los que entra un administrador (o el del SYSDBA). */
    public function scopeDeAdministrador(Builder $query): void
    {
        $query->where('estatus', EstatusDispositivo::Activo)
            ->where(fn ($q) => $q->whereNotNull('uso_admin_at')->orWhereNotNull('codigo_inicial_hash'));
    }

    /**
     * Por qué este administrador no puede cambiar este dispositivo; null si sí puede.
     *
     * @param  bool  $quitaAcceso  Suspender, dar de baja o eliminar (no "Nuevo código" ni editar).
     */
    public function proteccionPara(User $usuario, ?self $actual, bool $quitaAcceso): ?string
    {
        if ($this->esDeSysdba() && ! $usuario->esSysdba()) {
            return "{$this->nombre} es el equipo del SYSDBA: solo el usuario SYSDBA puede cambiarlo o eliminarlo.";
        }

        if ($actual?->is($this)) {
            return "{$this->nombre} es el equipo que estás usando. Hazlo desde otro dispositivo autorizado.";
        }

        if ($quitaAcceso && $this->operable() && static::deAdministrador()->whereKey($this->id)->exists()
            && static::deAdministrador()->whereKeyNot($this->id)->doesntExist()) {
            return "{$this->nombre} es el último equipo autorizado de un administrador. Autoriza primero otro equipo "
                .'desde el que entre un administrador; si no, nadie podría volver a entrar a Dispositivos.';
        }

        return null;
    }
}
