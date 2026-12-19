<?php

use App\Enums\EstatusDispositivo;
use App\Enums\Rol;
use App\Models\Dispositivo;
use App\Models\DispositivoEvento;
use App\Models\User;
use App\Services\MacRed;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Livewire\Volt\Volt;

// Dispositivos autorizados (AA_DISPOSITIVOS=true en el servidor): solo los dispositivos activos entran a la app.

beforeEach(function () {
    config(['aa.dispositivos.activo' => true]);
    macEnLaRed(null); // por defecto el servidor no ve la MAC (como por VPN); nunca se ejecuta arp en las pruebas
});

/** Lo que el servidor "ve" en su tabla ARP para cualquier IP. */
function macEnLaRed(?string $mac): void
{
    app()->instance(MacRed::class, new class($mac) extends MacRed {
        public function __construct(private ?string $mac) {}

        public function de(?string $ip): ?string
        {
            return $this->mac;
        }
    });
}

/** Da de alta un dispositivo y devuelve [dispositivo, código]. */
function altaDispositivo(string $nombre = 'Caja Centro', ?string $mac = 'AA:BB:CC:00:00:01'): array
{
    $d = Dispositivo::create(['nombre' => $nombre, 'mac' => $mac, 'estatus' => EstatusDispositivo::Activo]);

    return [$d, $d->nuevoCodigo()];
}

/** Canjea el código en /dispositivo y devuelve la llave que queda en la cookie del dispositivo. */
function activarEquipo($test, string $codigo): ?string
{
    return $test->actingAs(usuario(Rol::Cajero))
        ->post(route('dispositivo.activar'), ['codigo' => $codigo])
        ->getCookie(config('aa.dispositivos.cookie'))?->getValue();
}

function conLlave($test, ?string $llave, ?User $usuario = null)
{
    return $test->actingAs($usuario ?? usuario(Rol::Cajero))->withCookie(config('aa.dispositivos.cookie'), (string) $llave);
}

function accionesDe(Dispositivo $d): array
{
    return $d->eventos()->orderBy('id')->pluck('accion')->all();
}

it('un dispositivo sin autorizar no entra a la app y se le pide el código; Consulta queda exento', function () {
    $this->actingAs(usuario(Rol::Cajero))->get(route('inicio'))->assertRedirect(route('dispositivo.mostrar'));
    $this->actingAs(usuario(Rol::Admin))->get(route('pedidos.index'))->assertRedirect(route('dispositivo.mostrar'));

    // La pantalla para capturar el código siempre abre; si no, ningún dispositivo podría activarse.
    $this->actingAs(usuario(Rol::Cajero))->get(route('dispositivo.mostrar'))->assertOk();

    $this->actingAs(usuario(Rol::Consulta))->get(route('rastreo'))->assertOk();
});

it('con la protección apagada (desarrollo local) no se pide código', function () {
    config(['aa.dispositivos.activo' => false]);

    $this->actingAs(usuario(Rol::Cajero))->get(route('inicio'))->assertOk();
});

it('activa el dispositivo con un código válido y desde entonces entra', function () {
    [$d, $codigo] = altaDispositivo();

    $llave = activarEquipo($this, strtolower($codigo)); // se acepta en minúsculas, como lo teclean

    expect($llave)->toHaveLength(64)
        ->and($d->fresh()->conexion())->toBe('Vinculado')
        ->and(accionesDe($d))->toContain('Dispositivo vinculado');

    conLlave($this, $llave)->get(route('inicio'))->assertOk();
});

it('acepta el código sin guion, con espacios o en minúsculas', function (callable $como) {
    [$d, $codigo] = altaDispositivo();

    expect(activarEquipo($this, $como($codigo)))->toHaveLength(64)
        ->and($d->fresh()->conexion())->toBe('Vinculado');
})->with([
    'sin guion' => [fn (string $c) => str_replace('-', '', $c)],
    'con espacios' => [fn (string $c) => ' '.str_replace('-', ' ', $c).' '],
    'en minúsculas sin guion' => [fn (string $c) => strtolower(str_replace('-', '', $c))],
]);

