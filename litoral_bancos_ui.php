<?php

// Pantallas de Bancos. La lógica y el ajax están en litoral_bancos.php; el JS común es window.LitCC (litoral_cc_ui.php).

function litoral_sim_bancos($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    litoral_cc_ensure($pdo);
    litoral_cc_ui_comun($pdo, $itemId, 'bancos');
    if ($itemId === 'bco-ctas') {
        litoral_ctb_ui($pdo);
    } elseif ($itemId === 'bco-che3') {
        litoral_ch3_ui_abm($pdo);
    } else {
        litoral_ch3_ui_inf($pdo);
    }
}

function litoral_ctb_ui(PDO $pdo)
{
    litoral_ctb_ensure($pdo);
    $bo = '<option value="">—</option>';
    foreach (litoral_pago_bancos($pdo) as $cod => $nom) {
        $bo .= '<option value="' . coscal_h($cod) . '">' . coscal_h($cod . ' · ' . $nom) . '</option>';
    }
    $mo = '';
    foreach (LITORAL_CTB_MONEDAS as $k => $v) {
        $mo .= '<option value="' . coscal_h($k) . '">' . coscal_h($k . ' · ' . $v) . '</option>';
    }
    echo '<style>.lit-ctb .ctb-uso{display:inline-block;margin:0 .2rem .1rem 0;padding:.05rem .45rem;border-radius:999px;font-size:.72rem;font-weight:600;background:#e0f2fe;color:#075985}
.lit-ctb tr.ctb-off td{opacity:.55}.lit-ctb .ctb-chk{display:flex;flex-wrap:wrap;gap:.4rem 1.4rem;align-items:center;padding-top:1.3rem}
.lit-ctb .ctb-chk label{display:flex;gap:.4rem;align-items:center;font-weight:500;margin:0}</style>';
    echo '<div class="cli-abm lit-cc lit-ctb">';
    echo '<p class="abm-hint">Las cuentas bancarias de la empresa. Desde acá se define en qué cuentas se acreditan las transferencias que hacen los clientes (recibos y facturas) '
        . 'y con cuáles se paga a los proveedores (cheques propios y transferencias de la orden de pago). Una cuenta inactiva no aparece en ninguna pantalla.</p>';
    echo '<section class="abm-ficha" id="fichaBus">';
    litoral_cli_sec_open('Cuentas');
    echo '<div class="w12 form-actions" style="margin:0"><button type="button" class="btn secondary" id="btnAgregarTop">Agregar cuenta</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblLista"><thead><tr><th>Descripción</th><th>Banco</th><th>Suc.</th><th>Cuenta</th><th>Mon.</th><th>CBU</th>'
        . '<th class="num">Saldo</th><th>Se usa para</th><th>Estado</th></tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="fichaCta">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_cli_sec_open('Datos de la cuenta');
    echo '<div class="w4"><label for="kDes">Descripción <span class="req">*</span></label><input id="kDes" type="text" maxlength="25" autocomplete="off" placeholder="Ej.: Nación cta cte"></div>';
    echo '<div class="w4"><label for="kBco">Banco <span class="req">*</span></label><select id="kBco">' . $bo . '</select></div>';
    echo '<div class="w4"><label for="kSuc">Sucursal</label><input id="kSuc" type="text" maxlength="30" autocomplete="off"></div>';
    echo '<div class="w3"><label for="kCta">Nº de cuenta <span class="req">*</span></label><input id="kCta" type="text" maxlength="15" autocomplete="off"></div>';
    echo '<div class="w2"><label for="kMon">Moneda <span class="req">*</span></label><select id="kMon">' . $mo . '</select></div>';
    echo '<div class="w4"><label for="kCbu">CBU</label><input id="kCbu" type="text" inputmode="numeric" maxlength="22" autocomplete="off" placeholder="22 dígitos"></div>';
    echo '<div class="w3"><label>Saldo actual</label><input id="kSaldo" type="text" class="fe-num" readonly tabindex="-1"></div>';
    echo '<div class="w2"><label for="kSal">Saldo inicial <span class="req">*</span></label><input id="kSal" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w2"><label for="kFec">Al día <span class="req">*</span></label><input id="kFec" type="date"></div>';
    echo '<div class="w8 ctb-chk"><label><input id="kTrf" type="checkbox"> Acredita transferencias de clientes</label>'
        . '<label><input id="kPag" type="checkbox"> Se usa para pagar a proveedores</label><label><input id="kAct" type="checkbox"> Activa</label></div>';
    echo '<p class="abm-hint w12" id="kUsos"></p>';
    litoral_cli_sec_close();
    echo '<div id="abmErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnBorrar" disabled>Borrar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, num = L.num;
  var CAMPOS = ['kDes','kBco','kSuc','kCta','kMon','kCbu','kSal','kFec','kTrf','kPag','kAct'];
  var modo = 'idle', lista = [], sel = null;
  L.decimales($('fichaCta'));
  function setModo(m) {
    modo = m;
    var edit = m === 'alta' || m === 'edicion';
    CAMPOS.forEach(function (id) { $(id).disabled = !edit; });
    $('btnAgregar').disabled = $('btnAgregarTop').disabled = edit;
    $('btnModificar').disabled = m !== 'consulta';
    $('btnBorrar').disabled = m !== 'consulta';
    $('btnGrabar').disabled = !edit; $('btnCancelar').disabled = !edit && m !== 'consulta';
  }
  function limpiar() {
    ['kDes','kBco','kSuc','kCta','kCbu','kSal','kFec','kSaldo'].forEach(function (id) { $(id).value = ''; });
    $('kMon').value = '$'; $('kTrf').checked = $('kPag').checked = $('kAct').checked = false;
    $('kUsos').textContent = ''; $('abmErr').hidden = true; sel = null;
    document.querySelectorAll('#tblLista .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
  }
  function cerrar() { limpiar(); setModo('idle'); L.enfocar($('btnAgregarTop')); }
  function usosTxt(r) {
    var u = [];
    if (r.trf) u.push('Transferencias de clientes');
    if (r.pagos) u.push('Pagos a proveedores');
    return u;
  }
  function cargar() {
    return L.getJ('lista').then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      lista = d.rows || [];
      $('tblLista').querySelector('tbody').innerHTML = lista.length ? lista.map(function (r, i) {
        var u = usosTxt(r);
        return '<tr class="iva-row' + (r.activo ? '' : ' ctb-off') + '" tabindex="0" data-i="' + i + '"><td><strong>' + esc(r.des) + '</strong></td><td>' + esc(r.bnom || r.bco) + '</td><td>' + esc(r.suc)
          + '</td><td>' + esc(r.cta) + '</td><td>' + esc(r.mon) + '</td><td>' + esc(r.cbu) + '</td><td class="num">' + money(r.saldo) + '</td><td>'
          + (u.length ? u.map(function (x) { return '<span class="ctb-uso">' + esc(x) + '</span>'; }).join('') : '<small>Ninguno</small>') + '</td><td>' + (r.activo ? 'Activa' : 'Inactiva') + '</td></tr>';
      }).join('') : '<tr><td colspan="9">Todavía no hay cuentas. Cargá la primera con Agregar cuenta.</td></tr>';
    });
  }
  function mostrar(r, tr) {
    sel = r;
    document.querySelectorAll('#tblLista .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
    if (tr) tr.classList.add('is-sel');
    $('kDes').value = r.des; $('kBco').value = r.bco; $('kSuc').value = r.suc; $('kCta').value = r.cta; $('kMon').value = r.mon; $('kCbu').value = r.cbu;
    $('kSal').value = money(r.saldoI); $('kFec').value = r.fecha; $('kSaldo').value = money(r.saldo);
    $('kTrf').checked = r.trf; $('kPag').checked = r.pagos; $('kAct').checked = r.activo;
    $('abmErr').hidden = true; $('kUsos').textContent = '';
    setModo('consulta');
    L.getJ('usos&id=' + r.id).then(function (d) {
      if (d.ok && sel === r) $('kUsos').textContent = d.usos.length ? 'Tiene ' + d.usos.join(', ') + ': no se puede borrar (se puede dejar inactiva).' : 'Todavía no tiene movimientos.';
    });
  }
  L.enterSalta($('fichaCta'), 'btnGrabar');
  $('kSal').addEventListener('blur', function () { if ($('kSal').value) $('kSal').value = money(num($('kSal').value)); });
  $('kCbu').addEventListener('input', function () { $('kCbu').value = $('kCbu').value.replace(/\D/g, ''); });
  $('tblLista').addEventListener('click', function (e) {
    var tr = e.target.closest('.iva-row'); if (!tr || (modo !== 'idle' && modo !== 'consulta')) return;
    mostrar(lista[+tr.getAttribute('data-i')], tr);
    $('fichaCta').scrollIntoView({ behavior: 'smooth', block: 'start' });
    L.enfocar($('btnModificar'));
  });
  $('tblLista').addEventListener('keydown', function (e) { var tr = e.target.closest('.iva-row'); if (tr && e.key === 'Enter') { e.preventDefault(); tr.click(); } });
  function agregar() {
    limpiar(); setModo('alta');
    $('kFec').value = L.hoy(); $('kSal').value = money(0); $('kTrf').checked = $('kPag').checked = $('kAct').checked = true;
    $('kDes').focus();
  }
  $('btnAgregar').addEventListener('click', agregar);
  $('btnAgregarTop').addEventListener('click', agregar);
  $('btnModificar').addEventListener('click', function () { if (sel) { setModo('edicion'); $('kDes').focus(); } });
  $('btnCancelar').addEventListener('click', cerrar);
  $('btnBorrar').addEventListener('click', function () {
    if (!sel || !window.confirm('¿Borrar la cuenta ' + sel.des + '?')) return;
    L.postJ('borrar', { id: sel.id }).then(function (d) { (d.ok ? L.say(d.msg) : window.alert(d.error)); if (d.ok) { cerrar(); cargar(); } });
  });
  $('btnGrabar').addEventListener('click', function () {
    var msgs = [], bad = [];
    function f(id, m) { msgs.push(m); bad.push(id); }
    function cbuOk(c) {
      function dv(s, w) { var t = 0; for (var i = 0; i < s.length; i++) t += Number(s[i]) * w[i % w.length]; return (10 - t % 10) % 10; }
      return /^\d{22}$/.test(c) && dv(c.slice(0, 7), [7, 1, 3, 9]) === +c[7] && dv(c.slice(8, 21), [3, 9, 7, 1]) === +c[21];
    }
    if (!$('kDes').value.trim()) f('kDes', 'Cargá la descripción.');
    if (!$('kBco').value) f('kBco', 'Elegí el banco.');
    if (!$('kCta').value.trim()) f('kCta', 'Cargá el número de cuenta.');
    if ($('kCbu').value && $('kCbu').value.length !== 22) f('kCbu', 'El CBU son 22 dígitos.');
    else if ($('kCbu').value && !cbuOk($('kCbu').value)) f('kCbu', 'El CBU no es válido (no cierran los dígitos verificadores).');
    if (!$('kFec').value) f('kFec', 'Cargá la fecha del saldo inicial.');
    if (msgs.length) { L.errores($('abmErr'), msgs, bad); return; }
    if ($('kAct').checked && !$('kTrf').checked && !$('kPag').checked && !window.confirm('La cuenta no va a aparecer para transferencias de clientes ni para pagos. ¿Grabar igual?')) return;
    $('btnGrabar').disabled = true;
    L.postJ('grabar', { values: { id: modo === 'edicion' && sel ? sel.id : 0, desc: $('kDes').value, banco: $('kBco').value, suc: $('kSuc').value, cuenta: $('kCta').value,
      moneda: $('kMon').value, cbu: $('kCbu').value, saldoI: num($('kSal').value), fecha: $('kFec').value,
      trf: $('kTrf').checked, pagos: $('kPag').checked, activo: $('kAct').checked } }).then(function (d) {
      if (!d.ok) { L.errores($('abmErr'), [d.error]); $('btnGrabar').disabled = false; return; }
      L.say(d.msg); cerrar(); cargar();
    }).catch(function () { L.errores($('abmErr'), ['Error de conexión.']); $('btnGrabar').disabled = false; });
  });
  limpiar(); setModo('idle'); cargar();
  $('btnAgregarTop').focus();
})();
</script>
JS;
}

