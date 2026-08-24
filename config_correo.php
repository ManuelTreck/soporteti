<?php
// Configuración de correo SMTP para códigos de firma electrónica.
// Archivo: C:\xampp\htdocs\soporte\config_correo.php

define('SMTP_HOST', 'smtp.office365.com');
define('SMTP_PORT', '587');

define('SMTP_USER', 'no-reply@treck.cl');
define('SMTP_PASS', 'R*96805945#7603od');

define('SMTP_FROM', 'no-reply@treck.cl');
define('SMTP_FROM_NAME', 'Soporte TI - Treck S.A.');

define('SMTP_REPLY_TO', 'no-reply@treck.cl');
define('SMTP_REPLY_TO_NAME', 'Soporte TI - Treck S.A.');

define('SMTP_EHLO', 'treck.cl');

define('LICENCIAS_ALERTA_DIAS', 30);
define('LICENCIAS_ALERTA_TO', 'manuel.hidalgo@treck.cl, csilva@treck.cl, benjamin.henriquez@treck.cl');
// define('ACTAS_FIRMA_BASE_URL', 'https://soporte.treck.cl');
// define('LICENCIAS_ALERTA_TO', 'manuel.hidalgo@treck.cl');