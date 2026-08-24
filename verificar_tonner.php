<?php
// verificar_toner.php
require 'conexion.php';
header('Content-Type: application/json');

if (isset($_GET['id']) && isset($_GET['ip'])) {
    $id = $_GET['id'];
    $ip = $_GET['ip'];

    // URL DIRECTA AL ESTADO (Saltamos la pantalla de bienvenida)
    $url_impresora = "http://" . $ip . "/web/guest/es/websys/webArch/getDeviceStatus.cgi";

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url_impresora);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 3); // Si no responde en 3 seg, asumimos Offline
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    
    $codigo_html = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $estado_texto = "";

    // SI NO RESPONDE LA IP -> OFFLINE
    if ($http_code != 200 || !$codigo_html) {
        $estado_texto = 'Offline';
    } 
    else {
        // BUSCAMOS EL ANCHO DE LA BARRA DE TÓNER
        // En las Ricoh IM 550 el dato viene en una imagen con width="XX"
        if (preg_match('/tonerArea.*?width="(\d+)"/s', $codigo_html, $matches)) {
            $porcentaje = $matches[1];
            $estado_texto = $porcentaje . "%";
        } else {
            // Si conecta pero no encuentra el tóner (ej: otra marca o modelo raro)
            $estado_texto = "Error Lectura";
        }
    }

    // Guardamos en la BD para que quede registrado
    $stmt = $pdo->prepare("UPDATE impresoras SET estado = ? WHERE id = ?");
    $stmt->execute([$estado_texto, $id]);

    echo json_encode(["status" => "success", "id" => $id, "estado" => $estado_texto]);
} else {
    echo json_encode(["status" => "error", "message" => "Faltan datos"]);
}