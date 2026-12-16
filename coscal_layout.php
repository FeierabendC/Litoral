<?php
require_once __DIR__ . '/coscal_auth.php';
require_once __DIR__ . '/coscal_menu.php';
require_once __DIR__ . '/litoral_menu.php';

function coscal_money($n)
{
    return number_format((float)$n, 2, ',', '.');
}

function coscal_date_es($v)
{
    if ($v === null || $v === '') {
        return '';
    }
    if ($v instanceof DateTimeInterface) {
        return $v->format('d/m/Y');
    }
    $t = strtotime((string)$v);
    return $t ? date('d/m/Y', $t) : (string)$v;
}

function coscal_ensure_logo()
{
    $dest = __DIR__ . DIRECTORY_SEPARATOR . 'coscal-logo.png';
    $mark = __DIR__ . DIRECTORY_SEPARATOR . 'coscal-logo.ready';
    if (is_file($dest) && filesize($dest) > 20000) {
        return;
    }
    if (is_file($dest) && is_file($mark) && filesize($dest) > 800) {
        return;
    }
    $src = 'C:\\Users\\Administrador\\.cursor\\projects\\c-wamp64-www\\assets\\c__Users_Administrador_AppData_Roaming_Cursor_User_workspaceStorage_empty-window_images_coscal_reels__1_-844b7a93-ac24-48a5-8e92-c7e95f8b4c84.png';
    if (!is_file($src) && is_file($dest)) {
        $src = $dest;
    }
    if (!is_file($src) || !function_exists('imagecreatefromstring')) {
        return;
    }
    $im = @imagecreatefromstring((string)file_get_contents($src));
    if (!$im) {
        return;
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $tmp = imagecreatetruecolor($w, $h);
    imagealphablending($tmp, false);
    imagesavealpha($tmp, true);
    $clear = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
    imagefilledrectangle($tmp, 0, 0, $w, $h, $clear);
    $minX = $w;
    $minY = $h;
    $maxX = -1;
    $maxY = -1;
    for ($x = 0; $x < $w; $x++) {
        for ($y = 0; $y < $h; $y++) {
            $rgba = imagecolorat($im, $x, $y);
            $r = ($rgba >> 16) & 255;
            $g = ($rgba >> 8) & 255;
            $b = $rgba & 255;
            if ($r < 32 && $g < 32 && $b < 32) {
                continue;
            }
            imagesetpixel($tmp, $x, $y, imagecolorallocatealpha($tmp, $r, $g, $b, 0));
            if ($x < $minX) {
                $minX = $x;
            }
            if ($y < $minY) {
                $minY = $y;
            }
            if ($x > $maxX) {
                $maxX = $x;
            }
            if ($y > $maxY) {
                $maxY = $y;
            }
        }
    }
    if ($maxX < 0) {
        imagedestroy($im);
        imagedestroy($tmp);
        return;
    }
    $pad = 12;
    $minX = max(0, $minX - $pad);
    $minY = max(0, $minY - $pad);
    $maxX = min($w - 1, $maxX + $pad);
    $maxY = min($h - 1, $maxY + $pad);
    $cw = $maxX - $minX + 1;
    $ch = $maxY - $minY + 1;
    $out = imagecreatetruecolor($cw, $ch);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagefilledrectangle($out, 0, 0, $cw, $ch, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopy($out, $tmp, 0, 0, $minX, $minY, $cw, $ch);
    imagepng($out, $dest);
    @file_put_contents($mark, $cw . 'x' . $ch);
    imagedestroy($im);
    imagedestroy($tmp);
    imagedestroy($out);
}

function coscal_logo_img($class = 'brand-logo')
{
    coscal_ensure_logo();
    $cls = coscal_h($class);
    return '<img src="coscal-logo.png?v=4" alt="COSCAL" class="' . $cls . '">';
}

function coscal_html_start($title)
{
    coscal_ensure_logo();
    $t = coscal_h($title);
    $bodyClass = '';
    $favicon = '';
    if (coscal_logged_in()) {
        $coop = cooplus_current_coop();
        $theme = preg_replace('/[^a-z0-9\-]/', '', (string)($coop['theme'] ?? ''));
        if ($theme !== '') {
            $bodyClass = ' class="theme-' . $theme . '"';
        }
        $fav = preg_replace('/[^a-z0-9\-]/', '', (string)($coop['favicon'] ?? ''));
        if ($fav !== '') {
            $favicon = "\n  <link rel=\"icon\" type=\"image/png\" href=\"{$fav}.png?v=1\">"
                . "\n  <link rel=\"apple-touch-icon\" href=\"{$fav}-180.png?v=1\">";
        }
    }
    echo <<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$t}</title>{$favicon}
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,500;9..144,600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="coscal.css?v=ui164">
  <link rel="stylesheet" href="litoral_oscuro.css?v=ui164">
  <script>try { if (localStorage.getItem('lit_tema') === 'oscuro') document.documentElement.classList.add('dark'); } catch (e) {}</script>
  <script>
  (function () {
    // Cualquier respuesta que no sea JSON (aviso de PHP, sesión vencida, timeout) llega a la pantalla como error legible.
    Response.prototype.json = function () {
      var r = this;
      return r.text().then(function (t) {
        try { return JSON.parse(t); } catch (e) {
          var ses = r.redirected || /name=["']?(pass|clave|usuario)/i.test(t);
          return { ok: false, error: ses ? 'La sesión venció: no se grabó nada. Volvé a ingresar (F5) y repetí.'
            : 'El servidor respondió algo inesperado. Si estabas grabando, revisá si quedó hecho antes de repetir.' };
        }
      });
    };
    window.litCuitOk = function (c) {
      c = String(c || '').replace(/\D/g, '');
      if (c.length !== 11) return false;
      var s = 0;
      [5, 4, 3, 2, 7, 6, 5, 4, 3, 2].forEach(function (p, i) { s += Number(c[i]) * p; });
      var dv = 11 - s % 11;
      dv = dv === 11 ? 0 : dv === 10 ? 9 : dv;
      return dv === Number(c[10]);
    };
    window.litErr = function (id, msg) {
      var b = document.getElementById(id);
      if (!b) { window.alert(msg); return; }
      b.innerHTML = '<strong>No se grabó</strong><ul><li></li></ul>';
      b.querySelector('li').textContent = msg;
      b.hidden = false;
      b.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    };
    window.addEventListener('unhandledrejection', function (ev) {
      var m = String((ev.reason && ev.reason.message) || '');
      if (!/fetch|network|conex/i.test(m)) return;
      var d = document.getElementById('litNetErr');
      if (!d) {
        d = document.createElement('div'); d.id = 'litNetErr'; d.setAttribute('role', 'alert');
        d.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:9999;background:#b42318;color:#fff;padding:10px 18px;border-radius:8px;font:500 14px Inter,sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.25)';
        document.body.appendChild(d);
      }
      d.textContent = 'No hay conexión con el servidor. Si estabas grabando, revisá si quedó hecho antes de repetir.';
      d.hidden = false; clearTimeout(d._t); d._t = setTimeout(function () { d.hidden = true; }, 8000);
    });
  })();
  </script>
</head>
<body{$bodyClass}>
HTML;
}

function coscal_active_section($hint = '')
{
    $get = preg_replace('/[^a-z]/', '', (string)($_GET['menu'] ?? ''));
    if ($get !== '') {
        return $get;
    }
    if (preg_match('/[?&]menu=([a-z]+)/', (string)$hint, $m)) {
        return $m[1];
    }
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $map = [
        'cargaConexionCoscal.php' => 'facturacion',
        'cambiarEstadoCoscal.php' => 'facturacion',
        'pagosCooperativaCoscal.php' => 'pagos',
        'estadoCuentaCoscal.php' => 'informes',
        'informeCajaCoscal.php' => 'informes',
        'socioAbmCoscal.php' => 'abm',
        'facturaCoscal.php' => 'informes',
        'configCoopCoscal.php' => 'config',
        'comanderaCoscal.php' => 'ajustes',
        'dashboardCoscal.php' => '',
        'dashboardLitoral.php' => '',
    ];
    return $map[$script] ?? '';
}

function coscal_side_link($href, $id, $label, $active, $svg)
{
    $on = ($active === $id) ? ' is-on' : '';
    echo '<a class="side-link' . $on . '" href="' . coscal_h($href) . '">'
        . '<span class="side-ico" aria-hidden="true">' . $svg . '</span>'
        . '<span>' . coscal_h($label) . '</span></a>';
}

function litoral_shop_svg($id)
{
    $icons = [
        'cart' => '<circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M4 5h2.2L8.4 16h10.2l1.8-8H7"/>',
        'basket' => '<path d="M5 10h14l-1.1 8.2a2 2 0 0 1-2 1.5H8.1a2 2 0 0 1-2-1.5L5 10z"/><path d="M8.5 10V7.2A3.5 3.5 0 0 1 12 4a3.5 3.5 0 0 1 3.5 3.2V10"/>',
        'barcode' => '<path d="M4 5v14M7 5v14M9.2 5v14M13 5v14M15.5 5v14M19 5v14M21 5v14"/>',
        'bag' => '<path d="M6 8h12l-1 13H7L6 8z"/><path d="M9 8V6.2A3 3 0 0 1 12 3.4 3 3 0 0 1 15 6.2V8"/>',
        'tag' => '<path d="M3.8 12.2 12 4h7.5v7.5l-8.2 8.2-7.5-7.5z"/><circle cx="16.2" cy="8.2" r="1.3"/>',
        'apple' => '<path d="M12 7c1.6-2.2 3.8-2.6 4.2-2.6"/><path d="M7.2 10.2C7.2 7.6 9.2 5.6 12 5.6s4.8 2 4.8 4.6c0 4.6-3.1 9.6-4.8 9.6s-4.8-5-4.8-9.6z"/>',
        'bottle' => '<path d="M10 2.8h4v3.1l1.4 2.1v11.4a2 2 0 0 1-2 2h-2.8a2 2 0 0 1-2-2V8l1.4-2.1V2.8z"/><path d="M10 9.5h4"/>',
        'pos' => '<rect x="4" y="3" width="16" height="12" rx="2"/><path d="M8 20h8M12 15v5M7.5 8h9"/>',
        'scale' => '<path d="M12 3.5v3.2M5 9.5h14"/><path d="M5.2 9.5c.4 4.2 3.2 7.2 6.8 7.2s6.4-3 6.8-7.2"/><circle cx="12" cy="12.2" r="1.1"/>',
        'can' => '<ellipse cx="12" cy="5.4" rx="5" ry="2"/><path d="M7 5.4v12.2c0 1.2 2.2 2.1 5 2.1s5-.9 5-2.1V5.4"/>',
        'receipt' => '<path d="M7 3h10v18l-2.2-1.3-2.1 1.3-1.7-1.3-2 1.3-2-1.3V3z"/><path d="M10 8h4M10 12h4M10 16h2.4"/>',
        'scan' => '<path d="M4 8V5h3M17 5h3v3M4 16v3h3M17 19h3v-3"/><path d="M7 12h10"/>',
    ];
    $path = $icons[$id] ?? $icons['cart'];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
}

function litoral_header_deco()
{
    $items = [
        ['cart', 'belt', '12%', '32px', '12s', '-2s'],
        ['barcode', 'float', '32%', '30px', '9s', '-1.4s'],
        ['bag', 'belt', '52%', '34px', '13s', '-4s'],
        ['basket', 'float', '72%', '32px', '10s', '-.8s'],
        ['pos', 'belt', '88%', '30px', '11s', '-3.2s'],
    ];
    echo "    <div class=\"header-deco header-deco-shop\" aria-hidden=\"true\">\n";
    echo "      <span class=\"hd-halo hd-halo-a\"></span><span class=\"hd-halo hd-halo-b\"></span>\n";
    echo "      <span class=\"hd-ring hd-ring-a\"></span><span class=\"hd-ring hd-ring-b\"></span>\n";
    foreach ($items as $i => $it) {
        $hide = ($i === 1 || $i === 3) ? ' hd-shop-sm-hide' : '';
        echo '      <span class="hd-shop hd-shop-' . $it[1] . $hide . '" style="--l:' . $it[2] . ';--s:' . $it[3] . ';--dur:' . $it[4] . ';--del:' . $it[5] . '">' . litoral_shop_svg($it[0]) . '</span>' . "\n";
    }
    echo "    </div>\n";
}

function coscal_header($usuario, $backHref = '', $backLabel = 'Volver')
{
    unset($backLabel);
    $GLOBALS['coscal_shell'] = true;
    $active = coscal_active_section($backHref);
    $u = coscal_h($usuario);
    $coop = cooplus_current_coop();
    $logo = cooplus_coop_logo_img($coop, 'brand-logo brand-logo-nav');
    $home = $coop['home_url'] ?: 'dashboardCoscal.php';
    $nombre = coscal_h($coop['nombre']);
    $lugar = coscal_h($coop['lugar'] ?? '');
    $servicios = coscal_h($coop['servicios'] ?? '');
    $meta = trim($lugar . ($servicios !== '' ? ' · ' . $servicios : ''));
    if (cooplus_is_admin()) {
        $rolH = 'Administrador';
    } elseif (!empty($coop['rol_label'])) {
        $rolH = coscal_h((string)$coop['rol_label']);
    } else {
        $rolH = $lugar . ' · cooperativa';
    }
    if (!empty($_SESSION['litoral_web']['nombre'])) {
        $rolH = '<b style="background:#0ea5e9;color:#fff;border-radius:999px;padding:0 6px;font-size:.68rem;letter-spacing:.06em" title="Versión web">WEB</b> '
            . coscal_h((string)$_SESSION['litoral_web']['nombre']);
    }
    $isSistema = (($coop['tipo'] ?? 'coop') === 'sistema');
    $salir = cooplus_entry_login() . '?logout=1';
    $homeIco = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 11.5 12 4l8 7.5"/><path d="M6 10.5V20h12v-9.5"/></svg>';
    $cfgIco = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M12 3v2M12 19v2M5 12H3M21 12h-2M6.2 6.2l1.4 1.4M16.4 16.4l1.4 1.4M17.8 6.2l-1.4 1.4M7.6 16.4 6.2 17.8"/></svg>';
    $drops = [
        ['5%', '6px', '8px', '.45', '4.8s', '-2.1s'],
        ['11%', '9px', '13px', '.7', '3.6s', '-.8s'],
        ['18%', '5px', '7px', '.4', '6.2s', '-4s'],
        ['24%', '12px', '17px', '.8', '4.1s', '-1.5s'],
        ['31%', '8px', '11px', '.55', '5.4s', '-3.2s'],
        ['38%', '15px', '21px', '.85', '3.2s', '-.4s'],
        ['45%', '7px', '10px', '.5', '4.5s', '-2.8s'],
        ['52%', '10px', '14px', '.65', '5.8s', '-1.1s'],
        ['58%', '6px', '8px', '.42', '7.2s', '-5s'],
        ['64%', '13px', '18px', '.75', '3.9s', '-2.4s'],
        ['71%', '8px', '11px', '.6', '4.6s', '-.2s'],
        ['77%', '5px', '7px', '.48', '6.8s', '-3.7s'],
        ['83%', '11px', '15px', '.72', '4.3s', '-1.9s'],
        ['88%', '7px', '10px', '.52', '5.1s', '-4.4s'],
        ['92%', '9px', '13px', '.68', '3.4s', '-.6s'],
        ['95%', '6px', '8px', '.4', '7.8s', '-2.9s'],
    ];
    // Título del módulo dentro del header (en vez de la barra de título de la página): $GLOBALS['coscal_page'] = ['sec', 'title', 'ayuda'].
    $pageHtml = '';
    $pg = $GLOBALS['coscal_page'] ?? null;
    if (is_array($pg) && ($pg['title'] ?? '') !== '') {
        $pageHtml = '<div class="header-page">'
            . (($pg['sec'] ?? '') !== '' ? '<span class="header-page-sec">' . coscal_h($pg['sec']) . '</span>' : '')
            . '<span class="header-page-title">' . coscal_h($pg['title'])
            . (!empty($pg['prueba']) ? ' <span class="fe-prueba" title="ARCA homologación: el CAE no tiene validez fiscal">PRUEBA</span>' : '')
            . '</span><span class="header-page-hint" id="headerPageHint">' . coscal_h($pg['hint'] ?? '') . '</span></div>';
    }
    echo "  <header class=\"app-header coop-top\">\n";
    if (!empty($isSistema)) {
        litoral_header_deco();
    } else {
        echo "    <div class=\"header-deco\" aria-hidden=\"true\">\n";
        echo "      <span class=\"hd-halo hd-halo-a\"></span><span class=\"hd-halo hd-halo-b\"></span>\n";
        echo "      <span class=\"hd-ring hd-ring-a\"></span><span class=\"hd-ring hd-ring-b\"></span>\n";
        echo "      <span class=\"hd-ripple hd-ripple-a\"></span><span class=\"hd-ripple hd-ripple-b\"></span><span class=\"hd-ripple hd-ripple-c\"></span>\n";
        foreach ($drops as $i => $d) {
            $cls = ($i % 2 === 1) ? ' hd-drop-sm-hide' : '';
            echo '      <span class="hd-drop' . $cls . '" style="--l:' . $d[0] . ';--w:' . $d[1] . ';--h:' . $d[2] . ';--op:' . $d[3] . ';--dur:' . $d[4] . ';--del:' . $d[5] . '"></span>' . "\n";
        }
        echo "    </div>\n";
    }
    echo <<<HTML
    <button type="button" class="nav-toggle" id="navToggle" aria-label="Abrir menú" aria-controls="dashSide" aria-expanded="false">
      <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
    </button>
    <a class="login-mark" href="{$home}" title="Inicio">
      <span class="hd-logo">{$logo}</span>
      <span class="header-coop">
        <span class="brand-name">{$nombre}</span>
        <span class="header-meta">{$meta}</span>
      </span>
    </a>
    {$pageHtml}
    <div class="header-right">
      <div class="user-pill">
        <strong>{$u}</strong>
        <span>{$rolH}</span>
      </div>
    </div>
  </header>
  <div class="dash">
    <div class="dash-scrim" id="dashScrim"></div>
    <aside class="dash-side" id="dashSide">
      <div class="side-head">
        <span>Módulos</span>
        <button type="button" class="side-close" id="sideClose" aria-label="Cerrar menú">×</button>
      </div>
      <nav class="side-nav">
HTML;
    coscal_side_link($home, '', 'Inicio', $active, $homeIco);
    if (!empty($isSistema)) {
        $itemId = preg_replace('/[^a-z0-9\-]/', '', (string)($_GET['item'] ?? ''));
        foreach (litoral_menu() as $id => $sec) {
            $open = ($active === $id);
            $parentOn = $open ? ' is-on' : '';
            $openCls = $open ? ' is-open' : '';
            $chev = '<svg class="side-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m8 10 4 4 4-4"/></svg>';
            echo '<div class="side-tree' . $openCls . '">';
            echo '<button type="button" class="side-link side-tree-btn' . $parentOn . '" aria-expanded="' . ($open ? 'true' : 'false') . '">'
                . '<span class="side-ico" aria-hidden="true">' . coscal_icon_svg($id) . '</span>'
                . '<span class="side-lbl">' . coscal_h($sec['label']) . '</span>'
                . $chev
                . '</button>';
            echo '<div class="side-subs">';
            $lastGroup = '';
            foreach ($sec['items'] as $it) {
                $g = (string)($it['group'] ?? '');
                if ($g !== '' && $g !== $lastGroup) {
                    echo '<div class="side-group">' . coscal_h($g) . '</div>';
                    $lastGroup = $g;
                }
                $iid = (string)($it['id'] ?? '');
                $subOn = ($open && $itemId === $iid) ? ' is-on' : '';
                $href = 'dashboardLitoral.php?menu=' . rawurlencode($id) . '&item=' . rawurlencode($iid);
                echo '<a class="side-sub' . $subOn . '" href="' . coscal_h($href) . '">' . coscal_h($it['label']) . '</a>';
            }
            echo '</div></div>';
        }
    } else {
        foreach (coscal_menu() as $id => $sec) {
            coscal_side_link('dashboardCoscal.php?menu=' . rawurlencode($id), $id, $sec['label'], $active, coscal_icon_svg($id));
        }
        if (cooplus_is_admin()) {
            echo '<div class="side-div"></div>';
            coscal_side_link('configCoopCoscal.php', 'config', 'Conexión', $active, $cfgIco);
        }
    }
    echo <<<HTML
      </nav>
      <div class="side-foot">
        <label class="side-tema" title="Se recuerda en esta computadora">
          <input type="checkbox" id="temaOscuro" onchange="document.documentElement.classList.toggle('dark', this.checked); try { localStorage.setItem('lit_tema', this.checked ? 'oscuro' : 'claro'); } catch (e) {}">
          <span class="side-tema-sw" aria-hidden="true"></span>Modo oscuro
        </label>
        <script>document.getElementById('temaOscuro').checked = document.documentElement.classList.contains('dark');</script>
        <a class="side-logout" href="{$salir}"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="8 7 3 12 8 17"/><line x1="3" y1="12" x2="15" y2="12"/></svg>Cerrar sesión</a>
      </div>
    </aside>
    <div class="dash-body">
HTML;
}

function coscal_html_end($extraJs = '')
{
    if (!empty($GLOBALS['coscal_shell'])) {
        echo "    </div>\n  </div>\n";
        echo <<<'JS'
<script>
(function () {
  var btn = document.getElementById('navToggle');
  var closeBtn = document.getElementById('sideClose');
  var scrim = document.getElementById('dashScrim');
  function setOpen(on) {
    document.body.classList.toggle('side-open', on);
    if (btn) btn.setAttribute('aria-expanded', on ? 'true' : 'false');
  }
  if (btn) btn.addEventListener('click', function () { setOpen(!document.body.classList.contains('side-open')); });
  if (closeBtn) closeBtn.addEventListener('click', function () { setOpen(false); });
  if (scrim) scrim.addEventListener('click', function () { setOpen(false); });
  var topLinks = Array.prototype.slice.call(document.querySelectorAll('.side-nav > .side-link, .side-tree-btn'));
  var pageOn = topLinks.filter(function (a) { return a.classList.contains('is-on'); });
  function marcarPadre(target) {
    topLinks.forEach(function (a) { a.classList.toggle('is-on', target ? a === target : pageOn.indexOf(a) >= 0); });
  }
  document.querySelectorAll('.side-tree-btn').forEach(function (treeBtn) {
    treeBtn.addEventListener('click', function () {
      var tree = treeBtn.closest('.side-tree');
      if (!tree) return;
      var on = !tree.classList.contains('is-open');
      if (on) {
        document.querySelectorAll('.side-tree.is-open').forEach(function (t) {
          if (t === tree) return;
          t.classList.remove('is-open');
          var b = t.querySelector(':scope > .side-tree-btn');
          if (b) b.setAttribute('aria-expanded', 'false');
        });
      }
      tree.classList.toggle('is-open', on);
      treeBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (on) {
        marcarPadre(treeBtn);
      } else if (treeBtn.classList.contains('is-on')) {
        var otro = Array.prototype.slice.call(document.querySelectorAll('.side-tree.is-open > .side-tree-btn')).pop();
        marcarPadre(otro || null);
      }
    });
  });
})();
</script>
JS;
    }
    echo cooplus_app_footer();
    echo $extraJs;
    echo "\n</body>\n</html>\n";
}

function coscal_render_tile(array $item, $sectionId)
{
    $href = $item['href'] ?? '';
    $label = coscal_h($item['label']);
    $group = coscal_h($item['group']);
    $live = $href !== '';
    $cls = 'tile-card' . ($live ? ' is-live' : ' is-soon');
    $desc = $live ? ($group . ' · Abrir') : ($group . ' · Próximamente');
    $data = 'data-section="' . coscal_h($sectionId) . '" data-label="' . $label . '" data-group="' . $group . '"';
    $ico = '<span class="section-ico" aria-hidden="true">' . coscal_icon_svg($sectionId) . '</span>';
    $inner = '<span class="mod-body"><strong>' . $label . '</strong><span class="mod-desc">' . $desc . '</span></span>' . $ico;
    if ($live) {
        echo '<a class="' . $cls . '" href="' . coscal_h($href) . '" ' . $data . '>' . $inner . '</a>';
    } else {
        echo '<button type="button" class="' . $cls . '" ' . $data . '>' . $inner . '</button>';
    }
}
