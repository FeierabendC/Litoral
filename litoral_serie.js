// Selector de números de serie (una serie por unidad). Lo usan Emitir factura, Compras, Movimientos de stock y Artículos.
// LitSerie.pedir({ titulo, cod, nombre, cant, modo: 'cargar' | 'elegir', disponibles: [], actuales: [], nota })
//   → Promise con la lista de series, o null si cancelan.
// 'cargar' = series nuevas (se escriben o se escanean, una por renglón). 'elegir' = se marcan entre las disponibles.
(function () {
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }
  function norm(s) { return String(s || '').replace(/\s+/g, ' ').trim().toUpperCase().slice(0, 60); }
  function parse(txt) {
    var out = [], vistos = {}, rep = [];
    String(txt || '').split(/[\r\n,;]+/).forEach(function (x) {
      var s = norm(x);
      if (!s) return;
      if (vistos[s]) { rep.push(s); return; }
      vistos[s] = true;
      out.push(s);
    });
    return { lista: out, rep: rep };
  }
  var box = null, resolver = null, estado = null;
  function armar() {
    if (box) return;
    box = document.createElement('div');
    box.className = 'fe-modal ser-modal cli-abm';
    box.hidden = true;
    box.innerHTML = '<div class="fe-modal-box ser-box" role="dialog" aria-labelledby="serTit">'
      + '<h3 id="serTit"></h3><p class="ser-art" id="serArt"></p><p class="ser-nota" id="serNota"></p>'
      + '<div class="ser-cuerpo" id="serCuerpo"></div>'
      + '<div class="cli-err" id="serErr" hidden></div>'
      + '<div class="form-actions ser-acc"><button type="button" class="btn" id="serOk">Aceptar</button>'
      + '<button type="button" class="btn ghost" id="serCancel">Cancelar (Esc)</button><p class="ser-cont" id="serCont"></p></div></div>';
    document.body.appendChild(box);
    box.querySelector('#serOk').addEventListener('click', aceptar);
    box.querySelector('#serCancel').addEventListener('click', function () { cerrar(null); });
    box.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrar(null); }
    }, true);
  }
  function el(id) { return box.querySelector('#' + id); }
  function elegidas() {
    if (estado.modo === 'cargar') return parse(el('serTxt').value);
    var l = [];
    box.querySelectorAll('.ser-chk:checked').forEach(function (c) { l.push(c.value); });
    return { lista: l, rep: [] };
  }
  function contar() {
    var r = elegidas(), n = r.lista.length, c = el('serCont');
    c.textContent = n + ' de ' + estado.cant + ' serie(s)' + (r.rep.length ? ' · repetida: ' + r.rep[0] : '');
    c.className = 'ser-cont' + (n === estado.cant && !r.rep.length ? ' is-ok' : (n > estado.cant || r.rep.length ? ' is-bad' : ''));
    if (estado.modo === 'elegir') {
      box.querySelectorAll('.ser-chk').forEach(function (k) { k.disabled = !k.checked && n >= estado.cant; });
    }
  }
  function err(t) {
    var e = el('serErr');
    e.textContent = t || '';
    e.hidden = !t;
  }
  function aceptar() {
    var r = elegidas();
    if (r.rep.length) { err('La serie ' + r.rep[0] + ' está repetida.'); return; }
    if (r.lista.length !== estado.cant) {
      err('Tienen que ser exactamente ' + estado.cant + ' serie(s): una por unidad. Hay ' + r.lista.length + '.');
      return;
    }
    cerrar(r.lista);
  }
  function cerrar(v) {
    box.hidden = true;
    var f = resolver;
    resolver = null;
    if (estado && estado.volver && estado.volver.focus) try { estado.volver.focus(); } catch (e) {}
    if (f) f(v);
  }
  function pedir(o) {
    armar();
    if (resolver) cerrar(null);
    estado = {
      modo: o.modo === 'elegir' ? 'elegir' : 'cargar',
      cant: Math.max(0, parseInt(o.cant, 10) || 0),
      volver: document.activeElement
    };
    el('serTit').textContent = (o.titulo || 'Números de serie') + ' · ' + estado.cant + (estado.cant === 1 ? ' unidad' : ' unidades');
    el('serArt').innerHTML = o.cod ? '<strong>' + esc(o.cod) + '</strong> ' + esc(o.nombre || '') : '';
    el('serArt').hidden = !o.cod;
    var act = (o.actuales || []).map(norm);
    if (estado.modo === 'cargar') {
      el('serNota').textContent = o.nota || 'Una serie por unidad. Escribila o escaneala: cada Enter pasa a la siguiente y con la última se acepta sola.';
      el('serCuerpo').innerHTML = '<textarea id="serTxt" class="ser-txt" rows="8" spellcheck="false" autocomplete="off"></textarea>';
      el('serTxt').value = act.join('\n') + (act.length ? '\n' : '');
      el('serTxt').addEventListener('input', function () { err(''); contar(); });
      el('serTxt').addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' || e.shiftKey) return;
        var r = elegidas();
        if (estado.cant > 0 && r.lista.length === estado.cant && !r.rep.length) { e.preventDefault(); aceptar(); }
      });
    } else {
      var disp = (o.disponibles || []).map(norm);
      el('serNota').textContent = o.nota || (disp.length < estado.cant
        ? 'Solo hay ' + disp.length + ' serie(s) disponible(s) y hacen falta ' + estado.cant + '.'
        : 'Escaneá cada serie (o marcala con el mouse). Al completar las unidades se acepta sola.');
      el('serCuerpo').innerHTML = '<input type="text" id="serBus" class="ser-bus" autocomplete="off" spellcheck="false" placeholder="Escanear o buscar serie…">'
        + '<div class="ser-lista" id="serLista">' + (disp.length ? disp.map(function (s) {
          return '<label class="ser-item"><input type="checkbox" class="ser-chk" value="' + esc(s) + '"' + (act.indexOf(s) >= 0 ? ' checked' : '') + '> ' + esc(s) + '</label>';
        }).join('') : '<p class="ser-vacio">No hay series disponibles.</p>') + '</div>';
      el('serLista').addEventListener('change', function () { err(''); contar(); });
      var bus = el('serBus');
      bus.addEventListener('input', function () {
        var q = norm(bus.value);
        box.querySelectorAll('.ser-item').forEach(function (it) { it.hidden = q !== '' && it.textContent.toUpperCase().indexOf(q) < 0; });
      });
      bus.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        var q = norm(bus.value);
        if (!q) { aceptar(); return; }
        var k = null;
        box.querySelectorAll('.ser-chk').forEach(function (c) { if (c.value === q) k = c; });
        bus.value = '';
        box.querySelectorAll('.ser-item').forEach(function (it) { it.hidden = false; });
        if (!k) { err('La serie ' + q + ' no está entre las disponibles.'); return; }
        if (k.checked) { err('La serie ' + q + ' ya estaba marcada.'); return; }
        if (elegidas().lista.length >= estado.cant) { err('Ya marcaste las ' + estado.cant + ' unidades.'); return; }
        k.checked = true;
        err('');
        contar();
        if (elegidas().lista.length === estado.cant) aceptar();
      });
    }
    err('');
    contar();
    box.hidden = false;
    var f = el('serTxt') || el('serBus');
    if (f) { f.focus(); if (f.setSelectionRange) f.setSelectionRange(f.value.length, f.value.length); }
    return new Promise(function (res) { resolver = res; });
  }
  window.LitSerie = { pedir: pedir, parse: function (t) { return parse(t).lista; }, norm: norm };
})();
