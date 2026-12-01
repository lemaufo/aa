<?php

namespace App\Services;

use App\Contracts\TraspasosExpertos;
use App\Enums\Estatus;
use App\Enums\Rol;
use App\Models\Pedido;
use App\Models\User;
use App\Services\Firebird\Microsip;
use App\Support\Flujo;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Alta de un pedido a partir de un traspaso real de Expertos o de Microsip Inventarios. En Expertos no hay una marca que
 * distinga el pedido especial del resurtido normal, así que el cajero lo registra con su folio.
 * Un pedido es un artículo: se toma una partida del traspaso.
 */
class AltaPedido
{
    /** Segundos mínimos entre dos revisiones de traspasos nuevos al abrir Inicio o Pedidos. */
    public const IMPORTAR_CADA = 10;

    public function __construct(private TraspasosExpertos $expertos) {}

    /**
     * Lee el traspaso y revisa que se pueda registrar. Los mensajes son para mostrarse tal cual.
     *
     * @throws DomainException
     */
    public function buscar(string $folio): array
    {
        $folio = Microsip::folio($folio);

        if ($folio === '') {
            throw new DomainException('Captura el folio del traspaso.');
        }

        if ($existente = Pedido::where('folio', $folio)->first()) {
            throw new DomainException("El traspaso {$folio} ya está registrado como pedido ({$existente->estatus->label()}).");
        }

        $traspaso = $this->expertos->leer($folio)
            ?? throw new DomainException("El traspaso {$folio} no existe en Expertos ni en Microsip.");

        if ($traspaso['estatus'] === 'C') {
            throw new DomainException("El traspaso {$folio} está cancelado en {$traspaso['origen']}.");
        }

        if ($traspaso['partidas'] === []) {
            throw new DomainException("El traspaso {$folio} no tiene artículos.");
        }

        return $traspaso;
    }

    /**
     * Sucursal del pedido según Microsip: la que capturó el traspaso; si salió de CEDIS (no es sucursal), el destino.
     * Null si no hay ninguna de las dos.
     */
    public function sucursalDe(array $traspaso): ?string
    {
        return ($traspaso['sucursal_origen'] ?? null) ?: (($traspaso['destino'] ?? null) ?: null);
    }

    /**
     * Da de alta solos los traspasos capturados en Microsip desde aa.traspasos_desde, para que el cajero los vea
     * en Inicio sin buscarlos. Con la primera partida y la sucursal que lo capturó; aa.sucursal_traspasos_microsip
     * solo si Microsip no la dice (salida de CEDIS sin destino).
     * Devuelve cuántos pedidos creó; un traspaso que no se pueda leer se reporta y se intenta en la siguiente vuelta.
     */
    /**
     * Al abrir Inicio o Pedidos el personal de sucursal (o el administrador) trae los traspasos nuevos, para que
     * aparezcan al actualizar la página sin esperar al programador. Como mucho una vez cada IMPORTAR_CADA segundos
     * entre todos los usuarios, para no consultar Microsip en cada recarga. Un error no rompe la pantalla.
     */
    public function importarAlAbrir(User $user): void
    {
        if (config('aa.origen') !== 'firebird' || ! Flujo::tieneRol($user, Rol::deSucursal())) {
            return;
        }

        if (Cache::add('aa:importar-traspasos', true, self::IMPORTAR_CADA)) {
            try {
                $this->importarDeMicrosip();
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function importarDeMicrosip(): int
    {
        $folios = $this->expertos->deMicrosipDesde((string) config('aa.traspasos_desde'));
        $nuevos = array_diff($folios, Pedido::whereIn('folio', $folios)->pluck('folio')->all());
        $creados = 0;

        foreach ($nuevos as $folio) {
            try {
                $traspaso = $this->buscar($folio);
                $this->registrar($traspaso, $traspaso['partidas'][0]['partida'], null,
                    $this->sucursalDe($traspaso) ?? config('aa.sucursal_traspasos_microsip'));
                $creados++;
            } catch (DomainException) {
                // Sin artículos o ya registrado por otra vuelta: no hay nada que importar.
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $creados;
    }

    /**
     * Cajero y Sucursal registran para su sucursal; el administrador puede elegirla.
     * Sin usuario es la importación automática: queda a nombre del Sistema.
     */
    public function registrar(array $traspaso, int $partida, ?User $user, ?string $sucursal = null, ?string $cliente = null): Pedido
    {
        $linea = collect($traspaso['partidas'])->firstWhere('partida', $partida)
            ?? throw new DomainException("La partida {$partida} no existe en el traspaso.");

        return DB::transaction(function () use ($traspaso, $linea, $user, $sucursal, $cliente) {
            if (Pedido::where('folio', $traspaso['folio'])->lockForUpdate()->exists()) {
                throw new DomainException("El traspaso {$traspaso['folio']} ya está registrado como pedido.");
            }

            $pedido = Pedido::create([
                'folio' => $traspaso['folio'],
                'estatus' => Estatus::EnExpertos,
                'sucursal' => $user?->rol->limitadoASuSucursal() ? $user->sucursal : ($sucursal ?: ($this->sucursalDe($traspaso) ?? 'Sin sucursal')),
                'cliente' => trim((string) $cliente) ?: Pedido::CLIENTE_POR_CAPTURAR,
                'material' => $linea['articulo'],
                'articulo_clave' => $linea['clave'] ?? null,
                'metros_traspaso' => $linea['cantidad'],
                'peso_por_metro' => $linea['peso_unitario'],
                'instrucciones' => trim(($traspaso['observaciones'] ?? '').' '.($linea['notas'] ?? '')) ?: null,
            ]);

            $pedido->eventos()->create([
                'user_id' => $user?->getKey(),
                'estatus' => $pedido->estatus->value,
                'accion' => "Traspaso leído de {$traspaso['origen']}",
                'detalle' => "Partida {$linea['partida']}: {$linea['articulo']} ({$linea['cantidad']} {$linea['unidad']}). En {$traspaso['origen']}: "
                    .'origen '.(($traspaso['sucursal_origen'] ?? null) ?: 'no es sucursal').', destino '.(($traspaso['destino'] ?? null) ?: 'sin dato'),
            ]);

            return $pedido;
        });
    }
}
