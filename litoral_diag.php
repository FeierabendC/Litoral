<?php
// Configuración › Diagnóstico (solo Administrador): revisa de una vez lo que hace falta para que Litoral funcione en esta
// instalación y en la PC desde la que se entra. Solo lee: no graba nada ni imprime (a la fiscal le pide el estado).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LITORAL_DIAG_EXT = ['pdo_sqlsrv' => 'SQL Server', 'curl' => 'ARCA, Mercado Pago e impresoras', 'openssl' => 'certificado de ARCA',
    'gd' => 'logos y QR', 'mbstring' => 'textos', 'dom' => 'respuestas de ARCA'];

function litoral_diag_url($menu, $item)
{
    return 'dashboardLitoral.php?menu=' . $menu . '&item=' . $item;
}

/** Un renglón del informe. $estado: ok | warn | err | info. $ir = [texto, url] de la pantalla donde se corrige. */
function litoral_diag_fila($estado, $nombre, $detalle, array $ir = null)
{
    return ['estado' => $estado, 'nombre' => $nombre, 'detalle' => $detalle, 'ir' => $ir];
}

/** ¿Contesta el servidor? Cualquier respuesta HTTP sirve (no se manda nada con credenciales). */
function litoral_diag_web($url, &$error)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 8,
        CURLOPT_CAINFO => function_exists('litoral_arca_ca') ? litoral_arca_ca() : null]);
    curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    return $http > 0;
}

function litoral_diag_sistema(?PDO $pdo)
{
    $out = [];
    $vf = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'version.txt';
    $out[] = litoral_diag_fila('info', 'Versión de Litoral', is_file($vf) ? 'Paquete armado el ' . trim((string)file_get_contents($vf)) : 'Entorno de desarrollo');
    $falta = [];
    foreach (LITORAL_DIAG_EXT as $ext => $para) {
        if (!extension_loaded($ext)) {
            $falta[] = $ext . ' (' . $para . ')';
        }
    }
    $out[] = $falta
        ? litoral_diag_fila('err', 'PHP ' . PHP_VERSION, 'Faltan extensiones: ' . implode(', ', $falta) . '. Reinstalar con InstalarLitoral.exe.')
        : litoral_diag_fila('ok', 'PHP ' . PHP_VERSION, 'Extensiones completas.');
    $dirs = ['temporal' => sys_get_temp_dir()];
    if (function_exists('litoral_arca_dir')) {
        $dirs['ARCA'] = litoral_arca_dir();
    }
    $noEsc = [];
    foreach ($dirs as $k => $d) {
        if (!is_dir($d) || !is_writable($d)) {
            $noEsc[] = $k . ' (' . $d . ')';
        }
    }
    $out[] = $noEsc
        ? litoral_diag_fila('err', 'Carpetas de trabajo', 'No se puede escribir en: ' . implode(', ', $noEsc) . '.')
        : litoral_diag_fila('ok', 'Carpetas de trabajo', 'Se puede escribir en la carpeta temporal y en la de ARCA.');
    if ($pdo) {
        $sql = strtotime((string)$pdo->query('SELECT CONVERT(varchar(19), GETDATE(), 120)')->fetchColumn());
        $dif = abs($sql - time());
        $txt = 'Servidor web ' . date('d/m/Y H:i') . ' (' . date_default_timezone_get() . ')';
        $out[] = $dif > 300
            ? litoral_diag_fila('err', 'Fecha y hora', $txt . ', SQL Server ' . date('d/m/Y H:i', $sql) . ': difieren ' . round($dif / 60) . ' minutos. ARCA rechaza si la hora está mal: corregir la hora de Windows.')
            : litoral_diag_fila('ok', 'Fecha y hora', $txt . '; coincide con SQL Server.');
    }
    return $out;
}

