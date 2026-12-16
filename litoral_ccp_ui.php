<?php

// Pantallas de Cuenta corriente de proveedores. La lógica y el ajax están en litoral_ccp.php; el JS común es window.LitCC (litoral_cc_ui.php).

function litoral_sim_ccp($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    if (!litoral_plan_completo($pdo)) {
        echo '<div class="dash-empty"><strong>El plan Básico no tiene cuenta corriente de proveedores</strong><p>Se cambia en Configuración › Parámetros generales.</p></div>';
        return;
    }
    litoral_ccp_ensure($pdo);
    litoral_cc_ui_comun($pdo, $itemId, 'ctactep');
    litoral_ccp_ui_comun($pdo);
    if ($itemId === 'ccp-op') {
        litoral_ccp_ui_op($pdo);
    } elseif ($itemId === 'ccp-anular') {
        litoral_ccp_ui_anular($pdo);
    } elseif ($itemId === 'ccp-aplicar') {
        litoral_ccp_ui_aplicar($pdo);
    } elseif ($itemId === 'ccp-abm') {
        litoral_ccp_ui_abm($pdo);
    } elseif ($itemId === 'ccp-pagos') {
        litoral_ccp_ui_pagos($pdo);
    } elseif ($itemId === 'ccp-resumen') {
        litoral_ccp_ui_resumen($pdo);
    } else {
        litoral_ccp_ui_inf($pdo);
    }
}

/** Estilos de los medios de pago y LitCCP.imprimirOP (orden de pago + certificados de retención). */
function litoral_ccp_ui_comun(PDO $pdo)
{
    $emp = litoral_rpt_empresa($pdo);
    echo '<style>
.lit-ccp td.ccp-mot{font-size:.8rem;color:#5b6b80}
.lit-ccp .ccp-ret input.fe-num{width:8rem}
.lit-ccp .ccp-ret tr.ccp-man td.ccp-mot{color:#9a5b00}
.lit-ccp .ccp-cuenta{margin:.2rem 0 .6rem;font-size:.95rem}
.lit-ccp .ccp-cuenta b{font-variant-numeric:tabular-nums}
.lit-ccp-doc .ccp-cert{break-before:page;page-break-before:always}
.lit-ccp-doc .ccp-cert h3{margin:.6rem 0 .8rem;text-align:center;font-size:1.05rem}
.lit-ccp-doc .ccp-cert dl{display:grid;grid-template-columns:12rem 1fr;gap:.3rem .8rem;font-size:.92rem;margin:.6rem 0}
.lit-ccp-doc .ccp-cert dt{font-weight:600}
.lit-ccp-doc .ccp-cert dd{margin:0}
</style>';
    echo '<script>window.LIT_CCP_EMP = ' . json_encode(['razon' => $emp['razon'], 'cuit' => $emp['linea2'], 'dir' => $emp['linea1']], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo '<article class="coscal-rpt lit-rpt lit-cc-rec lit-ccp-doc" id="ccpOpDoc" hidden>';
    $h = litoral_rpt_head($pdo, 'Cuenta corriente proveedores', 'Orden de pago', '<p id="ccpOpFecha"></p>');
    echo str_replace('<strong>Orden de pago</strong>', '<strong id="ccpOpTit">Orden de pago</strong>', $h);
    echo '<div class="coscal-rpt-body" id="ccpOpCuerpo"></div></article>';
    echo <<<'JS'
<script>
window.LitCCP = (function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, E = window.LIT_CCP_EMP;
  function tabla(cab, filas) { return '<table class="coscal-rpt-table"><thead><tr>' + cab + '</tr></thead><tbody>' + filas + '</tbody></table>'; }
  function cuit(c) { c = String(c || ''); return c.length === 11 ? c.slice(0, 2) + '-' + c.slice(2, 10) + '-' + c.slice(10) : c; }
  // Arma la orden de pago (y un certificado por cada retención, en hoja aparte) en #ccpOpDoc y la manda a imprimir.
  function imprimirOP(id) {
    L.getJ('op&id=' + id).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      var r = d.row, h = '';
      h += '<div class="rec-cli"><strong>' + esc(r.pro.cod + ' · ' + r.pro.nom) + '</strong>' + (r.pro.cuit ? ' · CUIT ' + esc(cuit(r.pro.cuit)) : '') + (r.pro.dir ? '<br>' + esc(r.pro.dir) : '') + '</div>';
      h += '<p class="rec-letras">Pagamos la suma de pesos <strong>' + esc(r.letras) + '</strong> ($ ' + money(r.neto) + ').</p>';
      if (r.imps.length) {
        h += '<h4>Comprobantes que cancela</h4>' + tabla('<th>Comprobante</th><th>Fecha</th><th class="num">Importe</th>', r.imps.map(function (x) {
          return '<tr><td>' + esc(x.cte) + (x.aplic ? ' <small>(aplicado después)</small>' : '') + '</td><td>' + esc(L.fechaEs(x.fecha)) + '</td><td class="num">' + money(x.imp) + '</td></tr>';
        }).join(''));
      }
      if (r.aCuenta > 0.004) h += '<p>A cuenta (queda a nuestro favor): <strong>$ ' + money(r.aCuenta) + '</strong></p>';
      if (r.rets.length) {
        h += '<h4>Retenciones</h4>' + tabla('<th>Impuesto</th><th>Certificado</th><th class="num">Base</th><th class="num">Alícuota</th><th class="num">Importe</th>', r.rets.map(function (x) {
          return '<tr><td>' + esc(x.nom) + '</td><td>' + esc(x.cert) + '</td><td class="num">' + money(x.base) + '</td><td class="num">' + (x.alic ? String(x.alic).replace('.', ',') + ' %' : '') + '</td><td class="num">' + money(x.imp) + '</td></tr>';
        }).join(''));
      }
      if (r.pagos.length) {
        h += '<h4>Forma de pago</h4>' + tabla('<th>Medio</th><th>Detalle</th><th class="num">Importe</th>', r.pagos.map(function (p) {
          return '<tr><td>' + esc(p.nom) + '</td><td>' + esc(p.det) + '</td><td class="num">' + money(p.imp) + '</td></tr>';
        }).join(''));
      }
      h += '<table class="coscal-rpt-table"><tbody><tr><td>Total que cancela</td><td class="num">$ ' + money(r.aplicado) + '</td></tr>'
        + (r.retenciones ? '<tr><td>Menos retenciones</td><td class="num">$ ' + money(r.retenciones) + '</td></tr>' : '')
        + '<tr class="rpt-sum"><td>Neto pagado</td><td class="num">$ ' + money(r.neto) + '</td></tr></tbody></table>';
      if (r.nota) h += '<p>Obs.: ' + esc(r.nota) + '</p>';
      h += '<div class="rec-firma"><span>Recibí conforme · firma y aclaración</span></div>';
      r.rets.forEach(function (x) {
        h += '<section class="ccp-cert"><h3>Certificado de retención · ' + esc(x.nom) + (x.cert ? ' Nº ' + esc(x.cert) : '') + '</h3><dl>'
          + '<dt>Agente de retención</dt><dd>' + esc(E.razon) + (E.cuit ? ' · ' + esc(E.cuit) : '') + (E.dir ? '<br>' + esc(E.dir) : '') + '</dd>'
          + '<dt>Sujeto retenido</dt><dd>' + esc(r.pro.nom) + (r.pro.cuit ? ' · CUIT ' + esc(cuit(r.pro.cuit)) : '') + (r.pro.dir ? '<br>' + esc(r.pro.dir) : '') + '</dd>'
          + '<dt>Fecha</dt><dd>' + esc(L.fechaEs(r.fecha)) + '</dd><dt>Orden de pago</dt><dd>' + esc(r.nro) + '</dd>'
          + '<dt>Base imponible</dt><dd>$ ' + money(x.base) + '</dd>' + (x.alic ? '<dt>Alícuota</dt><dd>' + String(x.alic).replace('.', ',') + ' %</dd>' : '')
          + '<dt>Importe retenido</dt><dd><strong>$ ' + money(x.imp) + '</strong></dd></dl>'
          + '<div class="rec-firma"><span>Firma del agente de retención</span></div></section>';
      });
      $('ccpOpCuerpo').innerHTML = h;
      $('ccpOpTit').textContent = 'Orden de pago ' + r.nro;
      $('ccpOpFecha').textContent = 'Fecha ' + L.fechaEs(r.fecha);
      $('ccpOpDoc').hidden = false;
      setTimeout(function () { window.print(); setTimeout(function () { $('ccpOpDoc').hidden = true; }, 500); }, 150);
    });
  }
  // Muestra el detalle de una OP en box (lo usan Anular y el informe de pagos).
  function detalle(r) {
    var h = '<div class="cpr-ver"><h4>' + esc('Orden de pago ' + r.nro + ' · ' + r.pro.nom + ' · ' + L.fechaEs(r.fecha)) + '</h4>';
    if (r.imps.length) {
      h += '<table class="cat-det"><thead><tr><th>Comprobante</th><th>Fecha</th><th class="num">Importe</th><th class="num">Saldo hoy</th></tr></thead><tbody>'
        + r.imps.map(function (i) { return '<tr><td>' + esc(i.cte) + (i.aplic ? ' <small>(aplicado después desde el a cuenta)</small>' : '') + '</td><td>' + esc(L.fechaEs(i.fecha)) + '</td><td class="num">' + money(i.imp)
          + '</td><td class="num">' + money(i.saldo) + '</td></tr>'; }).join('') + '</tbody></table>';
    }
    var p = [];
    if (r.aCuenta > 0.004) p.push('A cuenta $ ' + money(r.aCuenta) + (r.faltaAplicar > 0.004 ? ' (sin aplicar $ ' + money(r.faltaAplicar) + ')' : ' (ya aplicado)'));
    if (r.retenciones > 0.004) p.push('Retenciones $ ' + money(r.retenciones) + ': ' + r.rets.map(function (t) { return t.nom + (t.cert ? ' cert. ' + t.cert : '') + ' $ ' + money(t.imp); }).join(', '));
    if (r.pagos.length) p.push('Medios: ' + r.pagos.map(function (m) { return m.nom + (m.det ? ' (' + m.det + ')' : '') + ' $ ' + money(m.imp); }).join(', '));
    p.forEach(function (t) { h += '<p>' + esc(t) + '</p>'; });
    if (r.nota) h += '<p>Obs.: ' + esc(r.nota) + '</p>';
    return h + '<p><strong>Cancela $ ' + money(r.aplicado) + ' · neto pagado $ ' + money(r.neto) + '</strong></p>';
  }
  function saldoTxt(p) {
    return 'Saldo $ ' + money(p.saldo) + ' (le debemos $ ' + money(p.deuda) + (p.favor > 0.004 ? ', a nuestro favor sin aplicar $ ' + money(p.favor) : '') + ')';
  }
  return { imprimirOP: imprimirOP, detalle: detalle, saldoTxt: saldoTxt, cuit: cuit };
})();
</script>
JS;
}

