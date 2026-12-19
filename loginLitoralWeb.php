<?php
require_once __DIR__ . '/coscal_auth.php';
require_once __DIR__ . '/coscal_layout.php';
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_permisos.php';
require_once __DIR__ . '/litoral_web.php';
require_once __DIR__ . '/litoral_celular.php';
litoral_celular_frenar();

if (isset($_GET['logout'])) {
    coscal_logout();
    header('Location: loginLitoralWeb.php');
    exit;
}

if (coscal_logged_in() && (string)($_SESSION['cooplus_entry'] ?? '') === 'litoral' && !empty($_SESSION['litoral_web'])) {
    header('Location: dashboardLitoral.php');
    exit;
}

// AJAX: CUIT → razón social + roles
if (isset($_GET['ajax']) && $_GET['ajax'] === 'cuit') {
    header('Content-Type: application/json; charset=utf-8');
    $cuit = $_GET['cuit'] ?? ($_POST['cuit'] ?? '');
    echo json_encode(litoral_web_lookup_cuit($cuit), JSON_UNESCAPED_UNICODE);
    exit;
}

$error = '';
$cuitPosted = litoral_web_norm_cuit($_POST['cuit'] ?? '');
$rolPosted = trim((string)($_POST['rol'] ?? ''));

if (!litoral_central_db()) {
    $error = 'El servidor web no está configurado (falta litoral_web_config.php o no responde la base central).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    unset($_SESSION['litoral_web']);
    if (function_exists('litoral_db_reset')) {
        litoral_db_reset();
    }
    if (litoral_web_login_cuit($cuitPosted, $rolPosted, $_POST['clave'] ?? '')) {
        cooplus_start_session('coop', 'litoral', 'litoral');
        header('Location: dashboardLitoral.php');
        exit;
    }
    sleep(1);
    $error = 'CUIT, rol o clave incorrectos.';
}