it('los códigos nuevos no traen caracteres que se confunden (0/O, 1/I/L)', function () {
    [$d] = altaDispositivo();

    foreach (range(1, 30) as $_) {
        expect($d->nuevoCodigo())->toMatch('/^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/');
    }
});

it('al rechazar un código anota el motivo real en la bitácora', function () {
    [$d, $codigo] = altaDispositivo();
    $nuevo = $d->nuevoCodigo(); // el administrador generó otro: el primero ya no sirve

    expect(activarEquipo($this, $codigo))->toBeNull()
        ->and(DispositivoEvento::latest('id')->value('detalle'))->toContain('ya se generó otro código');

    $d->update(['estatus' => EstatusDispositivo::Suspendido]);
    expect(activarEquipo($this, $nuevo))->toBeNull()
        ->and(DispositivoEvento::latest('id')->value('detalle'))->toContain('que está Suspendido');

    $d->update(['estatus' => EstatusDispositivo::Activo]);
    $this->travel((int) config('aa.dispositivos.codigo_vigencia_horas') + 1)->hours();
    expect(activarEquipo($this, $nuevo))->toBeNull()
        ->and(DispositivoEvento::latest('id')->value('detalle'))->toContain('venció el')
        ->and(DispositivoEvento::latest('id')->value('accion'))->toBe('Código rechazado');
});

it('si la MAC del equipo no es la registrada no gasta el código; al corregir la MAC el mismo código sirve', function () {
    config(['aa.dispositivos.validar_mac' => true]);
    [$d, $codigo] = altaDispositivo('ALMACEN1', 'CC:96:E5:07:52:A5');
    macEnLaRed('11:22:33:44:55:66');

    $this->actingAs(usuario(Rol::Cedis))->post(route('dispositivo.activar'), ['codigo' => $codigo])
        ->assertSessionHasErrors(['codigo' => 'Este código es de «ALMACEN1», registrado con la MAC CC:96:E5:07:52:A5, pero este equipo tiene la MAC 11:22:33:44:55:66. Pide al administrador que corrija la MAC del dispositivo (o que dé de alta este equipo) y vuelve a escribir el mismo código.'])
        ->assertCookieMissing(config('aa.dispositivos.cookie'));

    expect($d->fresh()->conexion())->toBe('Esperando activación')
        ->and(accionesDe($d))->toContain('MAC no coincide al activar');

    $d->update(['mac' => '11:22:33:44:55:66']); // el administrador corrige la MAC en Editar
    $llave = activarEquipo($this, $codigo);

    expect($llave)->toHaveLength(64);
    conLlave($this, $llave)->get(route('inicio'))->assertOk();
});

it('si el código se manda dos veces y la primera ya activó, la segunda entra en lugar de marcar error', function () {
    [, $codigo] = altaDispositivo();
    $llave = activarEquipo($this, $codigo);

    conLlave($this, $llave)->post(route('dispositivo.activar'), ['codigo' => $codigo])
        ->assertRedirect(route('inicio'))
        ->assertSessionHasNoErrors();
});

it('rechaza un código ya usado o vencido', function () {
    [, $usado] = altaDispositivo();
    expect(activarEquipo($this, $usado))->not->toBeNull();

    $this->actingAs(usuario(Rol::Cajero))->post(route('dispositivo.activar'), ['codigo' => $usado])
        ->assertSessionHasErrors(['codigo' => 'El código no es válido o ya venció. Pide uno nuevo al administrador.'])
        ->assertCookieMissing(config('aa.dispositivos.cookie'));

    [$vencido, $codigo] = altaDispositivo('Báscula CEDIS', 'AA:BB:CC:00:00:02');
    $this->travel((int) config('aa.dispositivos.codigo_vigencia_horas') + 1)->hours();

    expect(activarEquipo($this, $codigo))->toBeNull()
        ->and($vencido->fresh()->conexion())->toBe('Código vencido');
});