/** Con $agregar, el botón Agregar va arriba al lado del proveedor (espejo del de abajo: dashboardLitoral copia su estado). */
function litoral_ccp_ui_pro_sec($titulo, $extra = '', $agregar = false)
{
    litoral_cli_sec_open($titulo);
    echo '<div class="' . ($agregar ? 'w3' : 'w4') . '">';
    litoral_cli_lbl('pPro', 'Proveedor', true);
    echo '<div class="live-search"><input id="pPro" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo">'
        . '<div id="suggestCcpPro" class="suggest" hidden></div></div></div>';
    echo '<div class="' . ($agregar ? 'w4' : 'w5') . '"><label for="pNom">Razón social</label><input id="pNom" type="text" readonly tabindex="-1"></div>';
    echo $extra;
    if ($agregar) {
        echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAgregarTop" data-espejo>Agregar</button></div>';
    }
    echo '<p class="abm-hint w12" id="pSaldo"></p>';
    litoral_cli_sec_close();
}

function litoral_ccp_ui_cuentas(PDO $pdo)
{
    $o = '';
    foreach (litoral_pago_cuentas($pdo, true, 'pagos') as $c) {
        $nom = $c['des'] !== '' ? $c['des'] : trim($c['bnom'] . ' ' . $c['cta']);
        $o .= '<option value="' . (int)$c['id'] . '">' . coscal_h($nom . ($c['cta'] !== '' && $c['des'] !== '' ? ' · ' . $c['cta'] : '')) . '</option>';
    }
    return $o;
}

// ---------- Orden de pago ----------

