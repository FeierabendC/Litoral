<?php

const LITORAL_LISTAS_MAX = 6;

function litoral_listas_opts()
{
    return [
        'calc' => ['Precio Costo' => 'Precio de costo', 'Precio Venta' => 'Precio de la lista 1'],
        'tipo' => ['Precio Final' => 'Precio final (con IVA)', 'Precio Neto Gravado' => 'Neto gravado (sin IVA)'],
        'mon' => ['PES' => 'Pesos', 'DOL' => 'Dólares'],
        'red' => ['NO' => 'Sin redondeo', 'UNI' => 'Unidades', 'DEC' => 'Decenas', 'CEN' => 'Centenas', 'MIL' => 'Miles'],
    ];
}

function litoral_listas_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'listas')) {
        $pdo->exec("CREATE TABLE listas (
            lista bigint NOT NULL PRIMARY KEY,
            nombre varchar(20) NULL,
            porc float NULL,
            signo varchar(1) NULL,
            fec_mod datetime NULL,
            habilitado bit NOT NULL CONSTRAINT DF_listas_hab DEFAULT 1,
            fec_alta datetime NULL
        )");
    }
    foreach (['fec_mod' => 'datetime NULL', 'habilitado' => 'bit NOT NULL CONSTRAINT DF_listas_hab DEFAULT 1', 'fec_alta' => 'datetime NULL'] as $col => $def) {
        $st = $pdo->query("SELECT COL_LENGTH('listas', '" . $col . "')");
        if ($st->fetchColumn() === null) {
            $pdo->exec('ALTER TABLE listas ADD ' . $col . ' ' . $def);
        }
    }
    if (!litoral_tab_exists($pdo, 'paramListas')) {
        $pdo->exec("CREATE TABLE paramListas (
            lista_nro bigint NOT NULL PRIMARY KEY,
            lista_mon varchar(5) NULL,
            lista_tipoCal varchar(20) NULL,
            lista_dec int NULL,
            lista_redondeo varchar(5) NULL,
            lista_tipo varchar(25) NULL
        )");
    }
    $ok = true;
}

function litoral_listas_rows(PDO $pdo)
{
    litoral_listas_ensure($pdo);
    $st = $pdo->query('SELECT l.lista, l.nombre, l.porc, l.signo, l.habilitado, l.fec_alta, l.fec_mod,
            p.lista_mon, p.lista_tipoCal, p.lista_dec, p.lista_redondeo, p.lista_tipo
        FROM listas l LEFT JOIN paramListas p ON p.lista_nro = l.lista
        ORDER BY l.lista');
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $porc = (float)($r['porc'] ?? 0);
        if (trim((string)($r['signo'] ?? '')) === '-' && $porc > 0) {
            $porc = -$porc;
        }
        $fmt = static function ($d) {
            return $d ? date('d/m/Y', strtotime((string)$d)) : '';
        };
        $out[] = [
            'lCod' => (string)(int)$r['lista'],
            'lNom' => litoral_tab_str($r['nombre'] ?? ''),
            'lVar' => litoral_num_corto($porc),
            'lHab' => (bool)(int)($r['habilitado'] ?? 1),
            'lAlta' => $fmt($r['fec_alta'] ?? null),
            'lMod' => $fmt($r['fec_mod'] ?? null),
            'lMon' => litoral_tab_str($r['lista_mon'] ?? '') ?: 'PES',
            'lCalc' => litoral_tab_str($r['lista_tipoCal'] ?? '') ?: 'Precio Costo',
            'lDec' => (string)(int)($r['lista_dec'] ?? 2),
            'lRed' => litoral_tab_str($r['lista_redondeo'] ?? '') ?: 'NO',
            'lTipo' => litoral_tab_str($r['lista_tipo'] ?? '') ?: 'Precio Final',
        ];
    }
    return $out;
}