$coop = cooplus_coop('litoral');
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Litoral Web · Ingreso</title>
  <link rel="icon" type="image/png" href="litoral-favicon.png?v=1">
  <link rel="apple-touch-icon" href="litoral-favicon-180.png?v=1">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="coscal.css?v=login10">
  <style>
    .night-seal { position: relative; }
    .night-web { position: absolute; right: -6px; bottom: -6px; width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center;
      background: #0ea5e9; color: #fff; box-shadow: 0 0 0 3px rgba(255,255,255,.85), 0 6px 16px rgba(14,165,233,.45); }
    .night-web svg { width: 20px; height: 20px; }
    .night-sub-web { display: inline-flex; align-items: center; gap: 6px; }
    .night-sub-web b { font-size: .72rem; letter-spacing: .08em; padding: 2px 8px; border-radius: 999px; background: #0ea5e9; color: #fff; }

    .lw-empresa {
      margin: .15rem 0 .85rem;
      padding: .85rem 1rem;
      border-radius: 14px;
      background: linear-gradient(145deg, rgba(14,165,233,.18), rgba(15,23,42,.55));
      border: 1px solid rgba(14,165,233,.35);
      box-shadow: inset 0 1px 0 rgba(255,255,255,.06);
      text-align: left;
    }
    .lw-empresa-k { display: block; font-size: .68rem; letter-spacing: .12em; text-transform: uppercase; color: #7dd3fc; margin-bottom: .2rem; }
    .lw-empresa-razon { margin: 0; font-size: 1.05rem; font-weight: 700; color: #f8fafc; line-height: 1.25; }
    .lw-empresa-cuit { margin: .45rem 0 0; font-size: .88rem; color: #cbd5e1; font-variant-numeric: tabular-nums; }
    .lw-empresa-cuit span { color: #94a3b8; margin-right: .35rem; }

    .lw-roles {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: .55rem;
      margin: .25rem 0 .75rem;
    }
    .lw-rol {
      appearance: none;
      border: 1px solid rgba(148,163,184,.3);
      background: rgba(15,23,42,.5);
      color: #e2e8f0;
      border-radius: 12px;
      padding: .7rem .5rem;
      font: inherit;
      font-weight: 600;
      font-size: .9rem;
      cursor: pointer;
      transition: border-color .15s, background .15s, box-shadow .15s, color .15s;
    }
    .lw-rol:hover { border-color: rgba(14,165,233,.55); color: #fff; }
    .lw-rol.is-on {
      border-color: #0ea5e9;
      background: rgba(14,165,233,.22);
      color: #fff;
      box-shadow: 0 0 0 1px #0ea5e9, 0 8px 18px rgba(14,165,233,.2);
    }

    .lw-actions { display: flex; flex-direction: column; gap: .55rem; margin-top: .15rem; }
    .lw-volver {
      appearance: none;
      width: 100%;
      border: 1px solid rgba(148,163,184,.28);
      background: transparent;
      color: #cbd5e1;
      border-radius: 12px;
      padding: .65rem .75rem;
      font: inherit;
      font-weight: 600;
      cursor: pointer;
    }
    .lw-volver:hover { border-color: rgba(248,250,252,.45); color: #fff; }

    .lw-step2[hidden], #lwStepCuit[hidden], .night-btn[hidden], .lw-volver[hidden] { display: none !important; }
  </style>
</head>
<body class="login-night login-litoral">
  <?= cooplus_login_bg() ?>
  <main class="night-wrap">
    <section class="night-card">
      <div class="night-seal night-seal-litoral"><?= cooplus_coop_logo_img($coop, 'night-coop-logo') ?>
        <span class="night-web" title="Versión web"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18z"/></svg></span>
      </div>
      <h1>Bienvenido</h1>
      <p class="night-sub night-sub-web">Litoral · Barrios <b>WEB</b></p>

      <form class="night-form" method="post" action="loginLitoralWeb.php" id="lwForm" autocomplete="username">
        <?php if ($error !== ''): ?>
          <div class="alert" role="alert"><?= coscal_h($error) ?></div>
        <?php endif; ?>

        <div class="field" id="lwStepCuit">
          <label for="cuit">CUIT</label>
          <input id="cuit" name="cuit" type="text" inputmode="numeric" maxlength="13" required autofocus
                 placeholder="xx-xxxxxxxx-x" value="<?= coscal_h($_POST['cuit'] ?? '') ?>">
        </div>

        <div class="lw-step2" id="lwStep2" hidden>
          <div class="lw-empresa" aria-live="polite">
            <span class="lw-empresa-k">Empresa</span>
            <p class="lw-empresa-razon" id="lwRazon"></p>
            <p class="lw-empresa-cuit"><span>CUIT</span><strong id="lwCuitShow"></strong></p>
          </div>
          <input type="hidden" name="rol" id="rol" value="">
          <div class="field">
            <span class="label-like">Ingreso como</span>
            <div class="lw-roles" id="lwRoles" role="group" aria-label="Rol"></div>
          </div>
          <div class="field">
            <label for="clave">Clave</label>
            <input id="clave" name="clave" type="password" maxlength="40">
          </div>
        </div>

        <div class="lw-actions">
          <button class="night-btn" type="button" id="lwContinuar">Continuar</button>
          <button class="night-btn" type="submit" id="lwEntrar" hidden>Entrar</button>
          <button type="button" class="lw-volver" id="lwBack" hidden>Volver</button>
        </div>
      </form>
    </section>
  </main>
  <?= litoral_login_footer() ?>
  <script>
  (function () {
    var form = document.getElementById('lwForm');
    var stepCuit = document.getElementById('lwStepCuit');
    var cuit = document.getElementById('cuit');
    var step2 = document.getElementById('lwStep2');
    var razon = document.getElementById('lwRazon');
    var cuitShow = document.getElementById('lwCuitShow');
    var roles = document.getElementById('lwRoles');
    var rol = document.getElementById('rol');
    var btnC = document.getElementById('lwContinuar');
    var btnE = document.getElementById('lwEntrar');
    var btnB = document.getElementById('lwBack');
    var clave = document.getElementById('clave');
    var alertBox = form.querySelector('.alert');
    var preRol = <?= json_encode($rolPosted, JSON_UNESCAPED_UNICODE) ?>;

    function showErr(msg) {
      if (!alertBox) {
        alertBox = document.createElement('div');
        alertBox.className = 'alert';
        alertBox.setAttribute('role', 'alert');
        form.insertBefore(alertBox, form.firstChild);
      }
      alertBox.textContent = msg || '';
      alertBox.hidden = !msg;
    }

    function digits(v) { return String(v || '').replace(/\D+/g, ''); }

    function fmtCuit(d) {
      d = digits(d);
      if (d.length !== 11) return d;
      return d.slice(0, 2) + '-' + d.slice(2, 10) + '-' + d.slice(10);
    }

    function setStep(two) {
      step2.hidden = !two;
      stepCuit.hidden = !!two;
      btnC.hidden = !!two;
      btnE.hidden = !two;
      btnB.hidden = !two;
      cuit.required = !two;
      clave.required = !!two;
      if (two) clave.focus(); else { cuit.focus(); }
    }

    function selectRol(btn) {
      Array.prototype.forEach.call(roles.querySelectorAll('.lw-rol'), function (b) {
        b.classList.toggle('is-on', b === btn);
      });
      rol.value = btn.getAttribute('data-usuario') || '';
    }

    function paintRoles(list) {
      roles.innerHTML = '';
      rol.value = '';
      list.forEach(function (r, i) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'lw-rol';
        btn.textContent = r.label;
        btn.setAttribute('data-usuario', r.usuario);
        btn.setAttribute('data-nombre', r.usu_nombre);
        btn.addEventListener('click', function () { selectRol(btn); clave.focus(); });
        roles.appendChild(btn);
        if ((preRol && (preRol === r.usuario || preRol === r.usu_nombre)) || (!preRol && i === 0)) {
          selectRol(btn);
        }
      });
    }

    function lookup(keepErr) {
      var d = digits(cuit.value);
      if (d.length !== 11) { showErr('Ingresá un CUIT de 11 dígitos.'); return; }
      if (!keepErr) showErr('');
      btnC.disabled = true;
      fetch('loginLitoralWeb.php?ajax=cuit&cuit=' + encodeURIComponent(d), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          btnC.disabled = false;
          if (!j || !j.ok) { showErr((j && j.error) || 'No se encontró la empresa.'); setStep(false); return; }
          cuit.value = j.cuit;
          razon.textContent = j.razon || '';
          cuitShow.textContent = fmtCuit(j.cuit);
          paintRoles(j.roles || []);
          setStep(true);
        })
        .catch(function () {
          btnC.disabled = false;
          showErr('No se pudo consultar el CUIT.');
        });
    }

    form.addEventListener('submit', function (ev) {
      if (step2.hidden) {
        ev.preventDefault();
        lookup();
        return;
      }
      if (!rol.value) {
        ev.preventDefault();
        showErr('Elegí Administración o Ventas.');
      }
    });

    btnC.addEventListener('click', lookup);
    btnB.addEventListener('click', function () {
      setStep(false);
      roles.innerHTML = '';
      razon.textContent = '';
      cuitShow.textContent = '';
      rol.value = '';
      clave.value = '';
      showErr('');
    });
    cuit.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') { ev.preventDefault(); lookup(); }
    });

    <?php if ($cuitPosted !== '' && $error !== ''): ?>
    lookup(true);
    <?php endif; ?>
  })();
  </script>
</body>
</html>
