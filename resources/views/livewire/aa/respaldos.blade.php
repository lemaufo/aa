<?php

use App\Models\Respaldo;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Respaldos automáticos (spatie/laravel-backup): estado de la configuración, respaldos guardados en el servidor,
 * bitácora (servidor y Google Drive) y "Respaldar ahora". Solo SYSDBA; se revisa en cada petición (boot).
 */
new #[Title('Respaldos')] class extends Component {
    public function boot(): void
    {
        abort_unless(auth()->user()?->esSysdba(), 403);
    }

    #[Computed]
    public function estado(): array
    {
        return [
            'programados' => (bool) config('aa.respaldos.activos'),
            'cifrado' => filled(config('aa.respaldos.password')),
            'google' => in_array('google', (array) config('backup.backup.destination.disks'), true),
            'correo' => config('aa.respaldos.correo'),
            'carpeta' => config('filesystems.disks.respaldos.root'),
        ];
    }

    /**
     * Para resolver "Permission denied" en IIS: con qué cuenta de Windows corre PHP y si puede escribir en las dos
     * carpetas que usa el respaldo (donde arma el zip y donde lo guarda). Las crea si no existen.
     */
    #[Computed]
    public function diagnostico(): array
    {
        $cuenta = PHP_OS_FAMILY === 'Windows' ? trim((string) @shell_exec('whoami')) : (string) get_current_user();

        $carpetas = collect([
            'Donde se guardan' => config('filesystems.disks.respaldos.root'),
            'Donde se arma el zip' => config('backup.backup.temporary_directory'),
        ])->map(function ($ruta) {
            if (! is_dir($ruta)) {
                @mkdir($ruta, 0775, true);
            }

            return ['ruta' => $ruta, 'ok' => is_dir($ruta) && is_writable($ruta)];
        });

        return ['cuenta' => $cuenta ?: 'desconocida', 'carpetas' => $carpetas->all()];
    }

    /** Respaldos que hay en la carpeta del servidor, el más reciente primero. */
    #[Computed]
    public function archivos(): array
    {
        $disco = Storage::disk('respaldos');
        $carpeta = (string) config('backup.backup.name');

        if (! $disco->directoryExists($carpeta)) {
            return [];
        }

        return collect($disco->files($carpeta))
            ->filter(fn ($ruta) => str_ends_with($ruta, '.zip'))
            ->map(fn ($ruta) => ['ruta' => $ruta, 'nombre' => basename($ruta), 'tamano' => $disco->size($ruta), 'fecha' => $disco->lastModified($ruta)])
            ->sortByDesc('fecha')
            ->values()
            ->all();
    }

    #[Computed]
    public function bitacora()
    {
        return Respaldo::query()->with('user')->latest('id')->limit(30)->get();
    }

    public function respaldarAhora(): void
    {
        @set_time_limit(600);
        Context::add('respaldo_user_id', auth()->id());

        try {
            $codigo = Artisan::call('backup:run');
        } finally {
            Context::forget('respaldo_user_id');
        }

        unset($this->archivos, $this->bitacora);
        $codigo === 0
            ? $this->dispatch('toast', tipo: 'ok', mensaje: 'Respaldo terminado.')
            : $this->dispatch('toast', tipo: 'error', mensaje: 'El respaldo falló. Revisa la bitácora de abajo.');
    }

    public function descargar(string $nombre)
    {
        $ruta = config('backup.backup.name').'/'.basename($nombre);
        abort_unless(str_ends_with($ruta, '.zip') && Storage::disk('respaldos')->exists($ruta), 404);

        return Storage::disk('respaldos')->download($ruta);
    }
}; ?>

