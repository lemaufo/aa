<?php

namespace App\Enums;

enum Rol: string
{
    case Admin = 'admin';
    case Cajero = 'cajero';
    case Produccion = 'produccion';
    case Cedis = 'cedis';
    case Sucursal = 'sucursal';
    case Consulta = 'consulta';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Cajero => 'Cajero',
            self::Produccion => 'Producción',
            self::Cedis => 'CEDIS',
            self::Sucursal => 'Sucursal',
            self::Consulta => 'Consulta',
        };
    }

    /** Lo que hace este rol, en una frase, para la pantalla de inicio. */
    public function resumen(): string
    {
        return match ($this) {
            self::Admin => 'Puedes operar cualquier paso del flujo y revisar permisos.',
            self::Cajero, self::Sucursal => 'Ligas cada traspaso con su venta cobrada, capturas los datos del pedido, lo recibes en tu sucursal y lo entregas al cliente con acuse firmado.',
            self::Produccion => 'Imprimes la etiqueta, pesas, subes las fotos de evidencia y despachas a CEDIS.',
            self::Cedis => 'Recibes, pesas, validas y entregas, ya sea en CEDIS, con repartidor o hacia sucursal.',
            self::Consulta => 'Consultas el estatus y la bitácora de cualquier pedido. No modificas nada.',
        };
    }

    /**
     * Personal de sucursal: Cajero y Sucursal hacen las mismas tareas (ligar, cambiar entrega,
     * diseño, recibir, entregar y reintentar la venta). Se conservan los dos nombres por claridad.
     *
     * @return list<self>
     */
    public static function deSucursal(): array
    {
        return [self::Cajero, self::Sucursal];
    }

    /** Cajero y Sucursal solo ven los pedidos de su propia sucursal. */
    public function limitadoASuSucursal(): bool
    {
        return in_array($this, self::deSucursal(), true);
    }
}