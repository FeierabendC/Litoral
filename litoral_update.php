<?php
// Actualizaciones en línea: aviso de versión nueva y botón Actualizar (solo Administrador).
// litoral_version.php lo genera armar_paquete solo en el paquete del cliente; sin ese archivo
// (por ejemplo en la PC de desarrollo) todo esto queda apagado.

const LITORAL_UPD_TTL_OK = 3600;
const LITORAL_UPD_TTL_ERR = 600;

function litoral_upd_cfg()
{
    static $cfg = false;
    if ($cfg === false) {
        $f = __DIR__ . '/litoral_version.php';
        $cfg = is_file($f) ? include $f : null;
        if (!is_array($cfg) || empty($cfg['version']) || empty($cfg['url'])) {
            $cfg = null;
        }
    }
    return $cfg;
}

function litoral_upd_version()
{
    $c = litoral_upd_cfg();
    return $c ? $c['version'] : '';
}

function litoral_upd_get($url, $clave, $timeout, $destino = null)
{
    $ch = curl_init($url);
    $fh = null;
    $opt = [
        CURLOPT_HTTPHEADER => ['X-Litoral-Clave: ' . $clave, 'ngrok-skip-browser-warning: 1'],
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'LitoralWeb-Update',
    ];
    $ca = dirname(__DIR__) . '/litoral_vendor/cacert.pem';
    if (is_file($ca)) {
        $opt[CURLOPT_CAINFO] = $ca;
    }
    if ($destino !== null) {
        $fh = fopen($destino, 'wb');
        $opt[CURLOPT_FILE] = $fh;
    } else {
        $opt[CURLOPT_RETURNTRANSFER] = true;
    }
    curl_setopt_array($ch, $opt);
    $r = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($fh) {
        fclose($fh);
    }
    if ($r === false || $code !== 200) {
        return null;
    }
    return $destino !== null ? true : $r;
}

// Última versión publicada (con caché en data/). null si no hay conexión o está apagado.
function litoral_upd_info($fresco = false)
{
    $cfg = litoral_upd_cfg();
    if (!$cfg || !function_exists('curl_init')) {
        return null;
    }
    $fc = __DIR__ . '/data/litoral_upd.json';
    if (!$fresco && is_file($fc)) {
        $c = json_decode((string)@file_get_contents($fc), true);
        if (is_array($c) && isset($c['t'])) {
            $ttl = !empty($c['man']) ? LITORAL_UPD_TTL_OK : LITORAL_UPD_TTL_ERR;
            if (time() - (int)$c['t'] < $ttl) {
                return $c['man'] ?: null;
            }
        }
    }
    $r = litoral_upd_get($cfg['url'] . '?a=info', $cfg['clave'], 3);
    $man = $r !== null ? json_decode($r, true) : null;
    if (!is_array($man) || empty($man['version'])) {
        $man = null;
    }
    @file_put_contents($fc, json_encode(['t' => time(), 'man' => $man], JSON_UNESCAPED_UNICODE));
    return $man;
}

function litoral_upd_hay()
{
    $man = litoral_upd_info();
    return ($man && version_compare($man['version'], litoral_upd_version(), '>')) ? $man : null;
}

function litoral_upd_banner()
{
    $man = litoral_upd_hay();
    if (!$man) {
        return;
    }
    $v = coscal_h($man['version']);
    if (!litoral_perm_es_admin()) {
        echo '<div class="upd-bar upd-bar-info"><strong>Hay una actualización del sistema (versión ' . $v . ').</strong>'
            . ' Avisale al administrador para que la instale.</div>';
        return;
    }
    $notas = '';
    foreach ($man['historial'] ?? [] as $h) {
        if (!version_compare((string)($h['version'] ?? ''), litoral_upd_version(), '>')) {
            continue;
        }
        $notas .= '<li><b>' . coscal_h($h['version']) . '</b> · ' . coscal_h($h['notas'] ?? '') . '</li>';
    }
    echo '<div class="upd-bar" id="updBar">'
        . '<div class="upd-txt"><strong>Nueva actualización del sistema · Versión ' . $v . '</strong>'
        . '<span>Tenés la ' . coscal_h(litoral_upd_version()) . '.</span>'
        . ($notas !== '' ? '<ul class="upd-notas">' . $notas . '</ul>' : '') . '</div>'
        . '<button type="button" class="btn" id="btnActualizar">Actualizar</button></div>';
    echo <<<'JS'
<script>
(function () {
  var b = document.getElementById('btnActualizar');
  if (!b) return;
  b.addEventListener('click', function () {
    if (!confirm('Se va a instalar la actualización. Pediles a los demás usuarios que graben lo que están haciendo: durante unos segundos el sistema no responde.\n\n¿Actualizar ahora?')) return;
    b.disabled = true;
    b.textContent = 'Actualizando…';
    fetch('dashboardLitoral.php?upd=aplicar', { method: 'POST', headers: { 'X-Litoral-Upd': '1' }, credentials: 'same-origin' })
      .then(function (r) { return r.text(); })
      .then(function (t) {
        var j = null;
        try { j = JSON.parse(t); } catch (e) {}
        if (j && j.ok) {
          alert('Listo: el sistema quedó en la versión ' + j.version + '.');
          location.reload();
          return;
        }
        alert('No se pudo actualizar: ' + (j && j.error ? j.error : 'respuesta inesperada del servidor.') + '\nEl sistema sigue en la versión anterior.');
        b.disabled = false;
        b.textContent = 'Actualizar';
      })
      .catch(function () {
        alert('No se pudo actualizar: se cortó la conexión. Esperá un minuto y recargá la página.');
        b.disabled = false;
        b.textContent = 'Actualizar';
      });
  });
})();
</script>
JS;
}