function litoral_ch3_ui_estados($todos, $sel = '')
{
    $o = $todos ? '<option value="todos">Todos</option>' : '';
    foreach (LITORAL_CH3_ESTADOS as $k => $v) {
        $o .= '<option value="' . $k . '"' . ((string)$k === (string)$sel ? ' selected' : '') . '>' . coscal_h($v) . '</option>';
    }
    return $o;
}

function litoral_ch3_ui_abm(PDO $pdo)
{
    $bo = '<option value="">—</option>';
    foreach (litoral_pago_bancos($pdo) as $cod => $nom) {
        $bo .= '<option value="' . coscal_h($cod) . '">' . coscal_h($cod . ' · ' . $nom) . '</option>';
    }
    echo '<style>.lit-ch3 .ch3-est{display:inline-block;padding:.05rem .45rem;border-radius:999px;font-size:.75rem;font-weight:600;background:#e2e8f0}
.lit-ch3 .ch3-e1{background:#dcfce7;color:#166534}.lit-ch3 .ch3-e2{background:#dbeafe;color:#1e40af}.lit-ch3 .ch3-e4{background:#f3e8ff;color:#6b21a8}
.lit-ch3 .ch3-e5{background:#fee2e2;color:#991b1b}.lit-ch3 .ch3-vencido td.ch3-vto{color:#b91c1c;font-weight:600}
.lit-ch3 .cat-scroll{max-height:320px;overflow:auto}</style>';
    echo '<div class="cli-abm lit-cc lit-ch3">';
    echo '<p class="abm-hint">Cheques de terceros que recibimos. Los que entran con un recibo o una factura se cargan solos; acá se cargan los que llegan por fuera '
        . '(saldos iniciales, canjes) y se corrigen los datos. Un cheque en cartera sale con la orden de pago o el depósito.</p>';

    echo '<section class="abm-ficha" id="fichaBus">';
    litoral_cli_sec_open('Cartera');
    echo '<div class="w5"><label for="bQ">Buscar</label><input id="bQ" type="text" maxlength="40" autocomplete="off" placeholder="Número, banco, cliente, titular… Enter busca" data-enter="btnBuscar"></div>';
    echo '<div class="w2"><label for="bEst">Estado</label><select id="bEst">' . litoral_ch3_ui_estados(true, 1) . '</select></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnBuscar">Buscar</button></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAgregarTop">Agregar</button></div>';
    echo '<div class="w12"><strong id="tblTit">En cartera</strong></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblLista"><thead><tr><th>Banco</th><th>Suc.</th><th>Cuenta</th><th>Número</th><th>Vence</th>'
        . '<th class="num">Importe</th><th>Cliente</th><th>Estado</th><th>Origen</th></tr></thead><tbody></tbody><tfoot><tr><td colspan="5">Total</td><td class="num" id="tblTot"></td><td colspan="3"></td></tr></tfoot></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="fichaChe">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_cli_sec_open('Datos del cheque');
    echo '<div class="w4">';
    litoral_cli_lbl('cCli', 'Cliente', true);
    echo '<div class="live-search"><input id="cCli" type="text" autocomplete="off" maxlength="60" placeholder="Código, razón, CUIT… Enter lista todo">'
        . '<div id="suggestCcCli" class="suggest" hidden></div></div></div>';
    echo '<div class="w5"><label for="cNom">Razón social</label><input id="cNom" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w2"><label for="cIng">Ingreso <span class="req">*</span></label><input id="cIng" type="date"></div>';
    echo '<div class="w4"><label for="cBco">Banco <span class="req">*</span></label><select id="cBco">' . $bo . '</select></div>';
    echo '<div class="w1"><label for="cSuc">Suc.</label><input id="cSuc" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w2"><label for="cCta">Cuenta <span class="req">*</span></label><input id="cCta" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w2"><label for="cNro">Número <span class="req">*</span></label><input id="cNro" type="text" inputmode="numeric" maxlength="8" data-pad="8" autocomplete="off"></div>';
    echo '<div class="w2"><label for="cVto">Vence <span class="req">*</span></label><input id="cVto" type="date"></div>';
    echo '<div class="w2"><label for="cImp">Importe <span class="req">*</span></label><input id="cImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w4"><label for="cTit">Titular <span class="req">*</span></label><input id="cTit" type="text" maxlength="50" autocomplete="off"></div>';
    echo '<div class="w3"><label for="cCuit">CUIT del titular</label><input id="cCuit" type="text" inputmode="numeric" maxlength="13" autocomplete="off"></div>';
    echo '<div class="w2"><label for="cEst">Estado <span class="req">*</span></label><select id="cEst">' . litoral_ch3_ui_estados(false) . '</select></div>';
    echo '<div class="w2" id="wGas" hidden><label for="cGas">Gasto bancario</label><input id="cGas" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off" placeholder="0,00"></div>';
    echo '<div class="w12"><label for="cDet">Detalle</label><input id="cDet" type="text" maxlength="50" autocomplete="off" placeholder="Ej.: canje con…, rechazado por falta de fondos"></div>';
    echo '<p class="abm-hint w12" id="cRech" hidden></p>';
    echo '<p class="abm-hint w12" id="cOrigen"></p>';
    litoral_cli_sec_close();
    echo '<div id="abmErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnBorrar" disabled>Borrar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, num = L.num;
  var CAMPOS = ['cCli','cIng','cBco','cSuc','cCta','cNro','cVto','cImp','cTit','cCuit','cEst','cGas','cDet'];
  var MANUALES = ['1','3','5','6'];
  var modo = 'idle', lista = [], sel = null, cli = null;
  L.decimales($('fichaChe'));
  function setModo(m) {
    modo = m;
    var edit = m === 'alta' || m === 'edicion';
    CAMPOS.forEach(function (id) { $(id).disabled = !edit; });
    if (edit && sel && (sel.fijo || sel.rech)) { $('cCli').disabled = true; $('cImp').disabled = true; }
    if (edit && sel && sel.soloEstado) CAMPOS.forEach(function (id) { $(id).disabled = id !== 'cEst' && id !== 'cGas'; });
    var permitidos = sel && sel.soloEstado && edit ? ['4','5'] : MANUALES;
    Array.prototype.forEach.call($('cEst').options, function (o) { o.disabled = permitidos.indexOf(o.value) < 0 && !(sel && String(sel.estado) === o.value); });
    pintarRech();
    $('btnAgregar').disabled = $('btnAgregarTop').disabled = edit;
    $('btnModificar').disabled = m !== 'consulta' || !sel || !!sel.bloqueo;
    $('btnBorrar').disabled = m !== 'consulta' || !sel || !sel.borrable;
    $('btnGrabar').disabled = !edit; $('btnCancelar').disabled = !edit && m !== 'consulta';
    $('bQ').disabled = $('bEst').disabled = $('btnBuscar').disabled = edit;
  }
  function limpiar() {
    CAMPOS.forEach(function (id) { $(id).value = ''; });
    $('cNro').setAttribute('data-pad', '8'); $('cNro').maxLength = 8;
    $('cNom').value = ''; $('cEst').value = '1'; $('cOrigen').textContent = ''; $('abmErr').hidden = true;
    sel = null; cli = null;
    document.querySelectorAll('#tblLista .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
  }
  function cerrar() { limpiar(); setModo('idle'); L.enfocar($('bQ')); }
  function pintarRech() {
    var est = $('cEst').value, t = '', gas = false, imp = sel ? sel.imp : num($('cImp').value);
    if (modo === 'edicion' && sel && est === '5' && sel.estado !== 5) {
      gas = true;
      var g = num($('cGas').value);
      t = 'Al grabar se debitan $ ' + money(imp + g) + ' en la cuenta corriente de ' + (sel.cliNom || 'el cliente') + (g > 0 ? ' (cheque + gasto bancario)' : '')
        + (sel.opPro ? '; y como salió en la O.P. ' + sel.opNro + ', vuelve a quedar la deuda con ' + (sel.detalle || 'el proveedor') + ' por $ ' + money(sel.imp) : '') + '.';
    } else if (modo === 'edicion' && sel && sel.estado === 5 && est !== '5' && sel.rech) {
      t = 'Al grabar se borran los débitos del rechazo (' + [sel.rech.cc, sel.rech.ccp].filter(Boolean).join(' y ') + '), si todavía no tienen pagos.';
    } else if (modo === 'alta' && est === '5') {
      t = 'Cargado directamente como rechazado no genera débito: para debitarlo, cargalo en cartera y después pasalo a Rechazado.';
    }
    $('wGas').hidden = !gas; if (!gas) $('cGas').value = '';
    $('cRech').textContent = t; $('cRech').hidden = !t;
  }
  $('cEst').addEventListener('change', pintarRech);
  $('cGas').addEventListener('input', pintarRech);
  function buscar() {
    var est = $('bEst').value, q = $('bQ').value.trim();
    return L.getJ('lista&estado=' + encodeURIComponent(est) + '&q=' + encodeURIComponent(q)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      lista = d.rows || [];
      var hoy = L.hoy(), tot = 0;
      $('tblTit').textContent = $('bEst').selectedOptions[0].textContent + (q ? ' · "' + q + '"' : '') + ' (' + lista.length + (lista.length >= 300 ? ', se muestran los primeros 300' : '') + ')';
      $('tblLista').querySelector('tbody').innerHTML = lista.length ? lista.map(function (r, i) {
        tot += r.imp;
        var venc = r.estado === 1 && r.vto && r.vto < hoy;
        return '<tr class="iva-row' + (venc ? ' ch3-vencido' : '') + '" tabindex="0" data-i="' + i + '"><td>' + esc(r.bnom || r.bco) + '</td><td>' + esc(r.suc) + '</td><td>' + esc(r.cta) + '</td><td>' + esc(r.nro)
          + '</td><td class="ch3-vto">' + esc(L.fechaEs(r.vto)) + '</td><td class="num">' + money(r.imp) + '</td><td>' + esc(r.cliNom || r.cli) + '</td><td><span class="ch3-est ch3-e' + r.estado + '">' + esc(r.estadoNom)
          + '</span></td><td>' + esc(r.origen) + '</td></tr>';
      }).join('') : '<tr><td colspan="9">' + (q ? 'No hay cheques que coincidan.' : 'No hay cheques en ese estado.') + '</td></tr>';
      $('tblTot').textContent = money(tot);
    });
  }
  function mostrar(r) {
    sel = r; cli = { cod: r.cli, nom: r.cliNom };
    $('cCli').value = r.cli; $('cNom').value = r.cliNom; $('cIng').value = r.ing; $('cBco').value = r.bco; $('cSuc').value = r.suc; $('cCta').value = r.cta;
    var viejo = !/^\d{0,8}$/.test(r.nro);
    if (viejo) { $('cNro').removeAttribute('data-pad'); $('cNro').maxLength = 20; }
    $('cNro').value = r.nro; $('cVto').value = r.vto; $('cImp').value = money(r.imp); $('cTit').value = r.titular; $('cCuit').value = r.cuit;
    $('cEst').value = String(r.estado); $('cDet').value = r.detalle;
    var t = 'Origen: ' + r.origen + '.';
    if (r.fecDestino && r.estado !== 1) t += ' Cambió de estado el ' + L.fechaEs(r.fecDestino) + '.';
    if (r.rech) t += ' Rechazado: se debitaron $ ' + money(r.rech.imp) + ' al cliente' + (r.rech.cc ? ' (' + r.rech.cc + ')' : '') + (r.rech.ccp ? ' y volvió la deuda con el proveedor (' + r.rech.ccp + ')' : '') + '.';
    if (r.bloqueo) t += ' ' + r.bloqueo;
    else if (r.soloEstado) t += ' Salió en la O.P. ' + r.opNro + ': solo cambia entre Entregado y Rechazado (si el proveedor lo devuelve).';
    else if (r.fijo) t += ' El cliente y el importe vienen del comprobante y no se cambian; se borra anulando ese comprobante.';
    $('cOrigen').textContent = t;
    $('abmErr').hidden = true;
    setModo('consulta');
  }
  function ver(i, tr) {
    L.getJ('ver&id=' + lista[i].id).then(function (d) {
      if (!d.ok) { L.say(d.error); buscar(); return; }
      document.querySelectorAll('#tblLista .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
      tr.classList.add('is-sel');
      mostrar(d.row);
      $('fichaChe').scrollIntoView({ behavior: 'smooth', block: 'start' });
      L.enfocar($('btnModificar').disabled ? $('btnCancelar') : $('btnModificar'));
    });
  }
  L.buscadorCli($('cCli'), $('suggestCcCli'), function (cod) {
    L.getJ('cli&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      cli = d.cli; $('cCli').value = cli.cod; $('cNom').value = cli.nom;
      if (!$('cTit').value) { $('cTit').value = cli.nom; if (!$('cCuit').value) $('cCuit').value = cli.cuit || ''; }
      L.siguiente($('cCli'));
    });
  });
  $('cCli').addEventListener('input', function () { if (cli && $('cCli').value.trim() !== cli.cod) { cli = null; $('cNom').value = ''; } });
  $('cTit').addEventListener('change', function () {
    if (cli && cli.cuit && $('cCuit').value.replace(/\D/g, '') === cli.cuit && $('cTit').value.trim().toUpperCase() !== String(cli.nom).toUpperCase()) $('cCuit').value = '';
  });
  L.enterSalta($('fichaChe'), 'btnGrabar');
  L.enterSalta($('fichaBus'), 'btnBuscar');
  $('cNro').addEventListener('change', function () {
    var nro = $('cNro').value;
    if (!nro || (modo !== 'alta' && modo !== 'edicion') || (sel && sel.nro === nro)) return;
    if (!$('cBco').value || !$('cCta').value.trim()) return;
    L.getJ('dup&bco=' + encodeURIComponent($('cBco').value) + '&cta=' + encodeURIComponent($('cCta').value.trim()) + '&nro=' + encodeURIComponent(nro) + '&id=' + (modo === 'edicion' && sel ? sel.id : 0)).then(function (d) {
      if (!d.ok || !d.dup) { if ($('abmErr').dataset.dup) { $('abmErr').hidden = true; delete $('abmErr').dataset.dup; } return; }
      $('abmErr').dataset.dup = '1';
      L.errores($('abmErr'), ['Ese cheque (' + $('cBco').selectedOptions[0].textContent + ' cta. ' + $('cCta').value.trim() + ' nº ' + nro + ') ya está en la cartera.']);
      $('cNro').focus(); $('cNro').select();
    });
  });
  $('cImp').addEventListener('blur', function () { if ($('cImp').value) $('cImp').value = money(num($('cImp').value)); });
  $('cIng').addEventListener('change', function () { if (modo === 'alta' && !$('cVto').value) $('cVto').value = $('cIng').value; });
  $('tblLista').addEventListener('click', function (e) { var tr = e.target.closest('.iva-row'); if (tr && (modo === 'idle' || modo === 'consulta')) ver(+tr.getAttribute('data-i'), tr); });
  $('tblLista').addEventListener('keydown', function (e) { var tr = e.target.closest('.iva-row'); if (tr && e.key === 'Enter') { e.preventDefault(); tr.click(); } });
  $('btnBuscar').addEventListener('click', function () { buscar(); });
  $('bEst').addEventListener('change', function () { buscar(); });
  function agregar() {
    limpiar(); setModo('alta'); $('cIng').value = L.hoy(); $('cEst').value = '1';
    $('cCli').focus();
  }
  $('btnAgregar').addEventListener('click', agregar);
  $('btnAgregarTop').addEventListener('click', agregar);
  $('btnModificar').addEventListener('click', function () { if (!sel || sel.bloqueo) return; setModo('edicion'); L.enfocar(sel.soloEstado ? $('cEst') : sel.fijo ? $('cIng') : $('cCli')); });
  $('btnCancelar').addEventListener('click', cerrar);
  $('btnBorrar').addEventListener('click', function () {
    if (!sel || !sel.borrable) return;
    if (!window.confirm('¿Borrar el cheque nº ' + sel.nro + ' de ' + (sel.bnom || sel.bco) + ' por $ ' + money(sel.imp) + '?')) return;
    L.postJ('borrar', { id: sel.id }).then(function (d) { (d.ok ? L.say(d.msg) : window.alert(d.error)); if (d.ok) { cerrar(); buscar(); } });
  });
  $('btnGrabar').addEventListener('click', function () {
    var msgs = [], bad = [];
    function f(id, m) { msgs.push(m); bad.push(id); }
    if (!cli) f('cCli', 'Elegí el cliente que entregó el cheque.');
    if (!$('cIng').value) f('cIng', 'Cargá la fecha de ingreso.');
    if (!$('cBco').value) f('cBco', 'Elegí el banco.');
    if (!$('cCta').value.trim()) f('cCta', 'Cargá la cuenta.');
    if (!/^\d{8}$/.test($('cNro').value) && !(sel && modo === 'edicion' && sel.nro === $('cNro').value)) f('cNro', 'Cargá el número del cheque (8 dígitos).');
    if (!$('cVto').value) f('cVto', 'Cargá el vencimiento.');
    if (num($('cImp').value) <= 0) f('cImp', 'El importe tiene que ser mayor a cero.');
    if (!$('cTit').value.trim()) f('cTit', 'Cargá el titular.');
    var cuitCh = $('cCuit').value.replace(/\D/g, '');
    if (cuitCh && !L.cuitOk(cuitCh)) f('cCuit', 'El CUIT del titular no es válido.');
    if (msgs.length) { L.errores($('abmErr'), msgs, bad); return; }
    $('btnGrabar').disabled = true;
    L.postJ('grabar', { values: { id: modo === 'edicion' && sel ? sel.id : 0, cli: cli.cod, ingreso: $('cIng').value, banco: $('cBco').value, suc: $('cSuc').value, cuenta: $('cCta').value,
      nro: $('cNro').value, vto: $('cVto').value, importe: num($('cImp').value), titular: $('cTit').value, cuit: $('cCuit').value, estado: $('cEst').value, detalle: $('cDet').value, gasto: num($('cGas').value) } }).then(function (d) {
      if (!d.ok) { L.errores($('abmErr'), [d.error]); $('btnGrabar').disabled = false; return; }
      L.say(d.msg); cerrar(); buscar();
    }).catch(function () { L.errores($('abmErr'), ['Error de conexión.']); $('btnGrabar').disabled = false; });
  });
  limpiar(); setModo('idle'); buscar();
  $('bQ').focus();
})();
</script>
JS;
}

