<?php
/* =========================================================================
   LA LECTURA DEL TÓNER, TODOS LOS DÍAS Y SOLA

   Esto es lo mismo que hace el botón "Actualizar hoy" del panel Tóner bajo de
   la portada, pero sin que nadie tenga que apretarlo: lo corre el Programador
   de tareas de Windows.

   CUÁNDO CORRE
   La tarea de Windows se llama "Soporte IT - Toner diario" y está puesta de
   lunes a viernes a las 07:45. El PC se deja encendido con XAMPP levantado, así
   que a esa hora la base está disponible y la lectura se hace de una: toma unos
   7 u 8 minutos, porque las impresoras apagadas hacen esperar su tiempo de
   espera antes de darse por vencidas.

   POR SI ALGÚN DÍA XAMPP NO ESTÁ
   En este computador MySQL no está instalado como servicio: se levanta al abrir
   XAMPP. Si a las 07:45 estuviera cerrado, la tarea corre, no encuentra la base
   y termina. Para eso la tarea tiene puesto que reintente cada 15 minutos hasta
   8 veces (o sea, hasta las 09:45), y este archivo, al empezar, revisa si ya hay
   lectura de hoy:

     · si ya hay          → se va al tiro, no pregunta nada a las impresoras
     · si no hay          → recorre las impresoras y guarda la lectura del día

   Así el primer intento que encuentre la base arriba hace el trabajo y los demás
   terminan en un parpadeo. Y si el PC estuvo apagado, la tarea tiene puesto
   "recuperar el inicio perdido": corre al encenderlo.

   CÓMO SE USA A MANO
     C:\xampp\php\php.exe C:\xampp\htdocs\soporte\toner_diario.php
     C:\xampp\php\php.exe C:\xampp\htdocs\soporte\toner_diario.php --forzar
     C:\xampp\php\php.exe C:\xampp\htdocs\soporte\toner_diario.php --estado

   --forzar  lee de nuevo aunque ya haya lectura de hoy (para probar).
   --estado  solo dice cómo está la cosa, sin tocar nada.

   QUEDA UN REGISTRO en respaldos/toner_diario.log: qué día corrió, cuántas
   impresoras contestaron y cuánto demoró. Ahí se mira si algo dejó de andar.
   ========================================================================= */

/* Solo por línea de comandos: este archivo está dentro del sitio y no tiene
   login, así que no debe poder abrirse desde el navegador. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este archivo lo corre el Programador de tareas, no el navegador.');
}

/* La hora de Chile. El php.ini de este XAMPP quedó con Europe/Berlin, que va 6
   horas adelante, y si no se arregla acá el registro anota horas que no son. La
   base guarda bien porque usa CURDATE() de MySQL, que sí está en hora local. */
date_default_timezone_set('America/Santiago');

/* Preguntarle a 46 impresoras toma su tiempo: sin esto PHP corta a los 30s. */
set_time_limit(0);
ini_set('memory_limit', '512M');

$carpeta = __DIR__;
$forzar = in_array('--forzar', $argv, true);
$soloEstado = in_array('--estado', $argv, true);

/* ------------------------------------------------------------------ registro */
$archivoLog = $carpeta . DIRECTORY_SEPARATOR . 'respaldos' . DIRECTORY_SEPARATOR . 'toner_diario.log';
if (!is_dir(dirname($archivoLog))) @mkdir(dirname($archivoLog), 0777, true);

function anotar(string $texto): void
{
    global $archivoLog;
    $linea = date('Y-m-d H:i:s') . '  ' . $texto;
    echo $linea . PHP_EOL;
    @file_put_contents($archivoLog, $linea . PHP_EOL, FILE_APPEND);
}

/* El registro no crece para siempre: si pasa de 1 MB se deja solo lo último. */
if (is_file($archivoLog) && filesize($archivoLog) > 1048576) {
    $viejo = @file($archivoLog);
    if ($viejo) @file_put_contents($archivoLog, implode('', array_slice($viejo, -2000)));
}

/* ------------------------------------------------------------------ la base */
try {
    require $carpeta . '/conexion.php';
    require $carpeta . '/toner_lib.php';
} catch (Throwable $e) {
    /* La base apagada no es un error para avisar: es lo normal si XAMPP no está
       abierto. Como la tarea corre cada hora, se anota UNA vez al día para que el
       registro no se llene con la misma línea. */
    $marca = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'toner_diario_sin_base_' . date('Ymd') . '.txt';
    if (!is_file($marca)) {
        @file_put_contents($marca, date('c'));
        anotar('Sin base de datos (¿XAMPP apagado?). Se intenta de nuevo a la hora siguiente.');
    }
    exit(1);
}

/* --------------------------------------------------- ¿ya se leyó hoy? */
$yaHoy = lecturasTonerDeHoy($pdo);

if ($soloEstado) {
    anotar('Estado: hoy hay ' . $yaHoy . ' lectura(s) de tóner guardada(s).');
    exit(0);
}

if ($yaHoy > 0 && !$forzar) {
    /* Sin ruido: esto pasa la mayoría de las veces y llenaría el registro. */
    exit(0);
}

/* --------------------------------------------------- la corrida */
$inicio = time();
anotar('Empieza la lectura del tóner' . ($forzar ? ' (forzada)' : '') . '.');

try {
    $resumen = correrTonerDelDia($pdo, null, 'tarea_diaria');
} catch (Throwable $e) {
    anotar('Falló la lectura: ' . $e->getMessage());
    exit(1);
}

$demoro = time() - $inicio;
$minutos = intdiv($demoro, 60);
$segundos = $demoro % 60;

if ((int)$resumen['guardados'] === 0) {
    anotar('Ninguna impresora contestó con su tóner (' . (int)$resumen['total_impresoras'] . ' consultadas en '
         . $minutos . 'm ' . $segundos . 's). No se tocó la lectura del día anterior.');
    exit(1);
}

anotar('Listo: ' . (int)$resumen['guardados'] . ' impresoras guardadas, '
     . (int)$resumen['lecturas_toner'] . ' con porcentaje de tóner, de '
     . (int)$resumen['total_impresoras'] . ' consultadas. Demoró ' . $minutos . 'm ' . $segundos . 's.');
exit(0);