function litoral_ccp_ui_op(PDO $pdo)
{
    $tals = litoral_ccp_tals($pdo);
    $ctas = litoral_ccp_ui_cuentas($pdo);
    echo '<div class="cli-abm lit-cc lit-ccp">';
    echo '<p class="abm-hint no-print">Pago a proveedores con orden de pago. Imputás a mano cuánto pagás de cada factura; lo que sobra queda a cuenta, a nuestro favor. '
        . 'Las retenciones se calculan solas (como el sistema anterior) y se pueden corregir. El neto se paga combinando efectivo, cheques propios, cheques de terceros y transferencias: '
        . 'la suma de los medios tiene que dar el neto a pagar.</p>';
    if (!$tals['op']) {
        echo '<div class="cli-err">Falta el talonario <strong>OP</strong> (órdenes de pago) en Tablas Generales › Talonarios: sin él no se puede grabar.</div>';
    }
    echo '<section class="abm-ficha no-print" id="fichaOp">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_ccp_ui_pro_sec('Proveedor', '<div class="w2"><label for="pFec">Fecha <span class="req">*</span></label><input id="pFec" type="date"></div>'
        . '<div class="w1"><label>Orden</label><input type="text" readonly tabindex="-1" value="' . coscal_h($tals['op'] ? 'OP ' . $tals['op']['letra'] . $tals['op']['pv'] : '—') . '"></div>', true);

    litoral_cli_sec_open('1 · Facturas a pagar');
    echo '<div class="w12 cpr-grilla"><div class="cpr-grilla-tit"><span>Facturas pendientes del proveedor</span><span class="cpr-cuenta" id="deuCuenta">0 facturas</span></div>'
        . '<div class="cat-scroll"><table class="cat-det" id="tblDeu"><thead><tr><th>Comprobante</th><th>Fecha</th><th>Vence</th><th class="num">Atraso</th>'
        . '<th class="num">Importe</th><th class="num">Saldo</th><th class="num">Paga</th><th></th></tr></thead><tbody></tbody>'
        . '<tfoot><tr><td colspan="5">Total</td><td class="num" id="fSal">0,00</td><td class="num" id="fImp">0,00</td><td></td></tr></tfoot></table></div></div>';
    echo '<div class="w3"><label for="pACta">Importe a cuenta</label><input id="pACta" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"></div>';
    echo '<p class="abm-hint w9 chk-end">"Todo" carga el saldo de la factura. El importe a cuenta queda a nuestro favor para aplicarlo después (Aplica pago a cta).</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('2 · Retenciones');
    echo '<p class="abm-hint w12" id="rHint">' . ($tals['fiscal'] ? 'Base = lo que se cancela ÷ 1,21. Se sugiere según el régimen y la ficha del proveedor; si corregís un importe queda tal cual.'
        : 'El talonario OP no es fiscal: no se sugieren retenciones (igual podés cargar una a mano).') . '</p>';
    echo '<div class="w12"><table class="cat-det ccp-ret" id="tblRet"><thead><tr><th>Impuesto</th><th class="num">Base</th><th class="num">Alícuota</th><th class="num">Mínimo</th>'
        . '<th class="num">Sugerida</th><th>Por qué</th><th class="num">A retener</th></tr></thead><tbody>';
    foreach (LITORAL_CCP_RET as $k => $d) {
        $ok = $tals['ret'][$k];
        echo '<tr data-k="' . $k . '"><td>' . coscal_h($d['nom']) . '</td><td class="num" data-c="base"></td><td class="num" data-c="alic"></td><td class="num" data-c="min"></td>'
            . '<td class="num" data-c="sug"></td><td class="ccp-mot" data-c="mot">' . ($ok ? '' : 'Falta el talonario ' . coscal_h($d['tal']) . ' (certificados).') . '</td>'
            . '<td class="num"><input id="r' . $k . '" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"' . ($ok ? '' : ' data-sin="1"') . '></td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<div class="w4"><button type="button" class="btn ghost" id="btnRecalc">Volver a los importes sugeridos</button></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('3 · Cómo se paga');
    echo '<p class="w12 ccp-cuenta" id="mCuenta"></p>';

    echo '<div class="w6 ccp-medio ccp-efe"><header><strong>Efectivo</strong><span id="sEfe">$ 0,00</span></header>';
    echo '<p class="abm-hint">Sale de la caja abierta (concepto Pago a proveedores).</p><div class="cli-grid">';
    echo '<div class="w6"><label for="mEfe">Importe en efectivo</label><input id="mEfe" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"></div>';
    echo '<div class="w6 chk-end"><button type="button" class="btn ghost" id="btnResto">Completar lo que falta con efectivo</button></div>';
    echo '</div></div>';

    $sinCta = $ctas === '' ? ' <strong>No hay cuentas activas para pagar a proveedores: se cargan en Bancos › Cuentas bancarias.</strong>' : '';
    echo '<div class="w6 ccp-medio ccp-trf"><header><strong>Transferencia</strong><span id="sTrf">$ 0,00</span></header>';
    echo '<p class="abm-hint">Sale de una cuenta bancaria propia. Queda como débito en el banco.' . $sinCta . '</p><div class="cli-grid">';
    echo '<div class="w6"><label for="trCta">Desde la cuenta</label><select id="trCta">' . $ctas . '</select></div>';
    echo '<div class="w6"><label for="trFec">Fecha</label><input id="trFec" type="date"></div>';
    echo '<div class="w5"><label for="trNro">Nº operación</label><input id="trNro" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w4"><label for="trImp">Importe</label><input id="trImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" data-enter="btnTra" data-enter-si="trNro,trImp"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnTra">Sumar</button></div>';
    echo '</div><table class="cat-det" id="tblTrf"><tbody></tbody></table></div>';

    echo '<div class="w6 ccp-medio ccp-chp"><header><strong>Cheques propios</strong><span id="sChp">$ 0,00</span></header>';
    echo '<p class="abm-hint">Cheques que libramos nosotros. Se debitan del banco en la fecha de vencimiento.' . $sinCta . '</p><div class="cli-grid">';
    echo '<div class="w6"><label for="chpCta">Cuenta</label><select id="chpCta">' . $ctas . '</select></div>';
    echo '<div class="w6"><label for="chpNro">Nº de cheque</label><input id="chpNro" type="text" inputmode="numeric" maxlength="8" autocomplete="off"></div>';
    echo '<div class="w4"><label for="chpVto">Vence</label><input id="chpVto" type="date"></div>';
    echo '<div class="w4"><label for="chpTipo">Tipo</label><select id="chpTipo"><option value="1">Al día</option><option value="2">Diferido</option></select></div>';
    echo '<div class="w4"><label for="chpImp">Importe</label><input id="chpImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w9"><label for="chpCon">Concepto</label><input id="chpCon" type="text" maxlength="100" autocomplete="off" data-enter="btnChp" data-enter-si="chpNro,chpImp"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnChp">Sumar</button></div>';
    echo '</div><table class="cat-det" id="tblChp"><tbody></tbody></table></div>';

    echo '<div class="w6 ccp-medio ccp-ch3"><header><strong>Cheques de terceros</strong><span id="sCh3">$ 0,00</span></header>';
    echo '<p class="abm-hint">Tildá los cheques de la cartera que le entregás. Salen de la caja.</p>';
    echo '<div class="cat-scroll"><table class="cat-det" id="tblCh3"><thead><tr><th></th><th>Banco y número</th><th>Vence</th><th>De</th><th class="num">Importe</th></tr></thead><tbody></tbody></table></div></div>';

    echo '<div class="w12"><label for="pNota">Observaciones</label><input id="pNota" type="text" maxlength="500" autocomplete="off"></div>';
    echo '<div class="w12"><div class="fe-tot"><p class="fe-tot-note" id="tNota"></p>'
        . '<div class="ccp-t-efe"><span>Efectivo</span><strong id="tEfe">0,00</strong></div><div class="ccp-t-trf"><span>Transferencias</span><strong id="tTrf">0,00</strong></div>'
        . '<div class="ccp-t-chp"><span>Cheques propios</span><strong id="tChp">0,00</strong></div><div class="ccp-t-ch3"><span>Cheques de terceros</span><strong id="tCh3">0,00</strong></div>'
        . '<div><span>Medios cargados</span><strong id="tMed">0,00</strong></div><div class="fe-tot-big"><span>Neto a pagar</span><strong id="tNeto">0,00</strong></div></div></div>';
    litoral_cli_sec_close();

    echo '<div id="opErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_CCP_OP = ' . json_encode(['hayCtas' => $ctas !== ''], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, num = L.num, r2 = L.r2, CFG = window.LIT_CCP_OP;
  var RK = ['dgr', 'mun', 'gan'];
  var editando = false, pro = null, deudas = [], imps = {}, sug = {}, manual = {}, chp = [], trf = [], cartera = [], ch3 = {}, tRet = null, pedidoRet = 0;
  var CAMPOS = ['pPro','pFec','pACta','rdgr','rmun','rgan','mEfe','trCta','trFec','trNro','trImp','chpCta','chpNro','chpVto','chpTipo','chpImp','chpCon','pNota'];
  var BOTONES = ['btnRecalc','btnResto','btnTra','btnChp'];
  var BANCO = ['trCta','trFec','trNro','trImp','chpCta','chpNro','chpVto','chpTipo','chpImp','chpCon','btnTra','btnChp'];
  L.decimales(document.querySelector('.lit-ccp'));
  L.enterSalta($('fichaOp'), 'btnGrabar');

  function setEdit(on) {
    editando = on;
    CAMPOS.concat(BOTONES).forEach(function (id) { $(id).disabled = !on || (!CFG.hayCtas && BANCO.indexOf(id) >= 0) || !!$(id).getAttribute('data-sin'); });
    $('btnAgregar').disabled = on; $('btnGrabar').disabled = !on; $('btnCancelar').disabled = !on;
    pintarDeu(); pintarChp(); pintarTrf(); pintarCh3();
  }
  function limpiar() {
    pro = null; deudas = []; imps = {}; sug = {}; manual = {}; chp = []; trf = []; ch3 = {};
    CAMPOS.forEach(function (id) { var n = $(id); if (n.tagName !== 'SELECT') n.value = ''; else n.selectedIndex = 0; });
    $('pNom').value = ''; $('pSaldo').textContent = ''; $('opErr').hidden = true;
    pintarRet(); pintarDeu(); pintarChp(); pintarTrf(); pintarCh3();
  }
  function cerrar() { limpiar(); setEdit(false); $('btnAgregar').focus(); }

  // --- proveedor y facturas
  function cargarPro(cod) {
    L.getJ('pro&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      pro = d.pro; deudas = d.deudas || []; imps = {}; sug = {}; manual = {};
      $('pPro').value = pro.cod; $('pNom').value = pro.nom;
      $('pSaldo').textContent = window.LitCCP.saldoTxt(pro) + (pro.cuit ? ' · CUIT ' + window.LitCCP.cuit(pro.cuit) : '');
      RK.forEach(function (k) { $('r' + k).value = ''; });
      pintarDeu(); pedirRet();
      L.enfocar(document.querySelector('#tblDeu input:not([disabled])') || $('pACta'));
    });
  }
  L.buscadorCli($('pPro'), $('suggestCcpPro'), cargarPro, 'pro-buscar');
  $('pPro').addEventListener('input', function () { if (pro && $('pPro').value.trim() !== pro.cod) { pro = null; deudas = []; imps = {}; $('pNom').value = ''; $('pSaldo').textContent = ''; pintarDeu(); pedirRet(); } });
  $('pFec').addEventListener('change', pedirRet);

  function pintarDeu() {
    var tb = $('tblDeu').querySelector('tbody');
    $('deuCuenta').textContent = deudas.length + (deudas.length === 1 ? ' factura' : ' facturas');
    if (!deudas.length) { tb.innerHTML = '<tr class="cpr-vacio"><td colspan="8">' + (pro ? 'No hay facturas a pagar a este proveedor.' : 'Elegí un proveedor.') + '</td></tr>'; totales(); return; }
    tb.innerHTML = deudas.map(function (r, i) {
      var v = imps[r.id], dis = editando ? '' : ' disabled';
      return '<tr data-i="' + i + '"' + (v ? ' class="cc-sel"' : '') + '><td>' + esc(r.cte) + (r.detalle ? ' <small>' + esc(r.detalle) + '</small>' : '') + '</td><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>'
        + esc(L.fechaEs(r.vto)) + '</td><td class="num">' + (r.atraso ? r.atraso + ' d' : '') + '</td><td class="num">' + money(r.importe) + '</td><td class="num">' + money(r.saldo) + '</td>'
        + '<td class="num"><input type="text" inputmode="decimal" class="fe-num" data-dec value="' + (v ? money(v) : '') + '"' + dis + '></td>'
        + '<td class="acc">' + (editando ? '<button type="button" class="btn ghost btnTodo">Todo</button>' : '') + '</td></tr>';
    }).join('');
    L.decimales(tb);
    totales();
  }
  $('tblDeu').addEventListener('input', function (e) {
    var n = e.target; if (n.tagName !== 'INPUT') return;
    var r = deudas[+n.closest('tr').getAttribute('data-i')];
    imps[r.id] = num(n.value); n.closest('tr').classList.toggle('cc-sel', imps[r.id] > 0);
    totales(); pedirRet();
  });
  $('tblDeu').addEventListener('change', function (e) {
    var n = e.target; if (n.tagName !== 'INPUT') return;
    var r = deudas[+n.closest('tr').getAttribute('data-i')];
    if (imps[r.id] > r.saldo) { imps[r.id] = r.saldo; n.value = money(r.saldo); L.say('No puede superar el saldo de la factura ($ ' + money(r.saldo) + ').'); totales(); pedirRet(); }
  });
  $('tblDeu').addEventListener('click', function (e) {
    var b = e.target.closest('.btnTodo'); if (!b) return;
    var r = deudas[+b.closest('tr').getAttribute('data-i')];
    imps[r.id] = r.saldo; pintarDeu(); pedirRet();
  });
  $('pACta').addEventListener('input', function () { totales(); pedirRet(); });

  // --- retenciones (sugeridas por el servidor; si el usuario toca un importe queda manual)
  function aplicado() { return r2(Object.keys(imps).reduce(function (a, k) { return a + (imps[k] || 0); }, 0) + num($('pACta').value)); }
  function pedirRet() {
    clearTimeout(tRet);
    if (!pro || aplicado() <= 0) { sug = {}; RK.forEach(function (k) { if (!manual[k]) $('r' + k).value = ''; }); pintarRet(); totales(); return; }
    tRet = setTimeout(function () {
      var n = ++pedidoRet;
      L.getJ('ret&pro=' + encodeURIComponent(pro.cod) + '&fecha=' + encodeURIComponent($('pFec').value) + '&apl=' + aplicado()).then(function (d) {
        if (n !== pedidoRet || !d.ok) return;
        sug = d.ret || {};
        RK.forEach(function (k) { if (!manual[k] && !$('r' + k).getAttribute('data-sin')) $('r' + k).value = sug[k] && sug[k].sug ? money(sug[k].sug) : ''; });
        pintarRet(); totales();
      });
    }, 350);
  }
  function pintarRet() {
    RK.forEach(function (k) {
      var tr = document.querySelector('#tblRet tr[data-k="' + k + '"]'), s = sug[k], c = function (n) { return tr.querySelector('[data-c="' + n + '"]'); };
      c('base').textContent = s ? money(s.base) : ''; c('alic').textContent = s && s.alic ? String(s.alic).replace('.', ',') + ' %' : '';
      c('min').textContent = s && s.min ? money(s.min) : ''; c('sug').textContent = s ? money(s.sug) : '';
      if (!$('r' + k).getAttribute('data-sin')) c('mot').textContent = manual[k] ? 'Corregida a mano.' : s ? (s.motivo || 'Corresponde retener.') : '';
      tr.classList.toggle('ccp-man', !!manual[k]);
    });
  }
  RK.forEach(function (k) {
    $('r' + k).addEventListener('input', function () { manual[k] = true; pintarRet(); totales(); });
  });
  $('btnRecalc').addEventListener('click', function () { manual = {}; pedirRet(); });

  // --- medios
  function filaMed(d, imp, k, i) {
    return '<tr data-k="' + k + '" data-i="' + i + '"><td>' + esc(d) + '</td><td class="num">' + money(imp) + '</td><td class="acc">'
      + (editando ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
  }
  function pintarChp() {
    $('tblChp').querySelector('tbody').innerHTML = chp.map(function (c, i) { return filaMed(c.ctaNom + ' · nº ' + c.nro + ' · vence ' + L.fechaEs(c.vto) + (c.tipo === '2' ? ' (diferido)' : '') + (c.concepto ? ' · ' + c.concepto : ''), c.imp, 'chp', i); }).join('');
    totales();
  }
  function pintarTrf() {
    $('tblTrf').querySelector('tbody').innerHTML = trf.map(function (t, i) { return filaMed(t.ctaNom + (t.nro ? ' · op. ' + t.nro : '') + (t.fecha ? ' · ' + L.fechaEs(t.fecha) : ''), t.imp, 'trf', i); }).join('');
    totales();
  }
  function pintarCh3() {
    var tb = $('tblCh3').querySelector('tbody');
    tb.innerHTML = cartera.length ? cartera.map(function (c, i) {
      return '<tr data-i="' + i + '"' + (ch3[c.id] ? ' class="cc-sel"' : '') + '><td><input type="checkbox" value="' + c.id + '"' + (ch3[c.id] ? ' checked' : '') + (editando ? '' : ' disabled') + '></td><td>'
        + esc(c.banco + ' nº ' + c.nro) + '</td><td>' + esc(L.fechaEs(c.vto)) + '</td><td>' + esc(c.de) + '</td><td class="num">' + money(c.imp) + '</td></tr>';
    }).join('') : '<tr><td colspan="5">No hay cheques de terceros en cartera.</td></tr>';
    totales();
  }
  function cargarCartera() { L.getJ('cartera').then(function (d) { if (d.ok) { cartera = d.rows || []; ch3 = {}; pintarCh3(); } }); }
  $('tblCh3').addEventListener('change', function (e) {
    var n = e.target; if (n.type !== 'checkbox') return;
    if (n.checked) ch3[+n.value] = true; else delete ch3[+n.value];
    n.closest('tr').classList.toggle('cc-sel', n.checked); totales();
  });
  ['tblChp', 'tblTrf'].forEach(function (t) {
    $(t).addEventListener('click', function (e) {
      var b = e.target.closest('.btnQuitar'); if (!b || !editando) return;
      var tr = b.closest('tr');
      (tr.getAttribute('data-k') === 'chp' ? chp : trf).splice(+tr.getAttribute('data-i'), 1);
      pintarChp(); pintarTrf();
    });
  });
  function ctaNom(sel) { var o = sel.selectedOptions[0]; return o ? o.textContent : ''; }
  $('chpVto').addEventListener('change', function () { $('chpTipo').value = $('chpVto').value && $('chpVto').value > ($('pFec').value || L.hoy()) ? '2' : '1'; });
  $('btnChp').addEventListener('click', function () {
    var imp = num($('chpImp').value);
    if (!$('chpCta').value) { L.falta($('chpCta'), 'Elegí la cuenta del cheque.'); return; }
    var nroCh = $('chpNro').value.replace(/\D/g, '');
    if (!/^\d{1,8}$/.test(nroCh) || !+nroCh) { L.falta($('chpNro'), 'El número de cheque va de 1 a 8 dígitos.'); return; }
    $('chpNro').value = L.pad(nroCh, 8);
    if (!$('chpVto').value) { L.falta($('chpVto'), 'Cargá el vencimiento del cheque.'); return; }
    if (imp <= 0) { L.falta($('chpImp'), 'El importe del cheque tiene que ser mayor a cero.'); return; }
    if (chp.some(function (c) { return c.cta === +$('chpCta').value && c.nro === $('chpNro').value.trim(); })) { L.falta($('chpNro'), 'Ese cheque ya está cargado.'); return; }
    chp.push({ cta: +$('chpCta').value, ctaNom: ctaNom($('chpCta')), nro: $('chpNro').value.trim(), vto: $('chpVto').value, tipo: $('chpTipo').value, imp: r2(imp), concepto: $('chpCon').value.trim() });
    ['chpNro','chpVto','chpImp','chpCon'].forEach(function (id) { $(id).value = ''; }); $('chpTipo').value = '1';
    pintarChp(); $('chpNro').focus();
  });
  $('btnTra').addEventListener('click', function () {
    var imp = num($('trImp').value);
    if (!$('trCta').value) { L.falta($('trCta'), 'Elegí la cuenta de origen.'); return; }
    if (imp <= 0) { L.falta($('trImp'), 'El importe de la transferencia tiene que ser mayor a cero.'); return; }
    trf.push({ cta: +$('trCta').value, ctaNom: ctaNom($('trCta')), fecha: $('trFec').value, nro: $('trNro').value.trim(), imp: r2(imp) });
    ['trFec','trNro','trImp'].forEach(function (id) { $(id).value = ''; });
    pintarTrf(); $('trCta').focus();
  });
  $('mEfe').addEventListener('input', totales);

  function calc() {
    var imp = r2(Object.keys(imps).reduce(function (a, k) { return a + (imps[k] || 0); }, 0)), acta = r2(num($('pACta').value));
    var ret = r2(RK.reduce(function (a, k) { return a + num($('r' + k).value); }, 0)), apl = r2(imp + acta);
    var efe = r2(num($('mEfe').value)), tChp = r2(chp.reduce(function (a, c) { return a + c.imp; }, 0)), tTrf = r2(trf.reduce(function (a, t) { return a + t.imp; }, 0));
    var tCh3 = r2(cartera.reduce(function (a, c) { return a + (ch3[c.id] ? c.imp : 0); }, 0));
    return { imp: imp, acta: acta, apl: apl, ret: ret, neto: r2(apl - ret), efe: efe, chp: tChp, trf: tTrf, ch3: tCh3, med: r2(efe + tChp + tTrf + tCh3) };
  }
  function totales() {
    var c = calc();
    $('fSal').textContent = money(deudas.reduce(function (a, r) { return a + r.saldo; }, 0)); $('fImp').textContent = money(c.imp);
    $('sEfe').textContent = '$ ' + money(c.efe); $('sChp').textContent = '$ ' + money(c.chp); $('sTrf').textContent = '$ ' + money(c.trf); $('sCh3').textContent = '$ ' + money(c.ch3);
    $('tEfe').textContent = money(c.efe); $('tChp').textContent = money(c.chp); $('tTrf').textContent = money(c.trf); $('tCh3').textContent = money(c.ch3);
    $('tMed').textContent = money(c.med); $('tNeto').textContent = money(c.neto);
    $('mCuenta').innerHTML = c.apl > 0 ? 'Cancela <b>$ ' + money(c.apl) + '</b>' + (c.acta ? ' (facturas $ ' + money(c.imp) + ' + a cuenta $ ' + money(c.acta) + ')' : '')
      + (c.ret ? ' − retenciones <b>$ ' + money(c.ret) + '</b>' : '') + ' = <b>neto a pagar $ ' + money(c.neto) + '</b>' : 'Imputá facturas o cargá un importe a cuenta para ver el neto a pagar.';
    var dif = r2(c.neto - c.med), n = $('tNota');
    n.className = 'fe-tot-note ccp-dif ' + (Math.abs(dif) < 0.005 ? 'cc-ok' : 'cc-falta');
    n.textContent = c.apl <= 0 ? '' : 'Diferencia $ ' + (Math.abs(dif) < 0.005 ? money(0) : (dif > 0 ? '-' : '') + money(Math.abs(dif)))
      + (Math.abs(dif) < 0.005 ? '' : dif > 0 ? ' (faltante)' : ' (sobrante)');
  }
  $('btnResto').addEventListener('click', function () {
    var c = calc(), resto = r2(c.neto - c.chp - c.trf - c.ch3);
    if (resto < 0) { L.say('Los otros medios ya superan el neto a pagar.'); return; }
    $('mEfe').value = resto ? money(resto) : ''; totales();
  });

  // --- acciones
  $('btnAgregar').addEventListener('click', function () {
    limpiar(); setEdit(true); $('pFec').value = L.hoy(); cargarCartera(); $('pPro').focus();
  });
  $('btnCancelar').addEventListener('click', function () {
    if ((pro || chp.length || trf.length || Object.keys(ch3).length) && !window.confirm('¿Descartar la orden de pago?')) return;
    cerrar();
  });
  $('btnGrabar').addEventListener('click', function () {
    var c = calc(), msgs = [];
    if (!pro) msgs.push('Elegí el proveedor.');
    if (!$('pFec').value) msgs.push('Cargá la fecha.');
    if (c.apl <= 0) msgs.push('La orden no tiene importe: imputá facturas o cargá un importe a cuenta.');
    if (c.ret >= c.apl && c.apl > 0) msgs.push('Las retenciones no pueden igualar ni superar lo que se cancela.');
    if (Math.abs(c.neto - c.med) > 0.005) msgs.push('Los medios ($ ' + money(c.med) + ') tienen que sumar el neto a pagar ($ ' + money(c.neto) + ').');
    if (msgs.length) { L.errores($('opErr'), msgs); return; }
    $('opErr').hidden = true;
    var lista = Object.keys(imps).filter(function (k) { return imps[k] > 0; }).map(function (k) { return { id: +k, imp: imps[k] }; });
    var rets = {}; RK.forEach(function (k) { rets[k] = num($('r' + k).value); });
    var v = { pro: pro.cod, fecha: $('pFec').value, imps: lista, aCuenta: c.acta, rets: rets, nota: $('pNota').value,
      pago: { efectivo: c.efe, chp: chp, ch3: Object.keys(ch3).map(Number), transf: trf } };
    var med = [];
    if (c.efe) med.push('efectivo $ ' + money(c.efe));
    if (c.trf) med.push(trf.length + ' transferencia(s) $ ' + money(c.trf));
    if (c.chp) med.push(chp.length + ' cheque(s) propio(s) $ ' + money(c.chp));
    if (c.ch3) med.push(Object.keys(ch3).length + ' cheque(s) de terceros $ ' + money(c.ch3));
    var txt = '¿Grabar la orden de pago a ' + pro.nom + '?\n\n'
      + (lista.length ? 'Paga ' + lista.length + ' factura(s): $ ' + money(c.imp) + '.\n' : '') + (c.acta ? 'A cuenta: $ ' + money(c.acta) + '.\n' : '')
      + (c.ret ? 'Retenciones: $ ' + money(c.ret) + '.\n' : '') + 'Neto a pagar: $ ' + money(c.neto) + ' (' + med.join(', ') + ').';
    if (!window.confirm(txt)) return;
    $('btnGrabar').disabled = true;
    L.postJ('grabar', { values: v }).then(function (d) {
      if (!d.ok) { L.errores($('opErr'), [d.error || 'No se pudo grabar.']); $('btnGrabar').disabled = false; return; }
      L.say(d.msg);
      cerrar();
      if (window.confirm(d.msg + '\n\n¿Imprimir la orden de pago' + (c.ret ? ' y los certificados de retención' : '') + '?')) window.LitCCP.imprimirOP(d.id);
    }).catch(function () { L.errores($('opErr'), ['No se pudo grabar (conexión).']); $('btnGrabar').disabled = false; });
  });

  limpiar();
  setEdit(false);
  $('btnAgregar').focus();
})();
</script>
JS;
}