function litoral_diag_base(?PDO $pdo)
{
    $c = litoral_db_cfg();
    if (!$pdo) {
        return [litoral_diag_fila('err', 'Conexión', 'No conecta con ' . $c['server'] . ' / ' . $c['database'] . '. Revisar que SQL Server esté encendido y la conexión del instalador.')];
    }
    $out = [];
    $srv = $pdo->query("SELECT CAST(SERVERPROPERTY('ProductVersion') AS varchar(30)) AS v, CAST(SERVERPROPERTY('Edition') AS varchar(100)) AS e")->fetch();
    $out[] = litoral_diag_fila('ok', 'Conexión', $c['server'] . ' / ' . $c['database'] . ' · SQL Server ' . trim((string)$srv['v']) . ' ' . trim((string)$srv['e']));
    $falta = [];
    foreach (['configura', 'UsuCab', 'Talonarios', 'clientes', 'Articulos', 'VentasCab', 'caja', 'Empresa'] as $t) {
        if ($pdo->query("SELECT OBJECT_ID('" . $t . "')")->fetchColumn() === null) {
            $falta[] = $t;
        }
    }
    $out[] = $falta
        ? litoral_diag_fila('err', 'Tablas de Litoral', 'Faltan: ' . implode(', ', $falta) . '. La base no es de Litoral o está incompleta.')
        : litoral_diag_fila('ok', 'Tablas de Litoral', 'Están las tablas principales.');
    $mb = (float)$pdo->query('SELECT SUM(CAST(size AS bigint)) * 8 / 1024.0 FROM sys.database_files WHERE type = 0')->fetchColumn();
    $express = stripos((string)$srv['e'], 'Express') !== false;
    $txt = 'Datos: ' . number_format($mb / 1024, 2, ',', '.') . ' GB' . ($express ? ' de 10 GB (límite de SQL Express)' : '');
    $out[] = litoral_diag_fila($express && $mb > 8 * 1024 ? 'warn' : 'ok', 'Tamaño de la base', $txt . ($express && $mb > 8 * 1024 ? '. Cerca del límite: pasar a una edición paga de SQL Server.' : '.'));
    try {
        $st = $pdo->prepare("SELECT CONVERT(varchar(19), MAX(backup_finish_date), 120) FROM msdb.dbo.backupset WHERE database_name = DB_NAME() AND type = 'D'");
        $st->execute();
        $ult = $st->fetchColumn();
        if (!$ult) {
            $out[] = litoral_diag_fila('err', 'Backup', 'No hay registro de backups completos de esta base en este SQL Server. Programar un backup diario.');
        } else {
            $dias = (int)floor((time() - strtotime($ult)) / 86400);
            $out[] = litoral_diag_fila($dias > 7 ? 'err' : ($dias > 1 ? 'warn' : 'ok'), 'Backup',
                'Último backup completo: ' . date('d/m/Y H:i', strtotime($ult)) . ($dias > 0 ? ' (hace ' . $dias . ' día' . ($dias === 1 ? '' : 's') . ')' : ' (hoy)') . '.'
                . ($dias > 1 ? ' Conviene uno por día.' : ''));
        }
    } catch (Throwable $e) {
        $out[] = litoral_diag_fila('warn', 'Backup', 'No se pudo leer el historial de backups (permisos sobre msdb).');
    }
    return $out;
}

