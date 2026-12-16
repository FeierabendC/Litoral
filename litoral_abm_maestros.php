<?php
require_once __DIR__ . '/litoral_db.php';

function litoral_mae_defs()
{
    return [
        'vendedores' => [
            'table' => 'vendedor',
            'noun' => 'vendedor',
            'label' => 'Vendedor',
            'codeCol' => 'ven_Cod',
            'nameCol' => 'ven_Desc',
            'dirCol' => 'ven_Direc',
            'locCol' => 'ven_Loc',
            'prvCol' => 'venprv_Cod',
            'cpCol' => 'ven_CodPos',
            'telCol' => 'ven_Tel',
            'faxCol' => 'ven_Fax',
            'mailCol' => 'ven_email',
            'comiCol' => 'porcen',
            'locMode' => 'id',
            'hasCp' => true,
            'hasFax' => true,
            'hasMail' => true,
            'hasComi' => true,
            'hasResp' => false,
            'codeMax' => 8,
            'nameMax' => 25,
        ],
        'cobradores' => [
            'table' => 'cobrador',
            'noun' => 'cobrador',
            'label' => 'Cobrador',
            'codeCol' => 'cob_Cod',
            'nameCol' => 'cob_Desc',
            'dirCol' => 'cob_Direc',
            'locCol' => 'cob_Loc',
            'prvCol' => 'cobprv_Cod',
            'cpCol' => 'cob_CodPos',
            'telCol' => 'cob_Tel',
            'faxCol' => 'cob_Fax',
            'mailCol' => 'cob_email',
            'comiCol' => 'porcen',
            'locMode' => 'id',
            'hasCp' => true,
            'hasFax' => true,
            'hasMail' => true,
            'hasComi' => true,
            'hasResp' => false,
            'codeMax' => 8,
            'nameMax' => 25,
        ],
        'sucursales' => [
            'table' => 'Sucursales',
            'noun' => 'sucursal',
            'art' => 'una',
            'label' => 'Sucursal',
            'codeCol' => 'suc_cod',
            'nameCol' => 'suc_nombre',
            'dirCol' => 'suc_domic',
            'locCol' => 'suc_loca',
            'prvCol' => 'suc_prv',
            'telCol' => 'suc_telef',
            'respCol' => 'suc_responsable',
            'locMode' => 'name',
            'hasCp' => false,
            'hasFax' => false,
            'hasMail' => false,
            'hasComi' => false,
            'hasResp' => true,
            'codeMax' => 5,
            'nameMax' => 50,
        ],
    ];
}

function litoral_mae_tel($v)
{
    $t = preg_replace('/\D+/', '', litoral_sim_val($v));
    if ($t === '' || preg_match('/^0+$/', $t)) {
        return '';
    }
    return $t;
}

function litoral_mae_cod_sql($col)
{
    return 'LTRIM(RTRIM(REPLACE(STR(' . $col . ', 18, 0), CHAR(32), \'\')))';
}

function litoral_mae_loc_id_by_name(PDO $pdo, $nombre, $prv)
{
    $nombre = trim((string)$nombre);
    $prv = litoral_cli_id($prv);
    if ($nombre === '') {
        return '';
    }
    try {
        if ($prv === '') {
            $st = $pdo->prepare('SELECT TOP 1 CAST(Cod AS varchar(20)) AS id FROM Localidad WHERE UPPER(LTRIM(RTRIM(Nombre))) = UPPER(?)');
            $st->execute([$nombre]);
        } else {
            $st = $pdo->prepare('SELECT TOP 1 CAST(Cod AS varchar(20)) AS id FROM Localidad WHERE UPPER(LTRIM(RTRIM(Nombre))) = UPPER(?) AND CAST(CodProv AS varchar(20)) = ?');
            $st->execute([$nombre, $prv]);
        }
        $r = $st->fetch();
        return $r ? litoral_cli_id($r['id']) : '';
    } catch (Throwable $e) {
        return '';
    }
}