// ---------- Órdenes de pago emitidas (ver, reimprimir, anular) ----------

function litoral_ccp_ui_anular(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-ccp">';
    echo '<p class="abm-hint no-print">Órdenes de pago emitidas. Al anular una se revierte todo lo que generó: las facturas vuelven a quedar a pagar, '
        . 'la caja recibe un contraasiento con fecha de hoy, se borran los cheques propios y las transferencias, los cheques de terceros vuelven a cartera '
        . 'y se borran las retenciones (con su renglón en IVA Compras). No se puede si algún movimiento de banco ya está conciliado.</p>';
    echo '<section class="abm-ficha no-print" id="fichaBus">';
    litoral_cli_sec_open('Buscar órdenes de pago');
    echo '<div class="w2"><label for="bDes">Desde</label><input id="bDes" type="date" value="' . date('Y-m-01') . '"></div>';
    echo '<div class="w2"><label for="bHas">Hasta</label><input id="bHas" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w4"><label for="pPro">Proveedor</label><div class="live-search"><input id="pPro" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo">'
        . '<div id="suggestCcpPro" class="suggest" hidden></div></div></div>';
    echo '<div class="w2"><label for="bNro">Número</label><input id="bNro" type="text" maxlength="13" autocomplete="off" inputmode="numeric" placeholder="Nro. O.P." data-enter="btnBuscar"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnBuscar">Buscar</button></div>';
    echo '<div class="w12"><small>Con proveedor o número elegido se listan todas sus órdenes de pago, sin importar las fechas.</small></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblLista"><thead><tr><th>Fecha</th><th>Orden</th><th>Proveedor</th>'
        . '<th class="num">Cancela</th><th class="num">Retenciones</th><th class="num">Neto</th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w12" id="opVer" hidden></div>';
    litoral_cli_sec_close();
    echo '</section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money;
  var lista = [], selPro = '';
  function buscar() {
    var pro = selPro || ($('pPro').value.trim().match(/^\d+$/) ? $('pPro').value.trim() : ''), nro = $('bNro').value.replace(/\D/g, '');
    return L.getJ('lista&todas=1&desde=' + encodeURIComponent($('bDes').value) + '&hasta=' + encodeURIComponent($('bHas').value) + '&pro=' + encodeURIComponent(pro) + '&nro=' + encodeURIComponent(nro)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      lista = d.rows || [];
      $('opVer').hidden = true;
      $('tblLista').querySelector('tbody').innerHTML = lista.length ? lista.map(function (r, i) {
        return '<tr class="iva-row" tabindex="0" data-i="' + i + '"><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(r.nro) + '</td><td>' + esc(r.pro) + '</td><td class="num">' + money(r.aplicado)
          + '</td><td class="num">' + (r.ret ? money(r.ret) : '') + '</td><td class="num"><strong>' + money(r.neto) + '</strong></td></tr>';
      }).join('') : '<tr><td colspan="6">' + (pro ? 'Ese proveedor no tiene órdenes de pago' + (nro ? ' con ese número.' : '.') : nro ? 'No hay órdenes de pago con ese número.' : 'No hay órdenes de pago en ese período.') + '</td></tr>';
    });
  }
  L.buscadorCli($('pPro'), $('suggestCcpPro'), function (cod) { selPro = cod; $('pPro').value = cod; buscar().then(function () { var tr = $('tblLista').querySelector('.iva-row'); if (tr) tr.focus(); else L.enfocar($('bNro')); }); }, 'pro-buscar');
  $('pPro').addEventListener('input', function () { selPro = ''; });
  function ver(r, tr) {
    document.querySelectorAll('#tblLista .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
    tr.classList.add('is-sel');
    L.getJ('ver&id=' + r.id).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      var x = d.row;
      $('opVer').innerHTML = window.LitCCP.detalle(x) + '<div class="form-actions"><button type="button" class="btn secondary" id="btnImp">Imprimir' + (x.rets.length ? ' (con certificados)' : '') + '</button>'
        + '<button type="button" class="btn ghost" id="btnAnular">Anular esta orden de pago</button></div></div>';
      $('opVer').hidden = false;
      $('btnImp').addEventListener('click', function () { window.LitCCP.imprimirOP(x.id); });
      $('btnAnular').addEventListener('click', function () {
        if (!window.confirm('¿Anular la orden de pago ' + x.nro + ' a ' + x.pro.nom + ' (neto $ ' + money(x.neto) + ')?\n\nLas facturas vuelven a quedar a pagar, la caja recibe el contraasiento con fecha de hoy, '
          + 'se borran cheques propios, transferencias y retenciones, y los cheques de terceros vuelven a cartera.')) return;
        L.postJ('anular', { id: x.id }).then(function (res) { (res.ok ? L.say(res.msg) : window.alert(res.error)); if (res.ok) buscar(); });
      });
    });
  }
  $('tblLista').addEventListener('click', function (e) { var tr = e.target.closest('.iva-row'); if (tr) ver(lista[+tr.getAttribute('data-i')], tr); });
  $('tblLista').addEventListener('keydown', function (e) { var tr = e.target.closest('.iva-row'); if (tr && e.key === 'Enter') { e.preventDefault(); tr.click(); } });
  $('btnBuscar').addEventListener('click', buscar);
  L.enterSalta($('fichaBus'), 'btnBuscar');
  buscar();
  $('bDes').focus();
})();
</script>
JS;
}

