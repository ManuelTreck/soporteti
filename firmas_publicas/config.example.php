<?php
// Copiar como config.php en el hosting publico.

define('PUBLIC_DB_HOST', '127.0.0.1');
define('PUBLIC_DB_NAME', 'firmas_treck');
define('PUBLIC_DB_USER', 'usuario_db');
define('PUBLIC_DB_PASS', 'clave_db');
define('PUBLIC_DB_CHARSET', 'utf8mb4');

// Usa una clave larga, aleatoria y distinta a cualquier clave local.
define('FIRMAS_API_KEY', 'cambia-esta-clave-por-una-muy-larga');

// URL base publica donde quedara firma.php.
define('FIRMAS_PUBLIC_BASE_URL', 'https://firmas.treck.cl');

// Si no configuras SMTP, la firma por codigo no podra enviar correos.
define('SMTP_HOST', '');
define('SMTP_PORT', '587');
define('SMTP_USER', '');
define('SMTP_PASS', '');
define('SMTP_FROM', '');
define('SMTP_FROM_NAME', 'Soporte TI');

// Solo para pruebas locales. En produccion debe quedar false.
define('FIRMAS_MODO_PRUEBA', false);