function litoral_ch3_ui_inf(PDO $pdo)
{
    echo '<div class="cli-abm lit-cc lit-inf">';
    echo '<p class="abm-hint no-print">Cheques de terceros por estado y fecha de vencimiento, de un cliente o de todos. Vacío = sin filtro.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Informe de cheques de terceros');
    echo '<div class="w2"><label for="fEst">Estado</label><select id="fEst">' . litoral_ch3_ui_estados(true, 1) . '</select></div>';
    echo '<div class="w2"><label for="fDes">Vencen desde</label><input id="fDes" type="date"></div>';
    echo '<div class="w2"><label for="fHas">Vencen hasta</label><input id="fHas" type="date"></div>';
    echo '<div class="w3"><label for="cCli">Cliente</label><div class="live-search"><input id="cCli" type="text" autocomplete="off" maxlength="60" placeholder="Vacío = todos · Enter lista">'
        . '<div id="suggestCcCli" class="suggest" hidden></div></div></div>';
    echo '<div class="w3"><label for="cNom">Razón social</label><input id="cNom" type="text" readonly tabindex="-1"></div>';
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnVer">Ver informe</button><button type="button" class="btn secondary" id="btnPrint">Imprimir</button></div>';
    echo '</section>';
    echo '<article class="coscal-rpt lit-rpt lit-iva-rpt" id="rptDoc" hidden>';
    $h = litoral_rpt_head($pdo, 'Bancos', 'Cheques de terceros', '<p id="rptPer"></p><p id="rptEmitido"></p>');
    echo $h . litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div></article></div>';
    echo '<script>window.LIT_CH3_INF = ' . json_encode(['usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money, cli = null, ocupado = false;
  L.buscadorCli($('cCli'), $('suggestCcCli'), function (cod) {
    L.getJ('cli&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      cli = d.cli; $('cCli').value = cli.cod; $('cNom').value = cli.nom; L.siguiente($('cCli'));
    });
  });
  $('cCli').addEventListener('input', function () { if (cli && $('cCli').value.trim() !== cli.cod) { cli = null; $('cNom').value = ''; } });
  function err(t) { var b = $('infErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }
  function html(d) {
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Vence</th><th>Banco</th><th>Cuenta</th><th>Número</th><th>Cliente</th><th>Ingreso</th><th>Detalle</th>'
      + '<th class="num">Importe</th></tr></thead><tbody>';
    var grp = null, sub = 0, n = 0;
    function cierra() { if (grp !== null) h += '<tr class="rpt-sub"><td colspan="7">Total ' + esc(grp) + ' (' + n + ')</td><td class="num">' + money(sub) + '</td></tr>'; }
    d.rows.forEach(function (r) {
      if (r.estadoNom !== grp) { cierra(); grp = r.estadoNom; sub = 0; n = 0; h += '<tr class="rpt-grp"><td colspan="8">' + esc(grp) + '</td></tr>'; }
      sub += r.imp; n++;
      var tit = r.titular && r.titular.toUpperCase() !== String(r.cliNom).toUpperCase() ? '<br><small>Titular: ' + esc(r.titular) + '</small>' : '';
      h += '<tr><td>' + esc(L.fechaEs(r.vto)) + '</td><td>' + esc(r.bnom || r.bco) + '</td><td>' + esc(r.cta) + '</td><td>' + esc(r.nro) + '</td><td>' + esc(r.cliNom || r.cli) + tit
        + '</td><td>' + esc(L.fechaEs(r.ing)) + '</td><td>' + esc(r.detalle) + '</td><td class="num">' + money(r.imp) + '</td></tr>';
    });
    cierra();
    if (!d.rows.length) h += '<tr><td colspan="8">No hay cheques con esos filtros.</td></tr>';
    return h + '<tr class="rpt-sum"><td colspan="7">Total (' + d.rows.length + ' cheques)</td><td class="num">' + money(d.total) + '</td></tr></tbody></table>';
  }
  function generar(alListo) {
    if (ocupado) return;
    $('infErr').hidden = true;
    var des = $('fDes').value, has = $('fHas').value;
    if (des && has && des > has) { err('La fecha desde es posterior a la fecha hasta.'); return; }
    if ($('cCli').value.trim() && !cli) { err('Elegí el cliente de la lista o dejalo vacío.'); return; }
    ocupado = true; $('btnVer').disabled = $('btnPrint').disabled = true;
    L.getJ('inf&estado=' + encodeURIComponent($('fEst').value) + '&desde=' + des + '&hasta=' + has + '&cli=' + (cli ? cli.cod : '')).then(function (d) {
      if (!d.ok) { err(d.error || 'Error.'); return; }
      $('rptCuerpo').innerHTML = html(d);
      $('rptPer').textContent = des || has ? 'Vencen ' + (des ? 'desde el ' + L.fechaEs(des) + ' ' : '') + (has ? 'hasta el ' + L.fechaEs(has) : '') : 'Todos los vencimientos';
      var chips = ['Estado: ' + $('fEst').selectedOptions[0].textContent];
      if (cli) chips.push('Cliente: ' + cli.cod + ' · ' + cli.nom);
      $('rptFiltro').innerHTML = chips.map(function (c) { return '<span>' + esc(c) + '</span>'; }).join('');
      $('rptEmitido').textContent = L.emitido(window.LIT_CH3_INF.usuario);
      $('rptDoc').hidden = false;
      if (alListo) alListo(); else $('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; $('btnVer').disabled = $('btnPrint').disabled = false; });
  }
  $('btnVer').addEventListener('click', function () { generar(); });
  $('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
  L.enterSalta($('infFiltro'), 'btnVer');
  $('fEst').focus();
})();
</script>
JS;
}