function litoral_diag_empresa(PDO $pdo)
{
    $out = [];
    $emp = litoral_cert_empresa($pdo);
    $ir = ['Datos empresa', litoral_diag_url('tablas', 'empresa')];
    if (!$emp || $emp['razon'] === '' || strlen($emp['cuit']) !== 11) {
        $out[] = litoral_diag_fila('err', 'Datos de la empresa', 'Falta la razón social o el CUIT (11 dígitos).', $ir);
    } else {
        $out[] = litoral_diag_fila('ok', 'Datos de la empresa', $emp['razon'] . ' · CUIT ' . $emp['cuit'] . ($emp['ivaNom'] !== '' ? ' · ' . $emp['ivaNom'] : ''), $ir);
    }
    $out[] = litoral_diag_fila('info', 'Plan', litoral_plan_completo($pdo) ? 'Completo (con cuenta corriente)' : 'Básico (sin cuenta corriente)',
        ['Parámetros generales', litoral_diag_url('config', 'parametros')]);

    $a = $emp ? litoral_arca_estado($pdo, $emp['codigo']) : ['modo' => 'H', 'tieneCert' => false, 'vence' => '', 'cuit' => ''];
    $irA = ['Certificado y conexión', litoral_diag_url('arca', 'certificado')];
    if (!$a['tieneCert']) {
        $out[] = litoral_diag_fila('err', 'Certificado de ARCA', 'No está cargado: no se puede emitir factura electrónica.', $irA);
    } else {
        $vence = DateTime::createFromFormat('d/m/Y', $a['vence']);
        $dias = $vence ? (int)floor(($vence->setTime(0, 0)->getTimestamp() - strtotime('today')) / 86400) : 999;
        $est = $dias < 0 ? 'err' : ($dias <= 30 ? 'warn' : 'ok');
        $txt = 'CUIT ' . $a['cuit'] . ' · vence el ' . $a['vence'] . ($dias < 0 ? ': VENCIDO, renovarlo en ARCA.' : ($dias <= 30 ? ': faltan ' . $dias . ' días, renovarlo en ARCA.' : '.'));
        if ($emp && $a['cuit'] !== '' && $a['cuit'] !== $emp['cuit']) {
            $est = 'err';
            $txt .= ' No coincide con el CUIT de Datos empresa.';
        }
        $out[] = litoral_diag_fila($est, 'Certificado de ARCA', $txt, $irA);
    }
    $out[] = $a['modo'] === 'P'
        ? litoral_diag_fila('ok', 'Modo de ARCA', 'Producción: las facturas tienen validez fiscal.', $irA)
        : litoral_diag_fila('warn', 'Modo de ARCA', 'Homologación (prueba): el CAE no tiene validez fiscal. Pasar a producción para facturar de verdad.', $irA);
    try {
        $d = litoral_arca_dummy($a['modo']);
        $ok = strtoupper($d['app']) === 'OK' && strtoupper($d['db']) === 'OK' && strtoupper($d['auth']) === 'OK';
        $out[] = litoral_diag_fila($ok ? 'ok' : 'warn', 'Conexión con ARCA', $ok ? 'Los servidores de factura electrónica responden.'
            : 'ARCA informa problemas (app ' . $d['app'] . ', base ' . $d['db'] . ', autenticación ' . $d['auth'] . '). Suele ser de ARCA: probar más tarde.');
    } catch (Throwable $e) {
        $out[] = litoral_diag_fila('err', 'Conexión con ARCA', 'No responde: ' . $e->getMessage() . ' Revisar internet. Sin internet se puede facturar con la impresora fiscal.');
    }

    $m = $emp ? litoral_mail_estado($pdo, $emp['codigo']) : ['configurado' => false, 'tieneClave' => false];
    $out[] = $m['configurado'] && $m['tieneClave']
        ? litoral_diag_fila('ok', 'Correo de envío', ($m['from'] ?: $m['usuario']) . ' · ' . $m['host'] . ':' . $m['puerto'], ['Correo de envío', litoral_diag_url('tablas', 'correo-envio')])
        : litoral_diag_fila('warn', 'Correo de envío', 'Sin configurar: no se pueden mandar facturas por mail.', ['Correo de envío', litoral_diag_url('tablas', 'correo-envio')]);
    return $out;
}

function litoral_diag_mp(PDO $pdo)
{
    $ir = ['Cuenta y cajas QR', litoral_diag_url('mp', 'mp-config')];
    $e = litoral_mp_estado($pdo);
    if (!$e['habilitado']) {
        return [litoral_diag_fila('info', 'Mercado Pago', 'No habilitado: las transferencias se cargan solo con el importe.', $ir)];
    }
    $out = [];
    $cfg = litoral_mp_cobro_cfg($pdo);
    $modo = $e['modo'] === 'P' ? 'cuenta real' : 'modo PRUEBA';
    $out[] = $cfg
        ? litoral_diag_fila($e['modo'] === 'P' ? 'ok' : 'warn', 'Mercado Pago', 'Habilitado en ' . $modo . ' · cobro con QR en la caja ' . $cfg['caja'] . '.'
            . ($e['modo'] === 'P' ? '' : ' Los cobros no son reales.'), $ir)
        : litoral_diag_fila('err', 'Mercado Pago', 'Habilitado pero incompleto (credenciales, cuenta bancaria o cajas QR): completar los pasos.', $ir);
    $err = '';
    $out[] = litoral_diag_web('https://api.mercadopago.com/', $err)
        ? litoral_diag_fila('ok', 'Conexión con Mercado Pago', 'Responde.')
        : litoral_diag_fila('err', 'Conexión con Mercado Pago', 'No responde (' . $err . '). Sin internet, cargar el número de operación cuando vuelva.');
    return $out;
}