function litoral_upd_rmdir($d)
{
    if (!is_dir($d)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($d);
}

function litoral_upd_rel($name)
{
    $n = str_replace('\\', '/', (string)$name);
    if ($n === '' || substr($n, -1) === '/') {
        return '';
    }
    if (strpos($n, '..') !== false || $n[0] === '/' || strpos($n, ':') !== false || !preg_match('~^[A-Za-z0-9_.\-/]+$~', $n)) {
        throw new RuntimeException('El paquete trae un nombre de archivo inválido (' . $n . ').');
    }
    return strpos($n, 'data/') === 0 ? '' : $n;
}

function litoral_upd_aplicar()
{
    $cfg = litoral_upd_cfg();
    if (!$cfg) {
        throw new RuntimeException('Las actualizaciones en línea no están habilitadas en esta instalación.');
    }
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Falta la extensión zip de PHP.');
    }
    $man = litoral_upd_info(true);
    if (!$man) {
        throw new RuntimeException('No se pudo consultar el servidor de actualizaciones. Revisá la conexión a internet.');
    }
    if (!version_compare($man['version'], $cfg['version'], '>')) {
        return $cfg['version'];
    }
    @set_time_limit(300);
    ignore_user_abort(true);

    $base = dirname(__DIR__) . '/actualizaciones';
    if (!is_dir($base) && !@mkdir($base, 0777, true)) {
        throw new RuntimeException('No se pudo crear la carpeta ' . $base . '.');
    }
    $nuevo = $base . '/litoral_web_' . preg_replace('~[^0-9.]~', '', $man['version']) . '.zip';
    if (!litoral_upd_get($cfg['url'] . '?a=zip', $cfg['clave'], 240, $nuevo)) {
        @unlink($nuevo);
        throw new RuntimeException('No se pudo bajar la actualización.');
    }
    if (!hash_equals((string)$man['sha256'], (string)hash_file('sha256', $nuevo))) {
        @unlink($nuevo);
        throw new RuntimeException('El archivo bajado está incompleto o dañado. Probá de nuevo.');
    }

    $zip = new ZipArchive();
    if ($zip->open($nuevo) !== true) {
        throw new RuntimeException('No se pudo abrir el paquete bajado.');
    }
    $rels = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $rel = litoral_upd_rel($zip->getNameIndex($i));
        if ($rel !== '') {
            $rels[$i] = $rel;
        }
    }
    if (!in_array('litoral_version.php', $rels, true) || !in_array('dashboardLitoral.php', $rels, true)) {
        $zip->close();
        throw new RuntimeException('El paquete bajado no es una actualización de Litoral.');
    }

    $stage = $base . '/nueva';
    litoral_upd_rmdir($stage);
    mkdir($stage, 0777, true);
    foreach ($rels as $i => $rel) {
        $dest = $stage . '/' . $rel;
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0777, true);
        }
        if (file_put_contents($dest, $zip->getFromIndex($i)) === false) {
            $zip->close();
            throw new RuntimeException('No se pudo preparar ' . $rel . '.');
        }
    }
    $zip->close();

    $resp = $base . '/respaldo_' . preg_replace('~[^0-9.]~', '', $cfg['version']) . '_' . date('Ymd_His') . '.zip';
    $bk = new ZipArchive();
    if ($bk->open($resp, ZipArchive::CREATE) !== true) {
        throw new RuntimeException('No se pudo crear el respaldo de la versión actual.');
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen(__DIR__))), '/');
        if (!$f->isDir() && strpos($rel, 'data/') !== 0) {
            $bk->addFile($f->getPathname(), $rel);
        }
    }
    if (!$bk->close()) {
        throw new RuntimeException('No se pudo grabar el respaldo de la versión actual.');
    }

    // La versión nueva se escribe al final: si algo falla antes, sigue figurando la anterior.
    $orden = array_values(array_diff($rels, ['litoral_version.php']));
    $orden[] = 'litoral_version.php';
    try {
        foreach ($orden as $rel) {
            $dest = __DIR__ . '/' . $rel;
            if (!is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0777, true);
            }
            if (!@copy($stage . '/' . $rel, $dest)) {
                throw new RuntimeException('No se pudo reemplazar ' . $rel . '.');
            }
        }
    } catch (Throwable $e) {
        $rb = new ZipArchive();
        if ($rb->open($resp) === true) {
            $rb->extractTo(__DIR__);
            $rb->close();
        }
        throw new RuntimeException($e->getMessage() . ' Se volvió a la versión anterior.');
    }

    litoral_upd_rmdir($stage);
    @unlink($nuevo);
    @unlink(__DIR__ . '/data/litoral_upd.json');
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    $resps = glob($base . '/respaldo_*.zip');
    usort($resps, function ($a, $b) { return filemtime($b) - filemtime($a); });
    foreach (array_slice($resps, 3) as $viejo) {
        @unlink($viejo);
    }
    return $man['version'];
}

function litoral_upd_ajax()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_LITORAL_UPD'] ?? '') !== '1') {
        litoral_json(['ok' => false, 'error' => 'Pedido inválido.']);
    }
    if (!litoral_perm_es_admin()) {
        litoral_json(['ok' => false, 'error' => 'Solo el Administrador puede actualizar el sistema.']);
    }
    try {
        $v = litoral_upd_aplicar();
        litoral_json(['ok' => true, 'version' => $v]);
    } catch (Throwable $e) {
        error_log('Litoral actualizar: ' . $e->getMessage());
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    }
}
