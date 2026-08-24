<?php
// login.php
// Login estable para Soporte IT con soporte de roles.
// IMPORTANTE: este archivo NO debe incluir auth.php.

require 'conexion.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* =========================================================
   ASEGURAR COLUMNA ROL
   admin   = puede crear, editar, eliminar e importar
   soporte = solo lectura / navegación
   ========================================================= */
try {
    $pdo->exec("ALTER TABLE usuarios_login ADD COLUMN rol VARCHAR(30) NOT NULL DEFAULT 'soporte' AFTER nombre");
} catch (Throwable $e) {
    // Si la columna ya existe, no hacemos nada.
}

try {
    $pdo->exec("UPDATE usuarios_login SET rol = 'admin' WHERE codigo = 'admin'");
    $pdo->exec("UPDATE usuarios_login SET rol = 'soporte' WHERE codigo IN ('soporte1', 'soporte2')");
} catch (Throwable $e) {
    // Si la tabla aún no existe o hay otro problema, se mostrará error normal al intentar iniciar sesión.
}

if (isset($_GET['reset'])) {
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
    header('Location: login.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $codigo = trim($_POST['codigo'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if ($codigo === '' || $password === '') {
        $error = 'Ingresa usuario y contraseña.';
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT
                    id,
                    codigo,
                    nombre,
                    COALESCE(NULLIF(TRIM(rol), ''), 'soporte') AS rol,
                    password_hash,
                    activo
                FROM usuarios_login
                WHERE codigo = ?
                LIMIT 1
            ");
            $stmt->execute([$codigo]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                $error = 'Usuario o contraseña incorrectos.';
            } elseif ((int)$user['activo'] !== 1) {
                $error = 'Este usuario está inactivo.';
            } elseif (!password_verify($password, $user['password_hash'])) {
                $error = 'Usuario o contraseña incorrectos.';
            } else {
                session_regenerate_id(true);

                $rol = strtolower(trim((string)($user['rol'] ?? 'soporte')));
                if ($rol === '') {
                    $rol = 'soporte';
                }

                $_SESSION['login_ok'] = true;
                $_SESSION['usuario_login_id'] = $user['id'];
                $_SESSION['login_id'] = $user['id'];

                $_SESSION['usuario_codigo'] = $user['codigo'];
                $_SESSION['codigo'] = $user['codigo'];

                $_SESSION['nombre_usuario'] = $user['nombre'];
                $_SESSION['nombre'] = $user['nombre'];

                $_SESSION['rol'] = $rol;

                // Variables extra de compatibilidad por si alguna página antigua revisa otro nombre.
                $_SESSION['usuario_id'] = $user['id'];
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['logueado'] = true;
                $_SESSION['autenticado'] = true;

                try {
                    $upd = $pdo->prepare('UPDATE usuarios_login SET ultimo_acceso = NOW() WHERE id = ?');
                    $upd->execute([$user['id']]);
                } catch (Exception $e) {}

                header('Location: index.php');
                exit;
            }
        } catch (PDOException $e) {
            $error = 'Error de conexión con la tabla usuarios_login.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Login - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            background: #eef2f6;
            font-family: Arial, Helvetica, sans-serif;
            color: #111;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .login-wrap {
            width: min(430px, 92vw);
            text-align: center;
        }

        .logo { margin-bottom: 20px; }

        .logo .brand {
            font-size: 22px;
            font-weight: 900;
            letter-spacing: 2px;
            color: #111;
            line-height: 1;
        }

        .logo .brand::after {
            content: "";
            display: block;
            width: 44px;
            height: 5px;
            background: #ffc107;
            border-radius: 99px 99px 0 0;
            margin: 2px auto 0;
            transform: skewX(-18deg);
        }

        .logo .system {
            margin-top: 16px;
            letter-spacing: 6px;
            font-size: 12px;
            font-weight: 900;
            color: #7d8a9b;
        }

        .subtitle {
            margin: 16px 0 28px;
            color: #718096;
            font-size: 15px;
        }

        .card {
            background: #fff;
            border: 1px solid #dce3eb;
            border-radius: 10px;
            padding: 28px 26px 24px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, .05);
            text-align: left;
        }

        label {
            display: block;
            color: #718096;
            font-weight: 900;
            font-size: 13px;
            margin-bottom: 8px;
        }

        .field { margin-bottom: 16px; }

        input {
            width: 100%;
            height: 44px;
            border: 1px solid #bdc9d8;
            border-radius: 8px;
            padding: 0 14px;
            outline: none;
            font-size: 14px;
            font-weight: 700;
            color: #111;
            background: #fff;
        }

        input:focus {
            border-color: #17a2b8;
            box-shadow: 0 0 0 3px rgba(23, 162, 184, .13);
        }

        .password-wrap { position: relative; }

        .password-wrap input { padding-right: 44px; }

        .toggle-pass {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: #8b98a8;
            cursor: pointer;
            font-size: 16px;
            padding: 4px;
        }

        .btn-login {
            width: 100%;
            height: 46px;
            border: none;
            border-radius: 8px;
            background: #17a2d8;
            color: #fff;
            font-weight: 900;
            font-size: 15px;
            cursor: pointer;
            margin-top: 2px;
        }

        .btn-login:hover { background: #0f95c9; }

        .error {
            background: #fff2f2;
            color: #dc3545;
            border: 1px solid #ffd0d0;
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 13px;
            font-weight: 800;
            text-align: center;
            margin-bottom: 16px;
        }

        .footer {
            margin-top: 18px;
            font-size: 12px;
            color: #7d8a9b;
        }
    </style>
</head>
<body>
    <div class="login-wrap">
        <div class="logo">
            <div class="brand">TRECK</div>
            <div class="system">MANAGERPC</div>
        </div>

        <div class="subtitle">Ingresa tus credenciales</div>

        <form class="card" method="POST" action="login.php" autocomplete="off">
            <?php if ($error !== ''): ?>
                <div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <div class="field">
                <label for="codigo">Usuario</label>
                <input type="text" id="codigo" name="codigo" placeholder="Tu usuario" required autofocus>
            </div>

            <div class="field">
                <label for="password">Contraseña</label>
                <div class="password-wrap">
                    <input type="password" id="password" name="password" placeholder="Tu contraseña" required>
                    <button type="button" class="toggle-pass" onclick="togglePassword()" title="Mostrar contraseña">👁</button>
                </div>
            </div>

            <button type="submit" class="btn-login">Iniciar Sesión</button>
        </form>

        <div class="footer">Soporte IT · Control de Infraestructura</div>
    </div>

    <script>
        function togglePassword() {
            const input = document.getElementById('password');
            input.type = input.type === 'password' ? 'text' : 'password';
        }
    </script>
</body>
</html>
