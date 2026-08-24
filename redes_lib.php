<?php
/*
   LO QUE COMPARTEN LAS DOS PANTALLAS DE RED
   redes.php (el listado) y redes_carga.php (la carga del Excel) tienen que ver la
   misma tabla con las mismas columnas. Antes esto vivía solo en redes.php, así que
   si alguien entraba derecho a la carga —o si la carga corría antes de abrir el
   listado— la tabla todavía no tenía las columnas nuevas y el guardado se caía.

   Por eso vive acá y las dos lo llaman al empezar.
*/

/*
   LAS SUCURSALES DE CHILE, DE NORTE A SUR
   Son las 20 de la tabla `sucursales`, en su mismo orden (el campo orden va de
   norte a sur), con una sola diferencia: donde la tabla dice "Santiago" acá dice
   "Casa Matriz", que es como se llama en el resto del sistema y como la nombra
   quien carga los datos.

   Las de afuera (Perú, Uruguay) y cualquier otro lugar no salen en la lista a
   propósito: para esos está la opción "Otro", que deja escribir el nombre.
*/
const SUCURSALES_RED = [
    /* Zona Norte */
    'Arica',
    'Iquique',
    'Antofagasta',
    'Calama',
    'Copiapo',
    'La Serena',
    'Salamanca',
    /* Zona Central */
    'Los Andes',
    'Viña del Mar',
    'Casa Matriz',
    'Sala de Ventas',
    'Quilicura',
    'Valle Grande',
    'Rancagua',
    /* Zona Sur */
    'Talca',
    'Concepcion',
    'Los Angeles',
    'Temuco',
    'Puerto Montt',
    'Punta Arenas',
];

/*
   LA MISMA SUCURSAL CON OTRO NOMBRE
   La casa matriz aparece escrita de varias formas según de dónde salga el dato:
   "Santa Rosa" por la dirección, "Santiago" en la tabla de sucursales y
   "Treck Sta Rosa" en el Excel de red. Las tres son Casa Matriz.

   Se compara en minúsculas y sin tildes, y sin el "treck" de adelante.
*/
const SINONIMOS_SUCURSAL_RED = [
    'santa rosa'  => 'Casa Matriz',
    'sta rosa'    => 'Casa Matriz',
    'santiago'    => 'Casa Matriz',
    'casa matriz' => 'Casa Matriz',
];

/*
   El nivel dice qué tan arriba está el equipo en la red. Lo usa el informe por
   sucursal: el 2 es el equipo de entrada y el 3 lo que reparte.
*/
const NIVELES_RED = [
    1 => 'Enlace / entrada a internet',
    2 => 'Firewall / router',
    3 => 'Switch / distribución',
    4 => 'Punto de acceso / final',
];

/*
   LOS TIPOS DE EQUIPO QUE SE ESTÁN LLEVANDO
   Por ahora solo estos dos, que son los que están cargados. No es una lista
   cerrada: si el Excel trae equipos de otro tipo, ese tipo aparece solo como un
   botón más en el listado (el switch, la central, el monitoreo). Cuando se
   quiera dejar fijo uno nuevo, se agrega acá.
*/
const TIPOS_RED = [
    'Firewall',
    'Punto de acceso',
];

/*
   Cómo se llama cada tipo en el botón. "Punto de acceso" y "AP" son lo mismo, y
   se escriben los dos para que se entienda venga de donde venga.
*/
const ETIQUETAS_TIPO_RED = [
    'Punto de acceso' => 'Punto de acceso / AP',
];

function etiquetaTipoRed(string $tipo): string {
    return ETIQUETAS_TIPO_RED[$tipo] ?? $tipo;
}

/*
   El nivel no se pregunta: sale del tipo de equipo. Antes había que elegirlo a
   mano y era un número que no le dice nada a nadie; el tipo ya lo determina.
*/
function nivelPorTipoRed(string $tipo): int {
    $t = mb_strtolower(trim($tipo), 'UTF-8');
    $t = strtr($t, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);
    $t = preg_replace('/[^a-z0-9]+/', '', $t);

    if (in_array($t, ['antena', 'starlink', 'enlace'], true)) return 1;
    if (in_array($t, ['firewall', 'router'], true)) return 2;
    if ($t === 'switch') return 3;
    return 4;   /* punto de acceso, monitoreo, central, UPS y lo demás */
}

/*
   La tabla ya existe desde antes. Acá solo se le agregan las columnas que
   faltaban, y una por una: si ya está, se deja como está.
*/
function asegurarTablaRedes(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS redes_equipos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sucursal VARCHAR(100) NOT NULL,
            nivel INT NOT NULL DEFAULT 2,
            tipo_equipo VARCHAR(50) NOT NULL,
            marca VARCHAR(50) DEFAULT NULL,
            modelo VARCHAR(100) DEFAULT NULL,
            ip_gestion VARCHAR(50) DEFAULT NULL,
            costo_licencia DECIMAL(10,2) DEFAULT NULL,
            vencimiento_licencia DATE DEFAULT NULL,
            costo_hardware DECIMAL(10,2) DEFAULT NULL,
            fecha_registro TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $columnas = [];
    foreach ($pdo->query("SHOW COLUMNS FROM redes_equipos") as $col) {
        $columnas[strtolower((string)$col['Field'])] = true;
    }

    $nuevas = [
        'nombre'         => "ALTER TABLE redes_equipos ADD COLUMN nombre VARCHAR(120) DEFAULT NULL AFTER id",
        'numero_serie'   => "ALTER TABLE redes_equipos ADD COLUMN numero_serie VARCHAR(80) DEFAULT NULL AFTER modelo",
        'firmware'       => "ALTER TABLE redes_equipos ADD COLUMN firmware VARCHAR(60) DEFAULT NULL AFTER numero_serie",
        'url_acceso'     => "ALTER TABLE redes_equipos ADD COLUMN url_acceso VARCHAR(255) DEFAULT NULL AFTER ip_gestion",
        'usuario_acceso' => "ALTER TABLE redes_equipos ADD COLUMN usuario_acceso VARCHAR(80) DEFAULT NULL AFTER url_acceso",
        'clave_acceso'   => "ALTER TABLE redes_equipos ADD COLUMN clave_acceso VARCHAR(120) DEFAULT NULL AFTER usuario_acceso",
        /* La columna "Observaciones" del Excel: dónde está enchufado, en qué rack,
           a qué switch y puerto cuelga. Es el dato que dice cómo está armada la red. */
        'observaciones'  => "ALTER TABLE redes_equipos ADD COLUMN observaciones VARCHAR(255) DEFAULT NULL AFTER clave_acceso",
    ];

    foreach ($nuevas as $columna => $sql) {
        if (isset($columnas[$columna])) continue;
        try { $pdo->exec($sql); } catch (Throwable $e) { /* si otra pestaña la creó primero, da igual */ }
    }
}
