<?php
require_once __DIR__ . '/coscal_auth.php';
require_once __DIR__ . '/coscal_layout.php';
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_permisos.php';
require_once __DIR__ . '/litoral_celular.php';
litoral_celular_frenar();

if (isset($_GET['logout'])) {
    coscal_logout();
    header('Location: loginLitoral.php');
    exit;
}

if (coscal_logged_in() && (string)($_SESSION['cooplus_entry'] ?? '') === 'litoral' && empty($_SESSION['litoral_web'])) {
    header('Location: dashboardLitoral.php');
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    unset($_SESSION['litoral_web']);
    $user = $_POST['usuario'] ?? '';
    $pass = $_POST['clave'] ?? '';
    if (litoral_try_login($user, $pass)) {
        cooplus_start_session('coop', 'litoral', 'litoral');
        header('Location: dashboardLitoral.php');
        exit;
    }
    $error = 'Usuario o clave incorrectos.';
}

$coop = cooplus_coop('litoral');
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Litoral · Ingreso</title>
  <link rel="icon" type="image/png" href="litoral-favicon.png?v=1">
  <link rel="apple-touch-icon" href="litoral-favicon-180.png?v=1">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="coscal.css?v=login10">
</head>
<body class="login-night login-litoral">
  <?= cooplus_login_bg() ?>
  <main class="night-wrap">
    <section class="night-card">
      <div class="night-seal night-seal-litoral"><?= cooplus_coop_logo_img($coop, 'night-coop-logo') ?></div>
      <h1>Bienvenido</h1>
      <p class="night-sub">Litoral · Barrios</p>

      <form class="night-form" method="post" action="loginLitoral.php" autocomplete="username">
        <?php if ($error !== ''): ?>
          <div class="alert" role="alert"><?= coscal_h($error) ?></div>
        <?php endif; ?>
        <div class="field">
          <label for="usuario">Usuario</label>
          <input id="usuario" name="usuario" type="text" maxlength="40" required autofocus value="<?= coscal_h($_POST['usuario'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="clave">Clave</label>
          <input id="clave" name="clave" type="password" maxlength="40" required>
        </div>
        <button class="night-btn" type="submit">Entrar</button>
      </form>
    </section>
  </main>
  <?= litoral_login_footer() ?>
</body>
</html>