// ---------- Aplicar pagos a cuenta / NC ----------

function litoral_ccp_ui_aplicar(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-ccp">';
    echo '<p class="abm-hint">Aplica lo que tenemos a favor con el proveedor (importe a cuenta de una orden de pago, nota de crédito o crédito manual) a sus facturas. '
        . '<strong>1.</strong> Tildá un saldo a favor a la izquierda. <strong>2.</strong> Tildá las facturas de la derecha: cada una toma lo que alcance, en el orden en que las tildás. '
        . '<strong>3.</strong> Grabar. Una aplicación se puede deshacer desde la lista de abajo.</p>';
    echo '<section class="abm-ficha" id="fichaApl">';
    litoral_ccp_ui_pro_sec('Proveedor');
    echo '<div class="imp-bar">'
        . '<div class="imp-kpi k-favor"><small>A aplicar</small><strong id="kFavor">0,00</strong></div>'
        . '<div class="imp-kpi k-imp"><small>Imputado</small><strong id="kImp">0,00</strong></div>'
        . '<div class="imp-kpi k-falta"><small>X aplicar</small><strong id="kFalta">0,00</strong></div></div>';
    echo '<div class="imp-cols">';
    echo '<div class="imp-pan p-favor"><h4><span>1 · A nuestro favor (tildá uno)</span></h4><div class="imp-scroll"><table id="tblCre"><thead><tr><th></th><th>Comprobante</th><th>Fecha</th>'
        . '<th class="num">Importe</th><th class="num">Sin aplicar</th></tr></thead><tbody></tbody><tfoot><tr><td colspan="4">Saldo a favor</td><td class="num" id="fFavor">0,00</td></tr></tfoot></table></div></div>';
    echo '<div class="imp-pan p-deu"><h4><span>2 · Facturas a pagar (tildá hasta cubrir)</span></h4><div class="imp-scroll"><table id="tblDeu"><thead><tr><th></th><th>Comprobante</th><th>Fecha</th><th>Vence</th>'
        . '<th class="num">Importe</th><th class="num">Saldo</th><th class="num">Imputa</th></tr></thead><tbody></tbody><tfoot><tr><td colspan="5">Pendientes</td><td class="num" id="fPend">0,00</td>'
        . '<td class="num" id="fApl">0,00</td></tr></tfoot></table></div></div>';
    echo '</div>';
    echo '<div id="aplErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnAplicar" disabled>Grabar</button><button type="button" class="btn ghost" id="btnCancelar">Cancelar</button></div>';
    litoral_cli_sec_open('Aplicaciones hechas desde la web');
    echo '<div class="w12"><table class="cat-det" id="tblApl"><thead><tr><th>Fecha</th><th>Desde</th><th>A la factura</th><th class="num">Importe</th><th>Usuario</th><th></th></tr></thead><tbody></tbody></table></div>';
    litoral_cli_sec_close();
    echo '</section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, r2 = L.r2;
  var pro = null, cre = [], deu = [], apl = [], src = null, orden = [], imp = {};
  function cargar(cod) {
    L.getJ('pro&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      pro = d.pro; cre = d.creditos || []; deu = d.deudas || []; apl = d.aplic || []; orden = []; imp = {};
      src = cre.length === 1 ? cre[0].id : null;
      $('pPro').value = pro.cod; $('pNom').value = pro.nom;
      $('pSaldo').textContent = window.LitCCP.saldoTxt(pro);
      pintar();
      L.enfocar(document.querySelector(src ? '#tblDeu input:not([disabled])' : '#tblCre input'));
    });
  }
  L.buscadorCli($('pPro'), $('suggestCcpPro'), cargar, 'pro-buscar');
  function srcRow() { return cre.filter(function (c) { return c.id === src; })[0] || null; }
  // Reparte el saldo a favor entre las facturas tildadas, en el orden en que se tildaron.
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
    }).join('') : '<tr><td colspan="5" class="imp-vacio">' + (pro ? 'No hay saldos a nuestro favor con este proveedor.' : 'Elegí un proveedor.') + '</td></tr>';
    var falta = r2((srcRow() ? srcRow().favor : 0) - totalImp());
    $('tblDeu').querySelector('tbody').innerHTML = deu.length ? deu.map(function (r, i) {
      var on = imp[r.id] > 0, bloq = !src || (!on && falta <= 0.005);
      return '<tr class="fila' + (on ? ' on' : '') + (bloq ? ' off' : '') + '" data-i="' + i + '"><td><input type="checkbox"' + (on ? ' checked' : '') + (bloq ? ' disabled' : '') + ' aria-label="Imputar ' + esc(r.cte) + '"></td>'
        + '<td>' + esc(r.cte) + (r.detalle ? ' <small>' + esc(r.detalle) + '</small>' : '') + '</td><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(L.fechaEs(r.vto)) + '</td>'
        + '<td class="num">' + money(r.importe) + '</td><td class="num">' + money(r.saldo) + '</td><td class="num"><strong>' + (on ? money(imp[r.id]) : '') + '</strong></td></tr>';
    }).join('') : '<tr><td colspan="7" class="imp-vacio">' + (pro ? 'No hay facturas a pagar.' : '') + '</td></tr>';
    $('fFavor').textContent = money(cre.reduce(function (a, c) { return a + c.favor; }, 0));
    $('fPend').textContent = money(deu.reduce(function (a, r) { return a + r.saldo; }, 0));
    var t = totalImp();
    $('fApl').textContent = money(t);
    $('kFavor').textContent = money(srcRow() ? srcRow().favor : 0); $('kImp').textContent = money(t); $('kFalta').textContent = money(falta);
    $('btnAplicar').disabled = !src || t <= 0;
    $('tblApl').querySelector('tbody').innerHTML = apl.length ? apl.map(function (a, i) {
      return '<tr data-i="' + i + '"><td>' + esc(L.fechaEs(a.fecha)) + '</td><td>' + esc(a.src) + '</td><td>' + esc(a.dst) + '</td><td class="num">' + money(a.imp) + '</td><td>' + esc(a.usuario)
        + '</td><td class="acc"><button type="button" class="btn ghost btnDes">Deshacer</button></td></tr>';
    }).join('') : '<tr><td colspan="6">Sin aplicaciones.</td></tr>';
  }
  function foco(tabla, i) { var n = document.querySelector('#' + tabla + ' tr.fila[data-i="' + i + '"] input'); if (n && !n.disabled) n.focus(); }
  function elegirSrc(i) {
    var id = cre[i].id;
    src = src === id ? null : id; orden = []; $('aplErr').hidden = true; pintar();
    if (src) { var f = document.querySelector('#tblDeu input:not([disabled])'); if (f) f.focus(); } else foco('tblCre', i);
  }
  function alternar(i) {
    if (!src) { L.say('Primero tildá el saldo a favor (izquierda).'); return; }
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
    pro = null; cre = []; deu = []; apl = []; src = null; orden = []; imp = {};
    $('pPro').value = ''; $('pNom').value = ''; $('pSaldo').textContent = ''; $('aplErr').hidden = true;
    pintar(); $('pPro').focus();
  }
  $('btnCancelar').addEventListener('click', limpiar);
  $('btnAplicar').addEventListener('click', function () {
    var s = srcRow(), lista = orden.map(function (id) { return { id: id, imp: imp[id] }; }), t = totalImp();
    if (!s || t <= 0) { L.errores($('aplErr'), ['Tildá un saldo a favor y al menos una factura.']); return; }
    $('aplErr').hidden = true;
    if (!window.confirm('¿Aplicar $ ' + money(t) + ' de ' + s.cte + ' a ' + lista.length + ' factura(s)?')) return;
    L.bloq($('btnAplicar'), L.postJ('aplicar', { values: { src: s.id, imps: lista } })).then(function (d) {
      if (!d.ok) { L.errores($('aplErr'), [d.error]); return; }
      L.say(d.msg); limpiar();
    });
  });
  $('tblApl').addEventListener('click', function (e) {
    var b = e.target.closest('.btnDes'); if (!b) return;
    var a = apl[+b.closest('tr').getAttribute('data-i')];
    if (!window.confirm('¿Deshacer la aplicación de $ ' + money(a.imp) + ' de ' + a.src + ' a ' + a.dst + '?')) return;
    L.postJ('desaplicar', { id: a.id }).then(function (d) { (d.ok ? L.say(d.msg) : window.alert(d.error)); if (d.ok) cargar(pro.cod); });
  });
  pintar();
  $('pPro').focus();
})();
</script>
JS;
}

