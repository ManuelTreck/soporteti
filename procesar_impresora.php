<?php
// procesar_impresora.php
require 'conexion.php';
require 'auth.php';
// 1. Manejar la Eliminación (Por GET)
if (isset($_GET['accion']) && $_GET['accion'] == 'eliminar' && isset($_GET['id'])) {
    $id = $_GET['id'];
    $stmt = $pdo->prepare("DELETE FROM impresoras WHERE id = ?");
    $stmt->execute([$id]);
    
    header("Location: impresoras.php");
    exit;
}

// 2. Manejar Guardar o Modificar (Por POST)
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $id = $_POST['id'] ?? '';
    $sucursal = $_POST['sucursal'];
    $modelo = $_POST['modelo']; // <-- NUEVO CAMPO
    $ubicacion = $_POST['ubicacion'];
    $hh = $_POST['hh'];
    $ip = $_POST['ip'];
    $tipo_uso = $_POST['tipo_uso'];
    $estado = $_POST['estado'];
    
    $fecha_compra = !empty($_POST['fecha_compra']) ? $_POST['fecha_compra'] : null;
    $ultimo_contador = !empty($_POST['ultimo_contador']) ? (int)$_POST['ultimo_contador'] : 0;
    $vida_util_copias = !empty($_POST['vida_util_copias']) ? (int)$_POST['vida_util_copias'] : 0;
    
    $comentario = $_POST['comentario'];

    if (empty($id)) {
        // INSERT
        $sql = "INSERT INTO impresoras (sucursal, modelo, ubicacion, hh, ip, tipo_uso, estado, fecha_compra, ultimo_contador, vida_util_copias, comentario) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sucursal, $modelo, $ubicacion, $hh, $ip, $tipo_uso, $estado, $fecha_compra, $ultimo_contador, $vida_util_copias, $comentario]);
    } else {
        // UPDATE
        $sql = "UPDATE impresoras SET sucursal=?, modelo=?, ubicacion=?, hh=?, ip=?, tipo_uso=?, estado=?, fecha_compra=?, ultimo_contador=?, vida_util_copias=?, comentario=? WHERE id=?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$sucursal, $modelo, $ubicacion, $hh, $ip, $tipo_uso, $estado, $fecha_compra, $ultimo_contador, $vida_util_copias, $comentario, $id]);
    }

    header("Location: impresoras.php");
    exit;
}
?>