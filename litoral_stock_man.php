<?php

function litoral_sim_stock_man($itemId)
{
    $tipo = litoral_stm_tipo($itemId);
    $entre = $tipo === 3;
    $egreso = $tipo !== 1;
    $pdo = litoral_db();
    $sucs = [];
    if ($pdo) {
        litoral_stm_ensure($pdo);
        $sucs = litoral_stm_sucursales($pdo);
    }
    echo '<div class="cli-abm">';
    if ($entre && count($sucs) < 2) {
        echo '';
        echo '<div class="dash-empty"><strong>La empresa posee una sola sucursal</strong>';
        echo '<span>Para mover mercadería entre sucursales primero hay que dar de alta otra en '
            . '<a href="dashboardLitoral.php?menu=tablas&item=sucursales">Tablas Generales › Sucursales</a>.</span></div>';
        echo '</div>';
        return;
    }
    $hint = [
        1 => 'Suma unidades al stock disponible.',
        2 => 'Saca unidades del stock disponible; no deja sacar más de lo que hay.',
        3 => 'Saca de la sucursal de origen y suma en la de destino; no deja pasar más de lo que hay en origen.',
    ][$tipo];
    echo '<p class="abm-hint">' . $hint . ' Los kits no se mueven acá.</p>';

    $sucOpts = '';
    foreach ($sucs as $cod => $nom) {
        $sucOpts .= '<option value="' . (int)$cod . '">' . (int)$cod . ' · ' . coscal_h($nom) . '</option>';
    }
    echo '<section class="abm-ficha" id="fichaStm">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_cli_sec_open('Comprobante');
    echo '<div class="w2">';
    litoral_cli_lbl('sFec', 'Fecha', true);
    echo '<input id="sFec" type="date"></div>';
    echo '<div class="w3">';
    litoral_cli_lbl('sSuc', $entre ? 'Sucursal origen' : 'Sucursal', true);
    echo '<select id="sSuc">' . $sucOpts . '</select></div>';
    if ($entre) {
        echo '<div class="w3">';
        litoral_cli_lbl('sSuc2', 'Sucursal destino', true);
        echo '<select id="sSuc2">' . $sucOpts . '</select></div>';
    }
    echo '<div class="' . ($entre ? 'w2' : 'w3') . '">';
    litoral_cli_lbl('sTal', 'Comprobante', true);
    echo '<select id="sTal"></select></div>';
    echo '<div class="' . ($entre ? 'w2' : 'w3') . '"><label for="sNro">Número</label><input id="sNro" type="text" readonly></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Artículos');
    echo '<div class="w3"><label for="sArt">Artículo</label><div class="live-search">';
    echo '<input id="sArt" type="text" autocomplete="off" maxlength="40" placeholder="Código o descripción">';
    echo '<div id="suggestStm" class="suggest" hidden></div></div></div>';
    echo '<div class="w4"><label for="sArtNom">Descripción</label><input id="sArtNom" type="text" readonly></div>';
    echo '<div class="w1"><label for="sUme">U.M.</label><input id="sUme" type="text" readonly></div>';
    echo '<div class="w1"><label for="sStk">Stock</label><input id="sStk" type="text" readonly></div>';
    echo '<div class="w1">';
    litoral_cli_lbl('sCan', 'Cantidad');
    echo '<input id="sCan" type="text" inputmode="decimal" class="cli-dec" autocomplete="off"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAddDet" disabled>Sumar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblStm"><thead><tr>';
    echo '<th>Código</th><th>Artículo</th><th>U.M.</th><th>' . ($entre ? 'Stock origen' : 'Stock actual') . '</th><th>'
        . ($entre ? 'Pasa' : ($egreso ? 'Sale' : 'Entra')) . '</th><th>' . ($entre ? 'Queda en origen' : 'Queda') . '</th><th></th>';
    echo '</tr></thead><tbody></tbody><tfoot><tr><td colspan="4"><strong>Total unidades</strong></td><td id="sTot">0</td><td colspan="2"></td></tr></tfoot></table></div></div>';
    echo '<p class="abm-hint w12">Enter en el artículo vacío lista todo. Doble click en una fila la saca para corregir.</p>';
    litoral_cli_sec_close();

    echo '<div id="stmErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section>';

    litoral_cli_sec_open('Últimos ' . [1 => 'ingresos', 2 => 'egresos', 3 => 'movimientos entre sucursales'][$tipo], 'secUltStm');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblUlt"><thead><tr>';
    echo '<th>Fecha</th><th>Comprobante</th><th>Suc.</th><th>Artículos</th><th>Unidades</th><th>Usuario</th>';
    echo '</tr></thead><tbody></tbody></table></div></div>';
    echo '<p id="ultDet" class="abm-hint w12">Click en un movimiento para ver qué artículos llevó.</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<script>window.LIT_STM = ' . json_encode(['item' => $itemId, 'egreso' => $egreso, 'entre' => $entre]) . ';</script>';
    echo '<script src="litoral_serie.js?v=3"></script>';
    echo <<<'JS'