it('un dispositivo suspendido no opera, el intento queda en la bitácora y al reactivarlo vuelve a entrar', function () {
    [$d, $codigo] = altaDispositivo();
    $llave = activarEquipo($this, $codigo);

    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call('cambiarEstatus', $d->id, 'suspendido');
    expect($d->fresh()->estatus)->toBe(EstatusDispositivo::Suspendido);

    conLlave($this, $llave)->get(route('inicio'))
        ->assertRedirect(route('dispositivo.mostrar'))
        ->assertSessionHas('bloqueo', EstatusDispositivo::Suspendido->avisoBloqueo());
    conLlave($this, $llave)->get(route('pedidos.index'))->assertRedirect(route('dispositivo.mostrar'));

    // Se anota una vez, no en cada clic.
    expect(collect(accionesDe($d))->filter(fn ($a) => $a === 'Intento de uso con dispositivo suspendido'))->toHaveCount(1);

    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call('cambiarEstatus', $d->id, 'activo');
    conLlave($this, $llave)->get(route('inicio'))->assertOk();

    expect(accionesDe($d))->toContain('Cambio de estatus: Activo → Suspendido', 'Cambio de estatus: Suspendido → Activo');
});

it('la baja es definitiva: el dispositivo no opera, el intento se anota y no se puede reactivar', function () {
    [$d, $codigo] = altaDispositivo();
    $llave = activarEquipo($this, $codigo);

    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call('cambiarEstatus', $d->id, 'baja');
    $d->refresh();
    expect($d->estatus)->toBe(EstatusDispositivo::Baja)
        ->and($d->revocado_at)->not->toBeNull();

    // La llave se sigue reconociendo: se bloquea con el motivo y queda anotado.
    conLlave($this, $llave)->get(route('inicio'))
        ->assertRedirect(route('dispositivo.mostrar'))
        ->assertSessionHas('bloqueo', EstatusDispositivo::Baja->avisoBloqueo());
    expect(accionesDe($d))->toContain('Intento de uso con dispositivo baja');

    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call('cambiarEstatus', $d->id, 'activo')->assertForbidden();
    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call('nuevoCodigo', $d->id)->assertForbidden();
    expect($d->fresh()->estatus)->toBe(EstatusDispositivo::Baja);
});

it('un dispositivo dado de baja que todavía trae su llave se bloquea y se anota', function () {
    // Baja hecha sin pasar por la pantalla (p. ej. un dispositivo de antes de este cambio que conservó la llave).
    [$d, $codigo] = altaDispositivo();
    $llave = activarEquipo($this, $codigo);
    $d->update(['estatus' => EstatusDispositivo::Baja]);

    conLlave($this, $llave)->get(route('inicio'))
        ->assertRedirect(route('dispositivo.mostrar'))
        ->assertSessionHas('bloqueo', EstatusDispositivo::Baja->avisoBloqueo());

    expect(accionesDe($d))->toContain('Intento de uso con dispositivo baja');
});