<div class="grid gap-8">
    <header class="grid gap-1.5">
        <h1 class="font-display text-[42px] font-semibold leading-none sm:text-5xl">Respaldos</h1>
        <p class="max-w-prose text-acero">Copia de la base de datos de la app y de las fotos y acuses. Se hace sola cada noche,
            se guarda en el servidor y en Google Drive. La base de Microsip no se respalda aquí: la respalda el cliente.</p>
    </header>

    <section class="panel grid gap-3 px-5 py-5 sm:grid-cols-2 lg:grid-cols-4" aria-label="Configuración">
        @php($e = $this->estado)
        @foreach ([
            ['Respaldo automático', $e['programados'], $e['programados'] ? 'Cada noche a las 2:00' : 'Apagado (AA_RESPALDOS)'],
            ['Cifrado', $e['cifrado'], $e['cifrado'] ? 'Zip con contraseña (AES-256)' : 'Sin contraseña (AA_RESPALDO_PASSWORD)'],
            ['Google Drive', $e['google'], $e['google'] ? 'Conectado' : 'Sin configurar (GOOGLE_DRIVE_*)'],
            ['Aviso por correo', filled($e['correo']), $e['correo'] ?: 'Sin correo (AA_RESPALDO_CORREO)'],
        ] as [$titulo, $ok, $detalle])
            <div class="grid gap-1">
                <span class="flex items-center gap-2 font-semibold">
                    <x-aa.icon :name="$ok ? 'check-circle' : 'exclamation-triangle'" @class(['text-ok' => $ok, 'text-peligro' => ! $ok]) />
                    {{ $titulo }}
                </span>
                <span class="text-[15px] text-acero">{{ $detalle }}</span>
            </div>
        @endforeach
    </section>

    @php($d = $this->diagnostico)
    <section class="panel grid gap-2 px-5 py-4 text-[15px]" aria-label="Permisos de carpetas">
        <p><span class="font-semibold">PHP corre como:</span> <code>{{ $d['cuenta'] }}</code></p>
        @foreach ($d['carpetas'] as $titulo => $c)
            <p class="flex flex-wrap items-center gap-2">
                <x-aa.icon :name="$c['ok'] ? 'check-circle' : 'exclamation-triangle'" @class(['text-ok' => $c['ok'], 'text-peligro' => ! $c['ok']]) />
                <span class="font-semibold">{{ $titulo }}:</span> <code>{{ $c['ruta'] }}</code>
                <span @class(['text-acero' => $c['ok'], 'text-peligro font-semibold' => ! $c['ok']])>
                    {{ $c['ok'] ? 'se puede escribir' : 'sin permiso de escritura para '.$d['cuenta'] }}
                </span>
            </p>
        @endforeach
    </section>

    <section class="grid gap-3" aria-labelledby="en-servidor">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="grid gap-1">
                <h2 id="en-servidor" class="font-display text-[28px] font-semibold leading-none">En el servidor</h2>
                <p class="text-[15px] text-acero">{{ $e['carpeta'] }}</p>
            </div>
            <button type="button" wire:click="respaldarAhora" wire:loading.attr="disabled" class="btn btn-primario">
                <span wire:loading.remove wire:target="respaldarAhora">Respaldar ahora</span>
                <span wire:loading wire:target="respaldarAhora">Respaldando...</span>
            </button>
        </div>

        <div class="panel overflow-x-auto">
            <table class="w-full min-w-[36rem] text-left">
                <thead>
                    <tr class="border-b border-linea bg-plancha/60">
                        <th scope="col" class="px-5 py-3 font-semibold">Archivo</th>
                        <th scope="col" class="px-3 py-3 font-semibold">Fecha</th>
                        <th scope="col" class="px-3 py-3 font-semibold">Tamaño</th>
                        <th scope="col" class="px-3 py-3"><span class="sr-only">Descargar</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-linea">
                    @forelse ($this->archivos as $a)
                        <tr wire:key="zip-{{ $a['nombre'] }}">
                            <td class="px-5 py-3 font-semibold">{{ $a['nombre'] }}</td>
                            <td class="px-3 py-3 text-acero">{{ \Illuminate\Support\Carbon::createFromTimestamp($a['fecha'])->timezone(config('app.timezone'))->translatedFormat('j M Y, H:i') }}</td>
                            <td class="px-3 py-3 text-acero">{{ Respaldo::tamanoLegible($a['tamano']) }}</td>
                            <td class="px-3 py-3 text-right">
                                <button type="button" wire:click="descargar('{{ $a['nombre'] }}')" class="btn btn-secundario">Descargar</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-6 text-acero">Todavía no hay respaldos en el servidor.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="grid gap-3" aria-labelledby="bitacora-respaldos">
        <h2 id="bitacora-respaldos" class="font-display text-[28px] font-semibold leading-none">Bitácora</h2>
        <div class="panel overflow-x-auto">
            <table class="w-full min-w-[40rem] text-left">
                <thead>
                    <tr class="border-b border-linea bg-plancha/60">
                        <th scope="col" class="px-5 py-3 font-semibold">Cuándo</th>
                        <th scope="col" class="px-3 py-3 font-semibold">Destino</th>
                        <th scope="col" class="px-3 py-3 font-semibold">Resultado</th>
                        <th scope="col" class="px-3 py-3 font-semibold">Quién</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-linea">
                    @forelse ($this->bitacora as $r)
                        <tr wire:key="respaldo-{{ $r->id }}">
                            <td class="px-5 py-3 text-acero">{{ $r->created_at->translatedFormat('j M Y, H:i') }}</td>
                            <td class="px-3 py-3">{{ $r->destino() }}</td>
                            <td class="px-3 py-3">
                                @if ($r->estado === 'ok')
                                    <span class="font-semibold text-ok">Correcto</span>
                                    @if ($r->tamano)<span class="text-acero"> · {{ Respaldo::tamanoLegible($r->tamano) }}</span>@endif
                                @else
                                    <span class="font-semibold text-peligro">Falló</span>
                                    <span class="block text-[15px] font-medium">{{ $r->resumenError() }}</span>
                                    <details class="mt-1 text-[15px] text-acero">
                                        <summary class="cursor-pointer">Ver el error completo</summary>
                                        <pre class="mt-1 max-h-64 overflow-auto whitespace-pre-wrap break-words rounded-md bg-plancha px-3 py-2 text-[13px]">{{ $r->mensaje }}</pre>
                                    </details>
                                @endif
                            </td>
                            <td class="px-3 py-3 text-acero">{{ $r->user?->username ?? 'Programado' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-6 text-acero">Sin respaldos registrados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
