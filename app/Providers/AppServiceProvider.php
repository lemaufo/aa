<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Contracts\TraspasosExpertos;
use App\Contracts\UsuariosMicrosip;
use App\Contracts\VentasMicrosip;
use App\Http\Middleware\DispositivoAutorizado;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use Livewire\Livewire;
use Masbug\Flysystem\GoogleDriveAdapter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
         // Con AA_ORIGEN=firebird se usan las clases de Microsip/Expertos en vez de las tablas demo.
        $demo = config('aa.origen', 'demo') === 'demo';

        $this->app->bind(VentasMicrosip::class, $demo ? \App\Services\Demo\DemoVentas::class : \App\Services\Firebird\FirebirdVentas::class);
        $this->app->bind(TraspasosExpertos::class, $demo ? \App\Services\Demo\DemoTraspasos::class : \App\Services\Firebird\FirebirdTraspasos::class);
        // Solo se usa con aa.login_microsip; en demo se entra con las contraseñas de la app.
        $this->app->bind(UsuariosMicrosip::class, \App\Services\Firebird\FirebirdUsuarios::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Para que las acciones de Livewire (no solo la carga de la página) también exijan equipo autorizado.
        Livewire::addPersistentMiddleware([DispositivoAutorizado::class]);

        // IIS (FastCGI) no siempre hereda SystemRoot a PHP. Sin ella, los programas que PHP lanza (mysqldump en
        // los respaldos) no pueden abrir conexiones: "Can't create TCP/IP socket (10106)".
        if (PHP_OS_FAMILY === 'Windows' && getenv('SystemRoot') === false) {
            putenv('SystemRoot='.($_SERVER['SYSTEMROOT'] ?? $_SERVER['SystemRoot'] ?? getenv('windir') ?: 'C:\\Windows'));
        }

        // Disco "google" para los respaldos: Google Drive con el refresh token de aa:google-drive-token.
        Storage::extend('google', function ($app, array $config) {
            $cliente = new \Google\Client;
            $cliente->setClientId((string) $config['clientId']);
            $cliente->setClientSecret((string) $config['clientSecret']);
            $cliente->refreshToken((string) $config['refreshToken']);

            $adaptador = new GoogleDriveAdapter(new \Google\Service\Drive($cliente), $config['folder'] ?? '/');

            return new FilesystemAdapter(new Filesystem($adaptador, $config), $adaptador, $config);
        });
    }
}