// ---------- Movimientos manuales ----------

function litoral_ccp_ui_abm(PDO $pdo)
{
    $tals = litoral_ccp_tals_abm($pdo);
    echo '<div class="cli-abm lit-cc lit-ccp">';
    echo '<p class="abm-hint">Débitos y créditos que se cargan a mano en la cuenta corriente del proveedor (saldos iniciales, ajustes, comprobantes que no pasan por Compras). '
        . 'No mueven caja ni IVA. Un débito queda a pagar hasta que se cancele con una orden de pago; un crédito queda a nuestro favor hasta que se aplique.</p>';
    echo '<section class="abm-ficha" id="fichaAbm">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_ccp_ui_pro_sec('Proveedor', '', true);
    litoral_cli_sec_open('Movimiento');
    echo '<div class="w2"><label for="aTipo">Tipo <span class="req">*</span></label><select id="aTipo"><option value="D">Débito (le debemos)</option><option value="C">Crédito (a nuestro favor)</option></select></div>';
    $to = '';
    foreach ($tals as $t) {
        $to .= '<option value="' . coscal_h($t['cod']) . '" data-letra="' . coscal_h($t['letra']) . '">' . coscal_h($t['cod'] . ' · ' . $t['des']) . '</option>';
    }
    echo '<div class="w3"><label for="aTal">Comprobante <span class="req">*</span></label><select id="aTal">' . $to . '</select></div>';
    echo '<div class="w1"><label>Letra</label><input id="aLet" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w1"><label for="aPv">P. venta <span class="req">*</span></label><input id="aPv" type="text" inputmode="numeric" maxlength="4" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="aNro">Número <span class="req">*</span></label><input id="aNro" type="text" inputmode="numeric" maxlength="8" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="aFec">Fecha <span class="req">*</span></label><input id="aFec" type="date"></div>';
    echo '<div class="w2"><label for="aVto">Vence</label><input id="aVto" type="date"></div>';
    echo '<div class="w2"><label for="aImp">Importe <span class="req">*</span></label><input id="aImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w10"><label for="aDet">Detalle <span class="req">*</span></label><input id="aDet" type="text" maxlength="50" autocomplete="off" placeholder="Ej.: saldo inicial, ajuste por diferencia de precio"></div>';
    litoral_cli_sec_close();
    echo '<div id="abmErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions" style="margin-bottom:1.4rem">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div>';
    litoral_cli_sec_open('Movimientos manuales del proveedor');
    echo '<div class="w12"><table class="cat-det" id="tblMan"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Tipo</th><th>Detalle</th><th>Vence</th><th class="num">Importe</th>'
        . '<th class="num">Pendiente</th><th></th></tr></thead><tbody></tbody></table></div>';
    litoral_cli_sec_close();
    echo '</section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, num = L.num;
  var editando = false, pro = null, man = [];
  var CAMPOS = ['aTipo','aTal','aPv','aNro','aFec','aVto','aImp','aDet'];
  L.decimales(document.querySelector('.lit-ccp'));
  function setEdit(on) {
    editando = on;
    CAMPOS.forEach(function (id) { $(id).disabled = !on; });
    $('btnAgregar').disabled = on || !pro; $('btnGrabar').disabled = !on; $('btnCancelar').disabled = !on;
    $('pPro').disabled = on;
    if (on) tipoCambio();
  }
  function limpiar() { ['aPv','aNro','aFec','aVto','aImp','aDet','aLet'].forEach(function (id) { $(id).value = ''; }); $('aTipo').value = 'D'; $('aTal').selectedIndex = 0; $('abmErr').hidden = true; }
  function cerrar() { limpiar(); setEdit(false); L.enfocar(pro ? $('btnAgregar') : $('pPro')); }
  function tipoCambio() { var d = $('aTipo').value === 'D'; $('aVto').disabled = !editando || !d; if (!d) $('aVto').value = ''; }
  function talCambio() { var o = $('aTal').selectedOptions[0]; $('aLet').value = o ? o.getAttribute('data-letra') : ''; }
  function cargar(cod) {
    L.getJ('pro&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      pro = d.pro; man = d.manuales || [];
      $('pPro').value = pro.cod; $('pNom').value = pro.nom;
      $('pSaldo').textContent = window.LitCCP.saldoTxt(pro);
      pintar(); setEdit(editando);
      if (!editando) $('btnAgregar').focus();
    });
  }
  L.buscadorCli($('pPro'), $('suggestCcpPro'), cargar, 'pro-buscar');
  L.enterSalta($('fichaAbm'), 'btnGrabar');
  function pintar() {
    $('tblMan').querySelector('tbody').innerHTML = man.length ? man.map(function (r, i) {
      return '<tr data-i="' + i + '"><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td>' + esc(r.tipo) + '</td><td>' + esc(r.detalle) + '</td><td>' + esc(r.tipo === 'Débito' ? L.fechaEs(r.vto) : '')
        + '</td><td class="num">' + money(r.imp) + '</td><td class="num">' + money(r.pend) + '</td><td class="acc">' + (r.borrable ? '<button type="button" class="btn ghost btnDel">Eliminar</button>' : '') + '</td></tr>';
    }).join('') : '<tr><td colspan="8">' + (pro ? 'No tiene movimientos manuales.' : 'Elegí un proveedor.') + '</td></tr>';
  }
  $('aTipo').addEventListener('change', tipoCambio);
  $('aTal').addEventListener('change', talCambio);
  $('aPv').addEventListener('blur', function () { if ($('aPv').value) $('aPv').value = L.pad($('aPv').value.replace(/\D/g, ''), 4); });
  $('aNro').addEventListener('blur', function () { if ($('aNro').value) $('aNro').value = L.pad($('aNro').value.replace(/\D/g, ''), 8); });
  $('aFec').addEventListener('change', function () { if ($('aTipo').value === 'D' && !$('aVto').value) $('aVto').value = $('aFec').value; });
  $('btnAgregar').addEventListener('click', function () {
    if (!pro) { L.say('Elegí el proveedor.'); return; }
    limpiar(); setEdit(true); $('aFec').value = L.hoy(); talCambio(); $('aTipo').focus();
  });
  $('btnCancelar').addEventListener('click', cerrar);
  $('btnGrabar').addEventListener('click', function () {
    var msgs = [], bad = [];
    function f(id, m) { msgs.push(m); bad.push(id); }
    if (!$('aTal').value) f('aTal', 'Elegí el comprobante.');
    if (!+$('aPv').value.replace(/\D/g, '')) f('aPv', 'Cargá el punto de venta.');
    if (!+$('aNro').value.replace(/\D/g, '')) f('aNro', 'Cargá el número.');
    if (!$('aFec').value) f('aFec', 'Cargá la fecha.');
    if ($('aVto').value && $('aFec').value && $('aVto').value < $('aFec').value) f('aVto', 'El vencimiento no puede ser anterior a la fecha.');
    if (num($('aImp').value) <= 0) f('aImp', 'El importe tiene que ser mayor a cero.');
    if (!$('aDet').value.trim()) f('aDet', 'Cargá el detalle.');
    if (msgs.length) { L.errores($('abmErr'), msgs, bad); return; }
    var deb = $('aTipo').value === 'D';
    if (!window.confirm('¿Grabar un ' + (deb ? 'débito' : 'crédito') + ' de $ ' + money(num($('aImp').value)) + ' en la cuenta de ' + pro.nom + '?')) return;
    L.bloq($('btnGrabar'), L.postJ('grabar', { values: { pro: pro.cod, tipo: $('aTipo').value, tal: $('aTal').value, pv: $('aPv').value, nro: $('aNro').value, fecha: $('aFec').value, vto: $('aVto').value,
      imp: num($('aImp').value), detalle: $('aDet').value } })).then(function (d) {
      if (!d.ok) { L.errores($('abmErr'), [d.error]); return; }
      L.say(d.msg);
      pro = null; man = []; $('pPro').value = ''; $('pNom').value = ''; $('pSaldo').textContent = '';
      pintar(); cerrar();
    });
  });
  $('tblMan').addEventListener('click', function (e) {
    var b = e.target.closest('.btnDel'); if (!b) return;
    var r = man[+b.closest('tr').getAttribute('data-i')];
    if (!window.confirm('¿Eliminar ' + r.cte + ' ($ ' + money(r.imp) + ') de la cuenta corriente?')) return;
    L.postJ('eliminar', { id: r.id }).then(function (d) { (d.ok ? L.say(d.msg) : window.alert(d.error)); if (d.ok) cargar(pro.cod); });
  });
  limpiar(); setEdit(false); pintar();
  $('pPro').focus();
})();
</script>
JS;
}

