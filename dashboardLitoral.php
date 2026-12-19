<?php
require_once __DIR__ . '/coscal_layout.php';
require_once __DIR__ . '/litoral_abm_sim.php';
require_once __DIR__ . '/litoral_abm_maestros.php';
require_once __DIR__ . '/litoral_abm_tablas.php';
require_once __DIR__ . '/litoral_abm_articulos.php';
require_once __DIR__ . '/litoral_art_import.php';
require_once __DIR__ . '/litoral_grabar.php';
require_once __DIR__ . '/litoral_arca.php';
require_once __DIR__ . '/litoral_abm_cert.php';
require_once __DIR__ . '/litoral_abm_correo.php';
require_once __DIR__ . '/litoral_abm_kits.php';
require_once __DIR__ . '/litoral_abm_listas.php';
require_once __DIR__ . '/litoral_stock_core.php';
require_once __DIR__ . '/litoral_serie.php';
require_once __DIR__ . '/litoral_um2.php';
require_once __DIR__ . '/litoral_stock_man.php';
require_once __DIR__ . '/litoral_stock_mod.php';
require_once __DIR__ . '/litoral_stock_cero.php';
require_once __DIR__ . '/litoral_inventario.php';
require_once __DIR__ . '/litoral_stock_series.php';
require_once __DIR__ . '/litoral_rpt.php';
require_once __DIR__ . '/litoral_stock_inf.php';
require_once __DIR__ . '/litoral_home.php';
require_once __DIR__ . '/litoral_percep.php';
require_once __DIR__ . '/litoral_fac_emitir.php';
require_once __DIR__ . '/litoral_fac_grabar.php';
require_once __DIR__ . '/litoral_nc.php';
require_once __DIR__ . '/litoral_rem.php';
require_once __DIR__ . '/litoral_fac_registro.php';
require_once __DIR__ . '/litoral_fac_ver.php';
require_once __DIR__ . '/litoral_fac_pdf.php';
require_once __DIR__ . '/litoral_ticket.php';
require_once __DIR__ . '/litoral_parametros.php';
require_once __DIR__ . '/litoral_listas_actu.php';
require_once __DIR__ . '/litoral_etiquetas.php';
require_once __DIR__ . '/litoral_fis.php';
require_once __DIR__ . '/litoral_fis_config.php';
require_once __DIR__ . '/litoral_caja.php';
require_once __DIR__ . '/litoral_permisos.php';
require_once __DIR__ . '/litoral_iva.php';
require_once __DIR__ . '/litoral_compras.php';
require_once __DIR__ . '/litoral_cc.php';
require_once __DIR__ . '/litoral_cc_ui.php';
require_once __DIR__ . '/litoral_ccp.php';
require_once __DIR__ . '/litoral_ccp_ui.php';
require_once __DIR__ . '/litoral_bancos.php';
require_once __DIR__ . '/litoral_bancos_ui.php';
require_once __DIR__ . '/litoral_mp.php';
require_once __DIR__ . '/litoral_mp_ui.php';
require_once __DIR__ . '/litoral_diag.php';
require_once __DIR__ . '/litoral_reportes_cfg.php';
require_once __DIR__ . '/litoral_ayuda.php';
require_once __DIR__ . '/litoral_update.php';
require_once __DIR__ . '/litoral_celular.php';
litoral_celular_frenar();
coscal_require_login();

if ((string)($_SESSION['coop_id'] ?? '') !== 'litoral') {
    $coop = cooplus_current_coop();
    header('Location: ' . ($coop['home_url'] ?: 'dashboardCoscal.php'));
    exit;
}

$usuario = $_SESSION['coscal_user'];
$menu = litoral_menu();
$menuId = preg_replace('/[^a-z]/', '', (string)($_GET['menu'] ?? ''));
$itemId = preg_replace('/[^a-z0-9\-]/', '', (string)($_GET['item'] ?? ''));
$selId = trim((string)($_GET['id'] ?? ''));
$seccion = ($menuId !== '' && isset($menu[$menuId])) ? $menu[$menuId] : null;
$item = $itemId !== '' ? litoral_menu_item($itemId) : null;
$sinPermiso = $itemId !== '' && !$item && !litoral_perm_puede($itemId);

if ((string)($_GET['upd'] ?? '') === 'aplicar') {
    litoral_upd_ajax();
}
litoral_perm_guard_ajax($itemId, (string)($_GET['ajax'] ?? ''));
if ($itemId === 'perfiles' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_perm_ajax();
}
if ($itemId === '' && (string)($_GET['homedet'] ?? '') !== '') {
    litoral_home_det_ajax();
}

