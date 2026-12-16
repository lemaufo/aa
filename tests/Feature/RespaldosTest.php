<?php

use App\Enums\Rol;
use App\Models\Respaldo;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Livewire\Volt\Volt;
use Spatie\Backup\Events\BackupHasFailed;

// Respaldos automáticos (spatie/laravel-backup): pantalla solo para SYSDBA, zip cifrado y bitácora.

beforeEach(function () {
    $this->withoutVite();
    // Carpeta temporal propia: las pruebas no tocan storage/respaldos ni Google Drive.
    $this->carpeta = storage_path('framework/testing/respaldos-'.uniqid());
    config([
        'filesystems.disks.respaldos.root' => $this->carpeta,
        'backup.backup.destination.disks' => ['respaldos'],
        'backup.monitor_backups.0.disks' => ['respaldos'],
        // La base de pruebas es SQLite en memoria: no hay qué volcar con mysqldump. Se respaldan las evidencias.
        'backup.backup.source.databases' => [],
        // Solo la carpeta de prueba (no las evidencias que haya en esta máquina): más rápido.
        'backup.backup.source.files.include' => [storage_path('app/private/pruebas')],
        'backup.backup.temporary_directory' => $this->carpeta.'/.tmp',
        'backup.backup.password' => 'clave-de-prueba',
        'aa.respaldos.password' => 'clave-de-prueba',
    ]);
    // spatie arma su configuración una vez por ciclo: que tome los valores de arriba.
    app()->forgetScopedInstances();
    // En el servidor se conecta al arrancar porque AA_RESPALDO_PASSWORD ya está en el .env.
    Illuminate\Support\Facades\Event::listen(Spatie\Backup\Events\BackupZipWasCreated::class, Spatie\Backup\Listeners\EncryptBackupArchive::class);
    File::ensureDirectoryExists(storage_path('app/private/pruebas'));
    File::put(storage_path('app/private/pruebas/acuse.jpg'), 'foto');
});

afterEach(function () {
    File::deleteDirectory($this->carpeta);
    File::deleteDirectory(storage_path('app/private/pruebas'));
});

function sysdbaRespaldos(): User
{
    return tap(usuario(Rol::Admin), fn (User $u) => $u->forceFill(['username' => 'sysdba', 'name' => 'SYSDBA'])->save());
}

it('solo SYSDBA entra a Respaldos', function () {
    $this->actingAs(sysdbaRespaldos())->get(route('respaldos'))->assertOk()->assertSee('Respaldar ahora');

    foreach ([Rol::Admin, Rol::Cajero, Rol::Cedis] as $rol) {
        $this->actingAs(usuario($rol))->get(route('respaldos'))->assertForbidden();
    }
});

it('dice con qué cuenta corre PHP y si puede escribir en las carpetas del respaldo', function () {
    Volt::actingAs(sysdbaRespaldos())->test('aa.respaldos')
        ->assertSee('PHP corre como:')
        ->assertSee($this->carpeta)
        ->assertSee('se puede escribir')
        ->assertDontSee('sin permiso de escritura');

    expect(is_dir($this->carpeta.'/.tmp'))->toBeTrue();
});

it('el menú muestra Respaldos solo a SYSDBA', function () {
    $this->actingAs(sysdbaRespaldos())->get(route('inicio'))->assertSee(route('respaldos'));
    $this->actingAs(usuario(Rol::Admin))->get(route('inicio'))->assertDontSee(route('respaldos'));
});

it('Respaldar ahora deja un zip cifrado en el servidor y lo anota con quién lo pidió', function () {
    $yo = sysdbaRespaldos();

    Volt::actingAs($yo)->test('aa.respaldos')->call('respaldarAhora')->assertDispatched('toast', tipo: 'ok');

    $zips = File::glob($this->carpeta.'/trazabilidad-aa/*.zip');
    expect($zips)->toHaveCount(1);

    $zip = new ZipArchive;
    $zip->open($zips[0]);
    // En Windows el zip guarda las rutas con "\"; se comparan normalizadas.
    $acuse = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->statIndex($i))
        ->first(fn ($e) => str_replace('\\', '/', $e['name']) === 'app/private/pruebas/acuse.jpg');
    expect($acuse)->not->toBeNull()
        ->and($acuse['encryption_method'])->toBe(ZipArchive::EM_AES_256);
    $zip->close();

    $anotado = Respaldo::sole();
    expect($anotado->estado)->toBe('ok')
        ->and($anotado->disco)->toBe('respaldos')
        ->and($anotado->archivo)->toBe(basename($zips[0]))
        ->and($anotado->tamano)->toBeGreaterThan(0)
        ->and($anotado->user_id)->toBe($yo->id);

    Volt::actingAs($yo)->test('aa.respaldos')->assertSee(basename($zips[0]))->assertSee('Correcto');
});

it('el respaldo programado queda sin usuario', function () {
    $this->artisan('backup:run')->assertSuccessful();

    expect(Respaldo::sole()->user_id)->toBeNull();
});

it('una falla queda en la bitácora con su motivo', function () {
    event(new BackupHasFailed(new Exception('mysqldump no se encontró')));

    $falla = Respaldo::sole();
    expect($falla->estado)->toBe('error')->and($falla->mensaje)->toBe('mysqldump no se encontró');

    Volt::actingAs(sysdbaRespaldos())->test('aa.respaldos')->assertSee('Falló')->assertSee('mysqldump no se encontró');
});

it('del error de mysqldump muestra lo que dijo mysqldump', function () {
    $falla = Respaldo::create(['estado' => 'error', 'mensaje' => "The dump process failed with a none successful exitcode.\nExitcode\n========\n2: Misuse of shell builtins\n\nOutput\n======\n<no output>\n\nError Output\n============\nmysqldump: Got error: 1045: Access denied for user 'root'@'localhost' (using password: YES) when trying to connect\n\n#0 C:\\Laravel\\aa\\vendor\\spatie\\db-dumper\\src\\DbDumper.php(200)"]);

    expect($falla->resumenError())->toBe("mysqldump: Got error: 1045: Access denied for user 'root'@'localhost' (using password: YES) when trying to connect")
        ->and((new Respaldo(['mensaje' => 'mkdir(): Permission denied']))->resumenError())->toBe('mkdir(): Permission denied');

    Volt::actingAs(sysdbaRespaldos())->test('aa.respaldos')->assertSee('Access denied for user')->assertSee('Ver el error completo');
});

it('solo descarga zips de la carpeta de respaldos', function () {
    $this->artisan('backup:run')->assertSuccessful();
    $nombre = basename(File::glob($this->carpeta.'/trazabilidad-aa/*.zip')[0]);
    $pantalla = Volt::actingAs(sysdbaRespaldos())->test('aa.respaldos');

    $pantalla->call('descargar', $nombre)->assertFileDownloaded($nombre);
    $pantalla->call('descargar', '../../.env')->assertStatus(404);
});