function litoral_diag_fiscal(PDO $pdo)
{
    $ir = ['Impresoras fiscales', litoral_diag_url('config', 'fis-config')];
    $out = [];
    $act = litoral_fis_impresoras($pdo, true);
    if (!$act) {
        return [litoral_diag_fila('info', 'Impresoras fiscales', 'Ninguna activa (solo factura electrónica).', $ir)];
    }
    foreach ($act as $imp) {
        if ($imp['marca'] !== 'HASAR') {
            $out[] = litoral_diag_fila('info', $imp['nombre'], 'PV ' . $imp['pv'] . ' · va por USB en la PC del puesto: se revisa abajo, en Esta PC, entrando desde esa PC.', $ir);
            continue;
        }
        try {
            $e = litoral_fis_estado($imp);
            $out[] = litoral_diag_fila($e['bloqueo'] ? 'warn' : 'ok', $imp['nombre'], $imp['direccion'] . ' · PV ' . $imp['pv']
                . ($e['bloqueo'] ? ' · ' . $e['bloqueo'] : ' · responde' . ($e['entrenamiento'] ? ' (modo entrenamiento)' : '') . '.'), $ir);
        } catch (Throwable $ex) {
            $out[] = litoral_diag_fila('err', $imp['nombre'], $imp['direccion'] . ' · no responde: ' . $ex->getMessage(), $ir);
        }
    }
    return $out;
}

