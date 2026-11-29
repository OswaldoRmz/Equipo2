<?php
// =====================================================================
// CIERRE DE SESIÓN
// Elimina la sesión y su cookie, y regresa al inicio.
// =====================================================================
require_once 'config/conexion.php';

// Eliminar los datos y la cookie de la sesión
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}
session_destroy();

// Regreso al inicio
header('Location: index.php');
exit;