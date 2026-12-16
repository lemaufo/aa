<?php

namespace App\Http\Controllers;

use App\Models\Dispositivo;
use App\Models\DispositivoEvento;
use App\Services\MacRed;
use App\Support\CodigoInicial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class DispositivoController extends Controller
{
    public function mostrar()
    {
        return view('aa.dispositivo');
    }

    public function activar(Request $request, MacRed $red)
    {
        $request->validate(['codigo' => ['required', 'string', 'max:64']]);

        // Si este navegador ya tiene la llave de un dispositivo que opera (p. ej. el código se mandó dos veces y el
        // primer envío sí lo activó), no hay nada que canjear: a trabajar.
        if (Dispositivo::porLlave($request->cookie(config('aa.dispositivos.cookie')))?->operable()) {
            return redirect()->route('inicio');
        }

        $llave = 'dispositivo:'.$request->ip();
        if (RateLimiter::tooManyAttempts($llave, 5)) {
            return back()->withErrors(['codigo' => 'Demasiados intentos. Espera un minuto.']);
        }
        RateLimiter::hit($llave, 60);

        $codigo = (string) $request->string('codigo');

        if (CodigoInicial::coincide($codigo)) {
            $usuario = $request->user();

            if (! $usuario->esSysdba()) {
                DispositivoEvento::anotar(null, $usuario, 'Código inicial rechazado',
                    "{$usuario->username} ({$usuario->rol->label()}) intentó usar el código inicial; solo es para SYSDBA");

                return back()->withErrors(['codigo' => 'Este código solo lo puede usar SYSDBA.']);
            }

            if (CodigoInicial::usado()) {
                DispositivoEvento::anotar(null, $usuario, 'Código inicial rechazado', 'Ya se había usado');

                return back()->withErrors(['codigo' => 'El código inicial ya se usó. Para autorizar otra máquina, pon uno nuevo en el .env del servidor o pide un código al administrador.']);
            }

            return $this->conLlave($request, CodigoInicial::canjear($usuario, $red->de($request->ip())));
        }

        // Si el servidor ve la MAC de este equipo en la red y no es la registrada, no se gasta el código:
        // de otro modo se activaría y en seguida lo bloquearía la revisión de MAC, y el código ya no serviría.
        $pendiente = Dispositivo::porCodigo($codigo);
        if ($pendiente && config('aa.dispositivos.validar_mac') && $pendiente->mac
            && ($vista = $red->de($request->ip())) && $vista !== $pendiente->mac) {
            DispositivoEvento::anotar($pendiente, $request->user(), 'MAC no coincide al activar',
                "Registrada {$pendiente->mac}, vista en la red {$vista} (IP {$request->ip()}). El código sigue vigente.");

            return back()->withErrors(['codigo' => "Este código es de «{$pendiente->nombre}», registrado con la MAC {$pendiente->mac}, "
                ."pero este equipo tiene la MAC {$vista}. Pide al administrador que corrija la MAC del dispositivo "
                .'(o que dé de alta este equipo) y vuelve a escribir el mismo código.']);
        }

        $token = Dispositivo::activar($codigo);

        if ($token === null) {
            return back()->withErrors(['codigo' => 'El código no es válido o ya venció. Pide uno nuevo al administrador.']);
        }

        return $this->conLlave($request, $token);
    }

    /** Dos años, solo HTTP, para que ningún script de la página lo lea. */
    private function conLlave(Request $request, string $token)
    {
        return redirect()->route('inicio')->withCookie(
            cookie(config('aa.dispositivos.cookie'), $token, 60 * 24 * 730, '/', null, $request->isSecure(), true, false, 'Lax')
        );
    }
}