// ---------- Informes ----------

/** Hoja del informe (rptDoc) y botones Ver / Imprimir. */
function litoral_ccp_ui_rpt(PDO $pdo)
{
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnVer">Ver informe</button><button type="button" class="btn secondary" id="btnPrint">Imprimir</button></div>';
    echo '</section>';
    echo '<article class="coscal-rpt lit-rpt lit-iva-rpt" id="rptDoc" hidden>';
    $h = litoral_rpt_head($pdo, 'Cuenta corriente proveedores', 'Informe', '<p id="rptPer"></p><p id="rptEmitido"></p>');
    echo str_replace('<strong>Informe</strong>', '<strong id="rptTit">Informe</strong>', $h);
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div></article></div>';
    echo '<script>window.LIT_CCP_INF = ' . json_encode(['usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
// Ver / Imprimir comunes: cada pantalla define window.LitCCPInf.armar() → { q, tit, per, chips, html(d) }.
window.LitCCPRpt = function (armar) {
  var L = window.LitCC, $ = L.$, esc = L.esc, ocupado = false;
  function err(t) { var b = $('infErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }
  function generar(alListo) {
    if (ocupado) return;
    $('infErr').hidden = true;
    var a = armar();
    if (a.error) { err(a.error); return; }
    ocupado = true; $('btnVer').disabled = $('btnPrint').disabled = true;
    L.getJ(a.q).then(function (d) {
      if (!d.ok) { err(d.error || 'Error.'); return; }
      $('rptCuerpo').innerHTML = a.html(d);
      $('rptTit').textContent = a.tit; $('rptPer').textContent = a.per; $('rptFiltro').innerHTML = a.chips || '';
      $('rptEmitido').textContent = L.emitido(window.LIT_CCP_INF.usuario);
      $('rptDoc').hidden = false;
      if (alListo) alListo(); else $('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; $('btnVer').disabled = $('btnPrint').disabled = false; });
  }
  $('btnVer').addEventListener('click', function () { generar(); });
  $('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
  L.enterSalta($('infFiltro'), 'btnVer');
};
</script>
JS;
}

function litoral_ccp_ui_pro_filtro($w = 'w4', $opcional = false)
{
    echo '<div class="' . $w . ' fPro">';
    litoral_cli_lbl('pPro', 'Proveedor', !$opcional);
    echo '<div class="live-search"><input id="pPro" type="text" autocomplete="off" maxlength="60" placeholder="' . ($opcional ? 'Vacío = todos · Enter lista' : 'Código, razón, CUIT… Enter lista todo') . '">'
        . '<div id="suggestCcpPro" class="suggest" hidden></div></div></div>';
    echo '<div class="' . $w . ' fPro"><label for="pNom">Razón social</label><input id="pNom" type="text" readonly tabindex="-1"></div>';
}

function litoral_ccp_ui_inf(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-ccp lit-inf">';
    echo '<p class="abm-hint no-print">Movimientos de un proveedor con saldo anterior, o sus comprobantes pendientes (facturas a pagar con atraso y saldos a nuestro favor). '
        . 'En las órdenes de pago el haber incluye las retenciones: es lo que la orden cancela.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Informe');
    echo '<div class="w4"><label for="fTipo">Informe</label><select id="fTipo"><option value="mov">Movimientos de un proveedor</option><option value="saldos">Comprobantes pendientes de un proveedor</option></select></div>';
    litoral_ccp_ui_pro_filtro();
    echo '<div class="w2 fMov"><label for="fDes">Desde</label><input id="fDes" type="date" value="' . date('Y-01-01') . '"></div>';
    echo '<div class="w2 fMov"><label for="fHas">Hasta</label><input id="fHas" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w2 fAl"><label for="fAl">Atraso al</label><input id="fAl" type="date" value="' . date('Y-m-d') . '"></div>';
    litoral_cli_sec_close();
    litoral_ccp_ui_rpt($pdo);
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, pro = null;
  function td(v, cls) { return '<td class="num' + (cls ? ' ' + cls : '') + '">' + v + '</td>'; }
  function m0(n) { return n ? money(n) : ''; }
  function cab(p) { return '<p class="rec-cli">' + esc(p.cod + ' · ' + p.nom) + (p.cuit ? ' · CUIT ' + esc(window.LitCCP.cuit(p.cuit)) : '') + (p.tel ? ' · Tel. ' + esc(p.tel) : '') + '</p>'; }
  function tipoCambio() {
    var t = $('fTipo').value;
    document.querySelectorAll('.fMov').forEach(function (n) { n.hidden = t !== 'mov'; });
    document.querySelectorAll('.fAl').forEach(function (n) { n.hidden = t === 'mov'; });
    $('rptDoc').hidden = true;
  }
  $('fTipo').addEventListener('change', tipoCambio);
  L.buscadorCli($('pPro'), $('suggestCcpPro'), function (cod) {
    L.getJ('pro&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      pro = d.pro; $('pPro').value = pro.cod; $('pNom').value = pro.nom; L.siguiente($('pPro'));
    });
  }, 'pro-buscar');
  $('pPro').addEventListener('input', function () { if (pro && $('pPro').value.trim() !== pro.cod) { pro = null; $('pNom').value = ''; } });
  function htmlMov(d) {
    var h = cab(d.pro) + '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Detalle</th><th>Vence</th>'
      + '<th class="num">Debe</th><th class="num">Haber</th><th class="num">Saldo</th></tr></thead><tbody>';
    h += '<tr class="rpt-grp"><td colspan="6">Saldo anterior</td>' + td(money(d.anterior)) + '</tr>';
    d.rows.forEach(function (r) {
      h += '<tr><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td>' + esc(r.detalle) + '</td><td>' + esc(L.fechaEs(r.vto)) + '</td>' + td(m0(r.debe)) + td(m0(r.haber)) + td(money(r.saldo)) + '</tr>';
    });
    if (!d.rows.length) h += '<tr><td colspan="7">Sin movimientos en el período.</td></tr>';
    return h + '<tr class="rpt-sum"><td colspan="4">Totales del período</td>' + td(money(d.debe)) + td(money(d.haber)) + td(money(d.final)) + '</tr></tbody></table>';
  }
  function htmlSaldos(d) {
    var h = cab(d.pro) + '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Comprobante</th><th>Fecha</th><th>Vence</th><th class="num">Atraso</th><th class="num">Importe</th>'
      + '<th class="num">Pagado</th><th class="num">Saldo</th></tr></thead><tbody>';
    var ts = 0, tf = 0;
    d.deudas.forEach(function (r) {
      ts += r.saldo;
      h += '<tr><td>' + esc(r.cte) + '</td><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(L.fechaEs(r.vto)) + '</td>' + td(r.atraso ? r.atraso + ' d' : '') + td(money(r.importe)) + td(m0(r.pagos)) + td(money(r.saldo)) + '</tr>';
    });
    if (!d.deudas.length) h += '<tr><td colspan="7">No hay facturas a pagar.</td></tr>';
    h += '<tr class="rpt-sub"><td colspan="6">Total a pagar</td>' + td(money(ts)) + '</tr>';
    if (d.creditos.length) {
      h += '<tr class="rpt-grp"><td colspan="7">Saldos a nuestro favor sin aplicar</td></tr>';
      d.creditos.forEach(function (c) { tf += c.favor; h += '<tr><td>' + esc(c.cte) + '</td><td>' + esc(L.fechaEs(c.fecha)) + '</td><td colspan="4">' + esc(c.detalle) + '</td>' + td('− ' + money(c.favor)) + '</tr>'; });
    }
    return h + '<tr class="rpt-sum"><td colspan="6">Saldo</td>' + td(money(ts - tf)) + '</tr></tbody></table>';
  }
  window.LitCCPRpt(function () {
    var t = $('fTipo').value;
    if (!pro) return { error: 'Elegí el proveedor.' };
    return t === 'mov'
      ? { q: 'mov&pro=' + pro.cod + '&desde=' + $('fDes').value + '&hasta=' + $('fHas').value, tit: 'Movimientos de cuenta corriente', per: 'Del ' + L.fechaEs($('fDes').value) + ' al ' + L.fechaEs($('fHas').value), html: htmlMov }
      : { q: 'saldos&pro=' + pro.cod + '&fecha=' + $('fAl').value, tit: 'Comprobantes pendientes', per: 'Al ' + L.fechaEs($('fAl').value), html: htmlSaldos };
  });
  tipoCambio();
  $('fTipo').focus();
})();
</script>
JS;
}

function litoral_ccp_ui_pagos(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-ccp lit-inf">';
    echo '<p class="abm-hint no-print">Órdenes de pago del período con lo que cancelan, las retenciones por impuesto y cómo se pagó el neto. Tocá una fila del informe en pantalla para ver el detalle.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Informe de pagos');
    echo '<div class="w2"><label for="fDes">Desde</label><input id="fDes" type="date" value="' . date('Y-m-01') . '"></div>';
    echo '<div class="w2"><label for="fHas">Hasta</label><input id="fHas" type="date" value="' . date('Y-m-d') . '"></div>';
    litoral_ccp_ui_pro_filtro('w4', true);
    litoral_cli_sec_close();
    litoral_ccp_ui_rpt($pdo);
    echo '<div class="cli-abm lit-cc lit-ccp no-print"><div id="opVer" hidden></div></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, pro = null;
  function td(v) { return '<td class="num">' + v + '</td>'; }
  function m0(n) { return n ? money(n) : ''; }
  L.buscadorCli($('pPro'), $('suggestCcpPro'), function (cod) {
    L.getJ('pro&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      pro = d.pro; $('pPro').value = pro.cod; $('pNom').value = pro.nom; L.siguiente($('pPro'));
    });
  }, 'pro-buscar');
  $('pPro').addEventListener('input', function () { if (pro && $('pPro').value.trim() !== pro.cod) { pro = null; $('pNom').value = ''; } });
  function html(d) {
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Fecha</th><th>Orden</th><th>Proveedor</th><th class="num">Cancela</th><th class="num">IIBB</th><th class="num">Municipal</th>'
      + '<th class="num">Ganancias</th><th class="num">Neto</th><th class="num">Efectivo</th><th class="num">Ch. propios</th><th class="num">Ch. terceros</th><th class="num">Transf.</th></tr></thead><tbody>';
    d.rows.forEach(function (r) {
      h += '<tr class="iva-row" data-id="' + r.id + '"><td>' + esc(L.fechaEs(r.fecha)) + '</td><td>' + esc(r.nro) + '</td><td>' + esc(r.pro) + '</td>' + td(money(r.aplicado)) + td(m0(r.dgr)) + td(m0(r.mun)) + td(m0(r.gan))
        + td('<strong>' + money(r.neto) + '</strong>') + td(m0(r.efe)) + td(m0(r.chp)) + td(m0(r.ch3)) + td(m0(r.trf)) + '</tr>';
    });
    if (!d.rows.length) h += '<tr><td colspan="12">No hay órdenes de pago en el período.</td></tr>';
    var t = d.tot;
    return h + '<tr class="rpt-sum"><td colspan="3">Total · ' + d.rows.length + ' orden(es)</td>' + td(money(t.aplicado)) + td(money(t.dgr)) + td(money(t.mun)) + td(money(t.gan)) + td(money(t.neto))
      + td(money(t.efe)) + td(money(t.chp)) + td(money(t.ch3)) + td(money(t.trf)) + '</tr></tbody></table>';
  }
  window.LitCCPRpt(function () {
    if ($('fDes').value > $('fHas').value) return { error: 'La fecha desde es posterior a la hasta.' };
    var q = 'pagos&desde=' + $('fDes').value + '&hasta=' + $('fHas').value + (pro ? '&pro=' + pro.cod : '');
    $('opVer').hidden = true;
    return { q: q, tit: 'Informe de pagos a proveedores', per: 'Del ' + L.fechaEs($('fDes').value) + ' al ' + L.fechaEs($('fHas').value),
      chips: pro ? '<span>Proveedor: ' + esc(pro.cod + ' · ' + pro.nom) + '</span>' : '', html: html };
  });
  $('rptCuerpo').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-id]'); if (!tr) return;
    L.getJ('ver&id=' + tr.getAttribute('data-id')).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      $('opVer').innerHTML = window.LitCCP.detalle(d.row) + '<div class="form-actions"><button type="button" class="btn secondary" id="btnImpOp">Reimprimir la orden</button></div></div>';
      $('opVer').hidden = false;
      $('btnImpOp').addEventListener('click', function () { window.LitCCP.imprimirOP(d.row.id); });
      $('opVer').scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  });
  $('fDes').focus();
})();
</script>
JS;
}