if ($itemId === 'clientes' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_cli_ajax();
}
if ($itemId === 'proveedores' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_prv_ajax();
}
if (in_array($itemId, ['vendedores', 'cobradores', 'sucursales'], true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_mae_ajax($itemId);
}
if (in_array($itemId, litoral_tab_ids(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_tab_ajax($itemId);
}
if ($itemId === 'articulos-abm' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_art_ajax();
}
if ($itemId === 'articulos-importar' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_imp_ajax();
}
if ($itemId === 'clasificacion' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_clasif_ajax();
}
if ($itemId === 'listas' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_listas_ajax();
}
if (in_array($itemId, ['stock-ingreso', 'stock-egreso', 'stock-sucursales', 'stock-modifica', 'stock-cero'], true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_stm_ajax($itemId);
}
if (in_array($itemId, ['stock-control', 'stock-inventario'], true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_inv_ajax();
}
if (in_array($itemId, litoral_inf_ids(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_inf_ajax($itemId);
}
if ($itemId === 'kits' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_kit_ajax();
}
if ($itemId === 'empresa' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_emp_ajax();
}
if ($itemId === 'certificado' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_cert_ajax();
}
if ($itemId === 'correo-envio' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_correo_ajax();
}
if (in_array($itemId, ['fac-emitir', 'fac-registrar', 'fac-fiscal'], true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_fe_ajax();
}
if ($itemId === 'fis-config' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_fis_cfg_ajax();
}
if (in_array($itemId, ['fis-cierre-x', 'fis-cierre-z'], true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_fis_cierre_ajax($itemId === 'fis-cierre-z' ? 'Z' : 'X');
}
if ($itemId === 'fac-ver' && (string)($_GET['ajax'] ?? '') === 'ticket') {
    litoral_tk_ajax();
}
if ($itemId === 'fac-ver' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_fv_ajax();
}
if ($itemId === 'parametros' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_par_ajax();
}
if (in_array($itemId, litoral_lp_ids(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_lp_ajax($itemId);
}
if ($itemId === 'etiquetas' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_eti_ajax();
}
if (in_array($itemId, litoral_cj_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    if ($itemId === 'caja-conceptos') {
        litoral_tab_ajax('conceptos');
    }
    if (in_array($itemId, LITORAL_MENU_SOLO_TURNO, true) && !litoral_menu_por_turno()) {
        litoral_json(['ok' => false, 'error' => 'Turnos y cambio de turno solo existen con Parámetros › Cierre de caja = Por turno.']);
    }
    litoral_cj_ajax($itemId);
}
if (in_array($itemId, litoral_iva_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_iva_ajax($itemId);
}
if (in_array($itemId, litoral_cpr_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_cpr_ajax($itemId);
}
if (in_array($itemId, litoral_cc_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_cc_ajax($itemId);
}
if (in_array($itemId, litoral_ccp_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_ccp_ajax($itemId);
}
if (in_array($itemId, litoral_ch3_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_ch3_ajax($itemId);
}
if (in_array($itemId, litoral_mp_items(), true) && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_mp_ajax($itemId);
}
if ($itemId === 'reportes-config' && (string)($_GET['ajax'] ?? '') === 'pdf') {
    litoral_rc_ajax();
}
if ($itemId === 'diagnostico' && (string)($_GET['ajax'] ?? '') !== '') {
    litoral_diag_ajax();
}

$title = 'Litoral · Inicio';
if ($item) {
    $title = 'Litoral · ' . $item['label'];
} elseif ($seccion) {
    $title = 'Litoral · ' . $seccion['label'];
}

if ($item) {
    $GLOBALS['coscal_page'] = ['sec' => $seccion['label'] ?? '', 'title' => $item['label'],
        'prueba' => in_array($itemId, ['fac-emitir', 'fac-registrar'], true) && ($pdoT = litoral_db())
            && (litoral_arca_cfg($pdoT)['modo'] ?? 'H') !== 'P'];
} elseif ($seccion && !$sinPermiso) {
    $GLOBALS['coscal_page'] = ['title' => $seccion['label']];
} elseif (!$sinPermiso) {
    $dbCfg = litoral_db_cfg();
    $GLOBALS['coscal_page'] = ['title' => 'Inicio',
        'hint' => 'Tablero del día · ' . date('d/m/Y') . ' · Servidor ' . $dbCfg['server'] . ' · Base ' . $dbCfg['database']
            . (litoral_upd_version() !== '' ? ' · Versión ' . litoral_upd_version() : '')];
}
coscal_html_start($title);
coscal_header($usuario, $item || $seccion ? 'dashboardLitoral.php' : '', 'Inicio');
?>
  <main class="app app-tight">
    <?php litoral_upd_banner(); ?>
    <?php if ($item): ?>
      <?php
        if ($itemId === 'clientes') {
            litoral_sim_clientes($selId);
        } elseif ($itemId === 'proveedores') {
            litoral_sim_proveedores($selId);
        } elseif (in_array($itemId, ['vendedores', 'cobradores', 'sucursales'], true)) {
            litoral_sim_maestro($itemId);
        } elseif ($itemId === 'empresa') {
            litoral_sim_empresa();
        } elseif ($itemId === 'certificado') {
            litoral_sim_certificado();
        } elseif ($itemId === 'correo-envio') {
            litoral_sim_correo();
        } elseif ($itemId === 'fac-emitir') {
            if (litoral_cj_gate_fac()) {
                litoral_sim_fac_emitir();
            }
        } elseif ($itemId === 'fac-registrar') {
            if (litoral_cj_gate_fac()) {
                litoral_sim_fac_emitir(true);
            }
        } elseif ($itemId === 'fac-fiscal') {
            if (litoral_cj_gate_fac()) {
                litoral_sim_fac_emitir(false, true);
            }
        } elseif ($itemId === 'fis-config') {
            litoral_sim_fis_config();
        } elseif ($itemId === 'fis-cierre-x' || $itemId === 'fis-cierre-z') {
            litoral_sim_fis_cierre($itemId === 'fis-cierre-z' ? 'Z' : 'X');
        } elseif ($itemId === 'fac-ver') {
            litoral_sim_fac_ver();
        } elseif ($itemId === 'parametros') {
            litoral_sim_parametros();
        } elseif ($itemId === 'perfiles') {
            litoral_sim_perfiles();
        } elseif (in_array($itemId, litoral_lp_ids(), true)) {
            litoral_sim_listas_actu($itemId);
        } elseif (in_array($itemId, litoral_tab_ids(), true)) {
            litoral_sim_tab($itemId);
        } elseif ($itemId === 'articulos-abm') {
            litoral_sim_articulos();
        } elseif ($itemId === 'articulos-importar') {
            litoral_sim_art_import();
        } elseif ($itemId === 'clasificacion') {
            litoral_sim_clasificacion();
        } elseif ($itemId === 'kits') {
            litoral_sim_kits();
        } elseif ($itemId === 'etiquetas') {
            litoral_sim_etiquetas();
        } elseif ($itemId === 'listas') {
            litoral_sim_listas();
        } elseif (in_array($itemId, ['stock-ingreso', 'stock-egreso', 'stock-sucursales'], true)) {
            litoral_sim_stock_man($itemId);
        } elseif ($itemId === 'stock-modifica') {
            litoral_sim_stock_mod();
        } elseif ($itemId === 'stock-cero') {
            litoral_sim_stock_cero();
        } elseif ($itemId === 'stock-control' || $itemId === 'stock-inventario') {
            litoral_sim_inventario();
        } elseif ($itemId === 'stock-series') {
            litoral_sim_stock_series();
        } elseif (in_array($itemId, litoral_inf_ids(), true)) {
            litoral_sim_stock_inf($itemId);
        } elseif (in_array($itemId, litoral_cj_items(), true)) {
            litoral_sim_caja($itemId);
        } elseif (in_array($itemId, litoral_iva_items(), true)) {
            litoral_sim_iva($itemId);
        } elseif (in_array($itemId, litoral_cpr_items(), true)) {
            litoral_sim_compras($itemId);
        } elseif (in_array($itemId, litoral_cc_items(), true)) {
            litoral_sim_cc($itemId);
        } elseif (in_array($itemId, litoral_ccp_items(), true)) {
            litoral_sim_ccp($itemId);
        } elseif (in_array($itemId, litoral_ch3_items(), true)) {
            litoral_sim_bancos($itemId);
        } elseif (in_array($itemId, litoral_mp_items(), true)) {
            litoral_sim_mp($itemId);
        } elseif ($itemId === 'reportes-config') {
            litoral_sim_reportes_cfg();
        } elseif ($itemId === 'diagnostico') {
            litoral_sim_diag();
        } elseif ($itemId === 'ayuda' || $itemId === 'ayuda-consulta') {
            litoral_sim_ayuda($itemId === 'ayuda-consulta');
        } else {
            litoral_sim_soon($item['label']);
        }
      ?>
      <script>
      (function () {
        var hint = document.querySelector('main .cli-abm > .abm-hint:first-child');
        var enHeader = document.getElementById('headerPageHint');
        if (enHeader && hint) {
          while (hint.firstChild) enHeader.appendChild(hint.firstChild);
          enHeader.title = enHeader.textContent.trim();
          hint.remove();
        }
        var ls = document.querySelector('main .cli-abm .search-panel > .live-search');
        var add = document.getElementById('btnAgregar');
        var top = document.getElementById('btnAgregarTop');
        if (ls && add && !top) {
          var row = document.createElement('div');
          row.className = 'search-row';
          ls.parentNode.insertBefore(row, ls);
          row.appendChild(ls);
          top = document.createElement('button');
          top.type = 'button';
          top.className = 'btn secondary';
          top.id = 'btnAgregarTop';
          top.textContent = add.textContent;
          top.setAttribute('data-espejo', '');
          row.appendChild(top);
        }
        if (add && top && top.hasAttribute('data-espejo')) {
          var sync = function () { top.disabled = add.disabled; top.hidden = add.hidden || add.style.display === 'none'; };
          sync();
          new MutationObserver(sync).observe(add, { attributes: true, attributeFilter: ['disabled', 'hidden', 'style'] });
          top.addEventListener('click', function () { if (!add.disabled) add.click(); });
        }
      })();
      </script>
    <?php elseif ($sinPermiso): ?>
      <div class="dash-empty">
        <strong>Sin acceso</strong>
        <span>Tu perfil no tiene habilitada esta opción. La habilita el Administrador en Tablas › Perfiles.</span>
      </div>
    <?php elseif ($seccion): ?>
      <div class="dash-empty">
        <strong>Elegí un ítem a la izquierda</strong>
        <span>Elegí un ítem a la izquierda.</span>
      </div>
    <?php else: ?>
      <?php litoral_sim_home($usuario); ?>
    <?php endif; ?>
  </main>
  <script>
  (function () {
    function caja(inp) {
      var ls = inp.closest('.live-search');
      var box = ls ? ls.querySelector('.suggest') : null;
      return box && !box.hidden && box.querySelector('.suggest-item') ? box : null;
    }
    function marcar(box, b) {
      box.querySelectorAll('.suggest-item.is-active').forEach(function (x) { x.classList.remove('is-active'); });
      if (b) { b.classList.add('is-active'); b.scrollIntoView({ block: 'nearest' }); }
    }
    document.addEventListener('keydown', function (e) {
      var inp = e.target;
      if (!inp || inp.tagName !== 'INPUT' || e.ctrlKey || e.altKey) return;
      var box = caja(inp);
      if (!box) return;
      var items = Array.prototype.slice.call(box.querySelectorAll('.suggest-item'));
      var act = box.querySelector('.suggest-item.is-active');
      var i = items.indexOf(act);
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (e.key === 'ArrowDown') i = i < items.length - 1 ? i + 1 : 0;
        else i = i > 0 ? i - 1 : items.length - 1;
        marcar(box, items[i]);
      } else if (e.key === 'Enter' && act) {
        e.preventDefault();
        e.stopPropagation();
        act.click();
        box.hidden = true;
      } else if (e.key === 'Escape') {
        e.preventDefault();
        marcar(box, null);
        box.hidden = true;
      }
    }, true);
    document.addEventListener('mouseover', function (e) {
      var b = e.target.closest ? e.target.closest('.suggest .suggest-item') : null;
      if (b) marcar(b.parentNode, b);
    });
    function rellenar(inp) {
      var w = inp && inp.getAttribute ? +inp.getAttribute('data-pad') : 0;
      if (!w || inp.readOnly) return;
      var d = inp.value.replace(/\D/g, '');
      if (d && d.length <= w) d = d.padStart(w, '0');
      if (inp.value !== d) { inp.value = d; inp.dispatchEvent(new Event('change', { bubbles: true })); }
    }
    document.addEventListener('focusout', function (e) { rellenar(e.target); }, true);
    document.addEventListener('keydown', function (e) { if (e.key === 'Enter') rellenar(e.target); }, true);
    document.addEventListener('input', function (e) {
      var n = e.target;
      if (n && n.getAttribute && n.getAttribute('data-pad') && /\D/.test(n.value)) n.value = n.value.replace(/\D/g, '');
    }, true);
  })();
  </script>
<?php if (!in_array($itemId, ['fac-emitir', 'fac-registrar', 'fac-fiscal', 'parametros'], true)): ?>
  <script>
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'F8' || e.ctrlKey || e.altKey || e.shiftKey) return;
    e.preventDefault();
    location.href = 'dashboardLitoral.php?menu=config&item=parametros';
  });
  </script>
<?php endif; ?>
<?php
coscal_html_end();
