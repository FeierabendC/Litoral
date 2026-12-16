<?php

// Pantallas de Cuenta corriente de clientes. La lógica y el ajax están en litoral_cc.php.

function litoral_sim_cc($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    if (!litoral_plan_completo($pdo)) {
        echo '<div class="dash-empty"><strong>El plan Básico no tiene cuenta corriente</strong><p>Se cambia en Configuración › Parámetros generales.</p></div>';
        return;
    }
    litoral_cc_ensure($pdo);
    litoral_cc_ui_comun($pdo, $itemId);
    if ($itemId === 'cc-cobro') {
        if (function_exists('litoral_cj_gate_fac') && !litoral_cj_gate_fac()) {
            return;
        }
        litoral_cc_ui_cobro($pdo);
    } elseif ($itemId === 'cc-recibos') {
        litoral_cc_ui_recibos($pdo);
    } elseif ($itemId === 'cc-aplicar') {
        litoral_cc_ui_aplicar($pdo);
    } elseif ($itemId === 'cc-abm') {
        litoral_cc_ui_abm($pdo);
    } else {
        litoral_cc_ui_inf($pdo);
    }
}

/** Ayudantes JS compartidos (window.LitCC) y estilos propios del módulo. */
function litoral_cc_ui_comun(PDO $pdo, $itemId, $menu = 'ctacte')
{
    echo '<style>
.lit-cc .ccp-medio{border:1px solid #d9e3ef;border-radius:10px;padding:0 .9rem .8rem;background:#fff;overflow:hidden}
.lit-cc .ccp-medio > header{display:flex;justify-content:space-between;align-items:center;gap:.5rem;margin:0 -.9rem .6rem;padding:.5rem .9rem;background:var(--c);color:#fff}
.lit-cc .ccp-medio > header strong{color:#fff;font-size:1rem;letter-spacing:.01em}
.lit-cc .ccp-medio > header span{color:#fff;font-weight:700;font-size:1.05rem;font-variant-numeric:tabular-nums}
.lit-cc .ccp-medio .abm-hint{margin:0 0 .5rem}
.lit-cc .ccp-medio .cat-det{margin-top:.5rem}
.lit-cc .ccp-efe{--c:#15803d}.lit-cc .ccp-chp{--c:#4b5563}.lit-cc .ccp-ch3{--c:#1769C9}.lit-cc .ccp-trf{--c:#b91c1c}.lit-cc .ccp-tar{--c:#4b5563}
.lit-cc .fe-tot .ccp-t-efe span{color:#15803d}.lit-cc .fe-tot .ccp-t-chp span{color:#4b5563}.lit-cc .fe-tot .ccp-t-ch3 span{color:#1769C9}.lit-cc .fe-tot .ccp-t-trf span{color:#b91c1c}.lit-cc .fe-tot .ccp-t-tar span{color:#4b5563}
.lit-cc .cat-det input.fe-num{width:7.5rem;padding:.25rem .4rem}
.lit-cc .cat-det td.acc{white-space:nowrap;text-align:right}
.lit-cc .cc-sub{margin:.6rem 0 .2rem;font-weight:600;font-size:.85rem;opacity:.8}
.lit-cc tr.cc-sel td{background:rgba(37,99,235,.08)}
.imp-bar{display:flex;flex-wrap:wrap;gap:.6rem;margin:.4rem 0 .8rem}
.imp-kpi{flex:1 1 10rem;border:1px solid var(--line,#d6dde8);border-radius:10px;padding:.5rem .8rem;background:#fff}
.imp-kpi small{display:block;font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;opacity:.7}
.imp-kpi strong{font-size:1.35rem;font-variant-numeric:tabular-nums}
.imp-kpi.k-favor strong{color:#1d4ed8}.imp-kpi.k-imp strong{color:#15803d}.imp-kpi.k-falta strong{color:#b45309}.imp-kpi.k-mal strong{color:#b91c1c}
.imp-cols{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.35fr);gap:1rem}
@media (max-width:1000px){.imp-cols{grid-template-columns:1fr}}
.imp-pan{border:2px solid var(--c);border-radius:12px;overflow:hidden;background:#fff;display:flex;flex-direction:column}
.imp-pan.p-favor{--c:#93c5fd}.imp-pan.p-deu{--c:#fca5a5}
.imp-pan>h4{margin:0;padding:.5rem .8rem;background:color-mix(in srgb,var(--c) 30%,#fff);font-size:.9rem;display:flex;justify-content:space-between;align-items:center;gap:.5rem}
.imp-pan>h4 .btn{padding:.2rem .6rem;font-size:.78rem}
.imp-pan .imp-scroll{max-height:360px;overflow:auto;flex:1}
.imp-pan table{width:100%;border-collapse:collapse;font-size:.85rem}
.imp-pan th{position:sticky;top:0;background:#f8fafc;text-align:left;font-size:.72rem;text-transform:uppercase;padding:.35rem .5rem;border-bottom:1px solid #e2e8f0}
.imp-pan td{padding:.4rem .5rem;border-bottom:1px solid #f1f5f9;vertical-align:middle}
.imp-pan th.num,.imp-pan td.num{text-align:right;font-variant-numeric:tabular-nums}
.imp-pan tbody tr.fila{cursor:pointer}
.imp-pan tbody tr.fila:hover td{background:#f8fafc}
.imp-pan tbody tr.fila:focus{outline:2px solid var(--c);outline-offset:-2px}
.imp-pan.p-favor tr.on td{background:#dbeafe}
.imp-pan.p-deu tr.on td{background:#dcfce7}
.imp-pan tr.off td{opacity:.55}
.imp-pan input.fe-num{width:7rem;padding:.2rem .35rem}
.imp-pan tfoot td{position:sticky;bottom:0;background:color-mix(in srgb,var(--c) 18%,#fff);font-weight:700;border-top:1px solid var(--c)}
.imp-pan.p-favor tfoot .num{color:#1d4ed8}.imp-pan.p-deu tfoot .num{color:#b91c1c}
.imp-vacio{padding:1rem;text-align:center;opacity:.7}
.lit-cc .cc-falta{color:#b91c1c}
.lit-cc .cc-ok{color:#15803d}
.lit-cc-rec .rec-cli{margin:.6rem 0;font-size:.9rem;line-height:1.5}
.lit-cc-rec .rec-letras{margin:.4rem 0 .8rem;font-size:.9rem}
.lit-cc-rec .rec-firma{margin-top:3rem;display:flex;justify-content:flex-end}
.lit-cc-rec .rec-firma span{border-top:1px solid #333;padding-top:.3rem;min-width:16rem;text-align:center;font-size:.85rem}
.lit-cc-rec h4{margin:.8rem 0 .3rem;font-size:.9rem}
</style>';
    echo '<script>window.LIT_CC_BASE = ' . json_encode('dashboardLitoral.php?menu=' . $menu . '&item=' . $itemId . '&ajax=', JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
window.LitCC = (function () {
  var B = window.LIT_CC_BASE;
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 4500); }
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(s) { s = String(s == null ? '' : s).trim(); if (s.indexOf(',') >= 0) s = s.replace(/\./g, '').replace(',', '.'); var v = parseFloat(s); return isNaN(v) ? 0 : v; }
  function r2(n) { return Math.round((n + Number.EPSILON) * 100) / 100; }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : (iso || ''); }
  function pad(s, n) { s = String(s || ''); while (s.length < n) s = '0' + s; return s; }
  function hoy() { var d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1, 2) + '-' + pad(d.getDate(), 2); }
  function getJ(q) { return fetch(B + q, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function postJ(q, b) { return fetch(B + q, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(b) }).then(function (r) { return r.json(); }); }
  function falta(el, m) {
    window.alert(m);
    if (!el) return;
    el.classList.add('is-bad'); el.focus();
    el.addEventListener('input', function f() { el.classList.remove('is-bad'); el.removeEventListener('input', f); });
  }
  function bloq(btn, p) {
    btn.disabled = true;
    return p.then(function (d) { btn.disabled = false; return d; }, function (e) { btn.disabled = false; throw e; });
  }
  function errores(box, msgs, bad) {
    document.querySelectorAll('.is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
    box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
    box.hidden = false;
    (bad || []).forEach(function (id) {
      var n = document.getElementById(id); if (!n) return;
      n.classList.add('is-bad');
      n.addEventListener('input', function f() { n.classList.remove('is-bad'); n.removeEventListener('input', f); });
    });
    var first = bad && bad[0] && document.getElementById(bad[0]);
    if (first && !first.disabled) first.focus(); else box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }
  function decimales(root) {
    root.querySelectorAll('input.fe-num[data-dec]').forEach(function (n) {
      if (n._dec) return; n._dec = true;
      n.addEventListener('input', function () { n.value = n.value.replace(/[^\d,.]/g, ''); });
      n.addEventListener('blur', function () { if (n.value !== '') n.value = money(num(n.value)); });
    });
  }
  // Buscador de clientes (o proveedores, con accion 'pro-buscar') igual al de la ficha de Clientes: sugerencias al escribir, Enter vacío lista todo,
  // Enter con texto toma la primera sugerencia (o busca si todavía no hay lista).
  function buscadorCli(inp, box, elegir, accion) {
    accion = accion || 'cli-buscar';
    if (!inp.placeholder) inp.placeholder = 'Código, razón, CUIT… Enter lista todo';
    var t = null, pedido = 0;
    function pintar(items, v) {
      box.innerHTML = items.length ? items.map(function (it) {
        return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '"><strong>' + esc(it.codigo + ' · ' + it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
      }).join('') : '<div class="suggest-item">' + (v ? 'No hay coincidencias con «' + esc(v) + '».' : 'No hay registros.') + '</div>';
      box.hidden = false;
    }
    function buscar(v) { var n = ++pedido; getJ(accion + '&q=' + encodeURIComponent(v)).then(function (d) { if (n !== pedido) return; if (d.ok) pintar(d.items || [], v); else say(d.error || 'No se pudo buscar.'); }).catch(function () { say('No se pudo buscar (conexión).'); }); }
    function cerrar() { clearTimeout(t); pedido++; box.hidden = true; }
    inp.addEventListener('input', function () { clearTimeout(t); box.hidden = true; var v = inp.value.trim(); if (!v) { cerrar(); return; } t = setTimeout(function () { buscar(v); }, 220); });
    inp.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      clearTimeout(t);
      var v = inp.value.trim();
      if (!v) { buscar(''); return; }
      var first = box.hidden ? null : box.querySelector('button.suggest-item');
      if (first) { cerrar(); elegir(first.getAttribute('data-cod')); } else buscar(v);
    });
    box.addEventListener('click', function (e) { var b = e.target.closest('button.suggest-item'); if (b) { cerrar(); elegir(b.getAttribute('data-cod')); } });
    document.addEventListener('click', function (e) { if (!e.target.closest('.live-search')) box.hidden = true; });
  }
  // Enter (como Tab) pasa al campo siguiente; elegir con el mouse en un combo también. Al último va al botón final (sin tocarlo).
  // data-enter="btnId" en un campo: Enter toca ese botón; con data-enter-si="id1,id2" solo si alguno tiene algo, si no pasa de campo.
  function campos(root) {
    return Array.prototype.filter.call(root.querySelectorAll('input, select'), function (n) {
      if (n.disabled || n.readOnly || n.tabIndex < 0 || n.type === 'hidden' || n.offsetParent === null) return false;
      if (n.type === 'radio' && !n.checked) { var g = root.querySelector('input[type=radio][name="' + n.name + '"]:checked'); return !g && root.querySelector('input[type=radio][name="' + n.name + '"]') === n; }
      return true;
    });
  }
  function siguiente(n) {
    var root = n.closest('[data-enter-root]'); if (!root) return;
    var l = campos(root), i = l.indexOf(n), s = i >= 0 && i < l.length - 1 ? l[i + 1] : null;
    if (!s) { var f = $(root.getAttribute('data-enter-root')); if (f && !f.disabled) s = f; }
    if (!s) return;
    s.focus();
    if (s.tagName === 'INPUT' && s.type === 'text') s.select();
  }
  function enterSalta(root, fin) {
    root.setAttribute('data-enter-root', fin || '');
    var porTecla = false;
    root.addEventListener('keydown', function (e) {
      var n = e.target;
      if (n.tagName === 'SELECT') porTecla = e.key !== 'Enter' && e.key !== 'Tab';
      if (e.key !== 'Enter' || e.defaultPrevented || (n.tagName !== 'INPUT' && n.tagName !== 'SELECT') || n.type === 'button') return;
      e.preventDefault();
      if (n.type === 'radio' && !n.checked) { n.click(); return; }
      var b = n.getAttribute('data-enter') ? $(n.getAttribute('data-enter')) : null, si = n.getAttribute('data-enter-si');
      var lleno = !si || si.split(',').some(function (id) { return $(id).value.trim() !== ''; });
      if (b && !b.disabled && lleno) b.click(); else siguiente(n);
    });
    root.addEventListener('change', function (e) {
      var n = e.target;
      if (n.tagName === 'SELECT' && !porTecla) setTimeout(function () { siguiente(n); }, 0);
      porTecla = false;
    });
  }
  function enfocar(n) { if (n && !n.disabled) { n.focus(); if (n.tagName === 'INPUT' && n.type === 'text') n.select(); } }
  function emitido(user) {
    var now = new Date();
    return 'Emitido ' + now.toLocaleDateString('es-AR') + ' ' + now.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) + (user ? ' · ' + user : '');
  }
  // Arma el recibo en #ccRecDoc y lo manda a imprimir.
  function imprimirRecibo(id) {
    getJ('recibo&id=' + id).then(function (d) {
      if (!d.ok) { say(d.error); return; }
      var r = d.row, h = '';
      h += '<div class="rec-cli"><strong>' + esc(r.cli.cod + ' · ' + r.cli.nom) + '</strong>' + (r.cli.cuit ? ' · CUIT ' + esc(r.cli.cuit) : '') + (r.cli.dir ? '<br>' + esc(r.cli.dir) : '') + '</div>';
      h += '<p class="rec-letras">Recibimos la suma de pesos <strong>' + esc(r.letras) + '</strong> ($ ' + money(r.total) + ').</p>';
      if (r.imps.length) {
        h += '<h4>Comprobantes que cancela</h4><table class="coscal-rpt-table"><thead><tr><th>Comprobante</th><th>Fecha</th><th class="num">Capital</th><th class="num">Interés</th></tr></thead><tbody>'
          + r.imps.map(function (x) { return '<tr><td>' + esc(x.cte) + (x.aplic ? ' <small>(aplicado después)</small>' : '') + '</td><td>' + esc(fechaEs(x.fecha)) + '</td><td class="num">' + money(x.cap) + '</td><td class="num">' + (x.pun ? money(x.pun) : '') + '</td></tr>'; }).join('')
          + '</tbody></table>';
      }
      if (r.aCuenta > 0.004) h += '<p>A cuenta (queda a favor del cliente): <strong>$ ' + money(r.aCuenta) + '</strong></p>';
      if (r.rets.length) {
        h += '<h4>Retenciones</h4><table class="coscal-rpt-table"><thead><tr><th>Tipo</th><th>Certificado</th><th>Fecha</th><th class="num">Importe</th></tr></thead><tbody>'
          + r.rets.map(function (x) { return '<tr><td>' + esc(x.nom) + '</td><td>' + esc(x.nro) + '</td><td>' + esc(fechaEs(x.fecha)) + '</td><td class="num">' + money(x.imp) + '</td></tr>'; }).join('')
          + '</tbody></table>';
      }
      if (r.pagos.length) {
        h += '<h4>Forma de pago</h4><table class="coscal-rpt-table"><tbody>'
          + r.pagos.map(function (p) { return '<tr><td>' + esc(p.nom) + '</td><td class="num">' + money(p.imp) + '</td></tr>'; }).join('')
          + '</tbody></table>';
      }
      h += '<table class="coscal-rpt-table"><tbody><tr class="rpt-sum"><td>Total del recibo</td><td class="num">$ ' + money(r.total) + '</td></tr></tbody></table>';
      if (r.nota) h += '<p>Obs.: ' + esc(r.nota) + '</p>';
      h += '<div class="rec-firma"><span>Firma y aclaración</span></div>';
      $('ccRecCuerpo').innerHTML = h;
      $('ccRecTit').textContent = 'Recibo ' + r.nro;
      $('ccRecFecha').textContent = 'Fecha ' + fechaEs(r.fecha) + (r.usuario ? ' · ' + r.usuario : '');
      $('ccRecDoc').hidden = false;
      setTimeout(function () { window.print(); setTimeout(function () { $('ccRecDoc').hidden = true; }, 500); }, 150);
    });
  }
  function cuitOk(c) {
    if (!/^\d{11}$/.test(c)) return false;
    var s = 0;
    [5, 4, 3, 2, 7, 6, 5, 4, 3, 2].forEach(function (p, i) { s += Number(c[i]) * p; });
    var dv = 11 - s % 11;
    dv = dv === 11 ? 0 : dv === 10 ? 9 : dv;
    return dv === Number(c[10]);
  }
  return { say: say, $: $, esc: esc, money: money, num: num, r2: r2, fechaEs: fechaEs, pad: pad, hoy: hoy, getJ: getJ, postJ: postJ, bloq: bloq, falta: falta, errores: errores, cuitOk: cuitOk,
    decimales: decimales, buscadorCli: buscadorCli, emitido: emitido, imprimirRecibo: imprimirRecibo, enterSalta: enterSalta, siguiente: siguiente, enfocar: enfocar };
})();
</script>
JS;
}

/** Hoja del recibo para imprimir (la completa LitCC.imprimirRecibo). */
function litoral_cc_ui_recibo_doc(PDO $pdo)
{
    echo '<article class="coscal-rpt lit-rpt lit-cc-rec" id="ccRecDoc" hidden>';
    $h = litoral_rpt_head($pdo, 'Cuenta corriente', 'Recibo', '<p id="ccRecFecha"></p>');
    echo str_replace('<strong>Recibo</strong>', '<strong id="ccRecTit">Recibo</strong>', $h);
    echo '<div class="coscal-rpt-body" id="ccRecCuerpo"></div></article>';
}

/** Con $agregar, el botón Agregar va arriba al lado del cliente (espejo del de abajo: dashboardLitoral copia su estado). */
function litoral_cc_ui_cli_sec($titulo, $extra = '', $agregar = false)
{
    litoral_cli_sec_open($titulo);
    echo '<div class="' . ($agregar ? 'w3' : 'w4') . '">';
    litoral_cli_lbl('cCli', 'Cliente', true);
    echo '<div class="live-search"><input id="cCli" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo">'
        . '<div id="suggestCcCli" class="suggest" hidden></div></div></div>';
    echo '<div class="' . ($agregar ? 'w4' : 'w5') . '"><label for="cNom">Razón social</label><input id="cNom" type="text" readonly tabindex="-1"></div>';
    echo $extra;
    if ($agregar) {
        echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAgregarTop" data-espejo>Agregar</button></div>';
    }
    echo '<p class="abm-hint w12" id="cSaldo"></p>';
    litoral_cli_sec_close();
}

// ---------- Cobro (recibo) ----------

function litoral_cc_ui_cobro(PDO $pdo)
{
    $cfg = litoral_pago_cfg($pdo);
    $rets = litoral_cc_ret_tals($pdo);
    $tal = litoral_cc_tal($pdo, 'REC');
    echo '<div class="cli-abm lit-cc">';
    echo '<p class="abm-hint no-print">Cobro de facturas en cuenta corriente con recibo. Imputás a mano cuánto cancelás de cada factura (capital e interés punitorio); '
        . 'lo que sobra queda a cuenta, a favor del cliente, para aplicarlo después. Se graban el recibo, la caja, los cupones, cheques y transferencias, y las retenciones que informe el cliente.</p>';
    if (!$tal) {
        echo '<div class="cli-err">Falta el talonario <strong>REC</strong> (recibos) en Tablas Generales › Talonarios: sin él no se puede grabar.</div>';
    }
    echo '<section class="abm-ficha no-print" id="fichaRec">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_cc_ui_cli_sec('Cliente', '<div class="w2"><label for="cFec">Fecha <span class="req">*</span></label><input id="cFec" type="date"></div>'
        . '<div class="w1"><label>Recibo</label><input type="text" readonly tabindex="-1" value="' . coscal_h($tal ? 'REC ' . $tal['letra'] . $tal['pv'] : '—') . '"></div>', true);

    litoral_cli_sec_open('Comprobantes adeudados');
    echo '<p class="abm-hint w12" id="cTasa"></p>';
    echo '<div class="w12 cpr-grilla"><div class="cpr-grilla-tit"><span>Comprobantes adeudados</span><span class="cpr-cuenta" id="deuCuenta">0 comprobantes</span></div>'
        . '<div class="cat-scroll"><table class="cat-det" id="tblDeu"><thead><tr><th>Comprobante</th><th>Fecha</th><th>Vence</th><th class="num">Atraso</th>'
        . '<th class="num">Saldo</th><th class="num">Interés al día</th><th class="num">Cobra capital</th><th class="num">Cobra interés</th><th></th></tr></thead><tbody></tbody>'
        . '<tfoot><tr><td colspan="4">Total</td><td class="num" id="fSal">0,00</td><td class="num" id="fInt">0,00</td><td class="num" id="fCap">0,00</td><td class="num" id="fPun">0,00</td><td></td></tr></tfoot></table></div></div>';
    echo '<div class="w3"><label for="cACta">Importe a cuenta</label><input id="cACta" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"></div>';
    echo '<div class="w6 chk-end"><label class="check"><input type="checkbox" id="cSinAplic"> Sin aplicación: no imputa facturas, todo queda a cuenta</label></div>';
    echo '<p class="abm-hint w12">"Todo" carga el saldo y el interés del renglón. El interés se puede bajar o dejar en cero; no puede superar el calculado.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Retenciones que informa el cliente');
    $ro = '';
    foreach ($rets as $r) {
        $ro .= '<option value="' . coscal_h($r['cod']) . '"' . ($r['ok'] ? '' : ' disabled') . '>' . coscal_h($r['cod'] . ' · ' . $r['nom'] . ($r['ok'] ? '' : ' (falta el talonario)')) . '</option>';
    }
    echo '<div class="w3"><label for="rTipo">Tipo</label><select id="rTipo">' . $ro . '</select></div>';
    echo '<div class="w3"><label for="rNro">Nº de certificado</label><input id="rNro" type="text" maxlength="30" autocomplete="off"></div>';
    echo '<div class="w2"><label for="rFec">Fecha</label><input id="rFec" type="date"></div>';
    echo '<div class="w2"><label for="rImp">Importe</label><input id="rImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" data-enter="btnRet" data-enter-si="rNro,rImp"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnRet">Sumar</button></div>';
    echo '<div class="w12 cpr-grilla cpr-grilla-chica"><div class="cpr-grilla-tit"><span>Retenciones cargadas</span></div>'
        . '<div class="cat-scroll"><table class="cat-det" id="tblRet"><thead><tr><th>Tipo</th><th>Certificado</th><th>Fecha</th><th class="num">Importe</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    if (array_filter($rets, function ($r) { return !$r['ok']; })) {
        echo '<p class="abm-hint w12">Los tipos sin talonario no se pueden usar: cargalos en Tablas Generales › Talonarios (códigos CG, CIB, CR, CRO).</p>';
    }
    litoral_cli_sec_close();

    litoral_cli_sec_open('Medios de cobro');
    echo '<p class="w12 ccp-cuenta" id="mHint"></p>';

    echo '<div class="w6 ccp-medio ccp-efe"><header><strong>Efectivo y otros</strong><span id="sEfe">$ 0,00</span></header>';
    echo '<p class="abm-hint">Entra a la caja abierta. "Otros" es lo que no es efectivo ni va en las otras tarjetas.</p><div class="cli-grid">';
    echo '<div class="w4"><label for="mEfe">Efectivo</label><input id="mEfe" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"></div>';
    echo '<div class="w4"><label for="mOtr">Otros</label><input id="mOtr" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"></div>';
    echo '<div class="w4 chk-end"><button type="button" class="btn ghost" id="btnResto">Completar con efectivo</button></div>';
    echo '</div></div>';

    $co = '<option value="0">Sin cuenta (solo el importe)</option>';
    foreach ($cfg['cuentas'] as $c) {
        $co .= '<option value="' . (int)$c['id'] . '">' . coscal_h($c['nom']) . '</option>';
    }
    $bo = '<option value="">—</option>';
    foreach ($cfg['bancos'] as $b) {
        $bo .= '<option value="' . coscal_h($b[0]) . '">' . coscal_h($b[0] . ' · ' . $b[1]) . '</option>';
    }
    echo '<div class="w6 ccp-medio ccp-trf"><header><strong>Transferencia</strong><span id="sTrf">$ 0,00</span></header>';
    echo '<p class="abm-hint">Entra a una cuenta bancaria propia como crédito.</p><div class="cli-grid">';
    echo '<div class="w6"><label for="trCta">Cuenta de destino</label><select id="trCta">' . $co . '</select></div>';
    echo '<div class="w6"><label for="trBco">Banco de origen</label><select id="trBco">' . $bo . '</select></div>';
    echo '<div class="w4"><label for="trFec">Fecha</label><input id="trFec" type="date"></div>';
    echo '<div class="w3"><label for="trNro">Nº operación</label><input id="trNro" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w3"><label for="trImp">Importe</label><input id="trImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" data-enter="btnTra" data-enter-si="trNro,trImp"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnTra">Sumar</button></div>';
    echo '</div><table class="cat-det" id="tblTrf"><tbody></tbody></table></div>';

    $po = '';
    foreach ($cfg['planes'] as $p) {
        $po .= '<option value="' . (int)$p['id'] . '">' . coscal_h($p['tarNom'] . ' ' . ($p['cuotas'] <= 1 ? '1 pago' : $p['cuotas'] . ' cuotas')) . '</option>';
    }
    echo '<div class="w6 ccp-medio ccp-tar"><header><strong>Tarjeta</strong><span id="sTar">$ 0,00</span></header>';
    echo '<p class="abm-hint">Cupones de tarjeta (sin recargo). Quedan en la cartera de tarjetas para conciliar.</p><div class="cli-grid">';
    echo '<div class="w8"><label for="tPlan">Tarjeta y plan</label><select id="tPlan">' . $po . '</select></div>';
    echo '<div class="w4"><label for="tImp">Importe</label><input id="tImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w3"><label for="tCup">Cupón</label><input id="tCup" type="text" inputmode="numeric" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w3"><label for="tLote">Lote</label><input id="tLote" type="text" inputmode="numeric" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w3"><label for="tAut">Autorización</label><input id="tAut" type="text" maxlength="20" autocomplete="off" data-enter="btnTar" data-enter-si="tImp,tCup,tLote,tAut"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnTar">Sumar</button></div>';
    echo '</div><table class="cat-det" id="tblTar"><tbody></tbody></table></div>';

    echo '<div class="w6 ccp-medio ccp-ch3"><header><strong>Cheques recibidos</strong><span id="sChe">$ 0,00</span></header>';
    echo '<p class="abm-hint">Cheques de terceros que entrega el cliente. Entran a la cartera.</p><div class="cli-grid">';
    echo '<div class="w6"><label for="chBco">Banco</label><select id="chBco">' . $bo . '</select></div>';
    echo '<div class="w2"><label for="chSuc">Suc.</label><input id="chSuc" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w4"><label for="chCta">Cuenta</label><input id="chCta" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w4"><label for="chNro">Número</label><input id="chNro" type="text" inputmode="numeric" maxlength="8" data-pad="8" placeholder="8 dígitos" autocomplete="off"></div>';
    echo '<div class="w4"><label for="chVto">Vence</label><input id="chVto" type="date"></div>';
    echo '<div class="w4"><label for="chImp">Importe</label><input id="chImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w5"><label for="chTit">Titular</label><input id="chTit" type="text" maxlength="50" autocomplete="off"></div>';
    echo '<div class="w4"><label for="chCuit">CUIT del titular</label><input id="chCuit" type="text" inputmode="numeric" maxlength="13" autocomplete="off" data-enter="btnChe" data-enter-si="chSuc,chCta,chNro,chImp,chTit,chCuit"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnChe">Sumar</button></div>';
    echo '</div><table class="cat-det" id="tblChe"><tbody></tbody></table></div>';

    echo '<div class="w12"><label for="cNota">Observaciones</label><input id="cNota" type="text" maxlength="500" autocomplete="off"></div>';
    echo '<div class="w12"><div class="fe-tot"><p class="fe-tot-note" id="tNota"></p>'
        . '<div><span>Capital</span><strong id="tCap">0,00</strong></div><div><span>Interés</span><strong id="tPun">0,00</strong></div>'
        . '<div><span>A cuenta</span><strong id="tACta">0,00</strong></div><div><span>Retenciones</span><strong id="tRet">0,00</strong></div>'
        . '<div class="ccp-t-efe"><span>Efectivo y otros</span><strong id="tEfe">0,00</strong></div><div class="ccp-t-trf"><span>Transferencias</span><strong id="tTrf">0,00</strong></div>'
        . '<div class="ccp-t-tar"><span>Tarjetas</span><strong id="tTar">0,00</strong></div><div class="ccp-t-ch3"><span>Cheques</span><strong id="tChe">0,00</strong></div>'
        . '<div><span>Medios cargados</span><strong id="tMed">0,00</strong></div><div class="fe-tot-big"><span>Total recibo</span><strong id="tTot">0,00</strong></div></div></div>';
    litoral_cli_sec_close();

    echo '<div id="recErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section>';
    litoral_cc_ui_recibo_doc($pdo);
    echo '</div>';
    echo '<script>window.LIT_CC_COB = ' . json_encode(['planes' => $cfg['planes']], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, num = L.num, r2 = L.r2;
  var PLANES = {}; (window.LIT_CC_COB.planes || []).forEach(function (p) { PLANES[p.id] = p; });
  var editando = false, cli = null, deudas = [], imps = {}, rets = [], cupones = [], cheques = [], transf = [], tasa = 0;
  var CAMPOS = ['cCli','cFec','cACta','cSinAplic','rTipo','rNro','rFec','rImp','mEfe','mOtr','tPlan','tImp','tCup','tLote','tAut',
    'chBco','chSuc','chCta','chNro','chVto','chImp','chTit','chCuit','trCta','trBco','trFec','trNro','trImp','cNota'];
  var BOTONES = ['btnRet','btnResto','btnTar','btnChe','btnTra'];
  L.decimales(document.querySelector('.lit-cc'));
  L.enterSalta($('fichaRec'), 'btnGrabar');

  function setEdit(on) {
    editando = on;
    CAMPOS.concat(BOTONES).forEach(function (id) { $(id).disabled = !on; });
    $('btnAgregar').disabled = on; $('btnGrabar').disabled = !on; $('btnCancelar').disabled = !on;
    pintarDeu(); pintarRet(); pintarMed();
  }
  function limpiar() {
    cli = null; deudas = []; imps = {}; rets = []; cupones = []; cheques = []; transf = []; tasa = 0;
    CAMPOS.forEach(function (id) { var n = $(id); if (n.type === 'checkbox') n.checked = false; else if (n.tagName !== 'SELECT') n.value = ''; });
    ['rTipo','tPlan','chBco','trCta','trBco'].forEach(function (id) { var s = $(id); var o = s.querySelector('option:not([disabled])'); if (o) s.value = o.value; });
    $('cNom').value = ''; $('cSaldo').textContent = ''; $('cTasa').textContent = ''; $('recErr').hidden = true;
    pintarDeu(); pintarRet(); pintarMed();
  }
  function cerrar() { limpiar(); setEdit(false); $('btnAgregar').focus(); }

  // --- cliente y deuda
  function cargarCli(cod) {
    L.getJ('cli&id=' + encodeURIComponent(cod) + '&fecha=' + encodeURIComponent($('cFec').value || L.hoy())).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      cli = d.cli; deudas = d.deudas || []; tasa = d.tasa || 0; imps = {};
      $('cCli').value = cli.cod; $('cNom').value = cli.nom;
      var s = 'Saldo $ ' + money(cli.saldo) + ' (adeuda $ ' + money(cli.deuda) + (cli.favor > 0 ? ', a favor sin aplicar $ ' + money(cli.favor) : '') + ')';
      if (cli.tel) s += ' · Tel. ' + cli.tel;
      $('cSaldo').textContent = s;
      $('cTasa').textContent = cli.cobInt ? (tasa > 0 ? 'Interés punitorio: ' + String(tasa).replace('.', ',') + ' % diario sobre el saldo, desde el vencimiento o el último pago.' : 'El cliente cobra interés pero la tasa está en cero (Tablas Generales › Tasas de interés).')
        : 'Este cliente no tiene interés punitorio (se activa en su ficha).';
      $('chTit').value = ''; $('chCuit').value = ''; proponerTit();
      pintarDeu();
      L.enfocar(document.querySelector('#tblDeu input:not([disabled])') || $('cACta'));
    });
  }
  function cuitCli() { var c = cli ? String(cli.cuit || '').replace(/\D/g, '') : ''; return c.length === 11 ? c : ''; }
  function proponerTit() {
    if (!cli || $('chTit').value.trim()) return;
    $('chTit').value = cli.nom; $('chCuit').value = cuitCli();
  }
  $('chTit').addEventListener('input', function () {
    if (cli && cuitCli() && $('chCuit').value === cuitCli() && $('chTit').value.trim().toUpperCase() !== String(cli.nom).trim().toUpperCase()) $('chCuit').value = '';
  });
  L.buscadorCli($('cCli'), $('suggestCcCli'), cargarCli);
  $('cCli').addEventListener('input', function () { if (cli && $('cCli').value.trim() !== cli.cod) { cli = null; deudas = []; imps = {}; $('cNom').value = ''; $('cSaldo').textContent = ''; pintarDeu(); } });
  $('cFec').addEventListener('change', function () { if (cli) { L.say('Cambió la fecha: se recalcula el interés y se borra lo imputado.'); cargarCli(cli.cod); } });

  function pintarDeu() {
    var tb = $('tblDeu').querySelector('tbody'), sin = $('cSinAplic').checked;
    $('deuCuenta').textContent = deudas.length + (deudas.length === 1 ? ' comprobante' : ' comprobantes');
    if (!deudas.length) { tb.innerHTML = '<tr class="cpr-vacio"><td colspan="9">' + (cli ? 'No tiene comprobantes adeudados.' : 'Elegí un cliente.') + '</td></tr>'; totales(); return; }
    tb.innerHTML = deudas.map(function (r, i) {
      var m = imps[r.id] || { cap: '', pun: '' }, dis = !editando || sin ? ' disabled' : '';
      return '<tr data-i="' + i + '"' + (m.cap || m.pun ? ' class="cc-sel"' : '') + '><td>' + esc(r.cte) + (r.detalle ? ' <small>' + esc(r.detalle) + '</small>' : '') + '</td><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>'
        + esc(L.fechaEs(r.vto)) + '</td><td class="num">' + (r.atraso ? r.atraso + ' d' : '') + '</td><td class="num">' + money(r.saldo) + '</td><td class="num">' + (r.interes ? money(r.interes) : '') + '</td>'
        + '<td class="num"><input type="text" inputmode="decimal" class="fe-num" data-dec data-k="cap" value="' + (m.cap !== '' ? money(m.cap) : '') + '"' + dis + '></td>'
        + '<td class="num"><input type="text" inputmode="decimal" class="fe-num" data-dec data-k="pun" value="' + (m.pun !== '' ? money(m.pun) : '') + '"' + (dis || !r.interes ? ' disabled' : '') + '></td>'
        + '<td class="acc">' + (editando && !sin ? '<button type="button" class="btn ghost btnTodo">Todo</button>' : '') + '</td></tr>';
    }).join('');
    L.decimales(tb);
    totales();
  }
  $('tblDeu').addEventListener('input', function (e) {
    var n = e.target; if (!n.matches('input[data-k]')) return;
    var r = deudas[+n.closest('tr').getAttribute('data-i')], m = imps[r.id] = imps[r.id] || { cap: '', pun: '' };
    m[n.getAttribute('data-k')] = n.value === '' ? '' : num(n.value);
    n.closest('tr').classList.toggle('cc-sel', !!(m.cap || m.pun));
    totales();
  });
  $('tblDeu').addEventListener('change', function (e) {
    var n = e.target; if (!n.matches('input[data-k]')) return;
    var r = deudas[+n.closest('tr').getAttribute('data-i')], m = imps[r.id], k = n.getAttribute('data-k'), max = k === 'cap' ? r.saldo : r.interes;
    if (m && m[k] !== '' && m[k] > max) { m[k] = max; n.value = money(max); L.say((k === 'cap' ? 'El capital' : 'El interés') + ' no puede superar $ ' + money(max) + '.'); totales(); }
  });
  $('tblDeu').addEventListener('click', function (e) {
    var b = e.target.closest('.btnTodo'); if (!b) return;
    var r = deudas[+b.closest('tr').getAttribute('data-i')];
    imps[r.id] = { cap: r.saldo, pun: r.interes || '' };
    pintarDeu();
  });
  $('cSinAplic').addEventListener('change', function () {
    if ($('cSinAplic').checked) imps = {};
    pintarDeu();
  });
  $('cACta').addEventListener('input', totales);

  // --- retenciones
  function pintarRet() {
    var tb = $('tblRet').querySelector('tbody');
    tb.innerHTML = rets.length ? rets.map(function (x, i) {
      return '<tr data-i="' + i + '"><td>' + esc(x.tipo + ' · ' + x.nom) + '</td><td>' + esc(x.nro) + '</td><td>' + esc(L.fechaEs(x.fecha)) + '</td><td class="num">' + money(x.imp)
        + '</td><td class="acc">' + (editando ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
    }).join('') : '<tr class="cpr-vacio"><td colspan="5">Sin retenciones.</td></tr>';
    totales();
  }
  $('btnRet').addEventListener('click', function () {
    var o = $('rTipo').selectedOptions[0], imp = num($('rImp').value), nro = $('rNro').value.trim();
    if (!o || o.disabled) { L.falta($('rTipo'), 'Elegí el tipo de retención.'); return; }
    if (!nro) { L.falta($('rNro'), 'Cargá el número de certificado.'); return; }
    if (imp <= 0) { L.falta($('rImp'), 'El importe de la retención tiene que ser mayor a cero.'); return; }
    rets.push({ tipo: o.value, nom: o.textContent.split(' · ')[1] || o.value, nro: nro, fecha: $('rFec').value || $('cFec').value, imp: r2(imp) });
    $('rNro').value = ''; $('rImp').value = ''; $('rFec').value = '';
    pintarRet(); $('rNro').focus();
  });
  $('tblRet').addEventListener('click', function (e) { var b = e.target.closest('.btnQuitar'); if (b && editando) { rets.splice(+b.closest('tr').getAttribute('data-i'), 1); pintarRet(); } });

  // --- medios
  function pintarMed() {
    $('tblTar').querySelector('tbody').innerHTML = cupones.map(function (c, i) {
      var p = PLANES[c.plan] || {};
      return fila((p.tarNom || '') + ' ' + (p.cuotas > 1 ? p.cuotas + ' cuotas' : '1 pago') + (c.cupon ? ' · cupón ' + c.cupon : ''), c.monto, 'c', i);
    }).join('');
    $('tblChe').querySelector('tbody').innerHTML = cheques.map(function (c, i) { return fila(c.bancoNom + ' nº ' + c.nro + ' vto. ' + L.fechaEs(c.vto) + ' · ' + c.titular, c.importe, 'h', i); }).join('');
    $('tblTrf').querySelector('tbody').innerHTML = transf.map(function (t, i) { return fila((t.cuentaNom || 'sin cuenta') + (t.nro ? ' · op. ' + t.nro : ''), t.importe, 't', i); }).join('');
    totales();
  }
  function fila(d, imp, k, i) {
    return '<tr data-k="' + k + '" data-i="' + i + '"><td>' + esc(d) + '</td><td class="num">' + money(imp) + '</td><td class="acc">'
      + (editando ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
  }
  ['tblTar', 'tblChe', 'tblTrf'].forEach(function (id) {
    $(id).addEventListener('click', function (e) {
      var b = e.target.closest('.btnQuitar'); if (!b || !editando) return;
      var tr = b.closest('tr'), i = +tr.getAttribute('data-i'), k = tr.getAttribute('data-k');
      (k === 'c' ? cupones : k === 'h' ? cheques : transf).splice(i, 1); pintarMed();
    });
  });
  $('btnTar').addEventListener('click', function () {
    var imp = num($('tImp').value);
    if (!$('tPlan').value) { L.falta(null, 'No hay planes de tarjeta (Tablas Generales › Tarjetas).'); return; }
    if (imp <= 0) { L.falta($('tImp'), 'El importe de la tarjeta tiene que ser mayor a cero.'); return; }
    cupones.push({ plan: +$('tPlan').value, monto: r2(imp), cupon: $('tCup').value.trim(), lote: $('tLote').value.trim(), auto: $('tAut').value.trim() });
    ['tImp','tCup','tLote','tAut'].forEach(function (id) { $(id).value = ''; });
    pintarMed(); $('tPlan').focus();
  });
  $('btnChe').addEventListener('click', function () {
    var o = $('chBco').selectedOptions[0], imp = num($('chImp').value), msgs = [], bad = null;
    function m(id, t) { msgs.push(t); if (!bad) bad = $(id); }
    if (!$('chBco').value) m('chBco', 'Elegí el banco del cheque.');
    if (!$('chCta').value.trim()) m('chCta', 'Falta la cuenta del cheque.');
    var nro = $('chNro').value.replace(/\D/g, '');
    if (!nro || nro.length > 8 || !+nro) m('chNro', 'El número del cheque son 8 dígitos.');
    nro = nro.padStart(8, '0');
    if (!$('chVto').value) m('chVto', 'Falta el vencimiento del cheque.');
    if (imp <= 0) m('chImp', 'El importe del cheque tiene que ser mayor a cero.');
    if (!$('chTit').value.trim()) m('chTit', 'Falta el titular del cheque.');
    var cuit = $('chCuit').value.replace(/\D/g, '');
    if (cuit && !L.cuitOk(cuit)) m('chCuit', 'El CUIT del titular no es válido.');
    if (cheques.some(function (c) { return c.banco === $('chBco').value && c.cuenta === $('chCta').value.trim() && c.nro === nro; })) m('chNro', 'Ese cheque ya está cargado.');
    if (msgs.length) { L.falta(bad, 'Revisá el cheque:\n- ' + msgs.join('\n- ')); return; }
    cheques.push({ banco: $('chBco').value, bancoNom: o.textContent.replace(/^[^·]*·\s*/, ''), suc: $('chSuc').value.trim(), cuenta: $('chCta').value.trim(), nro: nro,
      vto: $('chVto').value, importe: r2(imp), titular: $('chTit').value.trim(), cuit: cuit });
    ['chSuc','chCta','chNro','chVto','chImp','chTit','chCuit'].forEach(function (id) { $(id).value = ''; });
    proponerTit();
    pintarMed(); $('chBco').focus();
  });
  $('btnTra').addEventListener('click', function () {
    var imp = num($('trImp').value);
    if (imp <= 0) { L.falta($('trImp'), 'El importe de la transferencia tiene que ser mayor a cero.'); return; }
    var c = $('trCta').selectedOptions[0];
    transf.push({ cuenta: +$('trCta').value, cuentaNom: +$('trCta').value ? c.textContent : '', banco: $('trBco').value, fecha: $('trFec').value, nro: $('trNro').value.trim(), importe: r2(imp) });
    ['trFec','trNro','trImp'].forEach(function (id) { $(id).value = ''; });
    pintarMed(); $('trCta').focus();
  });
  ['mEfe','mOtr'].forEach(function (id) { $(id).addEventListener('input', totales); });

  function calc() {
    var cap = 0, pun = 0;
    Object.keys(imps).forEach(function (k) { cap += num(imps[k].cap); pun += num(imps[k].pun); });
    cap = r2(cap); pun = r2(pun);
    var acta = r2(num($('cACta').value)), tot = r2(cap + pun + acta), ret = r2(rets.reduce(function (a, x) { return a + x.imp; }, 0));
    var tar = r2(cupones.reduce(function (a, c) { return a + c.monto; }, 0)), che = r2(cheques.reduce(function (a, c) { return a + c.importe; }, 0));
    var trf = r2(transf.reduce(function (a, t) { return a + t.importe; }, 0)), efe = r2(num($('mEfe').value) + num($('mOtr').value));
    var otros = r2(tar + che + trf);
    var med = r2(efe + otros);
    return { cap: cap, pun: pun, acta: acta, tot: tot, ret: ret, aCobrar: r2(tot - ret), med: med, otros: otros, efe: efe, tar: tar, che: che, trf: trf };
  }
  function totales() {
    var c = calc();
    var sal = deudas.reduce(function (a, r) { return a + r.saldo; }, 0), it = deudas.reduce(function (a, r) { return a + (r.interes || 0); }, 0);
    $('fSal').textContent = money(sal); $('fInt').textContent = money(it); $('fCap').textContent = money(c.cap); $('fPun').textContent = money(c.pun);
    $('tCap').textContent = money(c.cap); $('tPun').textContent = money(c.pun); $('tACta').textContent = money(c.acta); $('tRet').textContent = money(c.ret);
    $('tMed').textContent = money(c.med); $('tTot').textContent = money(c.tot);
    [['Efe', c.efe], ['Trf', c.trf], ['Tar', c.tar], ['Che', c.che]].forEach(function (x) { $('s' + x[0]).textContent = '$ ' + money(x[1]); $('t' + x[0]).textContent = money(x[1]); });
    var dif = r2(c.aCobrar - c.med);
    $('mHint').innerHTML = c.tot <= 0 ? 'Imputá facturas o cargá un importe a cuenta para ver cuánto hay que cobrar.'
      : 'A cobrar en medios: <b>$ ' + money(c.aCobrar) + '</b>' + (c.ret ? ' (total del recibo menos retenciones)' : '') + (Math.abs(dif) < 0.005 ? ' · cierra.' : dif > 0 ? ' · faltan <b>$ ' + money(dif) + '</b>.' : ' · sobran <b>$ ' + money(-dif) + '</b>.');
    var n = $('tNota');
    n.className = 'fe-tot-note ' + (Math.abs(dif) < 0.005 ? 'cc-ok' : 'cc-falta');
    n.textContent = c.tot <= 0 ? '' : Math.abs(dif) < 0.005 ? 'Los medios cierran con el total.' : dif > 0 ? 'Faltan $ ' + money(dif) + ' en medios.' : 'Sobran $ ' + money(-dif) + ' en medios.';
  }
  $('btnResto').addEventListener('click', function () {
    var c = calc(), resto = r2(c.aCobrar - num($('mOtr').value) - c.otros);
    if (resto < 0) { L.say('Los otros medios ya superan lo que hay que cobrar.'); return; }
    $('mEfe').value = resto ? money(resto) : ''; totales();
  });

  // --- acciones
  $('btnAgregar').addEventListener('click', function () {
    limpiar(); setEdit(true); $('cFec').value = L.hoy(); $('cCli').focus();
  });
  $('btnCancelar').addEventListener('click', function () {
    if ((cli || rets.length || cupones.length || cheques.length || transf.length) && !window.confirm('¿Descartar el recibo?')) return;
    cerrar();
  });
  $('btnGrabar').addEventListener('click', function () {
    var c = calc(), msgs = [];
    if (!cli) msgs.push('Elegí el cliente.');
    if (!$('cFec').value) msgs.push('Cargá la fecha.');
    if (c.tot <= 0) msgs.push('El recibo no tiene importe: imputá facturas o cargá un importe a cuenta.');
    if (c.ret > c.tot + 0.005) msgs.push('Las retenciones superan el total del recibo.');
    if (Math.abs(c.aCobrar - c.med) > 0.005) msgs.push('Los medios ($ ' + money(c.med) + ') tienen que sumar $ ' + money(c.aCobrar) + '.');
    if (msgs.length) { L.errores($('recErr'), msgs); return; }
    $('recErr').hidden = true;
    var lista = [];
    Object.keys(imps).forEach(function (k) { var m = imps[k]; if (num(m.cap) || num(m.pun)) lista.push({ id: +k, cap: num(m.cap), pun: num(m.pun) }); });
    var v = {
      cli: cli.cod, fecha: $('cFec').value, imps: lista, aCuenta: c.acta, sinAplic: $('cSinAplic').checked, nota: $('cNota').value,
      rets: rets.map(function (x) { return { tipo: x.tipo, nro: x.nro, fecha: x.fecha, imp: x.imp }; }),
      pago: { efectivo: num($('mEfe').value), otros: num($('mOtr').value), ctacte: 0, cupones: cupones, cheques: cheques, transf: transf }
    };
    var txt = '¿Grabar el recibo de ' + cli.nom + ' por $ ' + money(c.tot) + '?\n\n'
      + (lista.length ? 'Cancela ' + lista.length + ' comprobante(s): capital $ ' + money(c.cap) + (c.pun ? ' + interés $ ' + money(c.pun) : '') + '.\n' : '')
      + (c.acta ? 'Quedan $ ' + money(c.acta) + ' a cuenta.\n' : '') + (c.ret ? 'Retenciones $ ' + money(c.ret) + '.\n' : '');
    if (!window.confirm(txt)) return;
    $('btnGrabar').disabled = true;
    L.postJ('grabar', { values: v }).then(function (d) {
      if (!d.ok) { L.errores($('recErr'), [d.error || 'No se pudo grabar.']); $('btnGrabar').disabled = false; return; }
      L.say(d.msg);
      cerrar();
      if (window.confirm(d.msg + '\n\n¿Imprimir el recibo?')) L.imprimirRecibo(d.id);
    }).catch(function () { L.errores($('recErr'), ['No se pudo grabar (conexión).']); $('btnGrabar').disabled = false; });
  });

  limpiar();
  setEdit(false);
  $('btnAgregar').focus();
})();
</script>
JS;
}

// ---------- Recibos emitidos (ver, imprimir, anular) ----------

function litoral_cc_ui_recibos(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc">';
    echo '<p class="abm-hint no-print">Recibos de cuenta corriente. Al anular uno se revierte todo lo que generó: las facturas vuelven a quedar adeudadas, '
        . 'la caja recibe un contraasiento con fecha de hoy, se borran los cupones, cheques y transferencias que entraron con él y sus retenciones. '
        . 'No se puede si algún cupón ya se cobró, algún cheque ya salió de cartera o alguna transferencia está conciliada.</p>';
    echo '<section class="abm-ficha no-print" id="fichaBus">';
    litoral_cli_sec_open('Buscar recibos');
    echo '<div class="w2"><label for="bDes">Desde</label><input id="bDes" type="date" value="' . date('Y-m-01') . '"></div>';
    echo '<div class="w2"><label for="bHas">Hasta</label><input id="bHas" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w4"><label for="cCli">Cliente</label><div class="live-search"><input id="cCli" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo">'
        . '<div id="suggestCcCli" class="suggest" hidden></div></div></div>';
    echo '<div class="w2"><label for="bNro">Número</label><input id="bNro" type="text" maxlength="13" autocomplete="off" inputmode="numeric" placeholder="Nro. recibo" data-enter="btnBuscar"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnBuscar">Buscar</button></div>';
    echo '<div class="w12"><small id="bAyuda">Con cliente o número elegido se listan todos sus recibos, sin importar las fechas.</small></div>';
    echo '<div class="w12"><strong id="tblTit">Últimos 5 recibos</strong></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblLista"><thead><tr><th>Fecha</th><th>Recibo<th>Cliente</th><th>Usuario</th>'
        . '<th class="num">Total</th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w12" id="recVer" hidden></div>';
    litoral_cli_sec_close();
    echo '</section>';
    litoral_cc_ui_recibo_doc($pdo);
    echo '</div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money;
  var lista = [], selCli = '';
  function buscar(ultimos) {
    ultimos = ultimos === true;
    var cli = selCli || ($('cCli').value.trim().match(/^\d+$/) ? $('cCli').value.trim() : ''), nro = $('bNro').value.replace(/\D/g, '');
    return L.getJ('lista&desde=' + encodeURIComponent($('bDes').value) + '&hasta=' + encodeURIComponent($('bHas').value) + '&cli=' + encodeURIComponent(cli) + '&nro=' + encodeURIComponent(nro) + (ultimos ? '&ultimos=1' : '')).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      lista = d.rows || [];
      $('recVer').hidden = true;
      $('tblTit').textContent = ultimos ? 'Últimos 5 recibos' : (cli || nro ? 'Recibos encontrados' : 'Recibos del ' + L.fechaEs($('bDes').value) + ' al ' + L.fechaEs($('bHas').value)) + ' (' + lista.length + ')';
      $('tblLista').querySelector('tbody').innerHTML = lista.length ? lista.map(function (r, i) {
        return '<tr class="iva-row" tabindex="0" data-i="' + i + '"><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(r.nro) + '</td><td>' + esc(r.cli) + '</td><td>' + esc(r.usuario)
          + '</td><td class="num"><strong>' + money(r.total) + '</strong></td></tr>';
      }).join('') : '<tr><td colspan="5">' + (ultimos ? 'Todavía no hay recibos.' : cli ? 'Ese cliente no tiene recibos' + (nro ? ' con ese número.' : '.') : nro ? 'No hay recibos con ese número.' : 'No hay recibos en ese período.') + '</td></tr>';
    });
  }
  L.buscadorCli($('cCli'), $('suggestCcCli'), function (cod) { selCli = cod; $('cCli').value = cod; buscar().then(function () { var tr = $('tblLista').querySelector('.iva-row'); if (tr) tr.focus(); else L.enfocar($('bNro')); }); });
  $('cCli').addEventListener('input', function () { selCli = ''; });
  function ver(r, tr) {
    document.querySelectorAll('#tblLista .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
    tr.classList.add('is-sel');
    L.getJ('ver&id=' + r.id).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      var x = d.row, h = '<div class="cpr-ver"><h4>' + esc('Recibo ' + x.nro + ' · ' + x.cli.nom + ' · ' + L.fechaEs(x.fecha)) + '</h4>';
      if (x.imps.length) {
        h += '<table class="cat-det"><thead><tr><th>Comprobante</th><th>Fecha</th><th class="num">Capital</th><th class="num">Interés</th><th class="num">Saldo hoy</th></tr></thead><tbody>'
          + x.imps.map(function (i) { return '<tr><td>' + esc(i.cte) + (i.aplic ? ' <small>(aplicado después desde el a cuenta)</small>' : '') + '</td><td>' + esc(L.fechaEs(i.fecha)) + '</td><td class="num">' + money(i.cap)
            + '</td><td class="num">' + (i.pun ? money(i.pun) : '') + '</td><td class="num">' + money(i.saldo) + '</td></tr>'; }).join('') + '</tbody></table>';
      }
      var p = [];
      if (x.aCuenta > 0.004) p.push('A cuenta $ ' + money(x.aCuenta) + (x.faltaAplicar > 0.004 ? ' (sin aplicar $ ' + money(x.faltaAplicar) + ')' : ' (ya aplicado)'));
      if (x.retenciones > 0.004) p.push('Retenciones $ ' + money(x.retenciones) + ': ' + x.rets.map(function (t) { return t.nom + (t.nro ? ' cert. ' + t.nro : '') + ' $ ' + money(t.imp); }).join(', '));
      if (x.pagos.length) p.push('Medios: ' + x.pagos.map(function (m) { return m.nom + ' $ ' + money(m.imp); }).join(', '));
      p.forEach(function (t) { h += '<p>' + esc(t) + '</p>'; });
      if (x.nota) h += '<p>Obs.: ' + esc(x.nota) + '</p>';
      h += '<p><strong>Total $ ' + money(x.total) + '</strong></p>';
      h += '<div class="form-actions"><button type="button" class="btn secondary" id="btnImp">Imprimir</button><button type="button" class="btn ghost" id="btnAnular">Anular este recibo</button></div></div>';
      $('recVer').innerHTML = h; $('recVer').hidden = false;
      $('btnImp').addEventListener('click', function () { L.imprimirRecibo(x.id); });
      $('btnAnular').addEventListener('click', function () {
        if (!window.confirm('¿Anular el recibo ' + x.nro + ' de ' + x.cli.nom + ' por $ ' + money(x.total) + '?\n\nLas facturas vuelven a quedar adeudadas, la caja recibe el contraasiento con fecha de hoy '
          + 'y se borran los cupones, cheques, transferencias y retenciones del recibo.')) return;
        L.postJ('anular', { id: x.id }).then(function (res) { (res.ok ? L.say(res.msg) : window.alert(res.error)); if (res.ok) buscar(/^Últimos/.test($('tblTit').textContent)); });
      });
    });
  }
  $('tblLista').addEventListener('click', function (e) { var tr = e.target.closest('.iva-row'); if (tr) ver(lista[+tr.getAttribute('data-i')], tr); });
  $('tblLista').addEventListener('keydown', function (e) { var tr = e.target.closest('.iva-row'); if (tr && e.key === 'Enter') { e.preventDefault(); tr.click(); } });
  $('btnBuscar').addEventListener('click', function () { buscar(); });
  L.enterSalta($('fichaBus'), 'btnBuscar');
  buscar(true);
  $('cCli').focus();
})();
</script>
JS;
}

// ---------- Aplicar saldos a favor ----------

function litoral_cc_ui_aplicar(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc">';
    echo '<p class="abm-hint">Imputa lo que el cliente tiene a favor contra sus facturas pendientes. '
        . '<strong>1.</strong> Tildá un comprobante a favor a la izquierda. <strong>2.</strong> Tildá las facturas de la derecha: cada una toma lo que alcance, en el orden en que las tildás. '
        . '<strong>3.</strong> Grabar.</p>';
    echo '<section class="abm-ficha" id="fichaApl">';
    litoral_cc_ui_cli_sec('Cliente');
    echo '<div class="imp-bar">'
        . '<div class="imp-kpi k-favor"><small>A aplicar</small><strong id="kFavor">0,00</strong></div>'
        . '<div class="imp-kpi k-imp"><small>Imputado</small><strong id="kImp">0,00</strong></div>'
        . '<div class="imp-kpi k-falta"><small>X aplicar</small><strong id="kFalta">0,00</strong></div></div>';
    echo '<div class="imp-cols">';
    echo '<div class="imp-pan p-favor"><h4><span>1 · A favor del cliente (tildá uno)</span></h4><div class="imp-scroll"><table id="tblCre"><thead><tr><th></th><th>Comprobante</th><th>Fecha</th>'
        . '<th class="num">Importe</th><th class="num">Saldo</th></tr></thead><tbody></tbody><tfoot><tr><td colspan="4">Saldo a favor</td><td class="num" id="fFavor">0,00</td></tr></tfoot></table></div></div>';
    echo '<div class="imp-pan p-deu"><h4><span>2 · Facturas pendientes (tildá hasta cubrir)</span></h4><div class="imp-scroll"><table id="tblDeu"><thead><tr><th></th><th>Comprobante</th><th>Fecha</th><th>Vence</th>'
        . '<th class="num">Debe</th><th class="num">Saldo</th><th class="num">Imputa</th></tr></thead><tbody></tbody><tfoot><tr><td colspan="5">Pendientes</td><td class="num" id="fPend">0,00</td>'
        . '<td class="num" id="fApl">0,00</td></tr></tfoot></table></div></div>';
    echo '</div>';
    echo '<div id="aplErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnAplicar" disabled>Grabar</button><button type="button" class="btn ghost" id="btnCancelar">Cancelar</button></div>';
    echo '</section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, r2 = L.r2;
  var cli = null, cre = [], deu = [], src = null, orden = [], imp = {};
  function cargar(cod) {
    L.getJ('cli&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      cli = d.cli; cre = d.creditos || []; deu = d.deudas || []; orden = []; imp = {};
      src = cre.length === 1 ? cre[0].id : null;
      $('cCli').value = cli.cod; $('cNom').value = cli.nom;
      $('cSaldo').textContent = 'Saldo $ ' + money(cli.saldo) + ' · adeuda $ ' + money(cli.deuda) + ' · a favor sin aplicar $ ' + money(cli.favor);
      pintar();
      var f = document.querySelector(src ? '#tblDeu input' : '#tblCre input');
      if (f) f.focus();
    });
  }
  L.buscadorCli($('cCli'), $('suggestCcCli'), cargar);
  function srcRow() { return cre.filter(function (c) { return c.id === src; })[0] || null; }
  // Reparte el comprobante a favor entre las facturas tildadas, en el orden en que se tildaron.
  function repartir() {
    var s = srcRow(), resto = s ? s.favor : 0;
    imp = {};
    orden.forEach(function (id) {
      var r = deu.filter(function (x) { return x.id === id; })[0], x = r ? r2(Math.min(r.saldo, resto)) : 0;
      if (x > 0) { imp[id] = x; resto = r2(resto - x); }
    });
    orden = orden.filter(function (id) { return imp[id] > 0; });
  }
  function totalImp() { return r2(orden.reduce(function (a, id) { return a + imp[id]; }, 0)); }
  function pintar() {
    repartir();
    $('tblCre').querySelector('tbody').innerHTML = cre.length ? cre.map(function (c, i) {
      var on = c.id === src;
      return '<tr class="fila' + (on ? ' on' : '') + '" data-i="' + i + '"><td><input type="checkbox"' + (on ? ' checked' : '') + ' aria-label="Elegir ' + esc(c.cte) + '"></td><td>' + esc(c.cte)
        + (c.detalle ? ' <small>' + esc(c.detalle) + '</small>' : '') + '</td><td>' + esc(L.fechaEs(c.fecha)) + '</td><td class="num">' + money(c.importe) + '</td><td class="num"><strong>' + money(c.favor) + '</strong></td></tr>';
    }).join('') : '<tr><td colspan="5" class="imp-vacio">' + (cli ? 'No tiene comprobantes a favor.' : 'Elegí un cliente.') + '</td></tr>';
    var falta = r2((srcRow() ? srcRow().favor : 0) - totalImp());
    $('tblDeu').querySelector('tbody').innerHTML = deu.length ? deu.map(function (r, i) {
      var on = imp[r.id] > 0, bloq = !src || (!on && falta <= 0.005);
      return '<tr class="fila' + (on ? ' on' : '') + (bloq ? ' off' : '') + '" data-i="' + i + '"><td><input type="checkbox"' + (on ? ' checked' : '') + (bloq ? ' disabled' : '') + ' aria-label="Imputar ' + esc(r.cte) + '"></td>'
        + '<td>' + esc(r.cte) + '</td><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(L.fechaEs(r.vto)) + '</td>'
        + '<td class="num">' + money(r.importe) + '</td><td class="num">' + money(r.saldo) + '</td><td class="num"><strong>' + (on ? money(imp[r.id]) : '') + '</strong></td></tr>';
    }).join('') : '<tr><td colspan="7" class="imp-vacio">' + (cli ? 'No tiene facturas pendientes.' : '') + '</td></tr>';
    $('fFavor').textContent = money(cre.reduce(function (a, c) { return a + c.favor; }, 0));
    $('fPend').textContent = money(deu.reduce(function (a, r) { return a + r.saldo; }, 0));
    var t = totalImp();
    $('fApl').textContent = money(t);
    $('kFavor').textContent = money(srcRow() ? srcRow().favor : 0); $('kImp').textContent = money(t); $('kFalta').textContent = money(falta);
    $('btnAplicar').disabled = !src || t <= 0;
  }
  function foco(tabla, i) { var n = document.querySelector('#' + tabla + ' tr.fila[data-i="' + i + '"] input'); if (n && !n.disabled) n.focus(); }
  function elegirSrc(i) {
    var id = cre[i].id;
    src = src === id ? null : id; orden = []; $('aplErr').hidden = true; pintar();
    if (src) { var f = document.querySelector('#tblDeu input:not([disabled])'); if (f) f.focus(); } else foco('tblCre', i);
  }
  function alternar(i) {
    if (!src) { L.say('Primero tildá el comprobante a favor (izquierda).'); return; }
    var id = deu[i].id, k = orden.indexOf(id);
    if (k >= 0) orden.splice(k, 1); else orden.push(id);
    pintar(); foco('tblDeu', i);
  }
  // Clic en la fila o en el tilde; Enter o espacio sobre el tilde.
  [['tblCre', elegirSrc], ['tblDeu', alternar]].forEach(function (p) {
    var t = $(p[0]);
    t.addEventListener('click', function (e) {
      var tr = e.target.closest('tr.fila'); if (!tr) return;
      if (e.target.tagName === 'INPUT') e.preventDefault();
      var cb = tr.querySelector('input'); if (cb && cb.disabled) return;
      p[1](+tr.getAttribute('data-i'));
    });
    t.addEventListener('keydown', function (e) {
      var tr = e.target.closest('tr.fila'); if (!tr) return;
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); p[1](+tr.getAttribute('data-i')); }
      else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        var n = e.key === 'ArrowDown' ? tr.nextElementSibling : tr.previousElementSibling;
        while (n && n.querySelector('input:disabled')) n = e.key === 'ArrowDown' ? n.nextElementSibling : n.previousElementSibling;
        if (n) n.querySelector('input').focus();
      }
    });
  });
  function limpiar() {
    cli = null; cre = []; deu = []; src = null; orden = [];
    $('cCli').value = ''; $('cNom').value = ''; $('cSaldo').textContent = ''; $('aplErr').hidden = true;
    pintar(); $('cCli').focus();
  }
  $('btnCancelar').addEventListener('click', limpiar);
  $('btnAplicar').addEventListener('click', function () {
    var s = srcRow(), lista = orden.map(function (id) { return { id: id, imp: imp[id] }; }), t = totalImp();
    if (!s || t <= 0) { L.errores($('aplErr'), ['Tildá un comprobante a favor y al menos una factura.']); return; }
    $('aplErr').hidden = true;
    if (!window.confirm('¿Imputar $ ' + money(t) + ' de ' + s.cte + ' a ' + lista.length + ' factura(s)?')) return;
    L.bloq($('btnAplicar'), L.postJ('aplicar', { values: { src: s.id, imps: lista } })).then(function (d) {
      if (!d.ok) { L.errores($('aplErr'), [d.error]); return; }
      L.say(d.msg); limpiar();
    });
  });
  pintar();
  $('cCli').focus();
})();
</script>
JS;
}

// ---------- Movimientos manuales ----------

function litoral_cc_ui_abm(PDO $pdo)
{
    $tals = litoral_cc_tals_abm($pdo);
    echo '<div class="cli-abm lit-cc">';
    echo '<p class="abm-hint">Registrar cta cte clientes: débitos que se cargan a mano (saldos iniciales, ajustes, comprobantes en papel) o, tildando Nota de crédito, '
        . 'importes a favor del cliente. No mueven caja ni IVA ni avanzan el talonario. Un débito queda adeudado hasta que se cobre con recibo; un crédito queda a favor hasta que se aplique.</p>';
    echo '<section class="abm-ficha" id="fichaAbm">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_cli_sec_open('Registrar cta cte clientes');
    echo '<div class="w2"><label for="aFec">Fecha <span class="req">*</span></label><input id="aFec" type="date"></div>';
    echo '<div class="w10"></div>';
    echo '<div class="w4">';
    litoral_cli_lbl('cCli', 'Cliente', true);
    echo '<div class="live-search"><input id="cCli" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo">'
        . '<div id="suggestCcCli" class="suggest" hidden></div></div></div>';
    echo '<div class="w6"><label for="cNom">Razón social</label><input id="cNom" type="text" readonly tabindex="-1"></div>';
    echo '<p class="abm-hint w12" id="cSaldo"></p>';
    $to = '';
    foreach ($tals as $t) {
        $to .= '<option value="' . coscal_h($t['cod']) . '" data-letra="' . coscal_h($t['letra']) . '" data-pv="' . coscal_h($t['pv']) . '">' . coscal_h($t['cod'] . ' · ' . $t['des']) . '</option>';
    }
    echo '<div class="w3"><label for="aTal">Talonario <span class="req">*</span></label><select id="aTal">' . $to . '</select></div>';
    echo '<div class="w1"><label for="aLet">Letra <span class="req">*</span></label><input id="aLet" type="text" maxlength="1" autocomplete="off"></div>';
    echo '<div class="w1"><label for="aPv">P. venta <span class="req">*</span></label><input id="aPv" type="text" inputmode="numeric" maxlength="4" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="aNro">Número <span class="req">*</span></label><input id="aNro" type="text" inputmode="numeric" maxlength="8" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="aImp">Importe <span class="req">*</span></label><input id="aImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w10"><label for="aDet">Detalle <span class="req">*</span></label><input id="aDet" type="text" maxlength="50" autocomplete="off" placeholder="Ej.: saldo inicial, ajuste por diferencia de precio"></div>';
    echo '<div class="w12"><label class="check"><input type="checkbox" id="aNc"> Nota de crédito (queda a favor del cliente)</label></div>';
    litoral_cli_sec_close();
    echo '<div id="abmErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div>';
    echo '</section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, num = L.num;
  var editando = false, cli = null;
  var CAMPOS = ['aFec','cCli','aTal','aLet','aPv','aNro','aImp','aDet','aNc'];
  L.decimales(document.querySelector('.lit-cc'));
  function setEdit(on) {
    editando = on;
    CAMPOS.forEach(function (id) { $(id).disabled = !on; });
    $('btnAgregar').disabled = on; $('btnGrabar').disabled = !on; $('btnCancelar').disabled = !on;
  }
  function limpiar() {
    ['aFec','cCli','cNom','aLet','aPv','aNro','aImp','aDet'].forEach(function (id) { $(id).value = ''; });
    $('aNc').checked = false; $('aTal').selectedIndex = 0; $('cSaldo').textContent = ''; $('abmErr').hidden = true; cli = null;
  }
  function cerrar() { limpiar(); setEdit(false); $('btnAgregar').focus(); }
  function sugerirNro() {
    if (!$('aTal').value || !$('aPv').value) return;
    L.getJ('sig&tal=' + encodeURIComponent($('aTal').value) + '&pv=' + encodeURIComponent(L.pad($('aPv').value.replace(/\D/g, ''), 4))).then(function (d) { if (d.ok && editando) $('aNro').value = d.nro; });
  }
  function talCambio() {
    var o = $('aTal').selectedOptions[0]; if (!o) return;
    $('aLet').value = o.getAttribute('data-letra'); $('aPv').value = o.getAttribute('data-pv');
    sugerirNro();
  }
  function cargar(cod) {
    L.getJ('cli&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      cli = d.cli;
      $('cCli').value = cli.cod; $('cNom').value = cli.nom;
      $('cSaldo').textContent = 'Saldo $ ' + money(cli.saldo) + ' · adeuda $ ' + money(cli.deuda) + ' · a favor sin aplicar $ ' + money(cli.favor);
      if (editando) L.siguiente($('cCli'));
    });
  }
  L.buscadorCli($('cCli'), $('suggestCcCli'), cargar);
  L.enterSalta($('fichaAbm'), 'btnGrabar');
  $('cCli').addEventListener('input', function () { if (cli && $('cCli').value.trim() !== cli.cod) { cli = null; $('cNom').value = ''; $('cSaldo').textContent = ''; } });
  $('aTal').addEventListener('change', talCambio);
  $('aLet').addEventListener('input', function () { $('aLet').value = $('aLet').value.toUpperCase().replace(/[^ABCX]/g, ''); });
  $('aPv').addEventListener('change', function () { if ($('aPv').value) { $('aPv').value = L.pad($('aPv').value.replace(/\D/g, ''), 4); sugerirNro(); } });
  $('aNro').addEventListener('blur', function () { if ($('aNro').value) $('aNro').value = L.pad($('aNro').value.replace(/\D/g, ''), 8); });
  $('btnAgregar').addEventListener('click', function () {
    limpiar(); setEdit(true); $('aFec').value = L.hoy(); talCambio(); L.enfocar($('aFec'));
  });
  $('btnCancelar').addEventListener('click', cerrar);
  $('btnGrabar').addEventListener('click', function () {
    var msgs = [], bad = [];
    function f(id, m) { msgs.push(m); bad.push(id); }
    if (!$('aFec').value) f('aFec', 'Cargá la fecha.');
    if (!cli) f('cCli', 'Elegí el cliente.');
    if (!$('aTal').value) f('aTal', 'Elegí el talonario.');
    if (!$('aLet').value) f('aLet', 'Cargá la letra (A, B, C o X).');
    if (!+$('aPv').value.replace(/\D/g, '')) f('aPv', 'Cargá el punto de venta.');
    if (!+$('aNro').value.replace(/\D/g, '')) f('aNro', 'Cargá el número.');
    if (num($('aImp').value) <= 0) f('aImp', 'El importe tiene que ser mayor a cero.');
    if (!$('aDet').value.trim()) f('aDet', 'Cargá el detalle.');
    if (msgs.length) { L.errores($('abmErr'), msgs, bad); return; }
    var nc = $('aNc').checked;
    if (!window.confirm('¿Grabar ' + (nc ? 'una nota de crédito (a favor del cliente)' : 'un débito') + ' de $ ' + money(num($('aImp').value)) + ' en la cuenta de ' + cli.nom + '?')) return;
    L.bloq($('btnGrabar'), L.postJ('grabar', { values: { cli: cli.cod, tipo: nc ? 'C' : 'D', tal: $('aTal').value, letra: $('aLet').value, pv: $('aPv').value, nro: $('aNro').value, fecha: $('aFec').value,
      imp: num($('aImp').value), detalle: $('aDet').value } })).then(function (d) {
      if (!d.ok) { L.errores($('abmErr'), [d.error]); return; }
      L.say(d.msg); cerrar();
    });
  });
  limpiar(); setEdit(false);
  $('btnAgregar').focus();
})();
</script>
JS;
}

// ---------- Informes ----------

function litoral_cc_ui_inf(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-inf">';
    echo '<p class="abm-hint no-print">Movimientos de un cliente con saldo anterior, comprobantes pendientes de un cliente (con días de atraso e interés), '
        . 'o el resumen de saldos de todos los clientes con mora y último pago.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Informe');
    echo '<div class="w4"><label for="fTipo">Informe</label><select id="fTipo"><option value="mov">Movimientos de un cliente</option>'
        . '<option value="saldos">Comprobantes pendientes de un cliente</option><option value="resumen">Resumen de saldos (todos los clientes)</option></select></div>';
    echo '<div class="w4 fCli">';
    litoral_cli_lbl('cCli', 'Cliente', true);
    echo '<div class="live-search"><input id="cCli" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo"><div id="suggestCcCli" class="suggest" hidden></div></div></div>';
    echo '<div class="w4 fCli"><label for="cNom">Razón social</label><input id="cNom" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w2 fMov"><label for="fDes">Desde</label><input id="fDes" type="date" value="' . date('Y-01-01') . '"></div>';
    echo '<div class="w2 fMov"><label for="fHas">Hasta</label><input id="fHas" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w2 fAl"><label for="fAl">Interés y mora al</label><input id="fAl" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w3 fRes"><label for="fOrd">Ordenar por</label><select id="fOrd"><option value="nom">Nombre</option><option value="saldo">Saldo (mayor primero)</option>'
        . '<option value="mora">Mora (más atrasado primero)</option></select></div>';
    echo '<div class="w3 fRes chk-end"><label class="check"><input type="checkbox" id="fVenc"> Solo con deuda vencida</label></div>';
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnVer">Ver informe</button><button type="button" class="btn secondary" id="btnPrint">Imprimir</button></div>';
    echo '</section>';
    echo '<article class="coscal-rpt lit-rpt lit-iva-rpt" id="rptDoc" hidden>';
    $h = litoral_rpt_head($pdo, 'Cuenta corriente', 'Informe', '<p id="rptPer"></p><p id="rptEmitido"></p>');
    echo str_replace('<strong>Informe</strong>', '<strong id="rptTit">Informe</strong>', $h);
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div></article></div>';
    echo '<script>window.LIT_CC_INF = ' . json_encode(['usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, C = window.LIT_CC_INF;
  var cli = null, ocupado = false;
  function td(v, cls) { return '<td class="num' + (cls ? ' ' + cls : '') + '">' + v + '</td>'; }
  function m0(n) { return n ? money(n) : ''; }
  function err(t) { var b = $('infErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }
  function tipoCambio() {
    var t = $('fTipo').value;
    document.querySelectorAll('.fCli').forEach(function (n) { n.hidden = t === 'resumen'; });
    document.querySelectorAll('.fMov').forEach(function (n) { n.hidden = t !== 'mov'; });
    document.querySelectorAll('.fAl').forEach(function (n) { n.hidden = t === 'mov'; });
    document.querySelectorAll('.fRes').forEach(function (n) { n.hidden = t !== 'resumen'; });
    $('rptDoc').hidden = true;
  }
  $('fTipo').addEventListener('change', tipoCambio);
  L.buscadorCli($('cCli'), $('suggestCcCli'), function (cod) {
    L.getJ('cli&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      cli = d.cli; $('cCli').value = cli.cod; $('cNom').value = cli.nom;
      L.siguiente($('cCli'));
    });
  });
  L.enterSalta($('infFiltro'), 'btnVer');
  $('cCli').addEventListener('input', function () { if (cli && $('cCli').value.trim() !== cli.cod) { cli = null; $('cNom').value = ''; } });
  function cabCli(c) { return esc(c.cod + ' · ' + c.nom) + (c.cuit ? ' · CUIT ' + esc(c.cuit) : '') + (c.tel ? ' · Tel. ' + esc(c.tel) : ''); }
  function armarMov(d) {
    var h = '<p class="rec-cli">' + cabCli(d.cli) + '</p><table class="coscal-rpt-table iva-libro"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Detalle</th><th>Vence</th>'
      + '<th class="num">Debe</th><th class="num">Haber</th><th class="num">Saldo</th></tr></thead><tbody>';
    h += '<tr class="rpt-grp"><td colspan="6">Saldo anterior</td>' + td(money(d.anterior)) + '</tr>';
    d.rows.forEach(function (r) {
      h += '<tr><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td>' + esc(r.detalle) + '</td><td>' + esc(L.fechaEs(r.vto)) + '</td>' + td(m0(r.debe)) + td(m0(r.haber)) + td(money(r.saldo)) + '</tr>';
    });
    if (!d.rows.length) h += '<tr><td colspan="7">Sin movimientos en el período.</td></tr>';
    h += '<tr class="rpt-sum"><td colspan="4">Totales del período</td>' + td(money(d.debe)) + td(money(d.haber)) + td(money(d.final)) + '</tr></tbody></table>';
    if (Math.abs(d.final - d.cli.saldo) > 0.005 && $('fHas').value >= L.hoy()) h += '<p>Saldo según comprobantes pendientes hoy: $ ' + money(d.cli.saldo) + '.</p>';
    return h;
  }
  function armarSaldos(d) {
    var h = '<p class="rec-cli">' + cabCli(d.cli) + (d.cli.cobInt ? '' : ' · sin interés punitorio') + '</p>';
    h += '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Comprobante</th><th>Fecha</th><th>Vence</th><th class="num">Atraso</th><th class="num">Importe</th>'
      + '<th class="num">Pagado</th><th class="num">Saldo</th><th class="num">Interés</th></tr></thead><tbody>';
    var ts = 0, ti = 0;
    d.deudas.forEach(function (r) {
      ts += r.saldo; ti += r.interes;
      h += '<tr><td>' + esc(r.cte) + '</td><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(L.fechaEs(r.vto)) + '</td>' + td(r.atraso ? r.atraso + ' d' : '') + td(money(r.importe)) + td(m0(r.pagos))
        + td(money(r.saldo)) + td(m0(r.interes)) + '</tr>';
    });
    if (!d.deudas.length) h += '<tr><td colspan="8">No tiene comprobantes adeudados.</td></tr>';
    h += '<tr class="rpt-sub"><td colspan="6">Total adeudado</td>' + td(money(ts)) + td(money(ti)) + '</tr>';
    var tf = 0;
    if (d.creditos.length) {
      h += '<tr class="rpt-grp"><td colspan="8">Saldos a favor sin aplicar</td></tr>';
      d.creditos.forEach(function (c) { tf += c.favor; h += '<tr><td>' + esc(c.cte) + '</td><td>' + esc(L.fechaEs(c.fecha)) + '</td><td colspan="4">' + esc(c.detalle) + '</td>' + td('− ' + money(c.favor)) + '<td></td></tr>'; });
    }
    h += '<tr class="rpt-sum"><td colspan="6">Saldo</td>' + td(money(ts - tf)) + td(ti ? money(ts - tf + ti) + ' con int.' : '') + '</tr></tbody></table>';
    return h;
  }
  function armarRes(d) {
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Cliente</th><th>Teléfono</th><th class="num">Adeuda</th><th class="num">A favor</th><th class="num">Saldo</th>'
      + '<th class="num">Vencido</th><th class="num">Mora</th><th class="num">Interés</th><th>Últ. compra</th><th>Últ. pago</th></tr></thead><tbody>';
    var T = { deuda: 0, favor: 0, saldo: 0, vencido: 0, interes: 0 };
    d.rows.forEach(function (r) {
      Object.keys(T).forEach(function (k) { T[k] += r[k]; });
      h += '<tr><td>' + esc(r.cod + ' · ' + r.nom) + '</td><td>' + esc(r.tel) + '</td>' + td(m0(r.deuda)) + td(m0(r.favor)) + td(money(r.saldo), r.saldo < 0 ? 'rpt-neg' : '') + td(m0(r.vencido))
        + td(r.mora ? r.mora + ' d' : '') + td(m0(r.interes)) + '<td>' + esc(L.fechaEs(r.ultCompra)) + '</td><td>' + esc(L.fechaEs(r.ultPago)) + '</td></tr>';
    });
    if (!d.rows.length) h += '<tr><td colspan="10">No hay clientes con saldo.</td></tr>';
    h += '<tr class="rpt-sum"><td colspan="2">Total · ' + d.rows.length + ' cliente(s)</td>' + td(money(T.deuda)) + td(money(T.favor)) + td(money(T.saldo)) + td(money(T.vencido)) + '<td></td>'
      + td(money(T.interes)) + '<td colspan="2"></td></tr></tbody></table>';
    return h;
  }
  function generar(alListo) {
    if (ocupado) return;
    $('infErr').hidden = true;
    var t = $('fTipo').value, q;
    if (t !== 'resumen' && !cli) { err('Elegí el cliente.'); return; }
    if (t === 'mov') q = 'mov&cli=' + cli.cod + '&desde=' + $('fDes').value + '&hasta=' + $('fHas').value;
    else if (t === 'saldos') q = 'saldos&cli=' + cli.cod + '&fecha=' + $('fAl').value;
    else q = 'resumen&fecha=' + $('fAl').value + '&orden=' + $('fOrd').value + ($('fVenc').checked ? '&vencidos=1' : '');
    ocupado = true; $('btnVer').disabled = $('btnPrint').disabled = true;
    L.getJ(q).then(function (d) {
      if (!d.ok) { err(d.error || 'Error.'); return; }
      $('rptCuerpo').innerHTML = t === 'mov' ? armarMov(d) : t === 'saldos' ? armarSaldos(d) : armarRes(d);
      $('rptTit').textContent = t === 'mov' ? 'Movimientos de cuenta corriente' : t === 'saldos' ? 'Comprobantes pendientes' : 'Resumen de saldos';
      $('rptPer').textContent = t === 'mov' ? 'Del ' + L.fechaEs($('fDes').value) + ' al ' + L.fechaEs($('fHas').value) : 'Al ' + L.fechaEs($('fAl').value);
      $('rptFiltro').innerHTML = t === 'resumen' ? '<span>Orden: ' + esc($('fOrd').selectedOptions[0].textContent) + '</span>' + ($('fVenc').checked ? '<span>Solo con deuda vencida</span>' : '') : '';
      $('rptEmitido').textContent = L.emitido(C.usuario);
      $('rptDoc').hidden = false;
      if (alListo) alListo(); else $('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; $('btnVer').disabled = $('btnPrint').disabled = false; });
  }
  $('btnVer').addEventListener('click', function () { generar(); });
  $('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
  tipoCambio();
  $('fTipo').focus();
})();
</script>
JS;
}
