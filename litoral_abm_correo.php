<?php
// Tablas Generales › Correo de envío: cuenta SMTP con la que la empresa manda comprobantes a sus clientes.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LITORAL_MAIL_PUERTOS = [465 => '465 · SSL', 587 => '587 · STARTTLS'];

function litoral_mail_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'empresa_mail')) {
        $pdo->exec('CREATE TABLE empresa_mail (
            emp_codigo varchar(10) NOT NULL PRIMARY KEY,
            smtp_host varchar(120) NOT NULL,
            smtp_puerto int NOT NULL,
            smtp_usuario varchar(150) NOT NULL,
            smtp_clave varchar(500) NULL,
            from_email varchar(150) NOT NULL,
            from_nombre varchar(120) NULL,
            copia bit NOT NULL DEFAULT 0,
            fec_mod datetime NULL,
            usuario varchar(30) NULL
        )');
    }
    $ok = true;
}

function litoral_mail_row(PDO $pdo, $emp)
{
    litoral_mail_ensure($pdo);
    $st = $pdo->prepare('SELECT * FROM empresa_mail WHERE emp_codigo = ?');
    $st->execute([(string)$emp]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

// Lo que ve la pantalla: nunca incluye la clave.
function litoral_mail_estado(PDO $pdo, $emp)
{
    $r = litoral_mail_row($pdo, $emp);
    if (!$r) {
        return ['configurado' => false, 'host' => '', 'puerto' => 465, 'usuario' => '', 'from' => '', 'nombre' => '', 'copia' => false, 'tieneClave' => false, 'mod' => ''];
    }
    return [
        'configurado' => true,
        'host' => trim((string)$r['smtp_host']),
        'puerto' => (int)$r['smtp_puerto'],
        'usuario' => trim((string)$r['smtp_usuario']),
        'from' => trim((string)$r['from_email']),
        'nombre' => trim((string)$r['from_nombre']),
        'copia' => (int)$r['copia'] === 1,
        'tieneClave' => trim((string)$r['smtp_clave']) !== '',
        'mod' => $r['fec_mod'] ? date('d/m/Y H:i', strtotime((string)$r['fec_mod'])) . ' · ' . trim((string)$r['usuario']) : '',
    ];
}

/** Configuración lista para PortalLitoralSmtp, más 'copia' (bool). */
function litoral_mail_smtp_cfg(PDO $pdo)
{
    $emp = litoral_cert_empresa($pdo);
    $r = $emp ? litoral_mail_row($pdo, $emp['codigo']) : null;
    $pass = $r ? litoral_arca_dec($r['smtp_clave']) : '';
    if (!$r || $pass === '') {
        throw new DomainException('Falta configurar el correo de envío en Tablas Generales › Correo de envío.');
    }
    $nombre = trim((string)$r['from_nombre']);
    if ($nombre === '') {
        $nombre = $emp['fantasia'] !== '' ? $emp['fantasia'] : $emp['razon'];
    }
    return [
        'smtp_host' => trim((string)$r['smtp_host']),
        'smtp_port' => (int)$r['smtp_puerto'],
        'smtp_user' => trim((string)$r['smtp_usuario']),
        'smtp_pass' => $pass,
        'from_email' => trim((string)$r['from_email']),
        'from_name' => $nombre,
        'smtp_timeout' => 30,
        'copia' => (int)$r['copia'] === 1,
    ];
}

function litoral_mail_grabar(PDO $pdo, $emp, #[\SensitiveParameter] array $v)
{
    $host = strtolower(trim((string)($v['host'] ?? '')));
    $puerto = (int)($v['puerto'] ?? 0);
    $from = trim((string)($v['from'] ?? ''));
    $usuario = trim((string)($v['usuario'] ?? ''));
    $nombre = trim((string)($v['nombre'] ?? ''));
    $clave = (string)($v['clave'] ?? '');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('El correo emisor no es válido.');
    }
    if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) {
        throw new DomainException('El servidor SMTP no es válido (ej. smtp.hostinger.com).');
    }
    if (!isset(LITORAL_MAIL_PUERTOS[$puerto])) {
        throw new DomainException('El puerto tiene que ser 465 (SSL) o 587 (STARTTLS).');
    }
    if ($usuario === '') {
        $usuario = $from;
    }
    $actual = litoral_mail_row($pdo, $emp);
    if ($clave === '' && !($actual && trim((string)$actual['smtp_clave']) !== '')) {
        throw new DomainException('Falta la clave de la casilla.');
    }
    $datos = [mb_substr($host, 0, 120), $puerto, mb_substr($usuario, 0, 150), mb_substr($from, 0, 150), mb_substr($nombre, 0, 120),
        !empty($v['copia']) ? 1 : 0, litoral_usuario()];
    if ($actual) {
        $pdo->prepare('UPDATE empresa_mail SET smtp_host = ?, smtp_puerto = ?, smtp_usuario = ?, from_email = ?, from_nombre = ?, copia = ?,'
            . ' fec_mod = GETDATE(), usuario = ? WHERE emp_codigo = ?')->execute(array_merge($datos, [$emp]));
    } else {
        $pdo->prepare('INSERT INTO empresa_mail (smtp_host, smtp_puerto, smtp_usuario, from_email, from_nombre, copia, fec_mod, usuario, emp_codigo)'
            . ' VALUES (?, ?, ?, ?, ?, ?, GETDATE(), ?, ?)')->execute(array_merge($datos, [$emp]));
    }
    if ($clave !== '') {
        $pdo->prepare('UPDATE empresa_mail SET smtp_clave = ? WHERE emp_codigo = ?')->execute([litoral_arca_enc($clave), $emp]);
    }
}

// Toma la casilla que ya usa el portal Litoral (la clave pasa directo del archivo a la base, cifrada).
function litoral_mail_desde_portal(PDO $pdo, $emp)
{
    $path = __DIR__ . '/portal_litoral_mail_config.php';
    $cfg = is_file($path) ? require $path : null;
    if (!is_array($cfg) || trim((string)($cfg['smtp_pass'] ?? '')) === '') {
        throw new DomainException('No se encontró la configuración de correo del portal.');
    }
    litoral_mail_grabar($pdo, $emp, [
        'host' => $cfg['smtp_host'] ?? '', 'puerto' => (int)($cfg['smtp_port'] ?? 465), 'usuario' => $cfg['smtp_user'] ?? '',
        'from' => $cfg['from_email'] ?? '', 'nombre' => '', 'clave' => (string)$cfg['smtp_pass'], 'copia' => 0,
    ]);
}

function litoral_mail_probar(PDO $pdo, $to)
{
    $to = trim((string)$to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Escribí un correo válido para la prueba.');
    }
    $cfg = litoral_mail_smtp_cfg($pdo);
    require_once __DIR__ . '/portal_litoral_smtp.php';
    $body = "Este es un correo de prueba enviado desde Litoral.\r\n\r\n"
        . 'Cuenta: ' . $cfg['from_email'] . ' (' . $cfg['smtp_host'] . ':' . $cfg['smtp_port'] . ")\r\n"
        . 'Hora: ' . date('d/m/Y H:i:s') . "\r\n\r\nSi lo recibiste, el envío de comprobantes por correo está listo.\r\n";
    try {
        (new PortalLitoralSmtp($cfg))->send($to, '', 'Prueba de correo · ' . $cfg['from_name'], $body);
    } catch (Throwable $e) {
        litoral_fp_log('PRUEBA ERR to=' . $to . ' ' . $e->getMessage());
        throw new DomainException('No se pudo enviar: ' . $e->getMessage());
    }
    litoral_fp_log('PRUEBA OK to=' . $to . ' usuario=' . litoral_usuario());
}

function litoral_correo_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
    }
    try {
        $emp = litoral_cert_empresa($pdo);
        if (!$emp) {
            throw new DomainException('Primero cargá Datos empresa.');
        }
        $body = litoral_body();
        if ($ajax === 'grabar') {
            litoral_mail_grabar($pdo, $emp['codigo'], $body['values'] ?? []);
            litoral_json(['ok' => true, 'msg' => 'Correo de envío grabado en la base.', 'mail' => litoral_mail_estado($pdo, $emp['codigo'])]);
        }
        if ($ajax === 'portal') {
            litoral_mail_desde_portal($pdo, $emp['codigo']);
            litoral_json(['ok' => true, 'msg' => 'Se copió la cuenta del portal Litoral.', 'mail' => litoral_mail_estado($pdo, $emp['codigo'])]);
        }
        if ($ajax === 'probar') {
            litoral_mail_probar($pdo, (string)($body['to'] ?? ''));
            litoral_json(['ok' => true, 'msg' => 'Prueba enviada a ' . trim((string)$body['to']) . '.']);
        }
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_correo()
{
    $pdo = litoral_db();
    $emp = $pdo ? litoral_cert_empresa($pdo) : null;
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Casilla con la que salen las facturas por correo a los clientes. Una por empresa; la clave se guarda cifrada y no se vuelve a mostrar.</p>';
    if (!$emp) {
        echo '<div class="cli-err">Primero cargá <a href="dashboardLitoral.php?item=empresa">Datos empresa</a>.</div></div>';
        return;
    }
    $mail = litoral_mail_estado($pdo, $emp['codigo']);
    $portal = is_file(__DIR__ . '/portal_litoral_mail_config.php');

    echo '<section class="abm-ficha" id="fichaMail">';
    echo '<p class="socio-modo" id="lblModoMail">Modo: Consulta</p>';
    litoral_cli_sec_open('Remitente');
    echo '<div class="w4">';
    litoral_cli_lbl('mFrom', 'Correo emisor', true);
    echo '<input id="mFrom" type="text" inputmode="email" maxlength="150" autocomplete="off" placeholder="facturacion@empresa.com.ar"></div>';
    echo '<div class="w4">';
    litoral_cli_lbl('mNombre', 'Nombre que ve el cliente', false);
    echo '<input id="mNombre" type="text" maxlength="120" autocomplete="off" placeholder="' . coscal_h($emp['fantasia'] !== '' ? $emp['fantasia'] : $emp['razon']) . '"></div>';
    echo '<div class="w4 chk-end"><label class="check"><input type="checkbox" id="mCopia"> Mandar copia de cada envío a esta casilla</label></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Servidor de salida (SMTP)');
    echo '<div class="w3"><label for="mProv">Proveedor</label><select id="mProv">'
        . '<option value="">Otro / manual</option><option value="hostinger">Hostinger</option><option value="gmail">Gmail / Google Workspace</option>'
        . '<option value="outlook">Outlook / Microsoft 365</option></select></div>';
    echo '<div class="w3">';
    litoral_cli_lbl('mHost', 'Servidor', true);
    echo '<input id="mHost" type="text" maxlength="120" autocomplete="off" placeholder="smtp.hostinger.com"></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('mPuerto', 'Puerto', true);
    echo '<select id="mPuerto">';
    foreach (LITORAL_MAIL_PUERTOS as $p => $l) {
        echo '<option value="' . $p . '">' . coscal_h($l) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="w4">';
    litoral_cli_lbl('mUsuario', 'Usuario', false);
    echo '<input id="mUsuario" type="text" maxlength="150" autocomplete="off" placeholder="Igual al correo emisor"></div>';
    echo '<div class="w4">';
    litoral_cli_lbl('mClave', 'Clave de la casilla', true);
    echo '<input id="mClave" type="password" maxlength="200" autocomplete="new-password" placeholder="Solo al cargarla o cambiarla"></div>';
    echo '<p class="abm-hint w8" id="mProvHint"></p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Probar');
    echo '<div class="w4"><label for="mPruebaTo">Enviar una prueba a</label><input id="mPruebaTo" type="text" inputmode="email" maxlength="150" autocomplete="off"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnMailProbar">Enviar correo de prueba</button></div>';
    if ($portal) {
        echo '<div class="w5 chk-end"><button type="button" class="btn ghost" id="btnMailPortal">Usar la cuenta del portal Litoral</button></div>';
    }
    echo '<p class="abm-hint w12" id="mEstado"></p>';
    litoral_cli_sec_close();

    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar">Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_MAIL = ' . json_encode($mail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var toast = document.getElementById('toast');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast';
    toast.className = 'toast';
    document.body.appendChild(toast);
  }
  var timer;
  function say(t) {
    toast.textContent = t;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 3200);
  }
  function $(id) { return document.getElementById(id); }
  function val(id) { return String($(id).value || '').trim(); }
  var PROV = {
    hostinger: { host: 'smtp.hostinger.com', puerto: '465', hint: 'Usuario y clave de la casilla creada en el panel de Hostinger.' },
    gmail: { host: 'smtp.gmail.com', puerto: '587', hint: 'Gmail pide una "contraseña de aplicación" (Cuenta de Google › Seguridad › Verificación en 2 pasos › Contraseñas de aplicaciones). La clave normal no funciona.' },
    outlook: { host: 'smtp.office365.com', puerto: '587', hint: 'Microsoft 365 tiene que tener habilitado "SMTP autenticado" para esa casilla.' }
  };
  var orig = window.LIT_MAIL || { configurado: false };
  var editando = false;
  var campos = ['mFrom', 'mNombre', 'mCopia', 'mProv', 'mHost', 'mPuerto', 'mUsuario', 'mClave'];

  function provDe(host) {
    for (var k in PROV) if (PROV[k].host === host) return k;
    return '';
  }
  function cargar() {
    $('mFrom').value = orig.from || '';
    $('mNombre').value = orig.nombre || '';
    $('mCopia').checked = !!orig.copia;
    $('mHost').value = orig.host || '';
    $('mPuerto').value = String(orig.puerto || 465);
    $('mUsuario').value = orig.usuario && orig.usuario !== orig.from ? orig.usuario : '';
    $('mClave').value = '';
    $('mProv').value = provDe(orig.host || '');
    $('mProvHint').textContent = $('mProv').value ? PROV[$('mProv').value].hint : '';
    if (!val('mPruebaTo')) $('mPruebaTo').value = orig.from || '';
  }
  function pintar() {
    campos.forEach(function (id) { $(id).disabled = !editando; });
    $('mClave').placeholder = orig.tieneClave ? 'Cargada · escribí solo para cambiarla' : 'Clave de la casilla';
    $('btnGrabar').disabled = !editando;
    $('btnModificar').disabled = editando;
    $('btnCancelar').disabled = !editando;
    $('btnMailProbar').disabled = editando || !orig.configurado;
    $('mPruebaTo').disabled = editando || !orig.configurado;
    if ($('btnMailPortal')) $('btnMailPortal').hidden = editando || orig.configurado;
    $('lblModoMail').textContent = editando ? 'Modo: Edición' : 'Modo: Consulta';
  }
  function estado() {
    $('mEstado').textContent = orig.configurado
      ? 'Configurado · las facturas salen desde ' + orig.from + (orig.mod ? ' · última modificación ' + orig.mod : '') + '.'
      : 'Sin configurar: todavía no se pueden mandar facturas por correo. Tocá Modificar para cargar la casilla.';
  }
  $('mProv').addEventListener('change', function () {
    var p = PROV[this.value];
    $('mProvHint').textContent = p ? p.hint : '';
    if (p) { $('mHost').value = p.host; $('mPuerto').value = p.puerto; }
  });
  $('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    editando = true;
    pintar();
    $('mEstado').textContent = '';
    $('mFrom').focus();
  });
  $('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    editando = false;
    cargar();
    pintar();
    estado();
  });
  function post(ajax, body, btn, txt, ok) {
    var label = btn.textContent;
    btn.disabled = true;
    btn.textContent = txt;
    fetch('dashboardLitoral.php?item=correo-envio&ajax=' + ajax, {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudo.'); $('mEstado').textContent = d.error || ''; return; }
      ok(d);
      say(d.msg || 'Listo.');
    }).catch(function () { say('Error de conexión.'); })
      .then(function () { btn.textContent = label; pintar(); });
  }
  $('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val('mFrom'))) { say('Escribí el correo emisor.'); $('mFrom').focus(); return; }
    if (!val('mHost')) { say('Falta el servidor SMTP.'); $('mHost').focus(); return; }
    if (!orig.tieneClave && !$('mClave').value) { say('Falta la clave de la casilla.'); $('mClave').focus(); return; }
    post('grabar', { values: {
      from: val('mFrom'), nombre: val('mNombre'), copia: $('mCopia').checked ? 1 : 0, host: val('mHost'),
      puerto: $('mPuerto').value, usuario: val('mUsuario'), clave: $('mClave').value
    } }, this, 'Grabando…', function (d) {
      orig = d.mail;
      editando = false;
      $('mPruebaTo').value = orig.from;
      cargar();
      estado();
    });
  });
  $('btnMailProbar').addEventListener('click', function () {
    if (this.disabled) return;
    $('mEstado').textContent = 'Conectando con ' + orig.host + '…';
    post('probar', { to: val('mPruebaTo') }, this, 'Enviando…', function (d) { $('mEstado').textContent = d.msg; });
  });
  if ($('btnMailPortal')) {
    $('btnMailPortal').addEventListener('click', function () {
      if (this.disabled) return;
      post('portal', {}, this, 'Copiando…', function (d) { orig = d.mail; cargar(); estado(); });
    });
  }
  cargar();
  pintar();
  estado();
})();
</script>
JS;
}