function litoral_mae_row(PDO $pdo, array $d, $cod)
{
    $cod = trim((string)$cod);
    if ($cod === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT TOP 1 * FROM ' . $d['table'] . ' WHERE ' . litoral_mae_cod_sql($d['codeCol']) . ' = ?');
    $st->execute([$cod]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $prv = litoral_cli_id($r[$d['prvCol']] ?? '');
    $locRaw = litoral_sim_val($r[$d['locCol']] ?? '');
    $locId = ($d['locMode'] ?? 'id') === 'name'
        ? litoral_mae_loc_id_by_name($pdo, $locRaw, $prv)
        : litoral_cli_id($locRaw);
    $locNom = $locId !== ''
        ? litoral_cli_lookup($pdo, 'SELECT TOP 1 Nombre AS nom FROM Localidad WHERE CAST(Cod AS varchar(20)) = ?', $locId)
        : $locRaw;
    $out = [
        'codigo' => litoral_cli_id($r[$d['codeCol']] ?? ''),
        'nombre' => litoral_sim_val($r[$d['nameCol']] ?? ''),
        'direccion' => litoral_sim_val($r[$d['dirCol']] ?? ''),
        'provincia' => $prv,
        'localidad' => $locId,
        'localidad_nom' => $locNom,
        'cp' => preg_replace('/\D+/', '', litoral_sim_val($r[$d['cpCol'] ?? ''] ?? '')),
        'tel' => litoral_mae_tel($r[$d['telCol']] ?? ''),
        'fax' => litoral_mae_tel($r[$d['faxCol'] ?? ''] ?? ''),
        'email' => litoral_sim_val($r[$d['mailCol'] ?? ''] ?? ''),
        'comision' => litoral_sim_val($r[$d['comiCol'] ?? ''] ?? '0'),
        'responsable' => litoral_sim_val($r[$d['respCol'] ?? ''] ?? ''),
    ];
    return $out;
}

function litoral_mae_ajax($itemId)
{
    $defs = litoral_mae_defs();
    if (!isset($defs[$itemId])) {
        litoral_json(['ok' => false, 'error' => 'ABM no válido.']);
    }
    $d = $defs[$itemId];
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'buscar') {
        $q = trim((string)($_GET['q'] ?? ''));
        $cod = litoral_mae_cod_sql($d['codeCol']);
        $sql = 'SELECT TOP 40 ' . $cod . ' AS codigo, ' . $d['nameCol'] . ' AS nombre, ' . $d['dirCol'] . ' AS extra
            FROM ' . $d['table'];
        $args = [];
        if ($q !== '') {
            $sql .= ' WHERE ' . $d['nameCol'] . ' LIKE ? OR ' . $d['dirCol'] . ' LIKE ? OR ' . $cod . ' LIKE ?';
            $like = '%' . $q . '%';
            $args = [$like, $like, $like];
        }
        $sql .= ' ORDER BY ' . $d['codeCol'];
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [
                'codigo' => litoral_cli_id($r['codigo'] ?? ''),
                'nombre' => litoral_sim_val($r['nombre'] ?? ''),
                'extra' => litoral_sim_val($r['extra'] ?? ''),
            ];
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'ficha') {
        $cod = trim((string)($_GET['id'] ?? ''));
        $row = litoral_mae_row($pdo, $d, $cod);
        if (!$row) {
            litoral_json(['ok' => false, 'error' => 'No se encontró el ' . $d['noun'] . '.']);
        }
        litoral_json(['ok' => true, 'row' => $row]);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $d, $body) {
            litoral_mae_grabar($pdo, $d, $body['values'] ?? [], !empty($body['baja']), !empty($body['alta']));
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_emp_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'logo') {
        litoral_emp_logo_send($pdo);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_emp_grabar($pdo, $body['values'] ?? []);
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_maestro($itemId)
{
    $defs = litoral_mae_defs();
    if (!isset($defs[$itemId])) {
        litoral_sim_soon($itemId);
        return;
    }
    $d = $defs[$itemId];
    $pdo = litoral_db();
    $cats = ['provincias' => [], 'localidades' => []];
    if ($pdo) {
        $all = litoral_cli_catalogos($pdo);
        $cats['provincias'] = $all['provincias'];
        $cats['localidades'] = $all['localidades'];
    }
    $off = [];
    if (!$d['hasCp']) {
        $off[] = 'cp-off';
    }
    if (!$d['hasFax']) {
        $off[] = 'fax-off';
    }
    if (!$d['hasMail']) {
        $off[] = 'mail-off';
    }
    if (!$d['hasComi']) {
        $off[] = 'comi-off';
    }
    if (!$d['hasResp']) {
        $off[] = 'resp-off';
    }
    $cfg = [
        'item' => $itemId,
        'noun' => $d['noun'],
        'label' => $d['label'],
        'hasCp' => $d['hasCp'],
        'hasFax' => $d['hasFax'],
        'hasMail' => $d['hasMail'],
        'hasComi' => $d['hasComi'],
        'hasResp' => $d['hasResp'],
        'reqPrv' => true,
    ];
    echo '<div class="cli-abm ' . coscal_h(implode(' ', $off)) . '">';
    $art = $d['art'] ?? 'un';
    echo '<p class="abm-hint">Buscá ' . coscal_h($art . ' ' . $d['noun']) . ' o presioná Agregar.</p>';
    echo '<div class="panel search-panel">';
    echo '<label for="qMae">' . coscal_h($d['label']) . '</label>';
    echo '<div class="live-search">';
    echo '<input id="qMae" type="text" autocomplete="off" maxlength="80" placeholder="Código o nombre… Enter lista todo">';
    echo '<div id="suggestMae" class="suggest" hidden></div>';
    echo '</div></div>';

    echo '<section class="abm-ficha" id="fichaMae">';
    echo '<p class="socio-modo" id="lblModoMae">Modo: Solo lectura</p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el resto se puede dejar vacío, pero no a medias</p>';

    litoral_cli_sec_open('Datos del ' . $d['noun']);
    litoral_cli_num('mCod', 'Código', 'w2', (int)$d['codeMax'], true);
    litoral_cli_inp('mNom', 'Nombre', 'w7', 'text', true);
    if ($d['hasComi']) {
        litoral_cli_inp('mComi', '% Comisión', 'w3 comi-fld');
    } else {
        echo '<div class="w3 comi-fld" hidden></div>';
        echo '<input type="hidden" id="mComi">';
    }
    if ($d['hasResp']) {
        litoral_cli_inp('mResp', 'Encargado', 'w3 resp-fld');
    } else {
        echo '<input type="hidden" id="mResp">';
    }
    litoral_cli_sec_close();

    litoral_cli_sec_open('Domicilio');
    litoral_cli_select('mPrv', 'Provincia', 'w3', $cats['provincias'], true);
    litoral_cli_select('mLoc', 'Localidad', 'w5', [], true);
    if ($d['hasCp']) {
        litoral_cli_num('mCp', 'C.P.', 'w2 cp-fld', 4, false, '4 dígitos');
    } else {
        echo '<div class="w2 cp-fld" hidden></div>';
        echo '<input type="hidden" id="mCp">';
    }
    litoral_cli_inp('mDir', 'Calle / Dirección', 'w12');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Contacto');
    litoral_cli_num('mTel', 'Teléfono', 'w4', 20);
    if ($d['hasFax']) {
        litoral_cli_num('mFax', 'Fax', 'w4 fax-fld', 20);
    } else {
        echo '<input type="hidden" id="mFax">';
    }
    if ($d['hasMail']) {
        litoral_cli_inp('mMail', 'E-mail', 'w4 mail-fld');
    } else {
        echo '<input type="hidden" id="mMail">';
    }
    litoral_cli_sec_close();

    echo '<div id="maeErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled title="No se borra: se inhabilita">Inhabilitar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_CATS = ' . json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';';
    echo 'window.LIT_MAE = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var cfg = window.LIT_MAE || {};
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
  function setVal(id, v) {
    var el = document.getElementById(id);
    if (el) el.value = v == null ? '' : String(v);
  }
  function val(id) {
    var el = document.getElementById(id);
    return el ? String(el.value || '').trim() : '';
  }
  function digitsOnly(el) {
    if (!el || el.type === 'hidden') return;
    function clean() {
      var v = (el.value || '').replace(/\D+/g, '');
      if (el.maxLength > 0) v = v.slice(0, el.maxLength);
      if (el.value !== v) el.value = v;
    }
    el.addEventListener('keydown', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
      var allow = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'Home', 'End'];
      if (allow.indexOf(ev.key) !== -1) return;
      if (!/^\d$/.test(ev.key)) ev.preventDefault();
    });
    el.addEventListener('input', clean);
    el.addEventListener('paste', function (ev) {
      ev.preventDefault();
      var t = ((ev.clipboardData || window.clipboardData).getData('text') || '').replace(/\D+/g, '');
      var start = el.selectionStart || 0;
      var end = el.selectionEnd || 0;
      var next = ((el.value || '').slice(0, start) + t + (el.value || '').slice(end)).replace(/\D+/g, '');
      if (el.maxLength > 0) next = next.slice(0, el.maxLength);
      el.value = next;
    });
  }
  function fillLocs(prv, selected) {
    var sel = document.getElementById('mLoc');
    if (!sel) return;
    var list = (window.LIT_CATS && LIT_CATS.localidades) ? LIT_CATS.localidades : [];
    if (prv) list = list.filter(function (x) { return String(x.prv) === String(prv); });
    else list = [];
    var html = prv ? '<option value="">Elegí…</option>' : '<option value="">Elegí la localidad primero</option>';
    list.forEach(function (x) {
      html += '<option value="' + esc(x.id) + '" data-cp="' + esc(x.cp || '') + '" data-nom="' + esc(x.nom || '') + '">'
        + esc((x.id ? (x.id + ' · ') : '') + (x.nom || '')) + '</option>';
    });
    sel.innerHTML = html;
    if (selected) {
      sel.value = String(selected);
      if (sel.value !== String(selected)) sel.selectedIndex = 0;
    }
  }
  function clearErr() {
    var box = document.getElementById('maeErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaMae .is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
  }
  function fail(id, msg) {
    var el = document.getElementById(id);
    if (el) el.classList.add('is-bad');
    msgs.push(msg);
    if (el) bad.push(el);
  }
  var msgs = [];
  var bad = [];
  function validar() {
    msgs = [];
    bad = [];
    clearErr();
    if (!val('mCod')) fail('mCod', 'El código es obligatorio.');
    if (!val('mNom')) fail('mNom', 'El nombre es obligatorio.');
    if (!val('mPrv')) fail('mPrv', 'La provincia es obligatoria.');
    if (!val('mLoc')) fail('mLoc', 'La localidad es obligatoria.');
    if (cfg.hasCp) {
      var cp = val('mCp');
      if (cp && !/^\d{4}$/.test(cp)) fail('mCp', 'El C.P., si se carga, debe tener 4 dígitos.');
    }
    var tel = val('mTel');
    if (tel && !/^\d{5,20}$/.test(tel)) fail('mTel', 'El teléfono, si se carga, debe tener al menos 5 dígitos.');
    if (cfg.hasFax) {
      var fax = val('mFax');
      if (fax && !/^\d{5,20}$/.test(fax)) fail('mFax', 'El fax, si se carga, debe tener al menos 5 dígitos.');
    }
    if (cfg.hasMail) {
      var mail = val('mMail');
      if (mail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) fail('mMail', 'El e-mail, si se carga, tiene que estar completo.');
    }
    if (cfg.hasComi) {
      var c = val('mComi').replace(',', '.');
      if (c && (isNaN(Number(c)) || Number(c) < 0 || Number(c) > 100)) fail('mComi', 'La comisión, si se carga, va entre 0 y 100.');
    }
    var box = document.getElementById('maeErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      if (bad[0]) {
        var fs = bad[0].closest('fieldset');
        if (fs && fs.scrollIntoView) fs.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        bad[0].focus();
      }
      say('Hay campos incompletos o mal cargados.');
      return false;
    }
    return true;
  }
  function fill(d) {
    clearErr();
    setVal('mCod', d.codigo);
    setVal('mNom', d.nombre);
    setVal('mDir', d.direccion);
    setVal('mPrv', d.provincia);
    fillLocs(d.provincia, d.localidad);
    setVal('mCp', d.cp);
    setVal('mTel', d.tel);
    setVal('mFax', d.fax);
    setVal('mMail', d.email);
    setVal('mComi', d.comision);
    setVal('mResp', d.responsable);
  }
  function limpiar() {
    clearErr();
    document.querySelectorAll('#fichaMae input[type="text"]').forEach(function (el) { el.value = ''; });
    document.querySelectorAll('#fichaMae select').forEach(function (el) { el.selectedIndex = 0; });
    fillLocs('', '');
  }
  function setFichaEdit(on) {
    document.querySelectorAll('#fichaMae input, #fichaMae select').forEach(function (el) {
      if (el.type === 'hidden') return;
      el.disabled = !on || (el.id === 'mCod' && modo === 'edicion');
    });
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
    document.getElementById('btnGrabar').disabled = !on.g;
    document.getElementById('btnAgregar').disabled = !on.a;
    document.getElementById('btnModificar').disabled = !on.mo;
    document.getElementById('btnBorrar').disabled = !on.b;
    document.getElementById('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    var extra = val('mCod');
    document.getElementById('lblModoMae').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  function jumpables() {
    return Array.prototype.filter.call(document.querySelectorAll('#fichaMae input, #fichaMae select'), function (el) {
      if (el.disabled || el.type === 'hidden') return false;
      if (el.closest('[hidden]')) return false;
      var st = window.getComputedStyle(el);
      if (st.display === 'none' || st.visibility === 'hidden') return false;
      return true;
    });
  }
  function nextField(el) {
    var list = jumpables();
    var i = list.indexOf(el);
    if (i < 0) return;
    if (i < list.length - 1) {
      list[i + 1].focus();
      if (list[i + 1].select) try { list[i + 1].select(); } catch (e) {}
      return;
    }
    var g = document.getElementById('btnGrabar');
    if (g && !g.disabled) g.focus();
  }
  var q = document.getElementById('qMae');
  var box = document.getElementById('suggestMae');
  var t = null;
  function elegir(cod) {
    if (!cod) return;
    q.value = cod;
    box.hidden = true;
    fetch('dashboardLitoral.php?menu=tablas&item=' + encodeURIComponent(cfg.item) + '&ajax=ficha&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo abrir.'); return; }
        fill(d.row);
        setModo('consulta');
      })
      .catch(function () { say('Error al abrir.'); });
  }
  function buscar(v) {
    fetch('dashboardLitoral.php?menu=tablas&item=' + encodeURIComponent(cfg.item) + '&ajax=buscar&q=' + encodeURIComponent(v), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) return;
        if (!d.items.length) { box.hidden = true; box.innerHTML = ''; return; }
        box.innerHTML = d.items.map(function (it) {
          return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '"><strong>'
            + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
        }).join('');
        box.hidden = false;
      });
  }
  q.addEventListener('input', function () {
    clearTimeout(t);
    var v = q.value.trim();
    if (!v) { box.hidden = true; box.innerHTML = ''; return; }
    t = setTimeout(function () { buscar(v); }, 220);
  });
  q.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    ev.preventDefault();
    var v = q.value.trim();
    if (!v) { buscar(''); return; }
    var first = box.querySelector('.suggest-item');
    if (first) elegir(first.getAttribute('data-cod'));
    else buscar(v);
  });
  box.addEventListener('click', function (e) {
    var b = e.target.closest('.suggest-item');
    if (b) elegir(b.getAttribute('data-cod'));
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.live-search')) box.hidden = true;
  });
  function collectFicha() {
    var values = {};
    document.querySelectorAll('#fichaMae input, #fichaMae select, #fichaMae textarea').forEach(function (n) {
      if (!n.id) return;
      if (n.type === 'checkbox') values[n.id] = !!n.checked;
      else values[n.id] = n.value;
    });
    return values;
  }
  function postGrabar(extra, done) {
    extra = extra || {};
    var btn = document.getElementById('btnGrabar');
    if (btn) btn.disabled = true;
    fetch('dashboardLitoral.php?item=' + encodeURIComponent(cfg.item) + '&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ values: collectFicha(), baja: !!extra.baja, alta: modo === 'alta' })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('maeErr', d.error || 'No se pudo grabar.'); if (btn) btn.disabled = false; return; }
      say(d.msg || 'Grabado en la base.');
      if (done) done(d);
    }).catch(function () { say('No se pudo grabar.'); if (btn) btn.disabled = false; });
  }
  document.getElementById('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    postGrabar({}, cerrar);
  });
  document.getElementById('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!val('mCod')) { say('Elegí un registro para modificarlo.'); return; }
    setModo('edicion');
    var n = document.getElementById('mNom');
    if (n) n.focus();
  });
  document.getElementById('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!window.confirm('¿Inhabilitar ' + val('mCod') + ' · ' + val('mNom') + '?')) return;
    postGrabar({ baja: true }, cerrar);
  });
  document.getElementById('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('alta');
    var c = document.getElementById('mCod');
    if (c) c.focus();
    say('Alta: cargá los datos. Solo Grabar y Cancelar quedan activos.');
  });
  function cerrar() {
    limpiar();
    q.value = '';
    setModo('idle');
    q.focus();
  }
  document.getElementById('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    cerrar();
  });
  digitsOnly(document.getElementById('mCod'));
  digitsOnly(document.getElementById('mCp'));
  digitsOnly(document.getElementById('mTel'));
  digitsOnly(document.getElementById('mFax'));
  document.getElementById('mPrv').addEventListener('change', function () {
    fillLocs(this.value, '');
    setVal('mCp', '');
  });
  document.getElementById('mLoc').addEventListener('change', function () {
    var opt = this.options[this.selectedIndex];
    var cp = opt ? (opt.getAttribute('data-cp') || '') : '';
    if (cp && cfg.hasCp) setVal('mCp', String(cp).replace(/\D+/g, ''));
  });
  document.getElementById('fichaMae').addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    var el = ev.target;
    if (!el || el.tagName === 'BUTTON') return;
    ev.preventDefault();
    nextField(el);
  });
  document.getElementById('fichaMae').addEventListener('change', function (ev) {
    var el = ev.target;
    if (el && el.tagName === 'SELECT' && el.value) nextField(el);
  });
  fillLocs('', '');
  setModo('idle');
  q.focus();
})();
</script>
JS;
}

