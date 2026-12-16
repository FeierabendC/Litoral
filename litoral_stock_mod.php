<?php

function litoral_sim_stock_mod()
{
    $pdo = litoral_db();
    $sucs = [];
    if ($pdo) {
        litoral_stm_ensure($pdo);
        $sucs = litoral_stm_sucursales($pdo);
    }
    $sucOpts = '';
    foreach ($sucs as $cod => $nom) {
        $sucOpts .= '<option value="' . (int)$cod . '">' . (int)$cod . ' · ' . coscal_h($nom) . '</option>';
    }
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Ingresos, egresos y movimientos entre sucursales manuales. '
        . 'Corregir o eliminar ajusta el stock y queda registrado en el historial del movimiento.</p>';

    echo '<div class="panel search-panel"><div class="cli-grid">';
    echo '<div class="w3"><label for="fTipo">Tipo</label><select id="fTipo"><option value="0">Todos</option>'
        . '<option value="1">Ingresos</option><option value="2">Egresos</option><option value="3">Entre sucursales</option></select></div>';
    echo '<div class="w2"><label for="fDesde">Desde</label><input id="fDesde" type="date"></div>';
    echo '<div class="w2"><label for="fHasta">Hasta</label><input id="fHasta" type="date"></div>';
    echo '<div class="w3"><label for="fQ">Comprobante o artículo</label><input id="fQ" type="text" autocomplete="off" placeholder="Ej. 00000002 o 01017"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnBuscarMov">Buscar</button></div>';
    echo '<div class="w12"><div class="cat-scroll mov-scroll"><table class="cat-det" id="tblMovs"><thead><tr>';
    echo '<th>Nro</th><th>Fecha</th><th>Tipo</th><th>Comprobante</th><th>Sucursal</th><th>Artículos</th><th>Unidades</th><th>Usuario</th><th>Modif.</th>';
    echo '</tr></thead><tbody></tbody></table></div></div>';
    echo '</div></div>';

    echo '<section class="abm-ficha" id="fichaMov">';
    litoral_cli_sec_open('Movimiento');
    echo '<div class="w1"><label for="mId">Nro</label><input id="mId" type="text" readonly></div>';
    echo '<div class="w2"><label for="mTipo">Tipo</label><input id="mTipo" type="text" readonly></div>';
    echo '<div class="w3"><label for="mCte">Comprobante</label><input id="mCte" type="text" readonly></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('mFec', 'Fecha', true);
    echo '<input id="mFec" type="date"></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('mSuc', 'Sucursal', true);
    echo '<select id="mSuc">' . $sucOpts . '</select></div>';
    echo '<div class="w2" id="wrapSuc2" hidden>';
    litoral_cli_lbl('mSuc2', 'Destino', true);
    echo '<select id="mSuc2">' . $sucOpts . '</select></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Artículos');
    echo '<div class="w3"><label for="mArt">Artículo</label><div class="live-search">';
    echo '<input id="mArt" type="text" autocomplete="off" maxlength="40" placeholder="Código o descripción">';
    echo '<div id="suggestMov" class="suggest" hidden></div></div></div>';
    echo '<div class="w5"><label for="mArtNom">Descripción</label><input id="mArtNom" type="text" readonly></div>';
    echo '<div class="w1"><label for="mUme">U.M.</label><input id="mUme" type="text" readonly></div>';
    echo '<div class="w1"><label for="mCan">Cantidad</label><input id="mCan" type="text" inputmode="decimal" autocomplete="off"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAddDet" disabled>Sumar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblMov"><thead><tr>';
    echo '<th>Código</th><th>Artículo</th><th>U.M.</th><th>Cantidad</th><th></th>';
    echo '</tr></thead><tbody></tbody><tfoot><tr><td colspan="3"><strong>Total unidades</strong></td><td id="mTot">0</td><td></td></tr></tfoot></table></div></div>';
    echo '<p class="abm-hint w12">Si cambiás cantidades o sucursales, se valida que alcance el stock con la diferencia. Doble click en una fila la saca para corregir.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Historial');
    echo '<div class="w12"><ul class="mov-log" id="movLog"><li>Elegí un movimiento.</li></ul></div>';
    litoral_cli_sec_close();

    echo '<div id="movErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled>Eliminar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';

    echo <<<'JS'