it('eliminar lo quita de la lista; si intenta operar se bloquea y se anota; su MAC queda libre', function () {
    [$d, $codigo] = altaDispositivo('Caja Centro', 'AA:BB:CC:00:00:01');
    $llave = activarEquipo($this, $codigo);
    $d->update(['estatus' => EstatusDispositivo::Suspendido]); // se elimina con cualquier estatus

    $pantalla = Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call('eliminar', $d->id)->assertOk();

    expect(Dispositivo::find($d->id))->toBeNull()
        ->and(Dispositivo::withTrashed()->find($d->id)->trashed())->toBeTrue()
        ->and($pantalla->get('dispositivos')->pluck('id')->all())->not->toContain($d->id)
        ->and(DispositivoEvento::where('dispositivo_id', $d->id)->latest('id')->first()->only('accion', 'detalle'))->toBe([
            'accion' => 'Dispositivo eliminado',
            'detalle' => 'MAC AA:BB:CC:00:00:01, estaba suspendido',
        ]);

    // Ya no opera: se bloquea, se anota una sola vez aunque insista.
    conLlave($this, $llave)->get(route('inicio'))
        ->assertRedirect(route('dispositivo.mostrar'))
        ->assertSessionHas('bloqueo', 'Este dispositivo fue eliminado de la lista de autorizados y ya no puede usar el sistema.');
    conLlave($this, $llave)->get(route('inicio'))->assertRedirect(route('dispositivo.mostrar'));
    expect(DispositivoEvento::where('dispositivo_id', $d->id)->where('accion', 'Intento de uso con dispositivo eliminado')->count())->toBe(1);

    // No se puede editar, cambiar de estatus ni regenerar código, ni eliminar otra vez.
    foreach ([['editar', $d->id], ['cambiarEstatus', $d->id, 'activo'], ['nuevoCodigo', $d->id], ['eliminar', $d->id]] as $llamada) {
        Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')->call(...$llamada)->assertNotFound();
    }

    // La MAC se puede volver a registrar en un dispositivo nuevo.
    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')
        ->set(['nombre' => 'Caja Centro (nueva)', 'mac' => 'AA:BB:CC:00:00:01'])->call('guardar')->assertHasNoErrors();
    $this->artisan('aa:dispositivo-codigo', ['nombre' => 'Otra', '--mac' => 'AA:BB:CC:00:00:01'])->assertFailed();
});

it('eliminar también valida el rol en el servidor', function () {
    [$d] = altaDispositivo();
    $pantalla = Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos');

    $this->actingAs(usuario(Rol::Cedis));
    $pantalla->call('eliminar', $d->id)->assertForbidden();

    expect(Dispositivo::find($d->id))->not->toBeNull()
        ->and(DispositivoEvento::where('accion', 'Acceso denegado a Dispositivos autorizados')->count())->toBe(1);
});

it('si el servidor ve en la red una MAC distinta a la registrada, bloquea; si no la ve, vale la cookie', function () {
    [$d, $codigo] = altaDispositivo(mac: 'AA:BB:CC:00:00:01');
    $llave = activarEquipo($this, $codigo);

    macEnLaRed('AA:BB:CC:00:00:01');
    conLlave($this, $llave)->get(route('inicio'))->assertOk();

    macEnLaRed(null); // por VPN o desde otra red
    conLlave($this, $llave)->get(route('inicio'))->assertOk();

    macEnLaRed('11:22:33:44:55:66'); // la cookie se copió a otro equipo
    conLlave($this, $llave)->get(route('inicio'))->assertRedirect(route('dispositivo.mostrar'));
    expect(accionesDe($d))->toContain('MAC no coincide')
        ->and($d->eventos()->where('accion', 'MAC no coincide')->value('detalle'))->toContain('11:22:33:44:55:66');

    config(['aa.dispositivos.validar_mac' => false]);
    conLlave($this, $llave)->get(route('inicio'))->assertOk();
});

it('solo SYSDBA y el administrador entran al apartado; los demás roles se bloquean y se anota', function () {
    $sysdba = User::create(['name' => 'SYSDBA', 'username' => 'sysdba', 'email' => 'sysdba@prueba.test', 'rol' => Rol::Admin, 'password' => 'secreto123']);

    config(['aa.dispositivos.activo' => false]); // para revisar solo el permiso del apartado
    $this->actingAs($sysdba)->get(route('dispositivos'))->assertOk()->assertSee('Dispositivos autorizados');
    $this->actingAs(usuario(Rol::Admin))->get(route('dispositivos'))->assertOk();

    foreach ([Rol::Cajero, Rol::Produccion, Rol::Cedis, Rol::Sucursal] as $rol) {
        $this->actingAs(usuario($rol))->get(route('dispositivos'))->assertForbidden();
    }

    expect(DispositivoEvento::where('accion', 'Acceso denegado a Dispositivos autorizados')->count())->toBe(4);
});

