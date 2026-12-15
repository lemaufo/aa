<?php

return [

    /*
    | Modo demostración: muestra en la pantalla de acceso los usuarios de prueba.
    | Apágalo (AA_DEMO=false) antes de enseñar el sistema fuera del equipo.
    */
    'demo' => (bool) env('AA_DEMO', true),

    /*
    | De dónde salen los tickets de venta y los traspasos:
    |   demo     = tablas demo_ventas y demo_traspasos en MySQL (prototipo)
    |   firebird = Microsip / AdminExpertos (conexión firebird de config/database.php)
    */
    'origen' => env('AA_ORIGEN', 'firebird'),

    /*
    | Acceso con los usuarios de Microsip. Con origen firebird se entra con el usuario y la contraseña de
    | Microsip (se validan contra el servidor Firebird) y solo si el administrador le asignó un rol en la app.
    | En demo (y en las pruebas) se entra con las contraseñas guardadas en la app.
    */
    'login_microsip' => (bool) env('AA_LOGIN_MICROSIP', env('AA_ORIGEN', 'firebird') === 'firebird'),

    /* Empresa de Microsip (CONFIG.FDB, EMPRESAS.NOMBRE_CORTO) a la que deben tener acceso los usuarios. */
    'empresa_microsip' => env('AA_EMPRESA_MICROSIP', 'ACEROS EL AGUILA'),

    /*
    | Rol de la app que se sugiere al asignar un usuario según su rol en Microsip (USUARIOS.TIPO = 'R').
    | Solo es la sugerencia: el rol que manda es el que guarda el administrador en la app.
    */
    'roles_microsip' => [
        'CAJERO' => 'cajero',
        'PRODUCCION' => 'produccion',
        'CEDIS' => 'cedis',
        'ALMACEN' => 'cedis',
        'SUCURSAL' => 'sucursal',
    ],

    /*
    | Conceptos de Microsip Inventarios (CONCEPTOS_IN.CONCEPTO_IN_ID) que cuentan como traspaso cuando el folio
    | no está en AdminExpertos. 223048 = TRASPASO DE SALIDA. Varios separados por coma; vacío = solo Expertos.
    */
    'conceptos_traspaso' => array_filter(array_map('trim', explode(',', (string) env('AA_CONCEPTOS_TRASPASO', '223048')))),

    /*
    | Los traspasos con esos conceptos, capturados en Microsip o en AdminExpertos, entran solos como pedido EN EXPERTOS
    | (comando aa:importar-traspasos cada minuto, y al abrir Inicio o Pedidos). Solo los de esta fecha en adelante:
    | la fecha en que la app empezó a operar (martes 24 de noviembre de 2026); los anteriores nunca entran.
    | El pedido queda en la sucursal (almacén) que capturó el traspaso. Esta se usa solo si salió de un almacén
    | que no es sucursal (CEDIS) y no trae destino; debe llamarse igual que la del cajero.
    */
    'traspasos_desde' => env('AA_TRASPASOS_DESDE', '2026-11-24'),
    'sucursal_traspasos_microsip' => env('AA_SUCURSAL_TRASPASOS_MICROSIP', 'PASO DEL TORO'),

    /*
    | Respaldos automáticos (spatie/laravel-backup, config/backup.php): base MySQL de la app y evidencias
    | (storage/app), en un .zip cifrado. Se guardan en el servidor (AA_RESPALDO_RUTA) y, si está configurado,
    | en Google Drive (GOOGLE_DRIVE_*). Ver docs/iis.md, sección Respaldos.
    */
    'respaldos' => [
        // Programados cada noche (respaldo 02:00, limpieza 01:30, revisión 08:00). En desarrollo: false.
        'activos' => (bool) env('AA_RESPALDOS', false),
        // Contraseña del .zip (AES-256). Sin ella el zip sale sin cifrar: en el servidor es obligatoria.
        'password' => env('AA_RESPALDO_PASSWORD'),
        // A quién avisar si un respaldo falla o tiene más de un día. Vacío = solo queda en el log.
        'correo' => env('AA_RESPALDO_CORREO'),
        // Carpeta donde está mysqldump.exe (ej. C:\Program Files\MySQL\MySQL Server 8.4\bin). Vacío = el PATH.
        'mysqldump' => env('AA_MYSQLDUMP_RUTA'),
    ],

    /* Solo demo: simula que Microsip no responde al marcar la venta como entregada. */
    'demo_falla_microsip' => (bool) env('AA_DEMO_FALLA_MICROSIP', false),

    /*
    | Tolerancia, en %, entre el peso medido (báscula de producción) y el peso teórico.
    | Acordado en la reunión: 5 % hacia arriba o hacia abajo.
    */
    'tolerancia_peso' => (float) env('AA_TOLERANCIA_PESO', 5.0),

    /*
    | Roles que autorizan con su usuario y contraseña la reimpresión de etiquetas y el peso fuera
    | de tolerancia. Por definir con el cliente (jefe de sucursal, encargado de CEDIS...); se agregan
    | separados por coma, p. ej. AA_ROLES_AUTORIZAN=admin,cedis. Valores: los de App\Enums\Rol.
    */
    'roles_autorizan' => array_values(array_filter(array_map('trim', explode(',', (string) env('AA_ROLES_AUTORIZAN', 'admin'))))),

    /* Máximo de renglones (medidas distintas) que caben en la etiqueta sin ocultar información. */
    'max_medidas' => 11,

    /*
    | Tamaño por defecto de la etiqueta térmica: ancho x alto, en in o mm (4x6in, 100x150mm, 4x2in...).
    | En la pantalla de la etiqueta cada equipo puede elegir otro tamaño (o escribir uno a la medida) y
    | se recuerda en ese navegador. El diseño se acomoda solo al tamaño.
    */
    'etiqueta' => env('AA_ETIQUETA', '4x6in'),

    /* Política: el pedido especial se vende en un ticket independiente, sin productos de línea. */
    'ticket_exclusivo' => (bool) env('AA_TICKET_EXCLUSIVO', true),

    /* Fotos y acuses se borran solos pasado este tiempo (comando aa:purgar-evidencias). */
    'retencion_fotos_anios' => (int) env('AA_RETENCION_FOTOS_ANIOS', 2),

    /*
    | Dispositivos autorizados. Apagado por defecto para no estorbar en el desarrollo;
    | en producción: AA_DISPOSITIVOS=true. El rol Consulta queda exento.
    | validar_mac: además de la cookie, si el servidor ve la MAC del dispositivo en la red local (tabla ARP),
    | debe coincidir con la registrada. Si no la ve (VPN, otra red), vale solo la cookie.
    */
    'dispositivos' => [
        'activo' => (bool) env('AA_DISPOSITIVOS', false),
        'validar_mac' => (bool) env('AA_DISPOSITIVOS_MAC', true),
        // Código de un solo uso para que SYSDBA autorice la primera máquina sin consola. Como los demás códigos:
        // XXXX-XXXX (mínimo 8 caracteres sin contar guiones);
        // vacío = apagado. Solo en el .env del servidor.
        'codigo_inicial' => env('AA_DISPOSITIVOS_CODIGO_INICIAL'),
        'cookie' => 'aa_dispositivo',
        'codigo_vigencia_horas' => 24,
    ],

    'logo' => env('AA_LOGO', 'img/logo.png'),

    /* Solo demo (o si Microsip no responde): con Microsip, las sucursales son sus almacenes. */
    'sucursales' => ['Sucursal Centro', 'Sucursal Norte'],

    /*
    | Almacenes de Microsip que no son sucursal y no se ofrecen al asignar usuarios (ALMACENES.ALMACEN_ID):
    | 19 CEDIS, 105674 materia prima, 105675 producción, 221759 tránsito, 238791 mercancía en tránsito.
    */
    'almacenes_no_sucursal' => array_filter(array_map('trim', explode(',', (string) env('AA_ALMACENES_NO_SUCURSAL', '19,105674,105675,221759,238791')))),

    /*
    | Usuarios de prueba (se crean con el seeder). El acceso es por nombre de usuario, no por correo.
    */
    'usuarios' => [
        ['name' => 'SYSDBA', 'username' => 'sysdba', 'password' => 'Admin#AA26', 'rol' => 'admin', 'sucursal' => null],
        ['name' => 'Cajero Centro', 'username' => 'cajero', 'password' => 'Caja#AA26', 'rol' => 'cajero', 'sucursal' => 'Sucursal Centro'],
        ['name' => 'Producción Planta', 'username' => 'produccion', 'password' => 'Prod#AA26', 'rol' => 'produccion', 'sucursal' => null],
        ['name' => 'Operador CEDIS', 'username' => 'cedis', 'password' => 'Cedis#AA26', 'rol' => 'cedis', 'sucursal' => null],
        ['name' => 'Encargado Sucursal Centro', 'username' => 'sucursal', 'password' => 'Suc#AA26', 'rol' => 'sucursal', 'sucursal' => 'Sucursal Centro'],
        ['name' => 'Consulta Dirección', 'username' => 'consulta', 'password' => 'Consulta#AA26', 'rol' => 'consulta', 'sucursal' => null],
    ],
];