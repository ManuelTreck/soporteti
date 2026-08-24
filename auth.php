<?php
// auth.php
// Protección para páginas internas.
// NO incluir en login.php ni logout.php.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$pagina_actual = basename($_SERVER['PHP_SELF'] ?? '');

if ($pagina_actual === 'login.php' || $pagina_actual === 'logout.php') {
    return;
}

$logueado = (
    !empty($_SESSION['login_ok']) ||
    !empty($_SESSION['usuario_login_id']) ||
    !empty($_SESSION['login_id'])
);

if (!$logueado) {
    header('Location: login.php');
    exit;
}

/*
   ROLES DEL SISTEMA
   admin   = puede ver, crear, editar, eliminar e importar
   soporte = solo puede ver/navegar
*/

function usuarioRol(): string {
    return strtolower(trim((string)($_SESSION['rol'] ?? 'soporte')));
}

function esAdmin(): bool {
    return usuarioRol() === 'admin';
}

function esSoporte(): bool {
    return usuarioRol() === 'soporte';
}

function requiereAdmin(): void {
    if (!esAdmin()) {
        header('Location: index.php?sin_permiso=1');
        exit;
    }
}

/*
   Esta función sirve para bloquear acciones POST/GET peligrosas
   dentro de cada módulo.
*/
function bloquearSiNoAdmin(): void {
    if (!esAdmin()) {
        http_response_code(403);
        die('No tienes permisos para realizar esta acción.');
    }
}

// Libera la sesión para que otras páginas puedan cargar al mismo tiempo.
// Esto evita que usuarios.php, impresoras.php o index.php se queden esperando.
session_write_close();
?>