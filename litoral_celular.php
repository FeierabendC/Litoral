<?php
/**
 * El módulo web es para la computadora.
 * Un celular que entra por el navegador ve el aviso de la APK.
 * La APK (OkHttp, Dalvik, WebView o encabezado X-Litoral-App) sigue usando el login y la API.
 */

function litoral_nav_celular()
{
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '') {
        return false;
    }
    if (preg_match('/BarriosPOS|LitoralAPK|okhttp|Dalvik/i', $ua)) {
        return false;
    }
    if (trim((string)($_SERVER['HTTP_X_LITORAL_APP'] ?? '')) !== '') {
        return false;
    }
    if (stripos($ua, '; wv)') !== false || stripos($ua, '; wv ') !== false) {
        return false;
    }
    return (bool)preg_match('/Android.+Mobile|iPhone|iPod|Windows Phone|IEMobile|Opera Mini/i', $ua);
}

function litoral_apk_archivo()
{
    $path = __DIR__ . DIRECTORY_SEPARATOR . 'descargas' . DIRECTORY_SEPARATOR . 'LitoralControl.apk';
    return is_file($path) ? 'descargas/LitoralControl.apk' : '';
}

function litoral_celular_frenar()
{
    if (!litoral_nav_celular()) {
        return;
    }
    $apk = litoral_apk_archivo();
    $btn = $apk !== ''
        ? '<a class="night-btn" href="' . coscal_h($apk) . '" download>Descargar APK</a>'
        : '';
    $bg = function_exists('cooplus_login_bg') ? cooplus_login_bg() : '';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Litoral · Solo versión de escritorio</title>
  <link rel="icon" type="image/png" href="litoral-favicon.png?v=1">
  <link rel="stylesheet" href="coscal.css?v=ui168">
  <style>
    .apk-card h1 { font-size: 1.35rem; line-height: 1.25; }
    .apk-txt { margin: 0 0 1rem; color: #cbd5e1; line-height: 1.45; text-align: left; }
    .apk-thanks { margin: 0; color: #f8fafc; font-weight: 600; text-align: center; }
  </style>
</head>
<body class="login-night login-litoral">
  ' . $bg . '
  <main class="night-wrap">
    <section class="night-card apk-card">
      <h1>🖥️ Solo versión de escritorio en web</h1>
      <p class="apk-txt">Este espacio web está optimizado para computadoras de escritorio. Si querés operar desde el celular o la tablet, usá la app (recordá descargar el APK si aún no lo instalaste).</p>
      <p class="apk-thanks">¡Muchas gracias! 👍</p>
      ' . $btn . '
    </section>
  </main>
</body>
</html>';
    exit;
}
