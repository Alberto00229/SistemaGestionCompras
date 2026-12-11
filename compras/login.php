<?php
require 'config.php';

$existingUser = currentUser($db);
if ($existingUser) {
    header('Location: ' . ((int)$existingUser['debe_cambiar_password'] === 1 ? 'cambiar_password.php' : 'index.php'));
    exit;
}

$totalUsers = (int)$db->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
$error = '';
$usernameVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        http_response_code(403);
        $error = 'Token de seguridad inválido o expirado. Recargue la página e intente de nuevo.';
    } else {
        $usernameVal = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $ip = clientIp();

        if ($usernameVal === '' || $password === '') {
            http_response_code(400);
            $error = 'Debe ingresar su usuario y contraseña.';
        } elseif (isLoginBlocked($db, $usernameVal, $ip)) {
            http_response_code(429);
            $error = 'Demasiados intentos fallidos. Espere 15 minutos antes de volver a intentarlo.';
        } else {
            $st = $db->prepare('SELECT id, username, password_hash, rol, debe_cambiar_password, estado, email_verificado FROM usuarios WHERE username = ?');
            $st->execute([$usernameVal]);
            $u = $st->fetch();

            if ($u && (int)$u['estado'] === 1 && (int)$u['email_verificado'] === 1 && password_verify($password, $u['password_hash'])) {
                clearLoginFailures($db, $usernameVal, $ip);
                if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $db->prepare('UPDATE usuarios SET password_hash = ? WHERE id = ?')->execute([$newHash, (int)$u['id']]);
                }
                $db->prepare('UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?')->execute([(int)$u['id']]);
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int)$u['id'];
                $_SESSION['last_activity'] = time();
                $_SESSION['_csrf'] = bin2hex(random_bytes(32));

                header('Location: ' . ((int)$u['debe_cambiar_password'] === 1 ? 'cambiar_password.php' : 'index.php'));
                exit;
            } else {
                recordLoginFailure($db, $usernameVal, $ip);
                http_response_code(401);
                $error = 'Usuario o contraseña incorrectos.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Iniciar sesión | Sistema de Compras</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<link href="style.css" rel="stylesheet">
</head>
<body class="auth-page">
<div class="auth-card panel">
  <div class="text-center mb-4">
    <div class="auth-icon mb-2"><i class="bi bi-bag-check-fill"></i></div>
    <h1 class="h4 fw-bold mb-1">Sistema de Gestión de Compras</h1>
    <p class="text-muted small mb-0">Inicie sesión para continuar</p>
  </div>

  <?php if ($totalUsers === 0): ?>
    <div class="alert alert-warning small">
      <strong>Configuración inicial requerida:</strong> Aún no existe un administrador en el sistema.
      Ejecute desde la terminal del servidor:<br>
      <code>php compras/setup_admin.php</code>
    </div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="alert alert-danger small py-2"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="loginUser">Usuario</label>
      <input id="loginUser" name="username" type="text" class="form-control" value="<?= e($usernameVal) ?>" required autofocus>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="loginPass">Contraseña</label>
      <input id="loginPass" name="password" type="password" class="form-control" required>
    </div>
    <button class="btn btn-navy w-100 py-2">Entrar</button>
  </form>

  <div class="text-center mt-3 pt-3 border-top small">
    <div class="mb-1"><a href="registro.php" class="text-decoration-none fw-semibold">¿No tienes cuenta? Regístrate aquí</a></div>
    <div><a href="reenviar_verificacion.php" class="text-decoration-none text-muted">¿No recibiste el correo de verificación? Reenviar</a></div>
  </div>
</div>
</body>
</html>