function litoral_ccp_ui_resumen(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-ccp lit-inf">';
    echo '<p class="abm-hint no-print">Saldo de cuenta corriente de todos los proveedores: cuánto les debemos, lo que tenemos a favor, lo vencido y la mora, con la última compra y el último pago.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Resumen cta cte');
    echo '<div class="w2"><label for="fAl">Vencido al</label><input id="fAl" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w3"><label for="fOrd">Ordenar por</label><select id="fOrd"><option value="nom">Nombre</option><option value="saldo">Saldo (mayor primero)</option>'
        . '<option value="mora">Mora (más atrasado primero)</option></select></div>';
    echo '<div class="w4 chk-end"><label class="check"><input type="checkbox" id="fVenc"> Solo con deuda vencida</label></div>';
    litoral_cli_sec_close();
    litoral_ccp_ui_rpt($pdo);
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money;
  function td(v, cls) { return '<td class="num' + (cls ? ' ' + cls : '') + '">' + v + '</td>'; }
  function m0(n) { return n ? money(n) : ''; }
  function html(d) {
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Proveedor</th><th>Teléfono</th><th class="num">Le debemos</th><th class="num">A favor</th><th class="num">Saldo</th>'
      + '<th class="num">Vencido</th><th class="num">Mora</th><th>Últ. compra</th><th>Últ. pago</th></tr></thead><tbody>';
    var T = { deuda: 0, favor: 0, saldo: 0, vencido: 0 };
    d.rows.forEach(function (r) {
      Object.keys(T).forEach(function (k) { T[k] += r[k]; });
      h += '<tr><td>' + esc(r.cod + ' · ' + r.nom) + '</td><td>' + esc(r.tel) + '</td>' + td(m0(r.deuda)) + td(m0(r.favor)) + td(money(r.saldo), r.saldo < 0 ? 'rpt-neg' : '') + td(m0(r.vencido))
        + td(r.mora ? r.mora + ' d' : '') + '<td>' + esc(L.fechaEs(r.ultCompra)) + '</td><td>' + esc(L.fechaEs(r.ultPago)) + '</td></tr>';
    });
    if (!d.rows.length) h += '<tr><td colspan="9">No hay proveedores con saldo.</td></tr>';
    return h + '<tr class="rpt-sum"><td colspan="2">Total · ' + d.rows.length + ' proveedor(es)</td>' + td(money(T.deuda)) + td(money(T.favor)) + td(money(T.saldo)) + td(money(T.vencido))
      + '<td colspan="3"></td></tr></tbody></table>';
  }
  window.LitCCPRpt(function () {
    return { q: 'resumen&fecha=' + $('fAl').value + '&orden=' + $('fOrd').value + ($('fVenc').checked ? '&vencidos=1' : ''), tit: 'Resumen de cuenta corriente de proveedores',
      per: 'Al ' + L.fechaEs($('fAl').value), chips: '<span>Orden: ' + esc($('fOrd').selectedOptions[0].textContent) + '</span>' + ($('fVenc').checked ? '<span>Solo con deuda vencida</span>' : ''), html: html };
  });
  $('fAl').focus();
})();
</script>
JS;
}