function litoral_emp_row(PDO $pdo)
{
    $r = $pdo->query('SELECT TOP 1 * FROM Empresa')->fetch();
    if (!$r) {
        return null;
    }
    $prv = litoral_cli_id($r['prv_codigo'] ?? '');
    $loc = litoral_cli_id($r['emp_locali'] ?? '');
    $iva = litoral_cli_id($r['empsiv_Cod'] ?? '');
    $sib = litoral_cli_id($r['empsib_Cod'] ?? '');
    return [
        'codigo' => litoral_sim_val($r['emp_codigo'] ?? ''),
        'razon' => litoral_sim_val($r['emp_razsoc'] ?? ''),
        'fantasia' => litoral_sim_val($r['emp_nomres'] ?? ''),
        'cuit' => preg_replace('/\D+/', '', litoral_sim_val($r['emp_cuit'] ?? '')),
        'calle' => litoral_sim_val($r['emp_calle'] ?? ''),
        'numero' => litoral_sim_val($r['emp_numero'] ?? ''),
        'piso' => litoral_sim_val($r['emp_piso'] ?? ''),
        'depto' => litoral_sim_val($r['emp_depto'] ?? ''),
        'localidad' => $loc,
        'localidad_nom' => litoral_cli_lookup($pdo, 'SELECT TOP 1 Nombre AS nom FROM Localidad WHERE CAST(Cod AS varchar(20)) = ?', $loc),
        'cp' => preg_replace('/\D+/', '', litoral_sim_val($r['emp_codpos'] ?? '')),
        'provincia' => $prv,
        'tel' => litoral_mae_tel($r['emp_telefono'] ?? ''),
        'fax' => litoral_mae_tel($r['emp_fax'] ?? ''),
        'email' => litoral_sim_val($r['emp_email'] ?? ''),
        'iva' => $iva,
        'sib' => $sib,
        'nroib' => litoral_sim_val($r['emp_NroIB'] ?? ''),
        'cargo' => litoral_sim_val($r['emp_carres'] ?? ''),
        'munic' => litoral_sim_val($r['emp_insdnrp'] ?? ''),
        'logoUrl' => litoral_emp_logo_url($pdo),
        'logoPropio' => litoral_emp_logo_bytes($pdo) !== null,
        'logoForma' => litoral_emp_logo_forma($pdo),
    ];
}

