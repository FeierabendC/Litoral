<?php

function litoral_sim_stock_cero()
{
    $pdo = litoral_db();
    $sucs = [];
    $prvs = [];
    if ($pdo) {
        litoral_stm_ensure($pdo);
        $sucs = litoral_stm_sucursales($pdo);
        $prvs = litoral_stm_proveedores($pdo);
    }
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Lleva a 0 los artículos con stock negativo de la sucursal, '
        . 'con un ingreso de ajuste (comprobante + kardex + historial). Primero generá la vista previa.</p>';

    $sucOpts = '';
    foreach ($sucs as $cod => $nom) {
        $sucOpts .= '<option value="' . (int)$cod . '">' . (int)$cod . ' · ' . coscal_h($nom) . '</option>';
    }
    $prvOpts = '<option value="">Todos</option>';
    foreach ($prvs as $cod => $nom) {
        $prvOpts .= '<option value="' . coscal_h($cod) . '">' . coscal_h($nom) . '</option>';
    }
    $claOpts = '<option value="">Todas</option>';
    foreach (litoral_stm_clasif_opciones() as $o) {
        $claOpts .= '<option value="' . coscal_h($o[0]) . '">' . coscal_h($o[1]) . '</option>';
    }

    echo '<section class="abm-ficha" id="fichaCero">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w3">';
    litoral_cli_lbl('cSuc', 'Sucursal', true);
    echo '<select id="cSuc">' . $sucOpts . '</select></div>';
    echo '<div class="w4"><label for="cPrv">Proveedor</label><select id="cPrv">' . $prvOpts . '</select></div>';
    echo '<div class="w3"><label for="cCla">Clasificación</label><select id="cCla">' . $claOpts . '</select></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnPrev">Vista previa</button></div>';
    echo '<p class="abm-hint w12">La clasificación incluye sus subniveles. Proveedor y clasificación se pueden combinar o dejar en blanco.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Comprobante del ajuste');
    echo '<div class="w2"><label for="cFec">Fecha</label><input id="cFec" type="date" disabled></div>';
    echo '<div class="w4">';
    litoral_cli_lbl('cTal', 'Comprobante', true);
    echo '<select id="cTal"></select></div>';
    echo '<div class="w3"><label for="cNro">Número</label><input id="cNro" type="text" readonly disabled></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Vista previa');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblCero"><thead><tr>';
    echo '<th>Código</th><th>Artículo</th><th>Proveedor</th><th>Stock actual</th><th>Ajuste</th><th>Queda</th>';
    echo '</tr></thead><tbody><tr><td colspan="6">Elegí el filtro y tocá Vista previa.</td></tr></tbody>';
    echo '<tfoot><tr><td colspan="4"><strong>Total a ingresar</strong></td><td id="cTot">0</td><td></td></tr></tfoot></table></div></div>';
    echo '<p id="cOmit" class="abm-hint w12" hidden></p>';
    litoral_cli_sec_close();

    echo '<div id="ceroErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnAplicar" disabled>Aplicar ajuste</button>';
    echo '</div></section>';
    echo '</div>';

    echo <<<'JS'
