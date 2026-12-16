<?php

function litoral_kit_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    litoral_kit_ensure($pdo);
    litoral_stock_ensure($pdo);
    if ($ajax === 'buscar') {
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = 'SELECT TOP 40 LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) AS codigo,
                RTRIM(ISNULL(ISNULL(k.kit_des, a.Descripcion), \'\')) AS nombre,
                CASE WHEN ISNULL(k.kit_activo, 1) = 0 OR ISNULL(a.Activo, \'S\') = \'N\' THEN 0 ELSE 1 END AS activo,
                (SELECT COUNT(*) FROM kit_det d WHERE LTRIM(RTRIM(d.kit_cod)) = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))) AS comps
            FROM Articulos a
            LEFT JOIN kit_cab k ON LTRIM(RTRIM(k.kit_cod)) = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))
            WHERE (a.Kit = \'S\' OR k.kit_cod IS NOT NULL)';
        $args = [];
        if ($q !== '') {
            $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(k.kit_des, \'\') LIKE ?)';
            $like = '%' . $q . '%';
            $args = [$like, $like, $like];
        }
        $sql .= ' ORDER BY a.Codigo';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [
                'codigo' => litoral_tab_str($r['codigo']),
                'nombre' => litoral_tab_str($r['nombre']),
                'extra' => ((int)$r['activo'] ? 'Activo' : 'Inactivo') . ' · '
                    . ((int)$r['comps'] ? (int)$r['comps'] . ' componente(s)' : 'sin composición'),
            ];
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'comp-buscar') {
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = 'SELECT TOP 40 LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) AS codigo,
                RTRIM(ISNULL(a.Descripcion, \'\')) AS nombre, a.Costo, s.stock_actual
            FROM Articulos a
            LEFT JOIN stock_art s ON s.suc_cod = 1 AND s.art_cod = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))
            WHERE ISNULL(a.Kit, \'N\') <> \'S\' AND ISNULL(a.Activo, \'S\') <> \'N\'
              AND NOT EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))))';
        $args = [];
        if ($q !== '') {
            $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(a.CodigoB, \'\') LIKE ?)';
            $like = '%' . $q . '%';
            $args = [$like, $like, $like];
        }
        $sql .= ' ORDER BY a.Descripcion';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [
                'codigo' => litoral_tab_str($r['codigo']),
                'nombre' => litoral_tab_str($r['nombre']),
                'extra' => 'Costo ' . litoral_tab_dec($r['Costo'] ?? '', 2) . ' · Stock ' . litoral_num_corto($r['stock_actual'] ?? 0),
            ];
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'art') {
        $row = litoral_kit_art($pdo, (string)($_GET['id'] ?? ''));
        if (!$row) {
            litoral_json(['ok' => false, 'error' => 'No se encontró el artículo.']);
        }
        if (!empty($_GET['comp']) && $row['kit']) {
            litoral_json(['ok' => false, 'error' => 'Ese artículo es un kit. Un kit no puede llevar otro kit adentro.']);
        }
        if (!empty($_GET['comp']) && $row['baja']) {
            litoral_json(['ok' => false, 'error' => 'Ese artículo está de baja.']);
        }
        litoral_json(['ok' => true, 'row' => $row]);
    }
    if ($ajax === 'ficha') {
        $row = litoral_kit_ficha($pdo, (string)($_GET['id'] ?? ''));
        if (!$row) {
            litoral_json(['ok' => false, 'error' => 'No se encontró el kit. Ese código tiene que existir en artículos.']);
        }
        litoral_json(['ok' => true, 'row' => $row]);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_kit_grabar($pdo, array_merge($body['values'] ?? [], ['dets' => $body['dets'] ?? []]), !empty($body['baja']), !empty($body['alta']));
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_kit_ficha(PDO $pdo, $id)
{
    $art = litoral_kit_art($pdo, $id);
    if (!$art) {
        return null;
    }
    $cod = $art['codigo'];
    litoral_kit_ensure($pdo);
    $cab = null;
    try {
        $st = $pdo->prepare('SELECT kit_des, kit_activo, kit_descuento FROM kit_cab WHERE LTRIM(RTRIM(kit_cod)) = ?');
        $st->execute([$cod]);
        $cab = $st->fetch() ?: null;
    } catch (Throwable $e) {
        $cab = null;
    }
    $dets = [];
    try {
        $st = $pdo->prepare('SELECT d.art_cod, d.art_des, d.cant, d.precio, s.stock_actual
            FROM kit_det d
            LEFT JOIN stock_art s ON s.suc_cod = 1 AND s.art_cod = LTRIM(RTRIM(d.art_cod))
            WHERE LTRIM(RTRIM(d.kit_cod)) = ? ORDER BY d.art_cod');
        $st->execute([$cod]);
        foreach ($st->fetchAll() as $r) {
            $dets[] = [
                'codigo' => litoral_tab_str($r['art_cod'] ?? ''),
                'nombre' => litoral_tab_str($r['art_des'] ?? ''),
                'cant' => litoral_num_corto($r['cant'] ?? 0),
                'precio' => litoral_tab_dec($r['precio'] ?? '', 2),
                'stock' => litoral_num_corto($r['stock_actual'] ?? 0),
            ];
        }
    } catch (Throwable $e) {
        $dets = [];
    }
    $kitStock = litoral_stock_get($pdo, $cod);
    $meta = litoral_overlay_bag('kit_meta')[$cod] ?? [];
    $nom = $cab ? litoral_tab_str($cab['kit_des'] ?? '') : $art['nombre'];
    if ($nom === '') {
        $nom = $art['nombre'];
    }
    $activo = $cab ? (int)($cab['kit_activo'] ?? 1) : ($art['baja'] ? 0 : 1);
    return [
        'kCod' => $cod,
        'kNom' => $nom,
        'kInact' => !$activo || !empty($art['baja']),
        'kDto' => litoral_tab_dec($cab['kit_descuento'] ?? '0', 2),
        'kDtoTipo' => (($meta['dto_tipo'] ?? '%') === '$') ? '$' : '%',
        'kCant' => $kitStock ? (string)(int)round($kitStock['actual']) : '0',
        'dets' => $dets,
    ];
}

function litoral_sim_kits()
{
    $pdo = litoral_db();
    if ($pdo) {
        litoral_kit_ensure($pdo);
    }
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">El kit se da de alta en Artículos (check KIT) y aparece acá inactivo. Acá se arma la receta y se compromete el stock de los componentes (sucursal 1).</p>';
    echo '<div class="panel search-panel">';
    echo '<label for="qKit">Kit</label>';
    echo '<div class="search-row">';
    echo '<div class="live-search">';
    echo '<input id="qKit" type="text" autocomplete="off" maxlength="80" placeholder="Código o descripción… Enter lista todo">';
    echo '<div id="suggestKit" class="suggest" hidden></div>';
    echo '</div>';
    echo '</div></div>';

    echo '<section class="abm-ficha" id="fichaKit">';
    echo '<p class="socio-modo" id="lblModoKit" hidden></p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el kit es un artículo; la composición son otros códigos</p>';

    litoral_cli_sec_open('Kit');
    litoral_cli_inp('kCod', 'Código', 'w3', 'text', true);
    litoral_cli_inp('kNom', 'Descripción', 'w7');
    echo '<div class="w2 chk-end"><label class="check"><input type="checkbox" id="kInact"> Inactivo</label></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Composición');
    echo '<div class="w4"><label for="kArt">Artículo</label><div class="live-search">';
    echo '<input id="kArt" type="text" autocomplete="off" maxlength="40" placeholder="Código del componente">';
    echo '<div id="suggestComp" class="suggest" hidden></div></div></div>';
    echo '<div class="w4"><label for="kArtNom">Descripción</label><input id="kArtNom" type="text" readonly></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('kCan', 'Cantidad');
    echo '<input id="kCan" type="text" inputmode="decimal" class="cli-dec" autocomplete="off"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAddDet" disabled>Sumar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det kit-grid" id="tblKit"><thead><tr>';
    echo '<th>Código</th><th>Artículo</th><th>Cant. x kit</th><th>Costo</th><th>Stock disp.</th><th></th>';
    echo '</tr></thead><tbody></tbody></table></div></div>';
    echo '<p class="abm-hint w12">Solo artículos sueltos: un kit no puede llevar otro kit. Doble click en una fila la saca para editar.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Precio');
    echo '<div class="w2"><label for="kDtoTipo">Tipo desc.</label>';
    echo '<select id="kDtoTipo"><option value="%" selected>%</option><option value="$">$</option></select></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('kDto', 'Descuento');
    echo '<input id="kDto" type="text" inputmode="decimal" class="cli-dec" autocomplete="off" value="0"></div>';
    echo '<div class="w3">';
    litoral_cli_lbl('kTot', 'Total costo');
    echo '<input id="kTot" type="text" readonly></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('kCant', 'Kits armados', true);
    echo '<input id="kCant" type="text" inputmode="numeric" autocomplete="off"></div>';
    echo '<p class="abm-hint w12">El total es costo × cantidad de la composición, menos el descuento. '
        . 'Kits armados es el stock del kit: con 0 se guarda solo la receta. Con más de 0 tiene que alcanzar el stock de cada componente; '
        . 'si alcanza, sale de disponible y pasa a comprometido. Si bajás la cantidad o inhabilitás el kit, se devuelve.</p>';
    litoral_cli_sec_close();

    echo '<div id="kitErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled>Inhabilitar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo <<<'JS'
<script>
(function () {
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2200);
  }
  function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function setVal(id, v) {
    var n = el(id);
    if (!n) return;
    if (n.type === 'checkbox') n.checked = !!v;
    else n.value = v == null ? '' : String(v);
  }
  function val(id) {
    var n = el(id);
    if (!n) return '';
    if (n.type === 'checkbox') return n.checked;
    return String(n.value || '').trim();
  }
  function num(v) {
    var n = Number(String(v || '').replace(',', '.'));
    return isNaN(n) ? 0 : n;
  }
  function money(n) { return (Math.round(n * 100) / 100).toFixed(2); }
  var dets = [];
  var pending = null;
  function renderDets(edit) {
    var tb = document.querySelector('#tblKit tbody');
    tb.innerHTML = dets.map(function (r, i) {
      return '<tr data-i="' + i + '"><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + '</td><td>'
        + esc(r.cant) + '</td><td>' + esc(money(num(r.precio))) + '</td><td>' + esc(r.stock == null ? '' : r.stock) + '</td><td>'
        + (edit ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
    }).join('');
    totalizar();
  }
  function totalizar() {
    var tot = 0;
    dets.forEach(function (r) { tot += num(r.cant) * num(r.precio); });
    var dto = num(val('kDto'));
    if (dto > 0) {
      if (val('kDtoTipo') === '$') tot -= dto;
      else tot -= tot * (dto / 100);
    }
    if (tot < 0) tot = 0;
    setVal('kTot', money(tot));
  }
  var msgs = [];
  var bad = [];
  function clearErr() {
    var box = el('kitErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaKit .is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
  }
  function fail(id, msg) {
    var n = el(id);
    if (n) { n.classList.add('is-bad'); bad.push(n); }
    msgs.push(msg);
  }
  function validar() {
    msgs = []; bad = []; clearErr();
    if (!val('kCod')) fail('kCod', 'El código del kit es obligatorio.');
    if (!val('kInact') && !dets.length) msgs.push('Agregá al menos un artículo a la composición.');
    if (!val('kInact') && !/^[0-9]+$/.test(val('kCant'))) fail('kCant', 'Ingresá cuántos kits hay armados (entero, 0 si todavía no armaste).');
    if (val('kDto') !== '' && isNaN(Number(String(val('kDto')).replace(',', '.')))) fail('kDto', 'El descuento tiene que ser un número.');
    var box = el('kitErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      if (bad[0]) bad[0].focus();
      say('Hay campos incompletos o mal cargados.');
      return false;
    }
    return true;
  }
  function fill(d) {
    clearErr();
    setVal('kCod', d.kCod);
    setVal('kNom', d.kNom);
    setVal('kInact', !!d.kInact);
    setVal('kDto', d.kDto == null || d.kDto === '' ? '0' : d.kDto);
    setVal('kDtoTipo', d.kDtoTipo || '%');
    setVal('kCant', d.kCant || '0');
    dets = (d.dets || []).map(function (r) {
      return { codigo: r.codigo, nombre: r.nombre, cant: r.cant, precio: r.precio, stock: r.stock };
    });
    pending = null;
    setVal('kArt', '');
    setVal('kArtNom', '');
    setVal('kCan', '');
    renderDets(false);
  }
  function limpiar() {
    clearErr();
    dets = [];
    pending = null;
    setVal('kCod', '');
    setVal('kNom', '');
    setVal('kInact', false);
    setVal('kDto', '0');
    setVal('kDtoTipo', '%');
    setVal('kTot', '');
    setVal('kCant', '');
    setVal('kArt', '');
    setVal('kArtNom', '');
    setVal('kCan', '');
    renderDets(true);
  }
  function setFichaEdit(on) {
    ['kCod','kNom','kInact','kDto','kDtoTipo','kArt','kCan','kCant'].forEach(function (id) {
      var n = el(id);
      if (!n) return;
      if (id === 'kCod' && (modo === 'consulta' || modo === 'edicion')) n.disabled = true;
      else n.disabled = !on;
    });
    el('kArtNom').disabled = true;
    el('kTot').disabled = true;
    el('btnAddDet').disabled = !on;
    renderDets(on);
  }
  var modo = 'idle';
  function setModo(m) {
    modo = m;
    var on = {
      idle:     { g: false, a: true,  mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' },
      alta:     { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Alta' },
      consulta: { g: false, a: true,  mo: true,  b: true,  c: true,  edit: false, lbl: 'Modo: Consulta' },
      edicion:  { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Edición' }
    }[m] || { g: false, a: true, mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' };
    el('btnGrabar').disabled = !on.g;
    el('btnModificar').disabled = !on.mo;
    el('btnBorrar').disabled = !on.b;
    el('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    var extra = val('kCod');
    el('lblModoKit').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  function bindSuggest(inp, box, onPick, url) {
    var t = null;
    function pintar(items) {
      if (!items.length) { box.hidden = true; box.innerHTML = ''; return; }
      box.innerHTML = items.map(function (it) {
        return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '" data-nom="' + esc(it.nombre) + '"><strong>'
          + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
      }).join('');
      box.hidden = false;
    }
    function buscar(v) {
      fetch(url + encodeURIComponent(v), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d.ok) pintar(d.items || []); })
        .catch(function () {});
    }
    inp.addEventListener('input', function () {
      clearTimeout(t);
      var v = inp.value.trim();
      if (!v) { box.hidden = true; box.innerHTML = ''; return; }
      t = setTimeout(function () { buscar(v); }, 220);
    });
    inp.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      var v = inp.value.trim();
      if (!v) { buscar(''); return; }
      var first = box.querySelector('.suggest-item');
      if (first) onPick(first.getAttribute('data-cod'), first.getAttribute('data-nom'));
      else buscar(v);
    });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.suggest-item');
      if (b) onPick(b.getAttribute('data-cod'), b.getAttribute('data-nom'));
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('.live-search')) box.hidden = true;
    });
  }
  function abrirKit(cod) {
    el('qKit').value = cod;
    el('suggestKit').hidden = true;
    fetch('dashboardLitoral.php?menu=articulos&item=kits&ajax=ficha&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo abrir.'); return; }
        fill(d.row);
        setModo('consulta');
      })
      .catch(function () { say('Error al abrir.'); });
  }
  function loadComp(cod) {
    el('suggestComp').hidden = true;
    if (!cod) return;
    fetch('dashboardLitoral.php?item=kits&ajax=art&comp=1&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No está ese artículo.'); pending = null; setVal('kArtNom', ''); return; }
        pending = d.row;
        setVal('kArt', d.row.codigo);
        setVal('kArtNom', d.row.nombre);
        el('kCan').focus();
      })
      .catch(function () { say('No se pudo buscar el artículo.'); });
  }
  function addDet() {
    if (el('btnAddDet').disabled) return;
    var cod = val('kArt');
    var can = val('kCan');
    if (!pending || pending.codigo !== cod) {
      if (cod) { loadComp(cod); say('Confirmá el artículo y la cantidad.'); }
      else say('Buscá un artículo.');
      return;
    }
    if (!can || num(can) <= 0) { el('kCan').classList.add('is-bad'); say('La cantidad tiene que ser mayor a 0.'); return; }
    el('kCan').classList.remove('is-bad');
    if (cod === val('kCod')) { say('El kit no puede incluirse a sí mismo.'); return; }
    var found = -1;
    dets.forEach(function (r, i) { if (r.codigo === cod) found = i; });
    if (found >= 0) dets[found].cant = String(num(dets[found].cant) + num(can));
    else dets.push({ codigo: pending.codigo, nombre: pending.nombre, cant: String(num(can)), precio: pending.costo || '0', stock: pending.stock });
    pending = null;
    setVal('kArt', '');
    setVal('kArtNom', '');
    setVal('kCan', '');
    renderDets(true);
    el('kArt').focus();
  }
  bindSuggest(el('qKit'), el('suggestKit'), function (cod) { abrirKit(cod); },
    'dashboardLitoral.php?menu=articulos&item=kits&ajax=buscar&q=');
  bindSuggest(el('kArt'), el('suggestComp'), function (cod) { loadComp(cod); },
    'dashboardLitoral.php?menu=articulos&item=kits&ajax=comp-buscar&q=');
  el('tblKit').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitar');
    if (!b || el('btnAddDet').disabled) return;
    var tr = b.closest('tr');
    var i = Number(tr && tr.getAttribute('data-i'));
    if (isNaN(i)) return;
    dets.splice(i, 1);
    renderDets(true);
  });
  el('tblKit').addEventListener('dblclick', function (e) {
    if (el('btnAddDet').disabled) return;
    var tr = e.target.closest('tr');
    if (!tr) return;
    var i = Number(tr.getAttribute('data-i'));
    if (isNaN(i) || !dets[i]) return;
    var r = dets.splice(i, 1)[0];
    pending = { codigo: r.codigo, nombre: r.nombre, costo: r.precio, stock: r.stock };
    setVal('kArt', r.codigo);
    setVal('kArtNom', r.nombre);
    setVal('kCan', r.cant);
    renderDets(true);
    el('kCan').focus();
  });
  el('btnAddDet').addEventListener('click', addDet);
  el('kCan').addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); addDet(); }
  });
  el('kInact').addEventListener('change', function () {
    if (this.checked) setVal('kCant', '0');
  });
  el('kCant').addEventListener('input', function () {
    var v = String(this.value || '').replace(/[^0-9]/g, '');
    if (this.value !== v) this.value = v;
  });
  el('kDto').addEventListener('input', totalizar);
  el('kDtoTipo').addEventListener('change', totalizar);
  function postGrabar(extra, done) {
    extra = extra || {};
    var btn = el('btnGrabar');
    if (btn) btn.disabled = true;
    fetch('dashboardLitoral.php?item=kits&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        values: { kCod: val('kCod'), kNom: val('kNom'), kInact: !!val('kInact'), kDto: val('kDto'), kDtoTipo: val('kDtoTipo'), kCant: val('kCant') },
        dets: dets,
        baja: !!extra.baja,
        alta: modo === 'alta'
      })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('kitErr', d.error || 'No se pudo grabar.'); if (btn) btn.disabled = false; return; }
      say(d.msg || 'Grabado en la base.');
      if (done) done(d);
    }).catch(function () { say('No se pudo grabar.'); if (btn) btn.disabled = false; });
  }
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    postGrabar({}, function () {
      limpiar();
      el('qKit').value = '';
      setModo('idle');
      el('qKit').focus();
    });
  });
  el('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    el('kArt').focus();
  });
  el('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!window.confirm('¿Inhabilitar el kit ' + val('kCod') + '?')) return;
    setVal('kInact', true);
    postGrabar({ baja: true }, function () {
      limpiar();
      el('qKit').value = '';
      setModo('idle');
      el('qKit').focus();
    });
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    el('qKit').value = '';
    setModo('idle');
    el('qKit').focus();
  });
  document.querySelectorAll('#fichaKit input.cli-dec').forEach(function (inp) {
    inp.addEventListener('input', function () {
      var v = String(inp.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
      var p = v.split('.');
      if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
      if (inp.value !== v) inp.value = v;
    });
  });
  setFichaEdit(false);
  setModo('idle');
  el('qKit').focus();
})();
</script>
JS;
}
