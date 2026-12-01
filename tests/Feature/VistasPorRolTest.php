<?php

use App\Enums\Estatus;
use App\Enums\Rol;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

// Cada vista con el rol que la usa y con uno que no debe verla.

beforeEach(fn () => $this->withoutVite());

it('pide sesión para entrar', function (string $ruta) {
    $this->get($ruta)->assertRedirect(route('login'));
})->with(['/inicio', '/pedidos', '/rastreo', '/usuarios']);

it('deja entrar al Inicio y a Pedidos a los roles internos', function (Rol $rol) {
    $u = usuario($rol);

    $this->actingAs($u)->get(route('inicio'))->assertOk();
    $this->actingAs($u)->get(route('pedidos.index'))->assertOk();
})->with([Rol::Admin, Rol::Cajero, Rol::Produccion, Rol::Cedis, Rol::Sucursal]);

it('manda al rol Consulta al rastreo y no a las pantallas internas', function () {
    $u = usuario(Rol::Consulta);
    $p = pedido();

    $this->actingAs($u)->get(route('inicio'))->assertRedirect(route('rastreo'));
    $this->actingAs($u)->get(route('pedidos.show', $p))->assertRedirect(route('rastreo'));
    $this->actingAs($u)->get(route('rastreo'))->assertOk();
});

it('el cajero solo ve los pedidos de su sucursal', function () {
    $centro = pedido();
    $norte = pedido(extra: ['sucursal' => 'Sucursal Norte']);
    $cajero = usuario(Rol::Cajero, 'Sucursal Centro');

    $this->actingAs($cajero)->get(route('pedidos.show', $centro))->assertOk()->assertSee($centro->folio);
    $this->actingAs($cajero)->get(route('pedidos.show', $norte))->assertForbidden();
    $this->actingAs($cajero)->get(route('pedidos.index'))->assertSee($centro->folio)->assertDontSee($norte->folio);
    $this->actingAs(usuario(Rol::Produccion))->get(route('pedidos.show', $norte))->assertOk();
});

it('no deja ver la etiqueta ni las evidencias de otra sucursal', function () {
    Storage::fake('local');
    Storage::disk('local')->put('evidencias/acuse.jpg', 'x');
    $p = pedido(Estatus::Cobrado, ['sucursal' => 'Sucursal Norte', 'acuse_path' => 'evidencias/acuse.jpg']);

    $this->actingAs(usuario(Rol::Cajero, 'Sucursal Centro'))->get(route('pedidos.etiqueta', $p))->assertForbidden();
    $this->actingAs(usuario(Rol::Cajero, 'Sucursal Centro'))->get(route('evidencia', [$p, 'acuse']))->assertForbidden();
    $this->actingAs(usuario(Rol::Cajero, 'Sucursal Norte'))->get(route('evidencia', [$p, 'acuse']))->assertOk();
    $this->actingAs(usuario(Rol::Produccion))->get(route('pedidos.etiqueta', $p))->assertOk()->assertSee($p->folio);
});

it('solo el administrador entra a Usuarios y Equipos', function (string $ruta) {
    $this->actingAs(usuario(Rol::Admin))->get(route($ruta))->assertOk();
    $this->actingAs(usuario(Rol::Cajero))->get(route($ruta))->assertForbidden();
    $this->actingAs(usuario(Rol::Cedis))->get(route($ruta))->assertForbidden();
})->with(['usuarios', 'dispositivos', 'articulos']);

it('el catálogo de artículos avisa que Microsip no está conectado en modo demo', function () {
    $this->actingAs(usuario(Rol::Admin))->get(route('articulos'))->assertOk()->assertSee('Microsip no está conectado');
});

it('el administrador da de alta y edita usuarios con su sucursal', function () {
    $admin = usuario(Rol::Admin);

    Volt::actingAs($admin)->test('aa.usuarios')
        ->call('nuevo')
        ->set('name', 'Cajera Norte')->set('username', ' Cajera.Norte ')->set('rol', 'cajero')->set('password', 'secreto123')
        ->call('guardar')
        ->assertHasErrors(['username', 'sucursal']) // punto no permitido; cajero sin sucursal
        ->set('username', 'cajera_norte')->set('sucursal', 'Sucursal Norte')
        ->call('guardar')
        ->assertHasNoErrors();

    $u = App\Models\User::where('username', 'cajera_norte')->firstOrFail();
    expect($u->rol)->toBe(Rol::Cajero)->and($u->sucursal)->toBe('Sucursal Norte')
        ->and(Illuminate\Support\Facades\Hash::check('secreto123', $u->password))->toBeTrue();

    // Editar sin contraseña conserva la actual; pasar a Producción quita la sucursal.
    Volt::actingAs($admin)->test('aa.usuarios')->call('editar', $u->id)->set('rol', 'produccion')->call('guardar')->assertHasNoErrors();
    $u->refresh();
    expect($u->rol)->toBe(Rol::Produccion)->and($u->sucursal)->toBeNull()
        ->and(Illuminate\Support\Facades\Hash::check('secreto123', $u->password))->toBeTrue();
});

