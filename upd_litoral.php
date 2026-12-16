<?php
// Servidor de actualizaciones de Litoral Web (lo consultan los clientes por mpbarrios.ngrok.dev).
//   GET ?a=info  -> JSON con la última versión y las novedades
//   GET ?a=zip   -> el paquete web de esa versión
// Clave en el header X-Litoral-Clave. Lo publicado lo arma Desktop\Cursor\LitoralWeb\tools\litoral_version.php.

$dir = 'C:/wamp64/litoral_update';
$clave = is_file($dir . '/clave.txt') ? trim(file_get_contents($dir . '/clave.txt')) : '';
$k = (string)($_SERVER['HTTP_X_LITORAL_CLAVE'] ?? '');
if ($clave === '' || !hash_equals($clave, $k)) {
    http_response_code(403);
    exit;
}
$man = is_file($dir . '/manifest.json') ? json_decode(file_get_contents($dir . '/manifest.json'), true) : null;
if (!is_array($man) || empty($man['version'])) {
    http_response_code(404);
    exit;
}

if ((string)($_GET['a'] ?? '') === 'zip') {
    $f = $dir . '/' . basename((string)$man['archivo']);
    if (!is_file($f)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($f));
    header('Content-Disposition: attachment; filename="' . basename($f) . '"');
    readfile($f);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode([
    'version' => $man['version'],
    'fecha' => $man['fecha'] ?? '',
    'sha256' => $man['sha256'] ?? '',
    'bytes' => $man['bytes'] ?? 0,
    'historial' => array_slice($man['historial'] ?? [], 0, 15),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