it('las acciones también validan el rol en el servidor, no solo la pantalla', function () {
    [$d] = altaDispositivo();

    // La pantalla la abrió un administrador, pero la acción llega con la sesión de un cajero.
    $pantalla = Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos');
    $this->actingAs(usuario(Rol::Cajero));
    $pantalla->call('cambiarEstatus', $d->id, 'baja')->assertForbidden();

    expect($d->fresh()->estatus)->toBe(EstatusDispositivo::Activo)
        ->and(DispositivoEvento::where('accion', 'Acceso denegado a Dispositivos autorizados')->exists())->toBeTrue();
});

it('da de alta con la MAC normalizada y rechaza una MAC inválida o repetida', function () {
    $pantalla = Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos');

    $pantalla->set(['nombre' => 'Caja Centro', 'mac' => 'aa-bb-cc-dd-ee-ff'])->call('guardar')->assertHasNoErrors();
    $d = Dispositivo::where('nombre', 'Caja Centro')->first();
    expect($d->mac)->toBe('AA:BB:CC:DD:EE:FF')
        ->and($d->estatus)->toBe(EstatusDispositivo::Activo)
        ->and($pantalla->get('codigoNuevo.codigo'))->toMatch('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/')
        ->and(accionesDe($d))->toBe(['Alta de dispositivo']);

    foreach (['AA:BB:CC:DD:EE', 'GG:BB:CC:DD:EE:FF', '00:00:00:00:00:00', ''] as $mala) {
        $pantalla->set(['nombre' => 'Otro', 'mac' => $mala])->call('guardar')->assertHasErrors('mac');
    }

    // Repetida, escrita de otra forma.
    $pantalla->set(['nombre' => 'Otro', 'mac' => 'AABB.CCDD.EEFF'])->call('guardar')
        ->assertHasErrors(['mac' => 'unique']);

    // Una MAC en baja sí se puede volver a dar de alta.
    $pantalla->call('cambiarEstatus', $d->id, 'baja');
    $pantalla->set(['nombre' => 'Caja Centro (nueva)', 'mac' => 'AA:BB:CC:DD:EE:FF'])->call('guardar')->assertHasNoErrors();

    expect(Dispositivo::where('mac', 'AA:BB:CC:DD:EE:FF')->count())->toBe(2);
});

it('la edición guarda los cambios y los anota en la bitácora', function () {
    [$d] = altaDispositivo('Caja 1', 'AA:BB:CC:00:00:01');

    Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos')
        ->call('editar', $d->id)
        ->set(['nombre' => 'Caja Centro', 'mac' => 'aa:bb:cc:00:00:09'])
        ->call('guardar')
        ->assertHasNoErrors();

    expect($d->fresh()->only('nombre', 'mac'))->toBe(['nombre' => 'Caja Centro', 'mac' => 'AA:BB:CC:00:00:09'])
        ->and($d->eventos()->latest('id')->first()->only('accion', 'detalle'))->toBe([
            'accion' => 'Dispositivo editado',
            'detalle' => 'Nombre: Caja 1 → Caja Centro; MAC: AA:BB:CC:00:00:01 → AA:BB:CC:00:00:09',
        ]);
});

it('busca por nombre y MAC y filtra por estatus', function () {
    altaDispositivo('Caja Centro', 'AA:BB:CC:00:00:01');
    [$bascula] = altaDispositivo('Báscula CEDIS', 'DE:AD:BE:EF:00:02');
    $bascula->update(['estatus' => EstatusDispositivo::Suspendido]);

    $pantalla = Volt::actingAs(usuario(Rol::Admin))->test('aa.dispositivos');

    expect($pantalla->set('q', 'caja')->get('dispositivos')->pluck('nombre')->all())->toBe(['Caja Centro'])
        ->and($pantalla->set('q', 'de-ad-be')->get('dispositivos')->pluck('nombre')->all())->toBe(['Báscula CEDIS'])
        ->and($pantalla->set(['q' => '', 'filtroEstatus' => 'suspendido'])->get('dispositivos')->pluck('nombre')->all())->toBe(['Báscula CEDIS']);
});