it('el administrador no puede quitarse su propio rol', function () {
    $admin = usuario(Rol::Admin);

    Volt::actingAs($admin)->test('aa.usuarios')->call('editar', $admin->id)->set('rol', 'consulta')->call('guardar')->assertHasErrors('rol');
    expect($admin->fresh()->rol)->toBe(Rol::Admin);
});

it('ofrece avisar por WhatsApp cuando el pedido está listo en CEDIS o en sucursal', function (Estatus $estatus, Rol $rol, string $donde) {
    $p = pedido($estatus);

    $this->actingAs(usuario($rol))->get(route('pedidos.show', $p))
        ->assertSee('Avisar al cliente por WhatsApp')
        ->assertSee('https://wa.me/52'.$p->telefono, false)
        ->assertSee(rawurlencode($donde), false);
})->with([
    'CEDIS' => [Estatus::EnCedis, Rol::Cedis, 'recoger en CEDIS'],
    'sucursal' => [Estatus::EnSucursal, Rol::Sucursal, 'recoger en Sucursal Centro'],
]);

it('muestra a cada rol solo el panel de su paso', function () {
    $p = pedido(Estatus::Cobrado);

    $this->actingAs(usuario(Rol::Produccion))->get(route('pedidos.show', $p))->assertSee('Imprimir');
    $this->actingAs(usuario(Rol::Cedis))->get(route('pedidos.show', $p))->assertDontSee('Imprimir la etiqueta');
});

/** Traspaso capturado en Microsip, tal como lo devuelve FirebirdTraspasos. */
function traspasosMicrosip(array $folios, ?string $sucursalOrigen = null, ?string $destino = null): void
{
    app()->instance(App\Contracts\TraspasosExpertos::class, new class($folios, $sucursalOrigen, $destino) implements App\Contracts\TraspasosExpertos
    {
        public function __construct(private array $folios, private ?string $sucursalOrigen, private ?string $destino) {}

        public function estaCancelado(string $folio): bool
        {
            return false;
        }

        public function leer(string $folio): ?array
        {
            return in_array($folio, $this->folios, true) ? [
                'folio' => $folio, 'estatus' => 'A', 'fecha' => '2026-10-28', 'destino' => $this->destino,
                'sucursal_origen' => $this->sucursalOrigen, 'origen' => 'Microsip',
                'observaciones' => "VERONICA CORZO\n12 LAM A 9 = 108 ML",
                'partidas' => [['partida' => 1, 'clave' => '09003031A', 'articulo' => 'LAMINA ZINTROALUM C-26 4 PIES ACANALADA',
                    'cantidad' => 108.0, 'unidad' => 'ML', 'peso_unitario' => 4.69, 'notas' => null]],
            ] : null;
        }

        public function deMicrosipDesde(string $fecha): array
        {
            return $this->folios;
        }
    });
}

it('el traspaso capturado en Microsip aparece solo en el Inicio del cajero, sin buscarlo', function () {
    config(['aa.origen' => 'firebird', 'aa.sucursal_traspasos_microsip' => 'Sucursal Centro']);
    traspasosMicrosip(['TSA013342']);

    $this->actingAs(usuario(Rol::Cajero))->get(route('inicio'))
        ->assertOk()
        ->assertSee('TSA013342')
        ->assertSee('Atender');

    $pedido = App\Models\Pedido::where('folio', 'TSA013342')->sole();
    expect($pedido->estatus)->toBe(Estatus::EnExpertos)
        ->and($pedido->sucursal)->toBe('Sucursal Centro')
        ->and($pedido->metros_traspaso)->toBe(108.0)
        ->and($pedido->eventos()->sole()->accion)->toBe('Traspaso leído de Microsip');
});