function litoral_listas_grabar(PDO $pdo, array $v, $alta, $borrar)
{
    $opts = litoral_listas_opts();
    $cod = trim((string)($v['lCod'] ?? ''));
    if (!ctype_digit($cod) || (int)$cod < 1 || (int)$cod > LITORAL_LISTAS_MAX) {
        litoral_grabar_fail('El número de lista va de 1 a ' . LITORAL_LISTAS_MAX . ' (cada artículo tiene lugar para ' . LITORAL_LISTAS_MAX . ' precios).');
    }
    $cod = (int)$cod;
    litoral_listas_ensure($pdo);
    $existe = litoral_sql_exists($pdo, 'listas', ['lista' => $cod]);
    if ($borrar) {
        if ($cod === 1) {
            litoral_grabar_fail('La lista 1 es la base de las demás: no se puede eliminar.');
        }
        if (!$existe) {
            litoral_grabar_fail('Esa lista no existe.');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM paramListas WHERE lista_nro = ?')->execute([$cod]);
            $pdo->prepare('DELETE FROM listas WHERE lista = ?')->execute([$cod]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        litoral_grabar_ok('Lista ' . $cod . ' eliminada en la base.');
    }
    if ($alta && $existe) {
        litoral_grabar_fail('La lista ' . $cod . ' ya existe. Elegila en la grilla y usá Modificar.');
    }
    $nom = trim((string)($v['lNom'] ?? ''));
    if ($nom === '') {
        litoral_grabar_fail('La descripción es obligatoria.');
    }
    $var = str_replace(',', '.', trim((string)($v['lVar'] ?? '')));
    if ($var === '' || !is_numeric($var)) {
        litoral_grabar_fail('La variación tiene que ser un número (negativo para descuento).');
    }
    $var = (float)$var;
    if ($var <= -100) {
        litoral_grabar_fail('La variación no puede ser -100% o menos.');
    }
    $dec = trim((string)($v['lDec'] ?? ''));
    if (!ctype_digit($dec) || (int)$dec > 4) {
        litoral_grabar_fail('Los decimales van de 0 a 4.');
    }
    $calc = (string)($v['lCalc'] ?? '');
    $tipo = (string)($v['lTipo'] ?? '');
    $mon = (string)($v['lMon'] ?? '');
    $red = (string)($v['lRed'] ?? '');
    if (!isset($opts['calc'][$calc]) || !isset($opts['tipo'][$tipo]) || !isset($opts['mon'][$mon]) || !isset($opts['red'][$red])) {
        litoral_grabar_fail('Completá cálculo, tipo de lista, moneda y redondeo.');
    }
    if ((int)$dec > 0) {
        $red = 'NO';
    }
    if ($cod === 1 && $calc === 'Precio Venta') {
        litoral_grabar_fail('La lista 1 no puede calcularse sobre sí misma: usá Precio de costo.');
    }
    $hab = !empty($v['lHab']) || $cod === 1;
    $pdo->beginTransaction();
    try {
        $lista = [
            'lista' => $cod,
            'nombre' => mb_substr($nom, 0, 20),
            'porc' => abs($var),
            'signo' => $var < 0 ? '-' : '+',
            'habilitado' => $hab ? 1 : 0,
        ];
        if ($existe) {
            $pdo->prepare('UPDATE listas SET nombre = ?, porc = ?, signo = ?, habilitado = ?, fec_mod = GETDATE() WHERE lista = ?')
                ->execute([$lista['nombre'], $lista['porc'], $lista['signo'], $lista['habilitado'], $cod]);
        } else {
            $pdo->prepare('INSERT INTO listas (lista, nombre, porc, signo, habilitado, fec_alta, fec_mod) VALUES (?, ?, ?, ?, ?, GETDATE(), GETDATE())')
                ->execute([$cod, $lista['nombre'], $lista['porc'], $lista['signo'], $lista['habilitado']]);
        }
        litoral_sql_upsert($pdo, 'paramListas', ['lista_nro' => $cod], [
            'lista_nro' => $cod,
            'lista_mon' => $mon,
            'lista_tipoCal' => $calc,
            'lista_dec' => (int)$dec,
            'lista_redondeo' => $red,
            'lista_tipo' => $tipo,
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    litoral_grabar_ok($existe ? 'Lista ' . $cod . ' actualizada en la base.' : 'Lista ' . $cod . ' dada de alta en la base.');
}

function litoral_listas_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'lista') {
        litoral_json(['ok' => true, 'items' => litoral_listas_rows($pdo)]);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_listas_grabar($pdo, $body['values'] ?? [], !empty($body['alta']), !empty($body['borrar']));
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_listas_select($id, $label, $w, array $opts, $req = true)
{
    echo '<div class="' . $w . '">';
    litoral_cli_lbl($id, $label, $req);
    echo '<select id="' . $id . '">';
    foreach ($opts as $k => $t) {
        echo '<option value="' . coscal_h($k) . '">' . coscal_h($t) . '</option>';
    }
    echo '</select></div>';
}

function litoral_sim_listas()
{
    $pdo = litoral_db();
    $rows = $pdo ? litoral_listas_rows($pdo) : [];
    $opts = litoral_listas_opts();
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Hasta ' . LITORAL_LISTAS_MAX
        . ' listas: cada una es una columna de precio del artículo. La lista 1 es la base.</p>';

    echo '<div class="panel search-panel">';
    echo '<div class="cat-scroll"><table class="cat-det" id="tblListas"><thead><tr>';
    echo '<th>Nro</th><th>Descripción</th><th>Variación</th><th>Calcula sobre</th><th>Tipo</th><th>Habilitada</th><th>Última mod.</th>';
    echo '</tr></thead><tbody></tbody></table></div>';
    echo '</div>';

    echo '<section class="abm-ficha" id="fichaLis">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';

    litoral_cli_sec_open('Lista');
    echo '<div class="w2">';
    litoral_cli_lbl('lCod', 'Nro lista', true);
    echo '<input id="lCod" type="text" inputmode="numeric" maxlength="1" autocomplete="off"></div>';
    echo '<div class="w6">';
    litoral_cli_lbl('lNom', 'Descripción', true);
    echo '<input id="lNom" type="text" maxlength="20" autocomplete="off"></div>';
    echo '<div class="w2 chk-end"><label class="check"><input type="checkbox" id="lHab"> Habilitada</label></div>';
    echo '<div class="w2"><label for="lAlta">Fecha alta</label><input id="lAlta" type="text" readonly></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Cálculo');
    litoral_listas_select('lCalc', 'Calcula sobre', 'w3', $opts['calc']);
    litoral_listas_select('lTipo', 'Tipo de lista', 'w3', $opts['tipo']);
    echo '<div class="w2">';
    litoral_cli_lbl('lVar', 'Variación %', true);
    echo '<input id="lVar" type="text" inputmode="decimal" autocomplete="off" placeholder="Ej. -10"></div>';
    echo '<div class="w4"></div>';
    litoral_listas_select('lMon', 'Moneda', 'w3', $opts['mon']);
    echo '<div class="w2">';
    litoral_cli_lbl('lDec', 'Decimales', true);
    echo '<input id="lDec" type="text" inputmode="numeric" maxlength="1" autocomplete="off"></div>';
    litoral_listas_select('lRed', 'Redondeo', 'w3', $opts['red']);
    echo '<p class="abm-hint w12">Sobre costo: costo + margen del artículo, más la variación. Sobre lista 1: precio de la lista 1 más la variación '
        . '(negativa = descuento, ej. -10 para mayoristas). El redondeo se usa solo con 0 decimales.</p>';
    litoral_cli_sec_close();

    echo '<div id="lisErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled>Eliminar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div>';
    echo '<div class="lis-ej" id="lisEj" hidden></div>';
    echo '</section></div>';

    echo '<script>window.LIT_LISTAS = ' . json_encode(['rows' => $rows, 'max' => LITORAL_LISTAS_MAX, 'opts' => $opts], JSON_UNESCAPED_UNICODE) . ';</script>';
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2600);
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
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
  var cfg = window.LIT_LISTAS || { rows: [], max: 6, opts: {} };
  var rows = cfg.rows || [];
  var modo = 'idle';
  var sel = '';
  var FIELDS = ['lCod', 'lNom', 'lHab', 'lCalc', 'lTipo', 'lVar', 'lMon', 'lDec', 'lRed'];

  function pintar() {
    var tb = document.querySelector('#tblListas tbody');
    tb.innerHTML = rows.map(function (r) {
      var v = Number(r.lVar) > 0 ? '+' + r.lVar + ' %' : r.lVar + ' %';
      return '<tr data-cod="' + esc(r.lCod) + '"' + (r.lCod === sel ? ' class="is-sel"' : '') + '><td>' + esc(r.lCod) + '</td><td>'
        + esc(r.lNom) + '</td><td>' + esc(v) + '</td><td>' + esc((cfg.opts.calc || {})[r.lCalc] || r.lCalc) + '</td><td>'
        + esc((cfg.opts.tipo || {})[r.lTipo] || r.lTipo) + '</td><td>' + (r.lHab ? 'Sí' : 'No') + '</td><td>' + esc(r.lMod) + '</td></tr>';
    }).join('') || '<tr><td colspan="7">No hay listas.</td></tr>';
  }
  function recargar(done) {
    fetch('dashboardLitoral.php?item=listas&ajax=lista', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok) { rows = d.items || []; pintar(); } if (done) done(); })
      .catch(function () { if (done) done(); });
  }
  function aplicarRedondeo() {
    var red = el('lRed');
    var conDec = Number(val('lDec') || 0) > 0;
    if (conDec) red.value = 'NO';
    red.disabled = red.disabled || conDec;
  }
  function limpiar() {
    clearErr();
    setVal('lCod', '');
    setVal('lNom', '');
    setVal('lHab', true);
    setVal('lAlta', '');
    setVal('lCalc', 'Precio Costo');
    setVal('lTipo', 'Precio Final');
    setVal('lVar', '0');
    setVal('lMon', 'PES');
    setVal('lDec', '2');
    setVal('lRed', 'NO');
  }
  function fill(r) {
    clearErr();
    FIELDS.forEach(function (id) { setVal(id, r[id]); });
    setVal('lAlta', r.lAlta);
  }
  function setFichaEdit(on) {
    FIELDS.forEach(function (id) {
      var n = el(id);
      if (!n) return;
      if (id === 'lCod') n.disabled = !(on && modo === 'alta');
      else if (id === 'lHab') n.disabled = !on || val('lCod') === '1';
      else n.disabled = !on;
    });
    el('lAlta').disabled = true;
    if (on) aplicarRedondeo();
  }
  function setModo(m) {
    modo = m;
    var on = {
      idle:     { g: false, a: true,  mo: false, b: false, c: false, edit: false },
      alta:     { g: true,  a: false, mo: false, b: false, c: true,  edit: true },
      consulta: { g: false, a: true,  mo: true,  b: true,  c: true,  edit: false },
      edicion:  { g: true,  a: false, mo: false, b: false, c: true,  edit: true }
    }[m];
    if (on.b && val('lCod') === '1') on.b = false;
    el('btnGrabar').disabled = !on.g;
    el('btnAgregar').disabled = !on.a;
    el('btnModificar').disabled = !on.mo;
    el('btnBorrar').disabled = !on.b;
    el('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    pintarEj();
  }
  var EJ = { costo: 10000, margen: 40, iva: 21 };
  function plata(n) {
    var p = Math.round(Number(n) * 100) / 100;
    var neg = p < 0;
    var parts = Math.abs(p).toFixed(2).split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return (neg ? '-' : '') + '$ ' + parts[0] + ',' + parts[1];
  }
  function numVar(s) {
    var n = Number(String(s == null ? '' : s).replace(',', '.'));
    return isNaN(n) ? 0 : n;
  }
  function redondear(n, dec, red) {
    var p = Math.round(Number(n) * 100) / 100;
    var paso = { UNI: 1, DEC: 10, CEN: 100, MIL: 1000 }[String(red || 'NO').toUpperCase()] || 0;
    if (paso > 0) return Math.round(p / paso) * paso;
    var d = Math.max(0, Math.min(4, parseInt(dec, 10) || 0));
    var f = Math.pow(10, d);
    return Math.round(p * f) / f;
  }
  function textoRedondeo(red, dec) {
    var nom = { UNI: 'unidades', DEC: 'decenas', CEN: 'centenas', MIL: 'miles' }[String(red || 'NO').toUpperCase()];
    if (nom) return 'Redondeo a ' + nom;
    var d = parseInt(dec, 10) || 0;
    return d === 0 ? 'Sin decimales' : 'Con ' + d + ' decimales';
  }
  function listaGuardada(cod) {
    if (String(val('lCod')) === String(cod)) {
      return { lNom: val('lNom'), lCalc: val('lCalc'), lVar: val('lVar'), lDec: val('lDec'), lRed: val('lRed') };
    }
    return rows.filter(function (x) { return x.lCod === String(cod); })[0] || null;
  }
  function pintarEj() {
    var box = el('lisEj');
    if (!box) return;
    if (!val('lCod') || modo === 'idle') { box.hidden = true; box.innerHTML = ''; return; }
    var vari = numVar(val('lVar'));
    var signo = (vari > 0 ? '+' : '') + String(vari).replace('.', ',') + ' %';
    var html = '<p class="lis-ej-kicker">Ejemplo con esta lista</p>';
    html += '<p>Artículo de ejemplo: costo ' + plata(EJ.costo) + ', margen ' + EJ.margen + ' % e IVA ' + EJ.iva + ' %.</p>';
    if (val('lCalc') === 'Precio Venta') {
      if (val('lCod') === '1') {
        html += '<p>La lista 1 no se calcula sobre sí misma. Tiene que usar precio de costo.</p>';
      } else {
        var l1 = listaGuardada('1');
        if (!l1 || l1.lCalc === 'Precio Venta') {
          html += '<p>Para armar el ejemplo hace falta la lista 1 calculada sobre el costo.</p>';
        } else {
          var base = EJ.costo * (1 + EJ.margen / 100) * (1 + numVar(l1.lVar) / 100);
          var venta1 = redondear(base * (1 + EJ.iva / 100), l1.lDec, l1.lRed);
          var crudo = venta1 * (1 + vari / 100);
          var venta = redondear(crudo, val('lDec'), val('lRed'));
          html += '<ol><li>En la lista 1' + (l1.lNom ? ' (' + esc(l1.lNom) + ')' : '') + ' ese artículo sale <b>' + plata(venta1) + '</b>.</li>';
          html += '<li>Esta lista aplica ' + signo + ' sobre ese precio: <b>' + plata(crudo) + '</b>.</li>';
          if (Math.abs(venta - crudo) >= 0.005) html += '<li>' + textoRedondeo(val('lRed'), val('lDec')) + '.</li>';
          html += '</ol>';
          html += '<p class="lis-ej-venta">Precio de venta: <b>' + plata(venta) + '</b></p>';
        }
      }
    } else {
      var sinIva = EJ.costo * (1 + EJ.margen / 100);
      var conVar = sinIva * (1 + vari / 100);
      var crudo = conVar * (1 + EJ.iva / 100);
      var venta = redondear(crudo, val('lDec'), val('lRed'));
      html += '<ol><li>Costo ' + plata(EJ.costo) + '.</li>';
      html += '<li>Más el margen del artículo (' + EJ.margen + ' %): <b>' + plata(sinIva) + '</b> sin IVA.</li>';
      html += '<li>Más la variación de esta lista (' + signo + '): <b>' + plata(conVar) + '</b> sin IVA.</li>';
      html += '<li>Más el IVA (' + EJ.iva + ' %): <b>' + plata(crudo) + '</b>.</li>';
      if (Math.abs(venta - crudo) >= 0.005) html += '<li>' + textoRedondeo(val('lRed'), val('lDec')) + '.</li>';
      html += '</ol>';
      html += '<p class="lis-ej-venta">Precio de venta: <b>' + plata(venta) + '</b></p>';
    }
    box.innerHTML = html;
    box.hidden = false;
  }
  var msgs = [];
  var bad = [];
  function clearErr() {
    var box = el('lisErr');
    box.hidden = true;
    box.innerHTML = '';
    document.querySelectorAll('#fichaLis .is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
  }
  function fail(id, msg) {
    var n = el(id);
    if (n) { n.classList.add('is-bad'); bad.push(n); }
    msgs.push(msg);
  }
  function validar() {
    msgs = []; bad = []; clearErr();
    var cod = val('lCod');
    if (!/^[0-9]+$/.test(cod) || Number(cod) < 1 || Number(cod) > cfg.max) fail('lCod', 'El número de lista va de 1 a ' + cfg.max + '.');
    else if (modo === 'alta' && rows.some(function (r) { return r.lCod === cod; })) fail('lCod', 'La lista ' + cod + ' ya existe.');
    if (!val('lNom')) fail('lNom', 'La descripción es obligatoria.');
    var v = val('lVar').replace(',', '.');
    if (v === '' || isNaN(Number(v))) fail('lVar', 'La variación tiene que ser un número (negativo para descuento).');
    else if (Number(v) <= -100) fail('lVar', 'La variación no puede ser -100% o menos.');
    if (!/^[0-4]$/.test(val('lDec'))) fail('lDec', 'Los decimales van de 0 a 4.');
    if (cod === '1' && val('lCalc') === 'Precio Venta') fail('lCalc', 'La lista 1 no puede calcularse sobre sí misma.');
    if (!msgs.length) return true;
    var box = el('lisErr');
    box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
    box.hidden = false;
    if (bad[0]) bad[0].focus();
    say('Hay campos incompletos o mal cargados.');
    return false;
  }
  function post(body, done) {
    el('btnGrabar').disabled = true;
    fetch('dashboardLitoral.php?item=listas&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('lisErr', d.error || 'No se pudo grabar.'); if (modo === 'alta' || modo === 'edicion') el('btnGrabar').disabled = false; return; }
      say(d.msg || 'Listo.');
      done();
    }).catch(function () { say('No se pudo grabar.'); el('btnGrabar').disabled = false; });
  }
  function valores() {
    var o = {};
    FIELDS.forEach(function (id) { o[id] = val(id); });
    return o;
  }
  function cerrar() {
    sel = '';
    limpiar();
    setModo('idle');
    recargar();
  }
  document.querySelector('#tblListas tbody').addEventListener('click', function (e) {
    if (modo === 'alta' || modo === 'edicion') return;
    var tr = e.target.closest('tr[data-cod]');
    if (!tr) return;
    var r = rows.filter(function (x) { return x.lCod === tr.getAttribute('data-cod'); })[0];
    if (!r) return;
    sel = r.lCod;
    fill(r);
    pintar();
    setModo('consulta');
  });
  el('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    sel = '';
    pintar();
    limpiar();
    var libre = '';
    for (var i = 1; i <= cfg.max; i++) {
      if (!rows.some(function (r) { return r.lCod === String(i); })) { libre = String(i); break; }
    }
    if (!libre) { say('Ya están las ' + cfg.max + ' listas. Modificá una existente.'); return; }
    setVal('lCod', libre);
    setModo('alta');
    el('lNom').focus();
  });
  el('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    el('lNom').focus();
  });
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled || !validar()) return;
    post({ values: valores(), alta: modo === 'alta' }, cerrar);
  });
  el('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!window.confirm('¿Eliminar la lista ' + val('lCod') + '? Los precios ya calculados de esa columna no se borran.')) return;
    post({ values: { lCod: val('lCod') }, borrar: true }, cerrar);
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    sel = '';
    pintar();
    limpiar();
    setModo('idle');
  });
  el('lDec').addEventListener('input', function () {
    var v = String(this.value || '').replace(/[^0-9]/g, '');
    if (this.value !== v) this.value = v;
    el('lRed').disabled = !(modo === 'alta' || modo === 'edicion');
    aplicarRedondeo();
    pintarEj();
  });
  el('lVar').addEventListener('input', function () {
    var v = String(this.value || '').replace(',', '.').replace(/[^0-9.\-]/g, '').replace(/(?!^)-/g, '');
    var p = v.split('.');
    if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
    if (this.value !== v) this.value = v;
    pintarEj();
  });
  ['lCalc', 'lRed'].forEach(function (id) {
    el(id).addEventListener('change', pintarEj);
  });
  el('lCod').addEventListener('input', function () {
    var v = String(this.value || '').replace(/[^0-9]/g, '');
    if (this.value !== v) this.value = v;
  });
  pintar();
  limpiar();
  setModo('idle');
})();
</script>
JS;
}