it('lee la MAC de la tabla ARP del servidor solo para IPs de la red local', function () {
    app()->forgetInstance(MacRed::class);
    Process::fake([
        '*' => Process::result("Interfaz: 192.168.1.10 --- 0x7\n  Dirección de Internet  Dirección física      Tipo\n  192.168.1.25          a4-5e-60-c1-22-3f     dinámico\n"),
    ]);

    $red = app(MacRed::class);

    expect($red->de('192.168.1.25'))->toBe('A4:5E:60:C1:22:3F')
        ->and($red->de('192.168.1.26'))->toBeNull()   // no está en la tabla
        ->and($red->de('8.8.8.8'))->toBeNull()        // pública: ni se consulta
        ->and($red->de('127.0.0.1'))->toBeNull();

    Process::assertRanTimes(fn ($p) => in_array('192.168.1.25', (array) $p->command, true), 1);
});

// Código inicial: SYSDBA autoriza la primera máquina sin consola.

function sysdba(): User
{
    return User::where('username', 'sysdba')->first()
        ?? tap(usuario(Rol::Admin), fn (User $u) => $u->forceFill(['username' => 'sysdba', 'name' => 'SYSDBA'])->save());
}

function canjearCodigo($test, User $usuario, string $codigo)
{
    return $test->actingAs($usuario)->post(route('dispositivo.activar'), ['codigo' => $codigo]);
}

it('SYSDBA autoriza la primera máquina con el código inicial, y ese código sirve una sola vez', function () {
    config(['aa.dispositivos.codigo_inicial' => 'k7q2-m9xa']);
    macEnLaRed('AA:BB:CC:00:00:AA');
    $sysdba = sysdba();

    $respuesta = canjearCodigo($this, $sysdba, ' K7Q2M9XA ')->assertRedirect(route('inicio'));
    $llave = $respuesta->getCookie(config('aa.dispositivos.cookie'))->getValue();

    $d = Dispositivo::sole();
    expect($d->nombre)->toBe('PC Administración (SYSDBA)')
        ->and($d->mac)->toBe('AA:BB:CC:00:00:AA')
        ->and($d->operable())->toBeTrue()
        ->and($d->conexion())->toBe('Vinculado')
        ->and($d->codigo_inicial_hash)->toBe(hash('sha256', 'K7Q2M9XA'))
        ->and(accionesDe($d))->toBe(['Primer dispositivo autorizado con el código inicial']);

    // Con esa llave ya entra, también al apartado de dispositivos.
    conLlave($this, $llave, $sysdba)->get(route('inicio'))->assertOk();
    conLlave($this, $llave, $sysdba)->get(route('dispositivos'))->assertOk();

    // Otra vez (otro navegador, sin la llave): ya se usó.
    $this->defaultCookies = [];
    canjearCodigo($this, $sysdba, 'K7Q2-M9XA')->assertSessionHasErrors(['codigo' => 'El código inicial ya se usó. Para autorizar otra máquina, pon uno nuevo en el .env del servidor o pide un código al administrador.']);
    expect(Dispositivo::count())->toBe(1);

    // Ni eliminando el dispositivo vuelve a servir; con un código distinto en el .env, sí.
    $d->delete();
    canjearCodigo($this, $sysdba, 'K7Q2-M9XA')->assertSessionHasErrors('codigo');
    config(['aa.dispositivos.codigo_inicial' => 'NUEV-2026']);
    canjearCodigo($this, $sysdba, 'nuev-2026')->assertRedirect(route('inicio'));
    expect(Dispositivo::count())->toBe(1)
        ->and(Dispositivo::withTrashed()->count())->toBe(2);
});