function litoral_sim_empresa()
{
    $pdo = litoral_db();
    $cats = ['provincias' => [], 'localidades' => [], 'iva' => [], 'sib' => []];
    $row = null;
    if ($pdo) {
        $all = litoral_cli_catalogos($pdo);
        $cats['provincias'] = $all['provincias'];
        $cats['localidades'] = $all['localidades'];
        $cats['iva'] = $all['iva'];
        $cats['sib'] = $all['sib'];
        try {
            $row = litoral_emp_row($pdo);
        } catch (Throwable $e) {
            $row = null;
        }
    }
    echo '<div class="cli-abm ib-off">';
    echo '<p class="abm-hint">Hay una sola ficha de empresa.</p>';
    echo '<section class="abm-ficha" id="fichaEmp">';
    echo '<p class="socio-modo" id="lblModoEmp">Modo: Solo lectura</p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el resto se puede dejar vacío, pero no a medias</p>';

    litoral_cli_sec_open('Datos de la empresa');
    litoral_cli_inp('eCod', 'Código', 'w2', 'text', true);
    litoral_cli_inp('eRazon', 'Razón social', 'w6', 'text', true);
    litoral_cli_inp('eFant', 'Nombre de fantasía', 'w4');
    litoral_cli_inp('eCargo', 'Cargo responsable', 'w4');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Datos fiscales');
    litoral_cli_select('eIva', 'Condición IVA', 'w3', $cats['iva']);
    litoral_cli_num('eCuit', 'CUIT', 'w3', 11, true, '11 dígitos sin guiones');
    litoral_cli_select('eSib', 'Perc. Ing. Brutos', 'w3', $cats['sib']);
    litoral_cli_num('eNroIb', 'Nro. Ing. Brutos', 'w3 ib-fld', 15);
    litoral_cli_inp('eMun', 'Nro. hab. municipal', 'w3');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Domicilio');
    litoral_cli_select('ePrv', 'Provincia', 'w3', $cats['provincias'], true);
    litoral_cli_select('eLoc', 'Localidad', 'w5', [], true);
    litoral_cli_num('eCp', 'C.P.', 'w2', 4, false, '4 dígitos');
    litoral_cli_inp('eCalle', 'Calle', 'w6');
    litoral_cli_inp('eNro', 'N°', 'w2');
    litoral_cli_inp('ePiso', 'Piso', 'w2');
    litoral_cli_inp('eDepto', 'Depto', 'w2');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Contacto');
    litoral_cli_num('eTel', 'Teléfono', 'w4', 20);
    litoral_cli_num('eFax', 'Fax', 'w4', 20);
    litoral_cli_inp('eMail', 'E-mail', 'w4');
    litoral_cli_sec_close();

    litoral_cli_sec_open('Logo para informes');
    $formaLogo = litoral_emp_logo_forma_norm(is_array($row) ? ($row['logoForma'] ?? 'C') : 'C');
    $boxCls = $formaLogo === 'H' ? 'forma-h' : ($formaLogo === 'Q' ? 'forma-q' : 'forma-c');
    echo '<div class="emp-logo-row">';
    echo '<div class="emp-logo-box ' . $boxCls . '" id="eLogoBox"><img id="eLogoImg" src="' . coscal_h(litoral_emp_logo_url($pdo)) . '" alt="Logo de la empresa"></div>';
    echo '<div class="emp-logo-ctl">';
    echo '<p class="abm-hint" id="eLogoEstado"></p>';
    echo '<input id="eLogoForma" type="hidden" value="' . coscal_h($formaLogo) . '">';
    echo '<div class="logo-formas" id="eLogoFormas">';
    foreach (['C' => 'Círculo', 'Q' => 'Cuadrado', 'H' => 'Horizontal'] as $cod => $nom) {
        echo '<label><input type="radio" name="logoForma" value="' . $cod . '"' . ($formaLogo === $cod ? ' checked' : '') . '><span>' . $nom . '</span></label>';
    }
    echo '</div>';
    echo '<input id="eLogoFile" type="file" accept="image/png,image/jpeg" hidden>';
    echo '<div class="form-actions"><button type="button" class="btn secondary" id="btnLogoElegir">Elegir imagen…</button>'
        . '<button type="button" class="btn ghost" id="btnLogoQuitar">Quitar logo</button></div>';
    echo '<p class="abm-hint">Círculo es el de ahora. Cuadrado tiene las puntas redondeadas. Horizontal es para un logo con el nombre al costado, que no entra en un círculo. PNG o JPG, se achica a 600 px. Es el mismo archivo del escritorio y sale en facturas e informes.</p>';
    echo '</div></div>';
    litoral_cli_sec_close();

    echo '<p class="abm-hint">El certificado de factura electrónica se carga en <a href="dashboardLitoral.php?menu=arca&amp;item=certificado">ARCA › Certificado y conexión</a>.</p>';

    echo '<div id="empErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_CATS = ' . json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';';
    echo 'window.LIT_EMP = ' . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ';</script>';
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
  function setVal(id, v) {
    var el = document.getElementById(id);
    if (el) el.value = v == null ? '' : String(v);
  }
  function val(id) {
    var el = document.getElementById(id);
    return el ? String(el.value || '').trim() : '';
  }
  function digitsOnly(el) {
    if (!el) return;
    function clean() {
      var v = (el.value || '').replace(/\D+/g, '');
      if (el.maxLength > 0) v = v.slice(0, el.maxLength);
      if (el.value !== v) el.value = v;
    }
    el.addEventListener('keydown', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
      var allow = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'Home', 'End'];
      if (allow.indexOf(ev.key) !== -1) return;
      if (!/^\d$/.test(ev.key)) ev.preventDefault();
    });
    el.addEventListener('input', clean);
  }
  function fillLocs(prv, selected) {
    var sel = document.getElementById('eLoc');
    if (!sel) return;
    var list = (window.LIT_CATS && LIT_CATS.localidades) ? LIT_CATS.localidades : [];
    if (prv) list = list.filter(function (x) { return String(x.prv) === String(prv); });
    else list = [];
    var html = prv ? '<option value="">Elegí…</option>' : '<option value="">Elegí la localidad primero</option>';
    list.forEach(function (x) {
      html += '<option value="' + esc(x.id) + '" data-cp="' + esc(x.cp || '') + '">'
        + esc((x.id ? (x.id + ' · ') : '') + (x.nom || '')) + '</option>';
    });
    sel.innerHTML = html;
    if (selected) {
      sel.value = String(selected);
      if (sel.value !== String(selected)) sel.selectedIndex = 0;
    }
  }
  function clearErr() {
    var box = document.getElementById('empErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaEmp .is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
  }
  var msgs = [];
  var bad = [];
  function fail(id, msg) {
    var el = document.getElementById(id);
    if (el) el.classList.add('is-bad');
    msgs.push(msg);
    if (el) bad.push(el);
  }
  function syncIibb() {
    var iva = val('eIva');
    var sib = document.getElementById('eSib');
    var nro = document.getElementById('eNroIb');
    var wrap = document.querySelector('.cli-abm');
    if (iva === '3' && sib) sib.value = '6';
    var aplica = sib && (sib.value === '1' || sib.value === '2');
    if (wrap) wrap.classList.toggle('ib-off', !aplica);
    if (nro && !aplica) nro.value = '';
    if (sib) sib.disabled = (iva === '3') || sib.disabled;
  }
  function validar() {
    msgs = [];
    bad = [];
    clearErr();
    if (!val('eCod')) fail('eCod', 'El código es obligatorio.');
    if (!val('eRazon')) fail('eRazon', 'La razón social es obligatoria.');
    var cuit = val('eCuit');
    if (!cuit) fail('eCuit', 'El CUIT es obligatorio.');
    else if (!/^\d{11}$/.test(cuit)) fail('eCuit', 'El CUIT debe tener 11 dígitos.');
    if (!val('ePrv')) fail('ePrv', 'La provincia es obligatoria.');
    if (!val('eLoc')) fail('eLoc', 'La localidad es obligatoria.');
    var cp = val('eCp');
    if (cp && !/^\d{4}$/.test(cp)) fail('eCp', 'El C.P., si se carga, debe tener 4 dígitos.');
    var tel = val('eTel');
    if (tel && !/^\d{6,20}$/.test(tel)) fail('eTel', 'El teléfono, si se carga, debe tener al menos 6 dígitos.');
    var fax = val('eFax');
    if (fax && !/^\d{6,20}$/.test(fax)) fail('eFax', 'El fax, si se carga, debe tener al menos 6 dígitos.');
    var mail = val('eMail');
    if (mail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) fail('eMail', 'El e-mail, si se carga, tiene que estar completo.');
    var sib = val('eSib');
    var nroib = val('eNroIb');
    if ((sib === '1' || sib === '2') && nroib && !/^\d{5,15}$/.test(nroib)) fail('eNroIb', 'El nro. de IIBB, si se carga, debe tener entre 5 y 15 dígitos.');
    var box = document.getElementById('empErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      if (bad[0]) {
        var fs = bad[0].closest('fieldset');
        if (fs && fs.scrollIntoView) fs.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        bad[0].focus();
      }
      say('Hay campos incompletos o mal cargados.');
      return false;
    }
    return true;
  }
  function fill(d) {
    if (!d) return;
    clearErr();
    setVal('eCod', d.codigo);
    setVal('eRazon', d.razon);
    setVal('eFant', d.fantasia);
    setVal('eCuit', d.cuit);
    setVal('eIva', d.iva);
    setVal('eSib', d.sib);
    setVal('eNroIb', d.nroib);
    setVal('eMun', d.munic);
    setVal('ePrv', d.provincia);
    fillLocs(d.provincia, d.localidad);
    setVal('eCp', d.cp);
    setVal('eCalle', d.calle);
    setVal('eNro', d.numero);
    setVal('ePiso', d.piso);
    setVal('eDepto', d.depto);
    setVal('eTel', d.tel);
    setVal('eFax', d.fax);
    setVal('eMail', d.email);
    setVal('eCargo', d.cargo);
    aplicarForma(d.logoForma);
    syncIibb();
  }
  function limpiar() {
    clearErr();
    document.querySelectorAll('#fichaEmp input[type="text"]').forEach(function (el) { el.value = ''; });
    document.querySelectorAll('#fichaEmp select').forEach(function (el) { el.selectedIndex = 0; });
    fillLocs('', '');
    aplicarForma('C');
    syncIibb();
  }
  function setFichaEdit(on, lockCod) {
    document.querySelectorAll('#fichaEmp input, #fichaEmp select').forEach(function (el) {
      el.disabled = !on;
    });
    var cod = document.getElementById('eCod');
    if (cod && lockCod) cod.disabled = true;
    if (on) syncIibb();
  }
  var orig = window.LIT_EMP;
  var FALLBACK_LOGO = 'litoral-logo.png?v=7';
  var logo = { accion: 'keep', data: '' };
  var editando = false;
  function logoPropio() { return !!(orig && orig.logoPropio); }
  function formaCodigo(v) {
    v = String(v || 'C').toUpperCase();
    return v === 'Q' || v === 'H' ? v : 'C';
  }
  function aplicarForma(v) {
    var f = formaCodigo(v);
    var box = document.getElementById('eLogoBox');
    if (box) {
      box.classList.remove('forma-c', 'forma-q', 'forma-h');
      box.classList.add(f === 'Q' ? 'forma-q' : (f === 'H' ? 'forma-h' : 'forma-c'));
    }
    var hid = document.getElementById('eLogoForma');
    if (hid) hid.value = f;
    document.querySelectorAll('#eLogoFormas input').forEach(function (r) { r.checked = r.value === f; });
  }
  function pintarLogo() {
    var img = document.getElementById('eLogoImg');
    var est = document.getElementById('eLogoEstado');
    if (logo.accion === 'set') {
      img.src = logo.data;
      est.textContent = 'Logo nuevo: se guarda al tocar Grabar.';
    } else if (logo.accion === 'quitar') {
      img.src = FALLBACK_LOGO;
      est.textContent = 'Se quita al tocar Grabar. Sin logo propio, los informes usan el de Litoral.';
    } else {
      img.src = (orig && orig.logoUrl) || FALLBACK_LOGO;
      est.textContent = logoPropio() ? 'Logo cargado. Es el que sale en los informes.' : 'Sin logo propio: los informes usan el de Litoral.';
    }
    document.getElementById('btnLogoElegir').disabled = !editando;
    document.getElementById('btnLogoQuitar').disabled = !editando || (logo.accion === 'quitar') || (logo.accion === 'keep' && !logoPropio());
    document.querySelectorAll('#eLogoFormas input').forEach(function (r) { r.disabled = !editando; });
  }
  function resetLogo() { logo = { accion: 'keep', data: '' }; pintarLogo(); }
  function cargarLogo(file) {
    if (!file) return;
    if (!/^image\/(png|jpeg)$/.test(file.type)) { say('El logo tiene que ser PNG o JPG.'); return; }
    var rd = new FileReader();
    rd.onload = function () {
      var im = new Image();
      im.onload = function () {
        var max = 600, w = im.naturalWidth, h = im.naturalHeight;
        var k = Math.min(1, max / Math.max(w, h));
        var cv = document.createElement('canvas');
        cv.width = Math.max(1, Math.round(w * k));
        cv.height = Math.max(1, Math.round(h * k));
        cv.getContext('2d').drawImage(im, 0, 0, cv.width, cv.height);
        var data = cv.toDataURL('image/png');
        if (data.length > 1900000) data = cv.toDataURL('image/jpeg', 0.9);
        logo = { accion: 'set', data: data };
        pintarLogo();
      };
      im.onerror = function () { say('No se pudo leer la imagen.'); };
      im.src = rd.result;
    };
    rd.readAsDataURL(file);
  }
  document.getElementById('btnLogoElegir').addEventListener('click', function () {
    if (this.disabled) return;
    document.getElementById('eLogoFile').click();
  });
  document.getElementById('eLogoFile').addEventListener('change', function () {
    cargarLogo(this.files && this.files[0]);
    this.value = '';
  });
  document.getElementById('eLogoFormas').addEventListener('change', function (ev) {
    var el = ev.target;
    if (!el || el.name !== 'logoForma' || el.disabled) return;
    aplicarForma(el.value);
  });
  document.getElementById('btnLogoQuitar').addEventListener('click', function () {
    if (this.disabled) return;
    logo = logo.accion === 'set' && !logoPropio() ? { accion: 'keep', data: '' } : { accion: 'quitar', data: '' };
    pintarLogo();
  });
  function setModo(m) {
    var has = !!(orig && orig.codigo);
    var on = {
      idle:     { g: false, a: !has, mo: has,  c: false, edit: false, lock: has, lbl: 'Modo: Solo lectura' },
      alta:     { g: true,  a: false, mo: false, c: true,  edit: true,  lock: false, lbl: 'Modo: Alta' },
      consulta: { g: false, a: false, mo: true,  c: true,  edit: false, lock: true, lbl: 'Modo: Consulta' },
      edicion:  { g: true,  a: false, mo: false, c: true,  edit: true,  lock: true, lbl: 'Modo: Edición' }
    }[m] || { g: false, a: !has, mo: has, c: false, edit: false, lock: has, lbl: 'Modo: Solo lectura' };
    document.getElementById('btnGrabar').disabled = !on.g;
    document.getElementById('btnAgregar').disabled = !on.a;
    document.getElementById('btnModificar').disabled = !on.mo;
    document.getElementById('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit, on.lock);
    editando = on.edit;
    pintarLogo();
    var extra = val('eCod');
    document.getElementById('lblModoEmp').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  function jumpables() {
    return Array.prototype.filter.call(document.querySelectorAll('#fichaEmp input, #fichaEmp select'), function (el) {
      if (el.disabled || el.type === 'hidden') return false;
      if (el.closest('[hidden]')) return false;
      var st = window.getComputedStyle(el);
      return st.display !== 'none' && st.visibility !== 'hidden';
    });
  }
  function nextField(el) {
    var list = jumpables();
    var i = list.indexOf(el);
    if (i < 0) return;
    if (i < list.length - 1) {
      list[i + 1].focus();
      if (list[i + 1].select) try { list[i + 1].select(); } catch (e) {}
      return;
    }
    var g = document.getElementById('btnGrabar');
    if (g && !g.disabled) g.focus();
  }
  function collectFicha() {
    var values = {};
    document.querySelectorAll('#fichaEmp input, #fichaEmp select, #fichaEmp textarea').forEach(function (n) {
      if (!n.id) return;
      if (n.type === 'checkbox') values[n.id] = !!n.checked;
      else values[n.id] = n.value;
    });
    return values;
  }
  document.getElementById('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    var btn = this;
    btn.disabled = true;
    fetch('dashboardLitoral.php?item=empresa&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ values: Object.assign(collectFicha(), { eLogoAccion: logo.accion, eLogoData: logo.data }) })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('empErr', d.error || 'No se pudo grabar.'); btn.disabled = false; return; }
      orig = {
        logoUrl: d.logoUrl, logoPropio: !!d.logoPropio,
        codigo: val('eCod'), razon: val('eRazon'), fantasia: val('eFant'), cuit: val('eCuit'),
        iva: val('eIva'), sib: val('eSib'), nroib: val('eNroIb'), munic: val('eMun'),
        provincia: val('ePrv'), localidad: val('eLoc'), cp: val('eCp'), calle: val('eCalle'),
        numero: val('eNro'), piso: val('ePiso'), depto: val('eDepto'), tel: val('eTel'),
        fax: val('eFax'), email: val('eMail'), cargo: val('eCargo'),
        logoForma: formaCodigo(d.logoForma || val('eLogoForma'))
      };
      say(d.msg || 'Grabado en la base.');
      logo = { accion: 'keep', data: '' };
      setModo('consulta');
    }).catch(function () { say('No se pudo grabar.'); btn.disabled = false; });
  });
  document.getElementById('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    var n = document.getElementById('eRazon');
    if (n) n.focus();
  });
  document.getElementById('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    setModo('alta');
    var c = document.getElementById('eCod');
    if (c) c.focus();
  });
  document.getElementById('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    logo = { accion: 'keep', data: '' };
    if (orig && orig.codigo) { fill(orig); setModo('consulta'); }
    else { limpiar(); setModo('idle'); }
  });
  digitsOnly(document.getElementById('eCuit'));
  digitsOnly(document.getElementById('eCp'));
  digitsOnly(document.getElementById('eTel'));
  digitsOnly(document.getElementById('eFax'));
  digitsOnly(document.getElementById('eNroIb'));
  document.getElementById('eIva').addEventListener('change', syncIibb);
  document.getElementById('eSib').addEventListener('change', syncIibb);
  document.getElementById('ePrv').addEventListener('change', function () {
    fillLocs(this.value, '');
    setVal('eCp', '');
  });
  document.getElementById('eLoc').addEventListener('change', function () {
    var opt = this.options[this.selectedIndex];
    var cp = opt ? (opt.getAttribute('data-cp') || '') : '';
    if (cp) setVal('eCp', String(cp).replace(/\D+/g, ''));
  });
  document.getElementById('fichaEmp').addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    var el = ev.target;
    if (!el || el.tagName === 'BUTTON') return;
    ev.preventDefault();
    nextField(el);
  });
  document.getElementById('fichaEmp').addEventListener('change', function (ev) {
    var el = ev.target;
    if (el && el.tagName === 'SELECT' && el.value) nextField(el);
  });
  fillLocs('', '');
  if (orig && orig.codigo) { fill(orig); setModo('consulta'); }
  else setModo('idle');
})();
</script>
JS;
}
