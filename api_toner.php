<?php
// api_toner.php
header('Content-Type: application/json');

if (!isset($_GET['ip'])) {
    echo json_encode(["status" => "error", "message" => "No IP provided"]);
    exit;
}

$ip = $_GET['ip'];
// URL directa al CGI de estado de las Ricoh IM 550
$url = "http://" . $ip . "/web/guest/es/websys/webArch/getDeviceStatus.cgi";

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 2); // Si en 2 seg no responde, asumimos apagada
curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);

$html = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($http_code !== 200 || !$html) {
    echo json_encode(["estado" => "Offline", "clase" => "badge-offline"]);
} else {
    // Buscamos el width de la imagen del tóner
    if (preg_match('/tonerArea.*?width="(\d+)"/s', $html, $matches)) {
        $nivel = $matches[1];
        $clase = ($nivel <= 20) ? "badge-critico" : "badge-ok";
        echo json_encode(["estado" => $nivel . "%", "clase" => $clase]);
    } else {
        echo json_encode(["estado" => "Error Lectura", "clase" => "badge-offline"]);
    }
}