it('el código inicial es solo para SYSDBA: otro usuario, aunque sea administrador, se rechaza y se anota', function () {
    config(['aa.dispositivos.codigo_inicial' => 'K7Q2-M9XA']);

    foreach ([usuario(Rol::Admin), usuario(Rol::Cajero)] as $otro) {
        canjearCodigo($this, $otro, 'K7Q2-M9XA')->assertSessionHasErrors(['codigo' => 'Este código solo lo puede usar SYSDBA.']);
    }

    expect(Dispositivo::count())->toBe(0)
        ->and(DispositivoEvento::where('accion', 'Código inicial rechazado')->count())->toBe(2);

    // Sigue disponible para SYSDBA.
    canjearCodigo($this, sysdba(), 'K7Q2-M9XA')->assertRedirect(route('inicio'));
});

it('el código inicial está apagado si viene vacío o tiene menos de 8 caracteres; la MAC se deja vacía si no se ve o ya está ocupada', function () {
    foreach ([null, '', 'CORT-123'] as $valor) {
        config(['aa.dispositivos.codigo_inicial' => $valor]);
        canjearCodigo($this, sysdba(), (string) ($valor ?: 'X'))->assertSessionHasErrors('codigo');
    }
    expect(Dispositivo::count())->toBe(0);

    altaDispositivo('Caja Centro', 'AA:BB:CC:00:00:01');
    macEnLaRed('AA:BB:CC:00:00:01');
    config(['aa.dispositivos.codigo_inicial' => 'K7Q2-M9XA']);
    canjearCodigo($this, sysdba(), 'K7Q2-M9XA')->assertRedirect(route('inicio'));

    expect(Dispositivo::where('nombre', 'PC Administración (SYSDBA)')->value('mac'))->toBeNull();
});

/** Dispositivo activo y vinculado, con su llave. Con $admin, como si un administrador ya hubiera entrado desde él. */
function equipoVinculado(string $nombre, string $mac, bool $admin = false): array
{
    [$d, $codigo] = altaDispositivo($nombre, $mac);
    $llave = Dispositivo::activar($codigo);

    if ($admin) {
        $d->forceFill(['uso_admin_at' => now()])->save();
    }

    return [$d->refresh(), $llave];
}

it('anota desde qué dispositivos entra un administrador', function () {
    [$caja, $llaveCaja] = equipoVinculado('Caja Centro', 'AA:BB:CC:00:00:01');
    [$oficina, $llaveOficina] = equipoVinculado('Oficina', 'AA:BB:CC:00:00:02');

    conLlave($this, $llaveCaja, usuario(Rol::Cajero))->get(route('inicio'))->assertOk();
    conLlave($this, $llaveOficina, usuario(Rol::Admin))->get(route('inicio'))->assertOk();

    expect($caja->refresh()->uso_admin_at)->toBeNull()
        ->and($oficina->refresh()->uso_admin_at)->not->toBeNull();
});

it('solo SYSDBA puede cambiar o eliminar el equipo del SYSDBA (el del código inicial)', function () {
    [$suyo] = equipoVinculado('PC Administración (SYSDBA)', 'AA:BB:CC:00:00:AA');
    $suyo->forceFill(['codigo_inicial_hash' => hash('sha256', 'K7Q2-M9XA')])->save();
    equipoVinculado('Oficina', 'AA:BB:CC:00:00:02', admin: true);

    $otroAdmin = usuario(Rol::Admin);
    foreach ([['eliminar', $suyo->id], ['cambiarEstatus', $suyo->id, 'suspendido'], ['cambiarEstatus', $suyo->id, 'baja'], ['nuevoCodigo', $suyo->id], ['editar', $suyo->id]] as $llamada) {
        Volt::actingAs($otroAdmin)->test('aa.dispositivos')->call(...$llamada)
            ->assertDispatched('toast', tipo: 'error')->assertSet('editando', null)->assertSet('codigoNuevo', null);
    }

    expect($suyo->refresh()->operable())->toBeTrue()
        ->and($suyo->estatus)->toBe(EstatusDispositivo::Activo)
        ->and(accionesDe($suyo))->toContain('Cambio no permitido')
        ->and(Volt::actingAs($otroAdmin)->test('aa.dispositivos')->html())->toContain('Equipo del SYSDBA: solo SYSDBA lo cambia.');

    // SYSDBA sí (desde otro equipo, y quedando otro equipo de administrador).
    Volt::actingAs(sysdba())->test('aa.dispositivos')->call('cambiarEstatus', $suyo->id, 'suspendido')->assertDispatched('toast', tipo: 'ok');
    expect($suyo->refresh()->estatus)->toBe(EstatusDispositivo::Suspendido);
});

