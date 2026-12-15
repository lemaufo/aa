<?php

namespace App\Console\Commands;

use Google\Client;
use Google\Service\Drive;
use Illuminate\Console\Command;
use Throwable;

/**
 * Autoriza una sola vez la cuenta de Google donde se guardan los respaldos y muestra el refresh token
 * para GOOGLE_DRIVE_REFRESH_TOKEN. Sirve con Gmail o con Google Workspace. Ver docs/iis.md, sección Respaldos.
 */
class GoogleDriveToken extends Command
{
    protected $signature = 'aa:google-drive-token';

    protected $description = 'Autoriza Google Drive para los respaldos y muestra el refresh token para el .env';

    public function handle(): int
    {
        $id = config('filesystems.disks.google.clientId');
        $secreto = config('filesystems.disks.google.clientSecret');

        if (! $id || ! $secreto) {
            $this->error('Primero pon GOOGLE_DRIVE_CLIENT_ID y GOOGLE_DRIVE_CLIENT_SECRET en el .env (cliente OAuth de tipo "App de escritorio").');

            return self::FAILURE;
        }

        $cliente = new Client;
        $cliente->setClientId($id);
        $cliente->setClientSecret($secreto);
        // Cliente de escritorio: Google regresa a localhost; el código se copia de la barra de direcciones.
        $cliente->setRedirectUri('http://localhost');
        // drive.file: la app solo ve los archivos y carpetas que ella misma crea, no el resto del Drive.
        $cliente->setScopes([Drive::DRIVE_FILE]);
        $cliente->setAccessType('offline');
        $cliente->setPrompt('consent');

        $this->line('1. Abre esta dirección con la cuenta de Google donde quedarán los respaldos y acepta el permiso:');
        $this->newLine();
        $this->line($cliente->createAuthUrl());
        $this->newLine();
        $this->line('2. El navegador termina en una página que no carga (http://localhost/?code=...). Es normal.');
        $this->line('   Copia el valor de "code" de la barra de direcciones (o pega la dirección completa).');

        $respuesta = trim((string) $this->ask('Código'));
        parse_str((string) parse_url($respuesta, PHP_URL_QUERY), $partes);
        $codigo = $partes['code'] ?? $respuesta;

        try {
            $token = $cliente->fetchAccessTokenWithAuthCode(urldecode($codigo));
        } catch (Throwable $e) {
            $this->error('Google no aceptó el código: '.$e->getMessage());

            return self::FAILURE;
        }

        if (empty($token['refresh_token'])) {
            $this->error('Google no devolvió el refresh token: '.($token['error_description'] ?? $token['error'] ?? 'vuelve a intentarlo con un código nuevo'));

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Listo. Pon esta línea en el .env del servidor (no la compartas ni la subas a Git):');
        $this->line('GOOGLE_DRIVE_REFRESH_TOKEN='.$token['refresh_token']);
        $this->line('Luego: php artisan optimize:clear && php artisan optimize, y prueba con: php artisan backup:run');

        return self::SUCCESS;
    }
}