function litoral_diag_pc(PDO $pdo)
{
    $out = [];
    $ip = preg_replace('/^::ffff:/i', '', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $ngrok = !empty($_SERVER['HTTP_X_FORWARDED_FOR']);
    $out[] = litoral_diag_fila('info', 'Acceso', $ngrok ? 'Por internet (' . ($_SERVER['HTTP_HOST'] ?? '') . '). La impresora fiscal USB solo funciona entrando por la red local.'
        : 'Red local · IP de esta PC ' . ($ip === '::1' ? '127.0.0.1 (el propio servidor)' : $ip) . '.');
    $u = litoral_usuario();
    $st = $pdo->prepare('SELECT RTRIM(nom_caja) FROM caja_rel WHERE RTRIM(usuario) = ?');
    try {
        $st->execute([$u]);
        $caja = $st->fetchColumn();
    } catch (Throwable $e) {
        $caja = false;
    }
    $out[] = litoral_diag_fila($caja ? 'ok' : 'warn', 'Usuario ' . $u, $caja ? 'Caja ' . $caja . '.' : 'Sin caja asignada: no puede cobrar en efectivo.',
        ['Usuarios', litoral_diag_url('tablas', 'usuarios')]);
    $f = litoral_fis_info($pdo);
    $ir = ['Impresoras fiscales', litoral_diag_url('config', 'fis-config')];
    if (!$f['imp']) {
        $out[] = litoral_diag_fila('info', 'Impresora fiscal del puesto', $f['falta'] ?: 'Sin impresora fiscal asignada.', $ir);
    } elseif ($f['error'] !== '') {
        $out[] = litoral_diag_fila('err', 'Impresora fiscal del puesto', $f['imp']['nombre'] . ' · ' . $f['error'], $ir);
    } else {
        $e = $f['estado'];
        $pend = count(array_filter($f['pend'], static function ($j) { return $j['estado'] !== 'ERR'; }));
        $prob = $e['bloqueo'] ?: ($pend ? $pend . ' comprobante(s) sin resolver: resolverlos en Emitir factura fiscal.' : ($e['zAviso'] ?? ''));
        $out[] = litoral_diag_fila($prob ? 'warn' : 'ok', 'Impresora fiscal del puesto', $f['imp']['nombre'] . ' · PV ' . $f['imp']['pv'] . ' · '
            . ($prob ?: 'detectada y lista' . ($e['entrenamiento'] ? ' (modo entrenamiento)' : '') . '.'), $ir);
    }
    return $out;
}

function litoral_diag_usuarios(PDO $pdo)
{
    $ir = ['Usuarios', litoral_diag_url('tablas', 'usuarios')];
    $r = $pdo->query("SELECT SUM(CASE WHEN ISNULL(perfil_id, 0) = " . LITORAL_PERFIL_ADMIN . " THEN 1 ELSE 0 END) AS adm,
        SUM(CASE WHEN LTRIM(RTRIM(ISNULL(usu_Clave, ''))) = '' THEN 1 ELSE 0 END) AS sincl, COUNT(*) AS n FROM UsuCab")->fetch();
    $out = [litoral_diag_fila((int)$r['adm'] > 0 ? 'ok' : 'err', 'Usuarios', (int)$r['n'] . ' usuarios, ' . (int)$r['adm'] . ' administrador(es).', $ir)];
    if ((int)$r['sincl'] > 0) {
        $out[] = litoral_diag_fila('warn', 'Usuarios sin clave', (int)$r['sincl'] . ' usuario(s) entran sin clave: ponerles una.', $ir);
    }
    return $out;
}

function litoral_diag_series(PDO $pdo)
{
    $ir = ['Números de serie', litoral_diag_url('stock', 'stock-series')];
    if ($pdo->query("SELECT OBJECT_ID('lit_art_serie')")->fetchColumn() === null || $pdo->query("SELECT OBJECT_ID('lit_serie')")->fetchColumn() === null) {
        return [litoral_diag_fila('info', 'Números de serie', 'Ningún artículo usa número de serie.', $ir)];
    }
    $n = (int)$pdo->query('SELECT COUNT(*) FROM lit_art_serie')->fetchColumn();
    if ($n === 0) {
        return [litoral_diag_fila('info', 'Números de serie', 'Ningún artículo usa número de serie.', $ir)];
    }
    $mal = litoral_serie_desfases($pdo);
    if (!$mal) {
        return [litoral_diag_fila('ok', 'Números de serie', $n . ' artículo(s) con serie: el stock coincide con las series cargadas.', $ir)];
    }
    $txt = array_map(static function ($d) {
        return $d['cod'] . ' suc. ' . $d['suc'] . ' (stock ' . litoral_num_corto($d['stock']) . ', series ' . $d['series'] . ')';
    }, array_slice($mal, 0, 8));
    return [litoral_diag_fila('warn', 'Números de serie', 'Stock y series no coinciden en: ' . implode(' · ', $txt) . (count($mal) > 8 ? ' y ' . (count($mal) - 8) . ' más' : '')
        . '. Suele venir de un comprobante fiscal que se resolvió después de imprimirse con series que no correspondían. Revisar el historial de esas series y avisar al técnico.', $ir)];
}

function litoral_diag_run()
{
    $pdo = litoral_db();
    $grupos = [['Sistema', litoral_diag_sistema($pdo)], ['Base de datos', litoral_diag_base($pdo)]];
    if ($pdo) {
        foreach ([['Empresa, ARCA y correo', 'litoral_diag_empresa'], ['Mercado Pago', 'litoral_diag_mp'], ['Impresoras fiscales', 'litoral_diag_fiscal'],
            ['Esta PC', 'litoral_diag_pc'], ['Usuarios', 'litoral_diag_usuarios'], ['Stock', 'litoral_diag_series']] as [$tit, $fn]) {
            try {
                $grupos[] = [$tit, $fn($pdo)];
            } catch (Throwable $e) {
                $grupos[] = [$tit, [litoral_diag_fila('err', $tit, 'No se pudo revisar: ' . $e->getMessage())]];
            }
        }
    }
    return ['fecha' => date('d/m/Y H:i'), 'usuario' => litoral_usuario(), 'grupos' => array_map(static function ($g) {
        return ['titulo' => $g[0], 'filas' => $g[1]];
    }, $grupos)];
}

function litoral_diag_ajax()
{
    if (!litoral_perm_es_admin()) {
        litoral_json(['ok' => false, 'error' => 'Solo el Administrador puede ver el diagnóstico.']);
    }
    if ((string)($_GET['ajax'] ?? '') === 'run') {
        @set_time_limit(90);
        litoral_json(['ok' => true] + litoral_diag_run());
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_diag()
{
    if (!litoral_perm_es_admin()) {
        echo '<div class="dash-empty"><strong>Sin acceso</strong><span>El diagnóstico es solo para el Administrador.</span></div>';
        return;
    }
    echo '<div class="cli-abm diag">';
    echo '<p class="abm-hint">Revisa la instalación (base, backups, ARCA, Mercado Pago, impresoras) y la PC desde la que entraste. Solo consulta: no graba ni imprime nada. '
        . 'Si algo está en rojo, el enlace de cada renglón lleva a la pantalla donde se corrige.</p>';
    echo '<div class="diag-bar"><span class="diag-res" id="dgRes">Revisando…</span>'
        . '<button type="button" class="btn ghost" id="dgCopiar" disabled>Copiar informe</button>'
        . '<button type="button" class="btn" id="dgOtra" disabled>Volver a revisar</button></div>';
    echo '<div id="dgGrupos"></div></div>';
    echo <<<'JS'
<script>
(function () {
  var datos = null, ICO = { ok: '✓', warn: '!', err: '✕', info: 'i' };
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function pintar(d) {
    var n = { ok: 0, warn: 0, err: 0 };
    $('dgGrupos').innerHTML = d.grupos.map(function (g) {
      return '<section class="abm-ficha diag-g"><h3>' + esc(g.titulo) + '</h3>' + g.filas.map(function (f) {
        if (n[f.estado] != null) n[f.estado]++;
        return '<div class="diag-f is-' + f.estado + '"><span class="diag-i">' + ICO[f.estado] + '</span><div class="diag-t"><strong>' + esc(f.nombre) + '</strong>'
          + '<span>' + esc(f.detalle) + '</span></div>' + (f.ir ? '<a class="diag-ir" href="' + esc(f.ir[1]) + '">' + esc(f.ir[0]) + ' ›</a>' : '') + '</div>';
      }).join('') + '</section>';
    }).join('');
    var r = $('dgRes');
    r.className = 'diag-res ' + (n.err ? 'is-err' : (n.warn ? 'is-warn' : 'is-ok'));
    r.textContent = (n.err ? n.err + ' a corregir' : 'Sin errores') + (n.warn ? ' · ' + n.warn + ' aviso' + (n.warn > 1 ? 's' : '') : '') + ' · ' + d.fecha;
  }
  function correr() {
    $('dgOtra').disabled = $('dgCopiar').disabled = true;
    $('dgRes').className = 'diag-res'; $('dgRes').textContent = 'Revisando… (puede tardar unos segundos)';
    fetch('dashboardLitoral.php?menu=config&item=diagnostico&ajax=run', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) throw new Error(d.error || 'No se pudo revisar.');
        datos = d; pintar(d); $('dgCopiar').disabled = false;
      })
      .catch(function (e) { $('dgRes').className = 'diag-res is-err'; $('dgRes').textContent = e.message; })
      .then(function () { $('dgOtra').disabled = false; });
  }
  $('dgOtra').addEventListener('click', correr);
  $('dgCopiar').addEventListener('click', function () {
    var M = { ok: 'OK', warn: 'AVISO', err: 'ERROR', info: '-' };
    var t = 'Diagnóstico Litoral · ' + datos.fecha + ' · ' + datos.usuario + '\n';
    datos.grupos.forEach(function (g) {
      t += '\n' + g.titulo.toUpperCase() + '\n';
      g.filas.forEach(function (f) { t += '[' + M[f.estado] + '] ' + f.nombre + ': ' + f.detalle + '\n'; });
    });
    var ta = document.createElement('textarea');
    ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(ta);
    $('dgCopiar').textContent = ok ? 'Copiado: pegalo en WhatsApp o en un mail' : 'No se pudo copiar';
    setTimeout(function () { $('dgCopiar').textContent = 'Copiar informe'; }, 2500);
  });
  correr();
})();
</script>
JS;
}