it('no deja suspender, dar de baja, eliminar ni regenerar el código del equipo que se está usando', function () {
    [$este, $llave] = equipoVinculado('Oficina', 'AA:BB:CC:00:00:02', admin: true);
    equipoVinculado('Oficina 2', 'AA:BB:CC:00:00:03', admin: true);
    $admin = usuario(Rol::Admin);

    foreach ([['eliminar', $este->id], ['cambiarEstatus', $este->id, 'suspendido'], ['cambiarEstatus', $este->id, 'baja'], ['nuevoCodigo', $este->id]] as $llamada) {
        Livewire::withCookie(config('aa.dispositivos.cookie'), $llave)->actingAs($admin)->test('aa.dispositivos')->call(...$llamada)
            ->assertDispatched('toast', tipo: 'error', mensaje: 'Oficina es el equipo que estás usando. Hazlo desde otro dispositivo autorizado.');
    }

    expect($este->refresh()->operable())->toBeTrue()->and($este->token_hash)->toBe(hash('sha256', $llave));

    // Desde otro equipo, sí. (La cookie de prueba de Livewire se queda puesta: se vacía.)
    Livewire::withCookie(config('aa.dispositivos.cookie'), '');
    Volt::actingAs($admin)->test('aa.dispositivos')->call('eliminar', $este->id)->assertDispatched('toast', tipo: 'ok');
    expect($este->refresh()->trashed())->toBeTrue();
});

it('no deja sin ningún equipo de administrador; reactivar siempre se puede', function () {
    [$unico] = equipoVinculado('Oficina', 'AA:BB:CC:00:00:02', admin: true);
    [$caja] = equipoVinculado('Caja Centro', 'AA:BB:CC:00:00:01');
    $admin = usuario(Rol::Admin);

    foreach ([['eliminar', $unico->id], ['cambiarEstatus', $unico->id, 'suspendido'], ['cambiarEstatus', $unico->id, 'baja']] as $llamada) {
        Volt::actingAs($admin)->test('aa.dispositivos')->call(...$llamada)->assertDispatched('toast', tipo: 'error');
    }
    expect($unico->refresh()->operable())->toBeTrue()
        ->and(Volt::actingAs($admin)->test('aa.dispositivos')->html())->toContain('Último equipo de administrador.');

    // Un equipo que no es de administrador se elimina normal.
    Volt::actingAs($admin)->test('aa.dispositivos')->call('eliminar', $caja->id)->assertDispatched('toast', tipo: 'ok');

    // Con otro equipo de administrador, el primero ya se puede suspender, y luego reactivar.
    equipoVinculado('Oficina 2', 'AA:BB:CC:00:00:03', admin: true);
    Volt::actingAs($admin)->test('aa.dispositivos')->call('cambiarEstatus', $unico->id, 'suspendido')->assertDispatched('toast', tipo: 'ok');
    Volt::actingAs($admin)->test('aa.dispositivos')->call('cambiarEstatus', $unico->id, 'activo')->assertDispatched('toast', tipo: 'ok');
    expect($unico->refresh()->operable())->toBeTrue();
});