<script>
(function () {
  var BASE = 'dashboardLitoral.php?menu=stock&item=stock-modifica&ajax=';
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 3000);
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
  function getJ(url) { return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function postJ(url, body) {
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json(); });
  }

  var modo = 'idle';
  var actual = null;
  var dets = [];
  var pending = null;

  function showErr(title, msgs) {
    var box = el('movErr');
    if (!msgs.length) { box.hidden = true; box.innerHTML = ''; return; }
    box.innerHTML = '<strong>' + esc(title) + '</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
    box.hidden = false;
  }

  function renderDets() {
    var edit = modo === 'edicion';
    var tot = 0;
    document.querySelector('#tblMov tbody').innerHTML = dets.map(function (r, i) {
      tot += num(r.cant);
      return '<tr data-i="' + i + '"><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + '</td><td>' + esc(r.umed) + '</td><td>'
        + esc(r.cant) + '</td><td>' + (edit ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
    }).join('');
    el('mTot').textContent = corto(tot);
  }

  function renderLog(log) {
    el('movLog').innerHTML = (log && log.length) ? log.map(function (l) {
      return '<li><strong>' + esc(l.fecha) + ' · ' + esc(l.usuario || 'sin usuario') + ' · ' + esc(l.accion) + '</strong>'
        + '<span>' + esc(l.detalle).replace(/\n/g, '<br>') + '</span></li>';
    }).join('') : '<li>Sin historial: movimiento grabado antes del registro de cambios.</li>';
  }

  function setModo(m) {
    modo = m;
    var edit = m === 'edicion';
    ['mFec', 'mSuc', 'mSuc2', 'mArt', 'mCan'].forEach(function (id) { el(id).disabled = !edit; });
    ['mId', 'mTipo', 'mCte', 'mArtNom', 'mUme'].forEach(function (id) { el(id).disabled = true; });
    el('btnAddDet').disabled = !edit;
    el('btnGrabar').disabled = !edit;
    el('btnModificar').disabled = m !== 'consulta';
    el('btnBorrar').disabled = m !== 'consulta';
    el('btnCancelar').disabled = m === 'idle';
    renderDets();
  }

  function limpiarArt() {
    pending = null;
    setVal('mArt', ''); setVal('mArtNom', ''); setVal('mUme', ''); setVal('mCan', '');
  }

  function limpiar() {
    actual = null;
    dets = [];
    limpiarArt();
    ['mId', 'mTipo', 'mCte', 'mFec'].forEach(function (id) { setVal(id, ''); });
    el('wrapSuc2').hidden = true;
    el('movLog').innerHTML = '<li>Elegí un movimiento.</li>';
    showErr('', []);
    document.querySelectorAll('#tblMovs tr.is-sel').forEach(function (t) { t.classList.remove('is-sel'); });
  }

  function fill(r) {
    actual = r;
    setVal('mId', r.mId);
    setVal('mTipo', r.mTipoNom);
    setVal('mCte', r.mCte);
    setVal('mFec', r.mFec);
    setVal('mSuc', r.mSuc);
    el('wrapSuc2').hidden = Number(r.mTipo) !== 3;
    if (Number(r.mTipo) === 3) setVal('mSuc2', r.mSuc2);
    dets = (r.dets || []).map(function (d) { return { codigo: d.codigo, nombre: d.nombre, umed: d.umed, cant: d.cant }; });
    limpiarArt();
    renderLog(r.log);
    showErr('', []);
  }

  function buscarMovs() {
    var q = 'movs&tipo=' + encodeURIComponent(val('fTipo')) + '&desde=' + encodeURIComponent(val('fDesde'))
      + '&hasta=' + encodeURIComponent(val('fHasta')) + '&q=' + encodeURIComponent(val('fQ'));
    getJ(BASE + q).then(function (d) {
      var items = (d && d.items) || [];
      document.querySelector('#tblMovs tbody').innerHTML = items.length ? items.map(function (r) {
        return '<tr data-id="' + r.id + '"' + (actual && actual.mId === r.id ? ' class="is-sel"' : '') + '><td>' + r.id + '</td><td>'
          + esc(r.fecha) + '</td><td>' + esc(r.tipoNom) + '</td><td>' + esc(r.cte) + '</td><td>' + esc(r.suc1)
          + (r.suc2 !== '' ? ' → ' + esc(r.suc2) : '') + '</td><td>' + esc(r.items) + '</td><td>' + esc(r.unidades) + '</td><td>'
          + esc(r.usuario) + '</td><td>' + (r.mods ? r.mods : '') + '</td></tr>';
      }).join('') : '<tr><td colspan="9">No hay movimientos con ese filtro.</td></tr>';
    });
  }

  function abrir(id) {
    if (modo === 'edicion') { say('Estás modificando: grabá o cancelá primero.'); return; }
    getJ(BASE + 'mov&id=' + id).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudo abrir.'); return; }
      fill(d.row);
      document.querySelectorAll('#tblMovs tr').forEach(function (t) { t.classList.toggle('is-sel', t.getAttribute('data-id') === String(id)); });
      setModo('consulta');
    });
  }

  el('tblMovs').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-id]');
    if (tr) abrir(Number(tr.getAttribute('data-id')));
  });
  el('btnBuscarMov').addEventListener('click', buscarMovs);
  ['fTipo', 'fDesde', 'fHasta'].forEach(function (id) { el(id).addEventListener('change', buscarMovs); });
  el('fQ').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); buscarMovs(); } });

  function sucArt() { return val('mSuc'); }

  function loadArt(cod) {
    el('suggestMov').hidden = true;
    if (!cod) return;
    getJ(BASE + 'art&suc=' + encodeURIComponent(sucArt()) + '&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error || 'No está ese artículo.'); limpiarArt(); return; }
      pending = d.row;
      setVal('mArt', d.row.codigo);
      setVal('mArtNom', d.row.nombre + ' · stock ' + d.row.stock);
      setVal('mUme', d.row.umed);
      el('mCan').focus();
    });
  }

  function addDet() {
    if (modo !== 'edicion') return;
    var cod = val('mArt');
    var can = num(val('mCan'));
    if (!pending || pending.codigo !== cod) {
      if (cod) { loadArt(cod); say('Confirmá el artículo y la cantidad.'); } else say('Buscá un artículo.');
      return;
    }
    if (can <= 0) { el('mCan').classList.add('is-bad'); say('La cantidad no puede ser menor o igual a cero.'); return; }
    el('mCan').classList.remove('is-bad');
    var found = -1;
    dets.forEach(function (r, i) { if (r.codigo === cod) found = i; });
    if (found >= 0) {
      dets[found].cant = corto(num(dets[found].cant) + can);
      say('El artículo ya estaba: se sumó la cantidad.');
    } else {
      dets.push({ codigo: pending.codigo, nombre: pending.nombre, umed: pending.umed, cant: corto(can) });
    }
    limpiarArt();
    renderDets();
    el('mArt').focus();
  }

  (function bindSuggest() {
    var inp = el('mArt'), box = el('suggestMov'), t = null;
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
      getJ(BASE + 'buscar&suc=' + encodeURIComponent(sucArt()) + '&q=' + encodeURIComponent(v))
        .then(function (d) { if (d.ok) pintar(d.items || []); });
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
      if (pending && pending.codigo === v) { el('mCan').focus(); return; }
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

  el('tblMov').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitar');
    if (!b || modo !== 'edicion') return;
    dets.splice(Number(b.closest('tr').getAttribute('data-i')), 1);
    renderDets();
  });
  el('tblMov').addEventListener('dblclick', function (e) {
    if (modo !== 'edicion') return;
    var tr = e.target.closest('tbody tr');
    if (!tr) return;
    var r = dets.splice(Number(tr.getAttribute('data-i')), 1)[0];
    if (!r) return;
    pending = { codigo: r.codigo, nombre: r.nombre, umed: r.umed };
    setVal('mArt', r.codigo); setVal('mArtNom', r.nombre); setVal('mUme', r.umed); setVal('mCan', r.cant);
    renderDets();
    el('mCan').focus();
  });
  el('btnAddDet').addEventListener('click', addDet);
  el('mCan').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); addDet(); } });
  el('mCan').addEventListener('input', function () {
    var v = String(this.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
    var p = v.split('.');
    if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
    if (this.value !== v) this.value = v;
  });

  function cerrar(msg) {
    say(msg);
    limpiar();
    setModo('idle');
    buscarMovs();
  }

  el('btnModificar').addEventListener('click', function () {
    if (this.disabled || !actual) return;
    setModo('edicion');
    el('mArt').focus();
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    setModo('idle');
  });
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled || !actual) return;
    var msgs = [];
    if (!val('mFec')) msgs.push('Ingresá la fecha.');
    if (Number(actual.mTipo) === 3 && val('mSuc2') === val('mSuc')) msgs.push('La sucursal de destino debe ser distinta a la de origen.');
    if (!dets.length) msgs.push('Tiene que quedar al menos un artículo. Para anularlo usá Eliminar.');
    if (msgs.length) { showErr('Revisá estos datos', msgs); return; }
    var btn = this;
    btn.disabled = true;
    postJ(BASE + 'modificar', {
      id: actual.mId,
      values: { mFec: val('mFec'), mSuc: val('mSuc'), mSuc2: val('mSuc2') },
      dets: dets.map(function (r) { return { codigo: r.codigo, cant: r.cant }; })
    }).then(function (d) {
      if (!d.ok) { showErr('No se grabó', [d.error || 'Error.']); btn.disabled = false; return; }
      cerrar(d.msg || 'Movimiento modificado.');
    }).catch(function () { say('No se pudo grabar.'); btn.disabled = false; });
  });
  el('btnBorrar').addEventListener('click', function () {
    if (this.disabled || !actual) return;
    if (!window.confirm('¿Eliminar el movimiento ' + actual.mCte + '? El stock vuelve atrás y queda registrado en el historial.')) return;
    var btn = this;
    btn.disabled = true;
    postJ(BASE + 'borrar', { id: actual.mId }).then(function (d) {
      if (!d.ok) { showErr('No se eliminó', [d.error || 'Error.']); btn.disabled = false; return; }
      cerrar(d.msg || 'Movimiento eliminado.');
    }).catch(function () { say('No se pudo eliminar.'); btn.disabled = false; });
  });

  limpiar();
  setModo('idle');
  buscarMovs();
})();
</script>
JS;
}