<script>
(function () {
  var CFG = window.LIT_STM || {};
  var BASE = 'dashboardLitoral.php?menu=stock&item=' + encodeURIComponent(CFG.item) + '&ajax=';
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2600);
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function setVal(id, v) { var n = el(id); if (n) n.value = v == null ? '' : String(v); }
  function num(v) { var n = Number(String(v || '').replace(',', '.')); return isNaN(n) ? 0 : n; }
  function corto(n) { return String(Math.round(n * 100) / 100); }
  function hoy() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function getJ(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }

  var dets = [];
  var pending = null;
  var editando = false;

  function renderDets() {
    var tb = document.querySelector('#tblStm tbody');
    var tot = 0;
    tb.innerHTML = dets.map(function (r, i) {
      var queda = num(r.stock) + (CFG.egreso ? -1 : 1) * num(r.cant);
      tot += num(r.cant);
      return '<tr data-i="' + i + '"' + (queda < 0 ? ' class="is-bad"' : '') + '><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + serieRen(r)
        + '</td><td>' + esc(r.umed) + '</td><td>' + esc(r.stock) + '</td><td>' + esc(r.cant) + '</td><td>' + esc(corto(queda))
        + '</td><td>' + (editando ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
    }).join('');
    el('sTot').textContent = corto(tot);
    el('btnGrabar').disabled = !editando || !dets.length;
  }

  function setEdit(on) {
    editando = on;
    ['sFec', 'sSuc', 'sSuc2', 'sTal', 'sArt', 'sCan'].forEach(function (id) { var n = el(id); if (n) n.disabled = !on; });
    ['sArtNom', 'sUme', 'sStk', 'sNro'].forEach(function (id) { var n = el(id); if (n) n.disabled = true; });
    el('btnAddDet').disabled = !on;
    el('btnAgregar').disabled = on;
    el('btnCancelar').disabled = !on;
    renderDets();
  }

  function limpiarArt() {
    pending = null;
    setVal('sArt', ''); setVal('sArtNom', ''); setVal('sUme', ''); setVal('sStk', ''); setVal('sCan', '');
  }

  function limpiar() {
    dets = [];
    limpiarArt();
    setVal('sFec', '');
    setVal('sNro', '');
    var box = el('stmErr');
    box.hidden = true; box.innerHTML = '';
  }

  function cargarTalonarios() {
    var sel = el('sTal');
    return getJ(BASE + 'talonarios&suc=' + encodeURIComponent(val('sSuc'))).then(function (d) {
      var items = (d && d.items) || [];
      sel.innerHTML = items.map(function (t) {
        return '<option value="' + esc(t.cod) + '" data-prox="' + esc(t.prox) + '">' + esc(t.cod) + ' · ' + esc(t.des) + '</option>';
      }).join('');
      if (!items.length) say('Esa sucursal no tiene talonarios de remito (abrev. REM).');
      mostrarNro();
    });
  }
  function mostrarNro() {
    var o = el('sTal').selectedOptions[0];
    setVal('sNro', o ? o.getAttribute('data-prox') : '');
  }

  function cargarUltimos() {
    getJ(BASE + 'ultimos').then(function (d) {
      var items = (d && d.items) || [];
      var tb = document.querySelector('#tblUlt tbody');
      tb.innerHTML = items.length ? items.map(function (r) {
        return '<tr data-id="' + r.id + '"><td>' + esc(r.fecha) + '</td><td>' + esc(r.cte) + '</td><td>'
          + esc(r.suc1) + (r.suc2 !== '' ? ' → ' + esc(r.suc2) : '') + '</td><td>'
          + esc(r.items) + '</td><td>' + esc(r.unidades) + '</td><td>' + esc(r.usuario) + '</td></tr>';
      }).join('') : '<tr><td colspan="6">Todavía no hay movimientos.</td></tr>';
    });
  }
  el('tblUlt').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    getJ(BASE + 'mov&id=' + tr.getAttribute('data-id')).then(function (d) {
      var box = el('ultDet');
      var items = (d && d.row && d.row.dets) || [];
      box.innerHTML = '<strong>' + esc(tr.children[1].textContent) + ':</strong> '
        + items.map(function (r) { return esc(r.codigo) + ' ' + esc(r.nombre) + ' × ' + esc(r.cant) + (r.series && r.series.length ? ' (S/N: ' + esc(r.series.join(', ')) + ')' : ''); }).join(' · ');
    });
  });
  function destinoDistinto() {
    var o = el('sSuc'), d = el('sSuc2');
    if (!d || d.value !== o.value) return;
    for (var i = 0; i < d.options.length; i++) {
      if (d.options[i].value !== o.value) { d.value = d.options[i].value; return; }
    }
  }

  function loadArt(cod) {
    el('suggestStm').hidden = true;
    if (!cod) return;
    getJ(BASE + 'art&suc=' + encodeURIComponent(val('sSuc')) + '&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error || 'No está ese artículo.'); limpiarArt(); return; }
      pending = d.row;
      setVal('sArt', d.row.codigo);
      setVal('sArtNom', d.row.nombre);
      setVal('sUme', d.row.umed);
      setVal('sStk', d.row.stock);
      el('sCan').focus();
    }).catch(function () { say('No se pudo buscar el artículo.'); });
  }

  function addDet() {
    if (!editando) return;
    var cod = val('sArt');
    var can = num(val('sCan'));
    if (!pending || pending.codigo !== cod) {
      if (cod) { loadArt(cod); say('Confirmá el artículo y la cantidad.'); } else say('Buscá un artículo.');
      return;
    }
    if (can <= 0) { el('sCan').classList.add('is-bad'); say('La cantidad no puede ser menor o igual a cero.'); return; }
    el('sCan').classList.remove('is-bad');
    var found = -1;
    dets.forEach(function (r, i) { if (r.codigo === cod) found = i; });
    var total = can + (found >= 0 ? num(dets[found].cant) : 0);
    if (CFG.egreso && total > num(pending.stock)) {
      say('No hay stock suficiente de ' + cod + ': hay ' + pending.stock + '.');
      el('sCan').classList.add('is-bad');
      return;
    }
    var meter = function (series) {
      if (found >= 0) {
        dets[found].cant = corto(total);
        if (series) dets[found].series = series;
        say('El artículo ya estaba en la grilla: se sumó la cantidad.');
      } else {
        dets.push({ codigo: pending.codigo, nombre: pending.nombre, umed: pending.umed, stock: pending.stock, cant: corto(can), serie: !!pending.serie, series: series || [] });
      }
      limpiarArt();
      renderDets();
      el('sArt').focus();
    };
    if (!pending.serie) { meter(null); return; }
    if (Math.round(total) !== total) { el('sCan').classList.add('is-bad'); say(cod + ' usa número de serie: la cantidad tiene que ser entera.'); return; }
    var antes = found >= 0 ? (dets[found].series || []) : (pending.series || []);
    pedirSeries({ codigo: cod, nombre: pending.nombre, cant: total }, antes).then(function (l) {
      if (!l) { say('Sin series no se suma: cada unidad necesita la suya.'); el('sCan').focus(); return; }
      meter(l);
    });
  }
  // Números de serie: el ingreso las carga; el egreso y el pase eligen entre las que hay en la sucursal (de origen).
  function pedirSeries(r, actuales) {
    if (!CFG.egreso) {
      return LitSerie.pedir({ titulo: 'Series que entran', cod: r.codigo, nombre: r.nombre, cant: Math.round(num(r.cant)), modo: 'cargar', actuales: actuales });
    }
    return getJ(BASE + 'series-disp&suc=' + encodeURIComponent(val('sSuc')) + '&id=' + encodeURIComponent(r.codigo)).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudieron leer las series.'); return null; }
      return LitSerie.pedir({ titulo: CFG.entre ? 'Series que pasan' : 'Series que salen', cod: r.codigo, nombre: r.nombre, cant: Math.round(num(r.cant)),
        modo: 'elegir', disponibles: d.items, actuales: actuales });
    });
  }
  function serieRen(r) {
    if (!r.serie) return '';
    var n = (r.series || []).length, falta = n !== Math.round(num(r.cant));
    return (n ? '<div class="ser-txt-ren">S/N: ' + esc(r.series.join(', ')) + '</div>' : '')
      + (editando ? '<button type="button" class="ser-btn btnSeries' + (falta ? ' is-falta' : '') + '">' + (falta ? 'Series (' + n + ' de ' + esc(r.cant) + ')' : 'Cambiar series') + '</button>' : '');
  }

  (function bindSuggest() {
    var inp = el('sArt'), box = el('suggestStm'), t = null;
    function pintar(items) {
      if (pending && pending.codigo === inp.value.trim()) return;
      if (!items.length) { box.hidden = true; box.innerHTML = ''; return; }
      box.innerHTML = items.map(function (it) {
        return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '"><strong>'
          + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
      }).join('');
      box.hidden = false;
    }
    function buscar(v) {
      getJ(BASE + 'buscar&suc=' + encodeURIComponent(val('sSuc')) + '&q=' + encodeURIComponent(v))
        .then(function (d) { if (d.ok) pintar(d.items || []); }).catch(function () {});
    }
    inp.addEventListener('input', function () {
      clearTimeout(t);
      pending = null;
      var v = inp.value.trim();
      if (!v) { box.hidden = true; box.innerHTML = ''; return; }
      t = setTimeout(function () { buscar(v); }, 220);
    });
    inp.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      var v = inp.value.trim();
      if (!v) { buscar(''); return; }
      if (pending && pending.codigo === v) { el('sCan').focus(); return; }
      var first = box.hidden ? null : box.querySelector('.suggest-item');
      loadArt(first ? first.getAttribute('data-cod') : v);
    });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.suggest-item');
      if (b) loadArt(b.getAttribute('data-cod'));
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('.live-search')) box.hidden = true;
    });
  })();

  el('tblStm').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSeries');
    if (!b || !editando) return;
    var r = dets[Number(b.closest('tr').getAttribute('data-i'))];
    if (r) pedirSeries(r, r.series).then(function (l) { if (l) { r.series = l; renderDets(); } });
  });
  el('tblStm').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitar');
    if (!b || !editando) return;
    dets.splice(Number(b.closest('tr').getAttribute('data-i')), 1);
    renderDets();
  });
  el('tblStm').addEventListener('dblclick', function (e) {
    if (!editando) return;
    var tr = e.target.closest('tbody tr');
    if (!tr) return;
    var r = dets.splice(Number(tr.getAttribute('data-i')), 1)[0];
    if (!r) return;
    pending = { codigo: r.codigo, nombre: r.nombre, umed: r.umed, stock: r.stock, serie: r.serie, series: r.series || [] };
    setVal('sArt', r.codigo); setVal('sArtNom', r.nombre); setVal('sUme', r.umed); setVal('sStk', r.stock); setVal('sCan', r.cant);
    renderDets();
    el('sCan').focus();
  });
  el('btnAddDet').addEventListener('click', addDet);
  el('sCan').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); addDet(); } });
  el('sCan').addEventListener('input', function () {
    var v = String(this.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
    var p = v.split('.');
    if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
    if (this.value !== v) this.value = v;
  });
  el('sSuc').addEventListener('change', function () {
    if (CFG.egreso && dets.some(function (r) { return r.serie && r.series.length; })) {
      dets.forEach(function (r) { if (r.serie) r.series = []; });
      renderDets();
      say('Cambió la sucursal: volvé a elegir las series (tienen que estar en la sucursal de origen).');
    } else if (dets.length) say('Cambió la sucursal: revisá el stock de los artículos cargados.');
    destinoDistinto();
    cargarTalonarios();
  });
  el('sTal').addEventListener('change', mostrarNro);

  el('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    setVal('sFec', hoy());
    destinoDistinto();
    setEdit(true);
    cargarTalonarios();
    el('sArt').focus();
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    setEdit(false);
  });
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    var msgs = [];
    if (!val('sFec')) msgs.push('Ingresá la fecha.');
    if (!val('sSuc')) msgs.push('Elegí la sucursal.');
    if (CFG.entre && val('sSuc2') === val('sSuc')) msgs.push('La sucursal de destino debe ser distinta a la de origen.');
    if (!val('sTal')) msgs.push('Seleccioná el comprobante.');
    if (!dets.length) msgs.push('Cargá al menos un artículo.');
    dets.forEach(function (r) {
      if (r.serie && (r.series || []).length !== Math.round(num(r.cant))) msgs.push(r.codigo + ' usa número de serie: cargá ' + r.cant + ' serie(s) en su renglón.');
    });
    var box = el('stmErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      return;
    }
    box.hidden = true;
    var btn = this;
    btn.disabled = true;
    fetch(BASE + 'grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        values: { sFec: val('sFec'), sSuc: val('sSuc'), sSuc2: val('sSuc2'), sTal: val('sTal') },
        dets: dets.map(function (r) { return { codigo: r.codigo, cant: r.cant, series: r.series || [] }; })
      })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) {
        box.innerHTML = '<strong>No se grabó</strong><ul><li>' + esc(d.error || 'Error.') + '</li></ul>';
        box.hidden = false;
        btn.disabled = false;
        return;
      }
      say(d.msg || 'Grabado en la base.');
      limpiar();
      setEdit(false);
      cargarUltimos();
    }).catch(function () { say('No se pudo grabar.'); btn.disabled = false; });
  });

  setEdit(false);
  cargarUltimos();
  el('btnAgregar').focus();
})();
</script>
JS;
}
