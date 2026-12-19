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
    $nombreEmpresa = $emp['fantasia'] !== '' ? $emp['fantasia'] : $emp['razon'];

    echo '<style>
    .mail-guia h2 { margin: 0 0 8px; font-size: 1.35rem; }
    .mail-kicker { margin: 0 0 4px; font-size: .78rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--teal); }
    .mail-ayuda { margin: 0 0 14px; max-width: 40rem; color: var(--muted); line-height: 1.45; }
    .mail-ops { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; max-width: 42rem; }
    .mail-op { text-align: left; border: 1px solid var(--line); background: var(--card); color: inherit; border-radius: 12px; padding: 12px 14px; cursor: pointer; font: inherit; }
    .mail-op b { display: block; }
    .mail-op span { display: block; margin-top: 3px; color: var(--muted); font-size: .88rem; }
    .mail-op.is-on { border-color: var(--teal); box-shadow: 0 0 0 1px var(--teal); }
    .mail-guia ol { margin: 0 0 14px; padding-left: 1.25rem; max-width: 40rem; line-height: 1.45; }
    .mail-guia li { margin: 0 0 8px; }
    .mail-serv { margin: 0 0 14px; max-width: 40rem; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; background: var(--paper); }
    .mail-resumen { max-width: 40rem; margin: 0 0 14px; }
    .mail-resumen div { display: flex; gap: 12px; padding: 7px 0; border-bottom: 1px solid var(--line); }
    .mail-resumen dt { width: 8.5rem; flex: none; color: var(--muted); }
    .mail-resumen dd { margin: 0; }
    .mail-campo { max-width: 28rem; margin-bottom: 12px; }
    .mail-campo label { display: block; margin-bottom: 4px; color: var(--teal); font-size: .75rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
    .mail-campo input, .mail-campo select { width: 100%; }
    @media (max-width: 720px) { .mail-ops { grid-template-columns: 1fr; } }
    </style>';

    echo '<section class="abm-ficha" id="fichaMail">';
    echo '<div id="mailConsulta">';
    echo '<p class="abm-hint" id="mEstado"></p>';
    echo '<div class="mail-resumen" id="mailResConsulta" hidden></div>';
    echo '<div class="cli-grid">';
    echo '<div class="w4"><label for="mPruebaTo">Enviar una prueba a</label><input id="mPruebaTo" type="text" inputmode="email" maxlength="150" autocomplete="off"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnMailProbar">Enviar correo de prueba</button></div>';
    if ($portal) {
        echo '<div class="w5 chk-end"><button type="button" class="btn ghost" id="btnMailPortal">Usar la cuenta del portal Litoral</button></div>';
    }
    echo '</div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnEmpezar">Configurar paso a paso</button>';
    echo '</div></div>';

    echo '<div id="mailGuia" class="mail-guia" hidden>';
    echo '<p class="mail-kicker" id="mailKicker">Paso 1</p>';
    echo '<div id="stCorreo">';
    echo '<h2>¿Desde qué correo salen las facturas?</h2>';
    echo '<p class="mail-ayuda">Es la casilla del negocio. El cliente ve ese correo como remitente.</p>';
    echo '<div class="mail-campo"><label for="mFrom">Correo emisor</label><input id="mFrom" type="text" inputmode="email" maxlength="150" autocomplete="off" placeholder="facturacion@empresa.com.ar"></div>';
    echo '<div class="mail-campo"><label for="mNombre">Nombre que ve el cliente</label><input id="mNombre" type="text" maxlength="120" autocomplete="off" placeholder="' . coscal_h($nombreEmpresa) . '"></div>';
    echo '</div>';
    echo '<div id="stLugar" hidden>';
    echo '<h2>¿Dónde está creada esa casilla?</h2>';
    echo '<p class="mail-ayuda">Según el lugar, cambia el servidor (la dirección por donde salen los correos) y el tipo de clave.</p>';
    echo '<div class="mail-ops">';
    echo '<button type="button" class="mail-op" data-prov="gmail"><b>Gmail o Google Workspace</b><span>gmail.com o el correo de la empresa en Google</span></button>';
    echo '<button type="button" class="mail-op" data-prov="hostinger"><b>Hostinger</b><span>Casilla creada en el panel de Hostinger</span></button>';
    echo '<button type="button" class="mail-op" data-prov="outlook"><b>Microsoft 365</b><span>Correo de la empresa en Outlook</span></button>';
    echo '<button type="button" class="mail-op" data-prov="otro"><b>Otro</b><span>Si te pasaron servidor, puerto y clave</span></button>';
    echo '</div></div>';
    echo '<div id="stActivar" hidden>';
    echo '<h2 id="mailTitActivar">Cómo activar el envío</h2>';
    echo '<ol id="mailPasos"></ol>';
    echo '<p class="mail-serv" id="mailServicio"></p>';
    echo '<div id="mailOtro" hidden>';
    echo '<div class="mail-campo"><label for="mHost">Servidor</label><input id="mHost" type="text" maxlength="120" autocomplete="off" placeholder="smtp.tuproveedor.com"></div>';
    echo '<div class="mail-campo"><label for="mPuerto">Puerto</label><select id="mPuerto">';
    foreach (LITORAL_MAIL_PUERTOS as $p => $l) {
        echo '<option value="' . $p . '">' . coscal_h($l) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="mail-campo"><label for="mUsuario">Usuario</label><input id="mUsuario" type="text" maxlength="150" autocomplete="off" placeholder="Vacío = el mismo correo emisor"></div>';
    echo '</div>';
    echo '<div class="mail-campo"><label for="mClave" id="lblClave">Clave</label><input id="mClave" type="password" maxlength="200" autocomplete="new-password"></div>';
    echo '<p class="mail-ayuda" id="mailClaveAyuda"></p>';
    echo '<button type="button" class="btn ghost" id="btnOtroProv">Esta casilla está en otro lado</button>';
    echo '</div>';
    echo '<div id="stConfirmar" hidden>';
    echo '<h2>Revisá y grabá</h2>';
    echo '<div class="mail-resumen" id="mailResumen"></div>';
    echo '<label class="check"><input type="checkbox" id="mCopia"> Mandar copia de cada envío a esta casilla</label>';
    echo '<p class="abm-hint" id="mEstadoGuia"></p>';
    echo '</div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn ghost" id="btnAtras">Atrás</button>';
    echo '<button type="button" class="btn" id="btnSig">Siguiente</button>';
    echo '<button type="button" class="btn" id="btnGrabar" hidden>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar">Cancelar</button>';
    echo '</div></div></section></div>';
    echo '<script>window.LIT_MAIL = ' . json_encode($mail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo '<script>window.LIT_MAIL_NOMBRE = ' . json_encode($nombreEmpresa, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 3800);
  }
  function $(id) { return document.getElementById(id); }
  function val(id) { return String($(id).value || '').trim(); }
  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function mailOk(s) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s); }
  var PROV = {
    gmail: {
      nombre: 'Gmail / Google Workspace', host: 'smtp.gmail.com', puerto: '587',
      clave: 'Contraseña de aplicación',
      ayuda: 'Son 16 letras que genera Google. La clave con la que entrás a Gmail no funciona acá.',
      pasos: [
        'En la cuenta de Google de <b>{correo}</b>, tocá <b>Seguridad e inicio de sesión</b> y entrá a <a href="https://myaccount.google.com/signinoptions/two-step-verification" target="_blank" rel="noopener">Verificación en 2 pasos</a>.',
        'Si ya está activa, no la cambies: vas a ver el teléfono, las notificaciones o una llave de acceso. Si está apagada, activala. Google pide el celular.',
        'Bajá hasta el final de esa misma pantalla. Ahí dice <b>Contraseñas de aplicación</b>. Tocá esa fila. No está en Contraseña de Google ni en Aplicaciones vinculadas.',
        'Creá una con el nombre Litoral. Google muestra 16 letras una sola vez: copialas. Si ya hay una y no la anotaste, creá otra: la anterior no se puede volver a ver.',
        'Pegala abajo. Esa es la clave que pide esta pantalla.'
      ]
    },
    hostinger: {
      nombre: 'Hostinger', host: 'smtp.hostinger.com', puerto: '465',
      clave: 'Clave de la casilla',
      ayuda: 'Es la misma clave con la que entrás a ese correo.',
      pasos: [
        'Entrá al <a href="https://hpanel.hostinger.com/" target="_blank" rel="noopener">panel de Hostinger</a>, sección Correos.',
        'La casilla <b>{correo}</b> tiene que existir. Si no está, creala ahí y anotá la clave.',
        'El servidor es la dirección por donde salen los correos. El sistema ya carga el de Hostinger; no lo cambies.',
        'Pegá abajo la clave de esa casilla.'
      ]
    },
    outlookp: {
      nombre: 'Outlook / Hotmail', host: 'smtp-mail.outlook.com', puerto: '587',
      clave: 'Contraseña de aplicación',
      ayuda: 'Microsoft no acepta la clave con la que entrás a Outlook. Hace falta una contraseña de aplicación.',
      pasos: [
        'Entrá a <a href="https://account.live.com/proofs/manage/additional" target="_blank" rel="noopener">Seguridad de la cuenta Microsoft</a> con <b>{correo}</b>.',
        'Activá la verificación en dos pasos si está apagada.',
        'En la misma seguridad, creá una <a href="https://account.live.com/proofs/AppPassword" target="_blank" rel="noopener">contraseña de aplicación</a> para Correo y copiala.',
        'Pegala en el campo de abajo.'
      ]
    },
    outlook: {
      nombre: 'Microsoft 365', host: 'smtp.office365.com', puerto: '587',
      clave: 'Clave de la casilla',
      ayuda: 'Si esa cuenta tiene verificación en dos pasos, la clave es una contraseña de aplicación, igual que en Gmail.',
      pasos: [
        'El servidor de Microsoft 365 ya queda cargado. Servidor es la dirección por donde salen los correos.',
        'Quien administra Microsoft 365 tiene que dejar habilitado el envío SMTP autenticado de <b>{correo}</b>. Si al probar el correo dice que no autentica, es eso.',
        'Pegá abajo la clave de esa casilla. Si tiene verificación en dos pasos, primero creá una contraseña de aplicación en la cuenta de Microsoft y pegá esa.'
      ]
    },
    otro: {
      nombre: 'Otro proveedor', host: '', puerto: '465',
      clave: 'Clave de la casilla',
      ayuda: 'Es la clave de ese correo. Si el proveedor te pide una contraseña de aplicación, usá esa.',
      pasos: [
        'El servidor es la dirección que te da quien te vende el correo para poder enviar. Casi siempre empieza con smtp.',
        'El puerto es 465 si te dijeron SSL, o 587 si te dijeron STARTTLS.',
        'El usuario, si no te dijeron otro, es el mismo correo. En ese caso dejalo vacío.',
        'Pegá abajo la clave de la casilla.'
      ]
    }
  };
  var orig = window.LIT_MAIL || { configurado: false };
  var pasos = ['correo'];
  var idx = 0;
  var prov = '';
  var paneles = { correo: 'stCorreo', lugar: 'stLugar', activar: 'stActivar', confirmar: 'stConfirmar' };

  function tipoDe(email) {
    var d = (email.split('@')[1] || '').toLowerCase();
    if (d === 'gmail.com' || d === 'googlemail.com') return 'gmail';
    if (['outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'outlook.es', 'hotmail.es', 'hotmail.com.ar'].indexOf(d) >= 0) return 'outlookp';
    return '';
  }
  function provDe(host) {
    host = String(host || '').toLowerCase();
    if (host === 'smtp.gmail.com') return 'gmail';
    if (host === 'smtp.hostinger.com') return 'hostinger';
    if (host === 'smtp-mail.outlook.com') return 'outlookp';
    if (host === 'smtp.office365.com') return 'outlook';
    return host ? 'otro' : '';
  }
  function puertoTxt(p) {
    return String(p) === '587' ? '587 · STARTTLS' : '465 · SSL';
  }
  function aplicarProv() {
    var p = PROV[prov];
    if (!p || prov === 'otro') return;
    $('mHost').value = p.host;
    $('mPuerto').value = p.puerto;
    $('mUsuario').value = '';
  }
  function armarPasos() {
    var auto = tipoDe(val('mFrom'));
    if (auto) prov = auto;
    pasos = ['correo'];
    if (!auto) pasos.push('lugar');
    pasos.push('activar', 'confirmar');
  }
  function fila(k, v) {
    return '<div><dt>' + esc(k) + '</dt><dd>' + esc(v) + '</dd></div>';
  }
  function pintarConsulta() {
    $('mailGuia').hidden = true;
    $('mailConsulta').hidden = false;
    $('btnEmpezar').textContent = orig.configurado ? 'Modificar paso a paso' : 'Configurar paso a paso';
    $('btnMailProbar').disabled = !orig.configurado;
    $('mPruebaTo').disabled = !orig.configurado;
    if ($('btnMailPortal')) $('btnMailPortal').hidden = !!orig.configurado;
    if (!orig.configurado) {
      $('mEstado').textContent = 'Todavía no se pueden mandar facturas por correo. El asistente te va pidiendo cada dato y te dice cómo activar la casilla.';
      $('mailResConsulta').hidden = true;
      return;
    }
    $('mEstado').textContent = 'Configurado' + (orig.mod ? ' · última modificación ' + orig.mod : '') + '. Mandá una prueba para confirmar que llega.';
    var p = PROV[provDe(orig.host)] || PROV.otro;
    $('mailResConsulta').hidden = false;
    $('mailResConsulta').innerHTML = fila('Correo', orig.from) + fila('Nombre', orig.nombre || window.LIT_MAIL_NOMBRE || '')
      + fila('Dónde', p.nombre) + fila('Servidor', orig.host + ' · ' + puertoTxt(orig.puerto));
    if (!val('mPruebaTo')) $('mPruebaTo').value = orig.from || '';
  }
  function mostrar() {
    var id = pasos[idx];
    Object.keys(paneles).forEach(function (k) { $(paneles[k]).hidden = k !== id; });
    $('mailKicker').textContent = 'Paso ' + (idx + 1) + (pasos.length > 1 ? ' de ' + pasos.length : '');
    $('btnAtras').hidden = idx === 0;
    $('btnSig').hidden = id === 'confirmar';
    $('btnGrabar').hidden = id !== 'confirmar';
    $('mEstadoGuia').textContent = '';
    if (id === 'activar') pintarGuia();
    if (id === 'confirmar') pintarResumen();
    var foco = id === 'correo' ? 'mFrom' : (id === 'activar' ? (prov === 'otro' ? 'mHost' : 'mClave') : '');
    if (foco) setTimeout(function () { $(foco).focus(); }, 30);
  }
  function pintarGuia() {
    var p = PROV[prov] || PROV.otro;
    var correo = esc(val('mFrom'));
    $('mailTitActivar').textContent = 'Cómo activar ' + p.nombre;
    $('mailPasos').innerHTML = p.pasos.map(function (t) { return '<li>' + t.replace(/\{correo\}/g, correo) + '</li>'; }).join('');
    $('lblClave').textContent = p.clave;
    $('mailClaveAyuda').textContent = p.ayuda + (orig.tieneClave ? ' Ya hay una clave guardada: escribí solo si la vas a cambiar.' : '');
    $('mClave').placeholder = orig.tieneClave ? 'Cargada · escribí solo para cambiarla' : p.clave;
    $('mailOtro').hidden = prov !== 'otro';
    $('btnOtroProv').hidden = prov === 'otro' || !!tipoDe(val('mFrom'));
    if (prov === 'otro') {
      $('mailServicio').textContent = 'Completá el servidor, el puerto y la clave que te pasó el proveedor.';
      if (!$('mHost').value) $('mPuerto').value = '465';
    } else {
      aplicarProv();
      $('mailServicio').textContent = 'Servidor: ' + p.host + ' · Puerto: ' + puertoTxt(p.puerto) + '. Es la dirección por donde salen los correos. El sistema la completa; no hace falta cambiarla.';
    }
    document.querySelectorAll('.mail-op').forEach(function (b) { b.classList.toggle('is-on', b.getAttribute('data-prov') === prov); });
  }
  function pintarResumen() {
    var p = PROV[prov] || PROV.otro;
    var host = prov === 'otro' ? val('mHost') : p.host;
    var puerto = prov === 'otro' ? $('mPuerto').value : p.puerto;
    $('mailResumen').innerHTML = fila('Correo', val('mFrom')) + fila('Nombre', val('mNombre') || window.LIT_MAIL_NOMBRE || val('mFrom'))
      + fila('Dónde', p.nombre) + fila('Servidor', host + ' · ' + puertoTxt(puerto));
  }
  function empezar() {
    $('mFrom').value = orig.from || '';
    $('mNombre').value = orig.nombre || '';
    $('mCopia').checked = !!orig.copia;
    $('mHost').value = orig.host || '';
    $('mPuerto').value = String(orig.puerto || 465);
    $('mUsuario').value = orig.usuario && orig.usuario !== orig.from ? orig.usuario : '';
    $('mClave').value = '';
    prov = provDe(orig.host);
    idx = 0;
    pasos = ['correo'];
    $('mailConsulta').hidden = true;
    $('mailGuia').hidden = false;
    mostrar();
  }
  function validar() {
    var id = pasos[idx];
    if (id === 'correo') {
      if (!mailOk(val('mFrom'))) { say('Escribí el correo emisor.'); $('mFrom').focus(); return false; }
      armarPasos();
      if (!tipoDe(val('mFrom')) && !prov) { /* el paso lugar lo pide */ }
    }
    if (id === 'lugar' && !prov) { say('Elegí dónde está creada la casilla.'); return false; }
    if (id === 'activar') {
      if (prov === 'otro') {
        if (!val('mHost')) { say('Falta el servidor.'); $('mHost').focus(); return false; }
      }
      if (!orig.tieneClave && !$('mClave').value) { say('Falta la clave.'); $('mClave').focus(); return false; }
    }
    return true;
  }
  $('btnEmpezar').addEventListener('click', empezar);
  $('btnSig').addEventListener('click', function () {
    if (!validar()) return;
    if (idx < pasos.length - 1) { idx++; mostrar(); }
  });
  $('btnAtras').addEventListener('click', function () {
    if (idx > 0) { idx--; mostrar(); }
  });
  $('btnCancelar').addEventListener('click', pintarConsulta);
  $('btnOtroProv').addEventListener('click', function () {
    prov = '';
    if (pasos.indexOf('lugar') < 0) pasos.splice(1, 0, 'lugar');
    idx = pasos.indexOf('lugar');
    mostrar();
  });
  document.querySelectorAll('.mail-op').forEach(function (b) {
    b.addEventListener('click', function () {
      prov = b.getAttribute('data-prov');
      document.querySelectorAll('.mail-op').forEach(function (x) { x.classList.toggle('is-on', x === b); });
    });
  });
  $('mFrom').addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); $('btnSig').click(); }
  });
  function post(ajax, body, btn, txt, ok) {
    var label = btn.textContent;
    btn.disabled = true;
    btn.textContent = txt;
    fetch('dashboardLitoral.php?item=correo-envio&ajax=' + ajax, {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudo.'); $('mEstadoGuia').textContent = d.error || ''; $('mEstado').textContent = d.error || ''; return; }
      ok(d);
      say(d.msg || 'Listo.');
    }).catch(function () { say('Error de conexión.'); })
      .then(function () { btn.disabled = false; btn.textContent = label; });
  }
  $('btnGrabar').addEventListener('click', function () {
    if (!validar()) return;
    var p = PROV[prov] || PROV.otro;
    post('grabar', { values: {
      from: val('mFrom'), nombre: val('mNombre'), copia: $('mCopia').checked ? 1 : 0,
      host: prov === 'otro' ? val('mHost') : p.host,
      puerto: prov === 'otro' ? $('mPuerto').value : p.puerto,
      usuario: prov === 'otro' ? val('mUsuario') : '',
      clave: $('mClave').value
    } }, this, 'Grabando…', function (d) {
      orig = d.mail;
      $('mPruebaTo').value = orig.from;
      pintarConsulta();
    });
  });
  $('btnMailProbar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!mailOk(val('mPruebaTo'))) { say('Escribí un correo para la prueba.'); $('mPruebaTo').focus(); return; }
    $('mEstado').textContent = 'Conectando con ' + orig.host + '…';
    post('probar', { to: val('mPruebaTo') }, this, 'Enviando…', function (d) { $('mEstado').textContent = d.msg; });
  });
  if ($('btnMailPortal')) {
    $('btnMailPortal').addEventListener('click', function () {
      post('portal', {}, this, 'Copiando…', function (d) { orig = d.mail; pintarConsulta(); });
    });
  }
  if (!orig.configurado) empezar();
  else pintarConsulta();
})();
</script>
JS;
}