<script>
(function () {
  var BASE = 'dashboardLitoral.php?menu=stock&item=stock-cero&ajax=';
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
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function corto(n) { return String(Math.round(n * 100) / 100); }
  function hoy() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function getJ(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }

  var prev = null;

  function filtro() { return { suc: val('cSuc'), prv: val('cPrv'), nodo: val('cCla') }; }
  function mismoFiltro() {
    var f = filtro();
    return prev && prev.f.suc === f.suc && prev.f.prv === f.prv && prev.f.nodo === f.nodo;
  }
  function refrescarBoton() {
    el('btnAplicar').disabled = !(mismoFiltro() && prev.items.length && val('cTal'));
  }
  function invalidar() {
    if (!prev) return;
    prev = null;
    document.querySelector('#tblCero tbody').innerHTML = '<tr><td colspan="6">Cambió el filtro: volvé a generar la vista previa.</td></tr>';
    el('cTot').textContent = '0';
    el('cOmit').hidden = true;
    refrescarBoton();
  }

  function cargarTalonarios() {
    var sel = el('cTal');
    return getJ(BASE + 'talonarios&suc=' + encodeURIComponent(val('cSuc'))).then(function (d) {
      var items = (d && d.items) || [];
      sel.innerHTML = items.map(function (t) {
        return '<option value="' + esc(t.cod) + '" data-prox="' + esc(t.prox) + '">' + esc(t.cod) + ' · ' + esc(t.des) + '</option>';
      }).join('');
      if (!items.length) say('Esa sucursal no tiene talonarios de remito (abrev. REM).');
      mostrarNro();
    });
  }
  function mostrarNro() {
    var o = el('cTal').selectedOptions[0];
    el('cNro').value = o ? o.getAttribute('data-prox') : '';
    refrescarBoton();
  }

  function vistaPrevia() {
    var f = filtro();
    el('ceroErr').hidden = true;
    getJ(BASE + 'cero-lista&suc=' + encodeURIComponent(f.suc) + '&prv=' + encodeURIComponent(f.prv) + '&nodo=' + encodeURIComponent(f.nodo))
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo armar la vista previa.'); return; }
        prev = { f: f, items: d.items || [] };
        var tot = 0;
        var tb = document.querySelector('#tblCero tbody');
        tb.innerHTML = prev.items.length ? prev.items.map(function (r) {
          tot += Number(r.ajuste);
          return '<tr><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + '</td><td>' + esc(r.proveedor) + '</td><td>'
            + esc(r.stock) + '</td><td>+' + esc(r.ajuste) + '</td><td>0</td></tr>';
        }).join('') : '<tr><td colspan="6">No hay artículos con stock negativo para ese filtro.</td></tr>';
        el('cTot').textContent = corto(tot);
        var om = d.omitidos || [];
        var box = el('cOmit');
        box.hidden = !om.length;
        box.innerHTML = om.length ? '<strong>No se tocan:</strong> ' + om.map(function (r) {
          return esc(r.codigo) + ' ' + esc(r.nombre) + ' (' + esc(r.stock) + ', ' + esc(r.motivo) + ')';
        }).join(' · ') : '';
        refrescarBoton();
      }).catch(function () { say('No se pudo armar la vista previa.'); });
  }

  el('cSuc').addEventListener('change', function () { invalidar(); cargarTalonarios(); });
  el('cPrv').addEventListener('change', invalidar);
  el('cCla').addEventListener('change', invalidar);
  el('cTal').addEventListener('change', mostrarNro);
  el('btnPrev').addEventListener('click', vistaPrevia);

  el('btnAplicar').addEventListener('click', function () {
    if (this.disabled || !mismoFiltro()) return;
    var n = prev.items.length;
    if (!window.confirm('Se van a llevar a 0 ' + n + ' artículo(s) con un ingreso de ajuste ' + val('cTal') + ' ' + val('cNro') + '. ¿Continuar?')) return;
    var btn = this;
    btn.disabled = true;
    var box = el('ceroErr');
    fetch(BASE + 'cero-aplicar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        suc: prev.f.suc, prv: prev.f.prv, nodo: prev.f.nodo, tal: val('cTal'),
        codigos: prev.items.map(function (r) { return r.codigo; })
      })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) {
        box.innerHTML = '<strong>No se aplicó</strong><ul><li>' + esc(d.error || 'Error.') + '</li></ul>';
        box.hidden = false;
        refrescarBoton();
        return;
      }
      say(d.msg || 'Ajuste aplicado.');
      box.hidden = true;
      cargarTalonarios().then(vistaPrevia);
    }).catch(function () { say('No se pudo aplicar.'); refrescarBoton(); });
  });

  el('cFec').value = hoy();
  cargarTalonarios();
})();
</script>
JS;
}