it('el traspaso importado queda en la sucursal que lo capturó, no en la de configuración', function (?string $origen, ?string $destino, string $esperada) {
    config(['aa.origen' => 'firebird', 'aa.sucursal_traspasos_microsip' => 'PASO DEL TORO']);
    traspasosMicrosip(['TSA013349'], $origen, $destino);

    $this->artisan('aa:importar-traspasos')->assertSuccessful();

    expect(App\Models\Pedido::where('folio', 'TSA013349')->sole()->sucursal)->toBe($esperada);
})->with([
    'capturado en una sucursal' => ['LERDO', null, 'LERDO'],
    'el origen manda sobre el destino' => ['CARDEL', 'LERDO', 'CARDEL'],
    'salió de CEDIS con destino' => [null, 'ISLA', 'ISLA'],
    'salió de CEDIS sin destino' => [null, null, 'PASO DEL TORO'],
]);

it('no duplica el traspaso al volver a importar', function () {
    config(['aa.origen' => 'firebird']);
    traspasosMicrosip(['TSA013342']);

    $this->artisan('aa:importar-traspasos')->expectsOutputToContain('Pedidos creados desde Microsip: 1')->assertSuccessful();
    $this->artisan('aa:importar-traspasos')->expectsOutputToContain('Pedidos creados desde Microsip: 0')->assertSuccessful();

    expect(App\Models\Pedido::where('folio', 'TSA013342')->count())->toBe(1);
});

it('Pedidos ya no tiene buscador de traspasos', function () {
    config(['aa.origen' => 'firebird']);
    traspasosMicrosip([]);

    $this->actingAs(usuario(Rol::Cajero))->get(route('pedidos.index'))->assertOk()->assertDontSee('Buscar traspaso');
});

it('pide el código de la etiqueta con escáner y sin el atajo de usar el folio', function () {
    $p = pedido(Estatus::EnviadoASucursal);

    $this->actingAs(usuario(Rol::Admin))->get(route('pedidos.show', $p))
        ->assertSee('Código de la etiqueta')
        ->assertSee('x-data="escaner"', false)
        ->assertSee('Escanear')
        ->assertDontSee('Usar folio');
});

it('al editar un usuario el formulario sale debajo de su fila y no arriba de la tabla', function () {
    $admin = usuario(Rol::Admin);
    $otro = usuario(Rol::Cedis);

    $html = Volt::actingAs($admin)->test('aa.usuarios')->call('editar', $otro->id)->html();

    $fila = strpos($html, 'wire:key="usuario-'.$otro->id.'"');
    $formulario = strpos($html, 'Editar usuario');
    expect($fila)->not->toBeFalse()
        ->and($formulario)->toBeGreaterThan($fila)
        ->and($html)->toContain('wire:key="editar-'.$otro->id.'"');

    // El de usuario nuevo sigue arriba de la tabla.
    $nuevo = Volt::actingAs($admin)->test('aa.usuarios')->call('nuevo')->html();
    expect(strpos($nuevo, 'wire:submit="guardar"'))->toBeLessThan(strpos($nuevo, '<table class="w-full min-w-[34rem]'));
});

it('al actualizar Pedidos entran los traspasos nuevos, como mucho cada 10 segundos', function () {
    config(['aa.origen' => 'firebird', 'aa.sucursal_traspasos_microsip' => 'Sucursal Centro']);
    $cajero = usuario(Rol::Cajero);

    traspasosMicrosip(['TSA020001']);
    $this->actingAs($cajero)->get(route('pedidos.index'))->assertOk()->assertSee('TSA020001');

    // Llega otro traspaso enseguida: dentro de los 10 segundos no se vuelve a consultar Microsip.
    traspasosMicrosip(['TSA020001', 'TSA020002']);
    $this->actingAs($cajero)->get(route('pedidos.index'))->assertDontSee('TSA020002');

    $this->travel(App\Services\AltaPedido::IMPORTAR_CADA + 1)->seconds();
    $this->actingAs($cajero)->get(route('pedidos.index'))->assertSee('TSA020002');
});

it('producción no dispara la importación al abrir Pedidos', function () {
    config(['aa.origen' => 'firebird', 'aa.sucursal_traspasos_microsip' => 'Sucursal Centro']);
    traspasosMicrosip(['TSA020003']);

    $this->actingAs(usuario(Rol::Produccion))->get(route('pedidos.index'))->assertOk();

    expect(App\Models\Pedido::where('folio', 'TSA020003')->exists())->toBeFalse();
});
