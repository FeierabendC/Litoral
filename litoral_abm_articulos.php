<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_clasif.php';

function litoral_art_iva($v)
{
    $s = litoral_tab_int($v);
    if ($s === '') {
        return '';
    }
    return str_pad($s, 2, '0', STR_PAD_LEFT);
}

function litoral_art_sn($v)
{
    return strtoupper(litoral_tab_str($v)) === 'S';
}

/**
 * Conceptos no gravados (tabla NoGravado, misma estructura que el Visual) y el concepto del artículo (articulos.noGrav_Cod).
 * El artículo conserva sus tasas de IVA; el concepto solo hace que Compras pida el importe no gravado que trae la factura.
 */
function litoral_nograv_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    $ok = true;
    $pdo->exec("IF OBJECT_ID('NoGravado', 'U') IS NULL BEGIN
        CREATE TABLE NoGravado (cod int NOT NULL PRIMARY KEY, descripcion varchar(50) NULL, mod_calculo int NULL, tasa_neto float NULL, tasa_efect float NULL,
            monto float NULL, considera_costo bit NULL, fecha_mod datetime NULL, usuario varchar(30) NULL, habilitado bit NULL, aplica_Sobre int NULL);
        INSERT INTO NoGravado (cod, descripcion, mod_calculo, tasa_neto, tasa_efect, monto, considera_costo, fecha_mod, usuario, habilitado, aplica_Sobre)
            VALUES (1, 'NO GRAVADO', 3, 0, 0, 0, 0, GETDATE(), 'web', 1, 1);
    END");
    $pdo->exec("IF COL_LENGTH('articulos', 'noGrav_Cod') IS NULL ALTER TABLE articulos ADD noGrav_Cod int NULL");
    $pdo->exec("IF COL_LENGTH('articulos', 'lit_nograv') IS NOT NULL BEGIN
        IF OBJECT_ID('DF_articulos_lit_nograv', 'D') IS NOT NULL ALTER TABLE articulos DROP CONSTRAINT DF_articulos_lit_nograv;
        ALTER TABLE articulos DROP COLUMN lit_nograv;
    END");
}

/** Conceptos habilitados: cod => [cod, des, mod, monto, tasa, aplica, costo, interno]. */
function litoral_nograv_lista(PDO $pdo, $todos = false)
{
    litoral_nograv_ensure($pdo);
    $out = [];
    $sql = 'SELECT cod, RTRIM(ISNULL(descripcion, \'\')) AS des, ISNULL(mod_calculo, 3) AS m, ISNULL(monto, 0) AS monto, ISNULL(tasa_neto, 0) AS tasa,
        ISNULL(aplica_Sobre, 1) AS apl, ISNULL(considera_costo, 0) AS costo FROM NoGravado' . ($todos ? '' : ' WHERE ISNULL(habilitado, 1) = 1') . ' ORDER BY cod';
    foreach ($pdo->query($sql) as $r) {
        $out[(int)$r['cod']] = ['cod' => (int)$r['cod'], 'des' => $r['des'], 'mod' => (int)$r['m'], 'monto' => (float)$r['monto'], 'tasa' => (float)$r['tasa'],
            'aplica' => (int)$r['apl'], 'costo' => !empty($r['costo']), 'interno' => stripos($r['des'], 'INTERN') !== false];
    }
    return $out;
}

function litoral_unimed_ensure(PDO $pdo)
{
    try {
        $have = [];
        foreach ($pdo->query('SELECT RTRIM(ume_Cod) AS id FROM UniMed') as $r) {
            $have[litoral_tab_str($r['id'] ?? '')] = true;
        }
        if (empty($have['1'])) {
            $pdo->prepare('INSERT INTO UniMed (ume_Cod, ume_Desc, ep2g) VALUES (?,?,?)')->execute(['1', 'unidad', 0]);
        }
        if (empty($have['2'])) {
            $pdo->prepare('INSERT INTO UniMed (ume_Cod, ume_Desc, ep2g) VALUES (?,?,?)')->execute(['2', 'litros', 0]);
        }
    } catch (Throwable $e) {
        // catálogo de prueba: si no se puede insertar, se sigue con lo que haya
    }
}

function litoral_art_cats(PDO $pdo = null)
{
    $out = [
        'iva' => [],
        'proveedores' => [],
        'unidades' => [],
        'clasif' => litoral_clasif_tree(),
        'conf' => ['um2' => true, 'aut' => false, 'tipo' => 1, 'long' => 40],
    ];
    if (!$pdo) {
        return $out;
    }
    $par = litoral_par_get($pdo);
    $out['conf'] = ['um2' => $par['art_2_um'], 'aut' => $par['art_aut'], 'tipo' => $par['art_tipo'], 'long' => $par['art_long']];
    litoral_unimed_ensure($pdo);
    $out['iva'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('tiv_Cod') . ' AS id, RTRIM(ISNULL(CAST(tiv_Insc AS varchar(20)),\'\')) + \' %\' AS nom FROM TIva ORDER BY tiv_Cod');
    foreach ($out['iva'] as &$it) {
        $it['id'] = litoral_art_iva($it['id']);
    }
    unset($it);
    $out['proveedores'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('pro_Cod') . ' AS id, RTRIM(ISNULL(pro_RazSoc,\'\')) AS nom FROM proveedor ORDER BY pro_RazSoc');
    $out['unidades'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('ume_Cod') . ' AS id, RTRIM(ISNULL(ume_Desc,\'\')) AS nom FROM UniMed ORDER BY ume_Cod');
    $out['nograv'] = [];
    try {
        foreach (litoral_nograv_lista($pdo, true) as $n) {
            $out['nograv'][] = ['id' => (string)$n['cod'], 'nom' => $n['des']];
        }
    } catch (Throwable $e) {
        $out['nograv'] = [];
    }
    return $out;
}

function litoral_art_row(PDO $pdo, $cod)
{
    $cod = trim((string)$cod);
    if ($cod === '') {
        return null;
    }
    litoral_nograv_ensure($pdo);
    litoral_art_comodin_ensure($pdo);
    $st = $pdo->prepare('SELECT TOP 1 * FROM articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $st->execute([$cod]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $um = litoral_tab_str($r['UnidadMedida'] ?? '');
    $ums = [];
    try {
        foreach ($pdo->query('SELECT RTRIM(ume_Cod) AS id FROM UniMed') as $u) {
            $ums[litoral_tab_str($u['id'] ?? '')] = true;
        }
    } catch (Throwable $e) {
        $ums = ['1' => true];
    }
    $umOk = $um !== '' && isset($ums[$um]);
    $stock = ['controla' => strtoupper(litoral_tab_str($r['ContStock'] ?? 'S')) !== 'N', 'kit' => strtoupper(litoral_tab_str($r['Kit'] ?? '')) === 'S',
        'umed' => litoral_stm_umed($pdo, $cod), 'sucs' => []];
    try {
        $nomSuc = litoral_stm_sucursales($pdo);
        $st = $pdo->prepare('SELECT suc_cod, ISNULL(stock_actual, 0) AS act, ISNULL(stock_comp, 0) AS comp FROM stock_art WHERE art_cod = ? ORDER BY suc_cod');
        $st->execute([$cod]);
        foreach ($st->fetchAll() as $s) {
            $stock['sucs'][] = ['suc' => (int)$s['suc_cod'], 'nom' => $nomSuc[(int)$s['suc_cod']] ?? ('Sucursal ' . (int)$s['suc_cod']),
                'actual' => (float)$s['act'], 'comp' => (float)$s['comp']];
        }
    } catch (Throwable $e) {
        $stock['sucs'] = null;
    }
    $u2 = litoral_um2_art($pdo, $cod);
    $um2 = $u2 ? $u2['um2'] : '';
    $stock['um2'] = $u2 && litoral_par_get($pdo)['art_2_um'] ? ['umed' => litoral_um2_label($pdo, $u2['um2']), 'eq' => $u2['equiv']] : null;
    $coef = litoral_tab_dec($r['Coef'] ?? '', 2);
    return [
        'codigo' => litoral_tab_str($r['Codigo'] ?? ''),
        'barras' => litoral_tab_str($r['CodigoB'] ?? ''),
        'nombre' => litoral_tab_str($r['Descripcion'] ?? ''),
        'unidad' => $umOk ? $um : '1',
        'um_raw' => $um,
        'um_ok' => $umOk,
        'um2' => $um2,
        'stock' => $stock,
        'um2_on' => $u2 !== null,
        'eq' => $u2 ? rtrim(rtrim(number_format($u2['equiv'], 6, '.', ''), '0'), '.') : '',
        'uxb' => litoral_num_corto($r['UxB'] ?? 0),
        'coef' => (float)$coef != 0 ? $coef : '',
        'iva' => litoral_art_iva($r['TaIva'] ?? ''),
        'ivac' => litoral_art_iva($r['TaIva'] ?? ''),
        'proveedor' => litoral_tab_int($r['CodP'] ?? ''),
        'tipo' => 'Articulo',
        'clasif' => litoral_clasif_art_path(litoral_tab_str($r['Codigo'] ?? '')),
        'costo' => litoral_tab_dec($r['Costo'] ?? '', 2),
        'margen' => litoral_tab_dec($r['PLi1'] ?? '', 2),
        'smin' => litoral_num_corto($r['SMin'] ?? 0),
        'notas' => litoral_tab_str($r['nota'] ?? ''),
        'kit' => litoral_art_sn($r['Kit'] ?? ''),
        'dolar' => litoral_art_sn($r['PDolar'] ?? ''),
        'nostock' => !litoral_art_sn($r['ContStock'] ?? 'S'),
        'comodin' => litoral_art_sn($r['Comodin'] ?? ''),
        'nograv' => (int)($r['noGrav_Cod'] ?? 0) > 0 ? (string)(int)$r['noGrav_Cod'] : '',
        'baja' => !litoral_art_sn($r['Activo'] ?? 'S'),
        'serie' => function_exists('litoral_serie_usa') && litoral_serie_usa($pdo, litoral_tab_str($r['Codigo'] ?? '')),
    ];
}

function litoral_art_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'buscar') {
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = 'SELECT TOP 40 LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) AS codigo, RTRIM(ISNULL(Descripcion,\'\')) AS nombre, RTRIM(ISNULL(CodigoB,\'\')) AS extra
            FROM articulos';
        $args = [];
        if ($q !== '') {
            $sql .= ' WHERE Descripcion LIKE ? OR CAST(Codigo AS varchar(40)) LIKE ? OR CAST(CodigoB AS varchar(40)) LIKE ?';
            $like = '%' . $q . '%';
            $args = [$like, $like, $like];
        }
        $sql .= ' ORDER BY Codigo';
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [
                'codigo' => litoral_tab_str($r['codigo']),
                'nombre' => litoral_tab_str($r['nombre']),
                'extra' => litoral_tab_str($r['extra']),
            ];
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'ficha') {
        $row = litoral_art_row($pdo, (string)($_GET['id'] ?? ''));
        if (!$row) {
            litoral_json(['ok' => false, 'error' => 'No se encontró el artículo.']);
        }
        litoral_json(['ok' => true, 'row' => $row]);
    }
    if ($ajax === 'next-cod') {
        try {
            litoral_json(['ok' => true, 'cod' => litoral_par_next_art($pdo, (string)($_GET['grupo'] ?? ''))]);
        } catch (DomainException $e) {
            litoral_json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_art_grabar($pdo, $body['values'] ?? [], !empty($body['baja']), !empty($body['alta']));
        });
    }
    if ($ajax === 'serie-info') {
        $cod = litoral_tab_str($_GET['id'] ?? '');
        litoral_serie_ensure($pdo);
        $st = $pdo->prepare('SELECT desde, usuario FROM lit_art_serie WHERE art_cod = ?');
        $st->execute([$cod]);
        $r = $st->fetch();
        $st->closeCursor();
        $stock = [];
        foreach (litoral_serie_stock_sucs($pdo, $cod) as $suc => $q) {
            $stock[] = ['suc' => $suc, 'q' => $q];
        }
        litoral_json(['ok' => true, 'usa' => (bool)$r, 'desde' => $r ? date('d/m/Y', strtotime((string)$r['desde'])) : '',
            'usuario' => $r ? litoral_tab_str($r['usuario']) : '', 'stock' => $stock,
            'enStock' => $r ? count(litoral_serie_stock($pdo, $cod)) : 0, 'apto' => $r ? '' : litoral_serie_apto($pdo, $cod)]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_articulos()
{
    $pdo = litoral_db();
    $cats = litoral_art_cats($pdo);
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Enter en el buscador vacío lista; al escribir, filtra.</p>';
    echo '<div class="panel search-panel">';
    echo '<label for="qArt">Artículo</label>';
    echo '<div class="search-row">';
    echo '<div class="live-search">';
    echo '<input id="qArt" type="text" autocomplete="off" maxlength="80" placeholder="Código, descripción o barras… Enter lista todo">';
    echo '<div id="suggestArt" class="suggest" hidden></div>';
    echo '</div>';
    echo '<button type="button" class="btn secondary" id="btnAgregarTop">Agregar</button>';
    echo '<div class="art-stock" id="artStock" hidden title="Solo consulta: el stock se mueve con compras, ventas y movimientos de stock"></div>';
    echo '</div></div>';

    echo '<section class="abm-ficha" id="fichaArt">';
    echo '<p class="socio-modo" id="lblModoArt" hidden></p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el resto se puede dejar vacío, pero no a medias</p>';

    litoral_cli_sec_open('Identificación');
    echo '<div class="w2">';
    litoral_cli_lbl('aCod', 'Código', true);
    echo '<input id="aCod" type="text" maxlength="' . (int)$cats['conf']['long'] . '" autocomplete="off"' . ($cats['conf']['tipo'] === 0 ? ' inputmode="numeric"' : '')
        . ' placeholder="' . ($cats['conf']['tipo'] === 0 ? 'Numérico' : 'Alfanumérico') . ', hasta ' . (int)$cats['conf']['long'] . '"></div>';
    litoral_cli_inp('aNom', 'Descripción', 'w7', 'text', true);
    litoral_cli_inp('aBar', 'Código de barras', 'w3');
    echo '<div class="w3"><label for="aTipo">Tipo <span class="req">*</span></label>';
    echo '<select id="aTipo"><option value="Articulo" selected>Artículo</option><option value="Servicio">Servicio</option></select></div>';
    echo '<div class="w9 chk-end">';
    echo '<label class="check"><input type="checkbox" id="aKit"> KIT</label>';
    echo '<label class="check"><input type="checkbox" id="aDolar"> Precio dólar</label>';
    echo '<label class="check"><input type="checkbox" id="aNoStock"> No controla stock</label>';
    echo '<label class="check" title="En la venta se cambia la descripción y el precio. No mueve stock. Un comodín por tasa de IVA."><input type="checkbox" id="aComodin"> Comodín</label>';
    echo '<label class="check" title="Cada unidad lleva su número de serie: se pide al comprar, vender y mover stock"><input type="checkbox" id="aSerie"> Usa número de serie</label>';
    echo '<label class="check"><input type="checkbox" id="aBaja"> De baja</label>';
    echo '</div>';
    litoral_cli_sec_close();

    echo '<div class="art-serie" id="artSerie" hidden><strong>Número de serie</strong> <span id="artSerieTxt"></span>'
        . '<span class="art-serie-acc"><a class="btn ghost" id="btnSerieVer" href="#">Ver series</a></span></div>';

    litoral_cli_sec_open('Proveedor');
    litoral_cli_select('aPrv', 'Proveedor', 'w5', $cats['proveedores'], true);
    litoral_cli_sec_close();

    $niveles = $cats['clasif']['niveles'] ?? [];
    $activos = [];
    foreach ($niveles as $nv) {
        if (!empty($nv['activo'])) {
            $activos[] = $nv;
        }
    }
    litoral_cli_sec_open('Clasificación');
    if (!$activos) {
        echo '<p class="abm-hint w12">No hay niveles habilitados. Se habilitan en Configuración › Parámetros generales › Artículos.</p>';
    }
    foreach ($activos as $nv) {
        $i = (int)$nv['nivel'];
        echo '<div class="w3 clasif-art cl' . $i . '-fld">';
        litoral_cli_lbl('aCl' . $i, (string)$nv['nom'], true);
        echo '<select id="aCl' . $i . '"><option value="">Elegí…</option></select></div>';
    }
    echo '<p class="abm-hint w12 clasif-art">Solo los niveles habilitados (Parámetros generales). El contenido de cada nivel se carga en Artículos › Clasificación.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Medidas');
    litoral_cli_select('aUm', 'Unidad de medida', 'w3', $cats['unidades'], true);
    echo '<div class="w3">';
    litoral_cli_lbl('aUxb', 'Unidades x bulto');
    echo '<input id="aUxb" type="text" inputmode="decimal" class="cli-dec" autocomplete="off" placeholder="Ej. 6"></div>';
    if ($cats['conf']['um2']) {
        echo '<div class="w6 chk-end"><label class="check"><input type="checkbox" id="aUm2On"> 2da unidad de medida</label></div>';
        litoral_cli_select('aUm2', 'Unidad med. 2', 'w3 um2-hide um2-start', $cats['unidades']);
        echo '<div class="w3 um2-hide">';
        litoral_cli_lbl('aEq', '1 unidad 2 = … unidad 1');
        echo '<input id="aEq" type="text" inputmode="decimal" class="cli-dec" autocomplete="off" placeholder="Ej. 0.005"></div>';
        echo '<div class="w3 um2-hide">';
        litoral_cli_lbl('aCoef', 'Ajuste precio UM 2 %');
        echo '<input id="aCoef" type="text" inputmode="decimal" autocomplete="off" placeholder="Opcional, ej. 20 o -5"></div>';
        echo '<p class="abm-hint w12 um2-hide" id="aEqVer"></p>';
    }
    echo '<p class="abm-hint w12">Unidades x bulto es el pack del <strong>mismo</strong> artículo (6 latas = 6). No es un KIT: el kit es otro código armado con varios artículos.'
        . ($cats['conf']['um2'] ? ' 2da unidad: el stock y la lista de precios van en la unidad 1; la 2 es otra forma de vender (clavos por kilo y por unidad, pintura por lata y por litro). El precio de la unidad 2 sale del de la unidad 1 × la equivalencia, más el ajuste % si lo cargás.' : ' La 2da unidad de medida está apagada en Parámetros generales.') . '</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Impuestos y precios');
    litoral_cli_select('aIvaC', 'Tasa IVA compras', 'w2', $cats['iva'], true);
    litoral_cli_select('aIva', 'Tasa IVA ventas', 'w2', $cats['iva'], true);
    echo '<div class="w2 kit-hide">';
    litoral_cli_lbl('aCosto', 'Precio costo', true);
    echo '<input id="aCosto" type="text" inputmode="decimal" class="cli-dec" autocomplete="off"></div>';
    echo '<div class="w1 kit-hide">';
    litoral_cli_lbl('aMargen', 'Margen %', true);
    echo '<input id="aMargen" type="text" inputmode="decimal" class="cli-dec" autocomplete="off"></div>';
    echo '<div class="w1 kit-hide">';
    litoral_cli_lbl('aSmin', 'Stock mín.', true);
    echo '<input id="aSmin" type="text" inputmode="decimal" class="cli-dec" autocomplete="off"></div>';
    echo '<div class="w4 art-ng"><label class="check" title="Concepto no gravado que trae la factura de compra de este artículo (ej.: impuestos internos del cigarrillo)">'
        . '<input type="checkbox" id="aNoGrav"> No gravado</label><select id="aNoGravCod" aria-label="Concepto no gravado"><option value="">Sin concepto</option>';
    foreach ($cats['nograv'] ?? [] as $n) {
        echo '<option value="' . coscal_h($n['id']) . '">' . coscal_h($n['id'] . ' · ' . $n['nom']) . '</option>';
    }
    echo '</select></div>';
    echo '<p class="abm-hint w12">El precio de venta no se carga acá: las listas lo arman después, sobre costo y margen. El tope de descuento en caja va en el usuario, no en el artículo.'
        . ' No gravado: tildalo y elegí el concepto (tabla No gravado) si la factura de compra de este artículo trae un importe aparte, como los impuestos internos del cigarrillo. Las tasas de IVA siguen siendo las del artículo.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Notas');
    echo '<div class="w12"><label for="aNotas">Notas</label><textarea id="aNotas" placeholder="Opcional"></textarea></div>';
    litoral_cli_sec_close();

    echo '<div id="artErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled>Inhabilitar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_ART_CATS = ' . json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo '<script src="litoral_serie.js?v=3"></script>';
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
  function ensureOpt(selId, id, nom) {
    var sel = el(selId);
    if (!sel || id === '' || id == null) return;
    var sid = String(id);
    for (var i = 0; i < sel.options.length; i++) {
      if (sel.options[i].value === sid) { sel.value = sid; return; }
    }
    var o = document.createElement('option');
    o.value = sid;
    o.textContent = sid + (nom ? (' · ' + nom) : '');
    sel.appendChild(o);
    sel.value = sid;
  }
  function clasifItems(nivel, padre) {
    var list = (window.LIT_ART_CATS && LIT_ART_CATS.clasif && LIT_ART_CATS.clasif.items) ? LIT_ART_CATS.clasif.items : [];
    return list.filter(function (x) {
      if (Number(x.nivel) !== nivel) return false;
      if (!x.activo) return false;
      if (nivel > 1 && String(x.padre) !== String(padre || '')) return false;
      return true;
    });
  }
  function maxNivel() {
    var nv = (window.LIT_ART_CATS && LIT_ART_CATS.clasif && LIT_ART_CATS.clasif.niveles) ? LIT_ART_CATS.clasif.niveles : [];
    var mx = 0;
    nv.forEach(function (n) { if (n.activo) mx = Math.max(mx, Number(n.nivel) || 0); });
    return mx;
  }
  function loadNivel(n, padre, selected) {
    var sel = el('aCl' + n);
    if (!sel) return;
    var list = clasifItems(n, padre);
    sel.innerHTML = '<option value="">Elegí…</option>' + list.map(function (x) {
      return '<option value="' + esc(x.id) + '">' + esc(x.nom || x.id) + '</option>';
    }).join('');
    if (selected) sel.value = String(selected);
  }
  function cascadeFrom(n) {
    var padre = val('aCl' + n);
    var mx = maxNivel();
    for (var i = n + 1; i <= 4; i++) {
      if (padre && i <= mx) loadNivel(i, padre, '');
      else if (el('aCl' + i)) el('aCl' + i).innerHTML = '<option value="">Elegí…</option>';
      padre = (i === n + 1) ? val('aCl' + i) : '';
    }
  }
  function isKit() { return !!val('aKit'); }
  function isServ() { return val('aTipo') === 'Servicio'; }
  function isUm2() { return !!val('aUm2On'); }
  function isNoStock() { return !!val('aNoStock'); }
  function isComodin() { return !!val('aComodin'); }
  function pickKnown(selId, id, fallback) {
    var sel = el(selId);
    if (!sel) return;
    var sid = String(id == null ? '' : id);
    for (var i = 0; i < sel.options.length; i++) {
      if (sel.options[i].value === sid) { sel.value = sid; return; }
    }
    if (fallback) {
      for (var j = 0; j < sel.options.length; j++) {
        if (sel.options[j].value === String(fallback)) { sel.value = String(fallback); return; }
      }
    }
    sel.selectedIndex = 0;
  }
  function applyFlags() {
    var ficha = document.querySelector('.cli-abm');
    if (!ficha) return;
    var kit = isKit();
    var mx = maxNivel();
    ficha.classList.toggle('um2-off', !isUm2());
    ficha.classList.toggle('serv-off', isServ());
    ficha.classList.toggle('cl1-off', mx < 1);
    ficha.classList.toggle('cl2-off', mx < 2);
    ficha.classList.toggle('cl3-off', mx < 3);
    ficha.classList.toggle('cl4-off', mx < 4);
    var editing = (modo === 'alta' || modo === 'edicion');
    var com = isComodin();
    if (com && editing) {
      setVal('aKit', false);
      setVal('aNoStock', true);
      kit = false;
    }
    ficha.classList.toggle('kit-off', kit);
    ['aCosto', 'aMargen'].forEach(function (id) {
      var n = el(id);
      if (n) n.disabled = !editing || kit;
    });
    var smin = el('aSmin');
    if (smin) smin.disabled = !editing || kit || isNoStock() || com;
    var ns = el('aNoStock');
    if (ns) {
      if (com && editing) ns.checked = true;
      ns.disabled = !editing || com;
    }
    var kitEl = el('aKit');
    if (kitEl) {
      if (com && editing) kitEl.checked = false;
      kitEl.disabled = !editing || com;
    }
    var ser = el('aSerie');
    if (ser) {
      var sinSerie = kit || isNoStock() || isServ() || com;
      if (sinSerie && editing) ser.checked = false;
      ser.disabled = !editing || sinSerie;
    }
    ['aUm2', 'aEq', 'aCoef'].forEach(function (id) {
      var n = el(id);
      if (n) n.disabled = !editing || !isUm2();
    });
    var ngc = el('aNoGravCod');
    if (ngc) {
      if (!val('aNoGrav') && editing) ngc.value = '';
      ngc.disabled = !editing || !val('aNoGrav');
    }
    pintarEq();
  }
  function umTxt(id) {
    var s = el(id);
    if (!s || !s.value || s.selectedIndex < 0) return '';
    return s.options[s.selectedIndex].text.replace(/^[^·]*·\s*/, '');
  }
  function pintarEq() {
    var box = el('aEqVer');
    if (!box) return;
    var q = Number(String(val('aEq')).replace(',', '.'));
    var u1 = umTxt('aUm'), u2 = umTxt('aUm2');
    if (!isUm2() || !u1 || !u2 || !(q > 0)) { box.textContent = ''; return; }
    var f = function (n) { return String(Math.round(n * 10000) / 10000).replace('.', ','); };
    box.textContent = 'Queda: 1 ' + u2 + ' = ' + f(q) + ' ' + u1 + ' (1 ' + u1 + ' = ' + f(1 / q) + ' ' + u2 + '). Vender 1 ' + u2 + ' descuenta ' + f(q) + ' ' + u1 + ' del stock.';
  }
  function decOk(v) {
    if (v === '') return true;
    var n = Number(String(v).replace(',', '.'));
    return !isNaN(n) && n >= 0;
  }
  var msgs = [];
  var bad = [];
  function clearErr() {
    var box = el('artErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaArt .is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
  }
  function fail(id, msg) {
    var n = el(id);
    if (n) { n.classList.add('is-bad'); bad.push(n); }
    msgs.push(msg);
  }
  var CONF = (window.LIT_ART_CATS && LIT_ART_CATS.conf) || { um2: true, aut: false, tipo: 1, long: 40 };
  var codPh = el('aCod').placeholder;
  function validar() {
    msgs = []; bad = []; clearErr();
    if (modo === 'alta' && CONF.aut && !isComodin()) { /* lo asigna el servidor al grabar */ }
    else if (!val('aCod')) fail('aCod', 'El código es obligatorio.');
    else if (modo === 'alta') {
      if (val('aCod').length > CONF.long) fail('aCod', 'El código no puede pasar los ' + CONF.long + ' caracteres (Parámetros generales).');
      else if (CONF.tipo === 0 && !/^\d+$/.test(val('aCod'))) fail('aCod', 'El código tiene que ser numérico (Parámetros generales).');
      else if (!/^[A-Za-z0-9\-_.\/]+$/.test(val('aCod'))) fail('aCod', 'El código solo admite letras, números y - _ . /');
    }
    if (!val('aNom')) fail('aNom', 'La descripción es obligatoria.');
    if (!val('aUm')) fail('aUm', 'La unidad de medida es obligatoria.');
    if (isUm2()) {
      if (!val('aUm2')) fail('aUm2', 'Elegí la 2da unidad de medida.');
      else if (val('aUm2') === val('aUm')) fail('aUm2', 'La 2da unidad tiene que ser distinta de la primera.');
      var eq = Number(String(val('aEq')).replace(',', '.'));
      if (!val('aEq')) fail('aEq', 'Cargá la equivalencia: 1 unidad 2 = cuántas unidades 1 (ej. 1 clavo = 0.005 kg).');
      else if (!(eq > 0)) fail('aEq', 'La equivalencia tiene que ser un número mayor a cero.');
      var aj = String(val('aCoef')).replace(',', '.');
      if (aj !== '' && (isNaN(Number(aj)) || Number(aj) <= -100 || Number(aj) > 1000)) fail('aCoef', 'El ajuste de precio va de -99,99 a 1000 %.');
      if (isKit() || val('aSerie')) fail('aUm2On', 'Un artículo con número de serie o un kit no puede tener 2da unidad de medida.');
    }
    if (!val('aPrv')) fail('aPrv', 'El proveedor es obligatorio.');
    if (!val('aIvaC')) fail('aIvaC', 'La tasa IVA de compras es obligatoria.');
    if (!val('aIva')) fail('aIva', 'La tasa IVA de ventas es obligatoria.');
    if (val('aNoGrav') && !val('aNoGravCod')) fail('aNoGravCod', 'Tildaste No gravado: elegí el concepto de la lista (o destildalo si no tiene).');
    if (!isKit()) {
      if (!val('aCosto')) fail('aCosto', 'El precio de costo es obligatorio.');
      else if (!decOk(val('aCosto'))) fail('aCosto', 'El costo, si se carga, tiene que ser un número.');
      if (!val('aMargen')) fail('aMargen', 'El margen es obligatorio.');
      else if (!decOk(val('aMargen'))) fail('aMargen', 'El margen, si se carga, tiene que ser un número.');
      if (!isNoStock()) {
        if (!val('aSmin')) fail('aSmin', 'El stock mínimo es obligatorio.');
        else if (!decOk(val('aSmin'))) fail('aSmin', 'El stock mínimo, si se carga, tiene que ser un número.');
      }
    }
    if (!isServ()) {
      var mx = maxNivel();
      for (var i = 1; i <= mx; i++) {
        if (!val('aCl' + i)) fail('aCl' + i, 'Completá la clasificación (' + (el('aCl' + i) && el('aCl' + i).previousElementSibling ? el('aCl' + i).previousElementSibling.textContent : ('nivel ' + i)) + ').');
      }
    }
    ['aUxb'].forEach(function (id) {
      var v = val(id);
      if (v && !decOk(v)) fail(id, 'El valor tiene que ser un número.');
    });
    var box = el('artErr');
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
    setVal('aCod', d.codigo);
    setVal('aBar', d.barras);
    setVal('aNom', d.nombre);
    setVal('aUxb', d.uxb);
    setVal('aCoef', d.coef);
    setVal('aEq', d.eq || '');
    setVal('aCosto', d.costo);
    setVal('aMargen', d.margen);
    setVal('aSmin', d.smin);
    setVal('aNotas', d.notas);
    setVal('aKit', d.kit);
    setVal('aDolar', d.dolar);
    setVal('aNoStock', d.nostock || d.comodin);
    setVal('aComodin', !!d.comodin);
    setVal('aNoGrav', !!d.nograv);
    pickKnown('aNoGravCod', d.nograv || '', '');
    setVal('aSerie', !!d.serie);
    setVal('aBaja', d.baja);
    setVal('aTipo', d.tipo || 'Articulo');
    pickKnown('aUm', d.unidad, '1');
    setVal('aUm2On', !!d.um2_on);
    pickKnown('aUm2', d.um2, '');
    if (d.um_raw && !d.um_ok) say('Este artículo tenía UM ' + d.um_raw + ' (no está en el catálogo). Quedó en unidad.');
    ensureOpt('aIvaC', d.ivac || d.iva, '');
    ensureOpt('aIva', d.iva, '');
    ensureOpt('aPrv', d.proveedor, '');
    loadNivel(1, '', (d.clasif && d.clasif[0]) || '');
    var padre = val('aCl1');
    for (var i = 2; i <= 4; i++) {
      loadNivel(i, padre, (d.clasif && d.clasif[i - 1]) || '');
      padre = val('aCl' + i);
    }
    applyFlags();
  }
  function limpiar() {
    clearErr();
    document.querySelectorAll('#fichaArt input[type="text"], #fichaArt textarea').forEach(function (n) { n.value = ''; });
    document.querySelectorAll('#fichaArt select').forEach(function (n) { n.selectedIndex = 0; });
    document.querySelectorAll('#fichaArt input[type="checkbox"]').forEach(function (n) { n.checked = false; });
    setVal('aTipo', 'Articulo');
    el('aCod').placeholder = codPh;
    loadNivel(1, '', '');
    cascadeFrom(1);
    applyFlags();
    pintarStock(null);
  }
  function pintarStock(s) {
    var b = el('artStock');
    if (!s) { b.hidden = true; b.innerHTML = ''; return; }
    var c = function (n) { return String(Math.round(Number(n) * 100) / 100).replace('.', ','); };
    var h;
    if (!s.controla) h = '<span class="art-stock-lbl">Stock</span> No controla';
    else if (s.sucs === null) h = '<span class="art-stock-lbl">Stock</span> No se pudo leer';
    else {
      var tot = 0, comp = 0;
      s.sucs.forEach(function (x) { tot += x.actual; comp += x.comp; });
      var en2 = function (n) { return s.um2 ? ' <span class="art-stock-det" title="Equivale en la 2da unidad (1 ' + esc(s.um2.umed) + ' = ' + String(Math.round(s.um2.eq * 10000) / 10000).replace('.', ',') + ' ' + esc(s.umed) + ')">≈ ' + c(n / s.um2.eq) + ' ' + esc(s.um2.umed) + '</span>' : ''; };
      h = '<span class="art-stock-lbl">' + (s.kit ? 'Kits armados' : 'Stock') + '</span> <strong' + (tot < 0 ? ' class="art-stock-neg"' : '') + '>' + c(tot) + '</strong> ' + esc(s.kit ? '' : s.umed) + en2(tot);
      if (!s.kit) h += '<span class="art-stock-sep"></span><span class="art-stock-lbl" title="Unidades reservadas en kits ya armados">Comprometido</span> <strong>' + c(comp) + '</strong> ' + esc(s.umed) + (comp ? en2(comp) : '');
      if (s.sucs.length > 1) h += ' <span class="art-stock-det">(' + s.sucs.map(function (x) { return esc(x.nom) + ' ' + c(x.actual) + (!s.kit && x.comp ? ' / ' + c(x.comp) + ' comp.' : ''); }).join(' · ') + ')</span>';
    }
    b.innerHTML = h;
    b.hidden = false;
  }
  // ---------- número de serie (check "Usa número de serie"; al activarlo con stock se cargan todas las unidades)
  var serie = null;
  function num(v) { return String(Math.round(Number(v) * 100) / 100).replace('.', ','); }
  function seriePintar() {
    var b = el('artSerie');
    if (!serie || !serie.usa || modo !== 'consulta') { b.hidden = true; return; }
    b.hidden = false;
    el('artSerieTxt').textContent = 'activo desde ' + serie.desde + ' · ' + serie.enStock + ' unidad(es) con serie en stock';
    el('btnSerieVer').href = 'dashboardLitoral.php?menu=stock&item=stock-series&art=' + encodeURIComponent(serie.cod);
  }
  // Activar en un artículo que ya tiene stock: pide las series de cada sucursal. Devuelve Promise con {suc: [series]} o null.
  function seriesActivar() {
    var sucs = (serie && serie.stock || []).filter(function (s) { return Number(s.q) !== 0; });
    var mal = sucs.filter(function (s) { return Number(s.q) < 0 || Math.round(s.q) !== Number(s.q); });
    if (mal.length) {
      say('La sucursal ' + mal[0].suc + ' tiene stock ' + num(mal[0].q) + ': con serie va por unidad entera. Ajustalo primero.');
      return Promise.resolve(null);
    }
    var porSuc = {}, i = 0;
    return new Promise(function (res) {
      (function sig() {
        if (i >= sucs.length) { res(porSuc); return; }
        var s = sucs[i];
        LitSerie.pedir({ titulo: 'Activar número de serie', cod: val('aCod'), nombre: val('aNom'), cant: Math.round(s.q), modo: 'cargar',
          nota: 'Sucursal ' + s.suc + ': hay ' + Math.round(s.q) + ' en stock. Cargá las ' + Math.round(s.q)
            + ' series (una por renglón o escaneando). Tienen que estar todas, para que la trazabilidad quede completa.' })
          .then(function (l) {
            if (!l) { res(null); return; }
            porSuc[s.suc] = l;
            i++;
            sig();
          });
      })();
    });
  }
  function serieInfo(cod) {
    serie = null;
    seriePintar();
    fetch('dashboardLitoral.php?menu=articulos&item=articulos-abm&ajax=serie-info&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok || val('aCod') !== cod) return;
        d.cod = cod;
        serie = d;
        seriePintar();
      });
  }
  function setFichaEdit(on) {
    document.querySelectorAll('#fichaArt input, #fichaArt select, #fichaArt textarea').forEach(function (n) {
      if (n.id === 'qArt') return;
      n.disabled = !on;
    });
    el('aCod').disabled = !on || modo === 'edicion' || (modo === 'alta' && CONF.aut && !isComodin());
    applyFlags();
  }
  var codSeq = 0;
  function previewCod() {
    if (modo !== 'alta' || !CONF.aut || isComodin()) return;
    var n = ++codSeq;
    el('aCod').placeholder = 'Automático';
    fetch('dashboardLitoral.php?menu=articulos&item=articulos-abm&ajax=next-cod&grupo=' + encodeURIComponent(val('aCl1')), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (n !== codSeq || modo !== 'alta') return;
        if (!d.ok) { say(d.error || 'No se pudo calcular el código.'); return; }
        el('aCod').placeholder = 'Automático · ' + d.cod;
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
    el('btnGrabar').disabled = !on.g;
    el('btnAgregar').disabled = !on.a;
    if (el('btnAgregarTop')) el('btnAgregarTop').disabled = !on.a;
    el('btnModificar').disabled = !on.mo;
    el('btnBorrar').disabled = !on.b;
    el('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    var extra = val('aCod');
    el('lblModoArt').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
    if (m === 'idle' || m === 'alta') serie = null;
    seriePintar();
  }
  function jumpables() {
    return Array.prototype.filter.call(document.querySelectorAll('#fichaArt input, #fichaArt select, #fichaArt textarea'), function (n) {
      if (n.disabled || n.type === 'hidden' || n.type === 'checkbox' || n.id === 'qArt') return false;
      if (n.closest('[hidden]')) return false;
      var st = window.getComputedStyle(n);
      return st.display !== 'none' && st.visibility !== 'hidden';
    });
  }
  function nextField(n) {
    var list = jumpables();
    var i = list.indexOf(n);
    if (i < 0) return;
    if (i < list.length - 1) {
      list[i + 1].focus();
      if (list[i + 1].select) try { list[i + 1].select(); } catch (e) {}
      return;
    }
    var g = el('btnGrabar');
    if (g && !g.disabled) g.focus();
  }
  var q = el('qArt');
  var box = el('suggestArt');
  var t = null;
  function elegir(cod) {
    if (!cod) return;
    q.value = cod;
    box.hidden = true;
    fetch('dashboardLitoral.php?menu=articulos&item=articulos-abm&ajax=ficha&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo abrir.'); return; }
        fill(d.row);
        setModo('consulta');
        pintarStock(d.row.stock);
        serieInfo(d.row.codigo);
      })
      .catch(function () { say('Error al abrir.'); });
  }
  function buscar(v) {
    fetch('dashboardLitoral.php?menu=articulos&item=articulos-abm&ajax=buscar&q=' + encodeURIComponent(v), { credentials: 'same-origin' })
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
    document.querySelectorAll('#fichaArt input, #fichaArt select, #fichaArt textarea').forEach(function (n) {
      if (!n.id || n.id === 'qArt') return;
      if (n.type === 'checkbox') values[n.id] = !!n.checked;
      else values[n.id] = n.value;
    });
    return values;
  }
  function postGrabar(extra, done) {
    extra = extra || {};
    var btn = el('btnGrabar');
    if (btn) btn.disabled = true;
    fetch('dashboardLitoral.php?item=articulos-abm&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ values: Object.assign(collectFicha(), { aSeriePorSuc: extra.porSuc || {} }), baja: !!extra.baja, alta: modo === 'alta' })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('artErr', d.error || 'No se pudo grabar.'); if (btn) btn.disabled = false; return; }
      say(d.msg || 'Grabado en la base.');
      if (done) done(d);
    }).catch(function () { say('No se pudo grabar.'); if (btn) btn.disabled = false; });
  }
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    var listo = function () {
      limpiar();
      q.value = '';
      setModo('idle');
      q.focus();
    };
    var activa = !!val('aSerie'), usaba = !!(serie && serie.usa);
    if (modo === 'edicion' && activa && !usaba) {
      var conStock = serie && serie.stock.some(function (s) { return Number(s.q) !== 0; });
      if (!conStock) {
        if (!confirm('¿Activar número de serie? Desde ahora cada compra, venta y movimiento de este artículo pide las series.')) return;
        postGrabar({}, listo);
        return;
      }
      seriesActivar().then(function (porSuc) {
        if (!porSuc) { say('Activación cancelada: no se grabó nada.'); return; }
        postGrabar({ porSuc: porSuc }, listo);
      });
      return;
    }
    if (modo === 'edicion' && !activa && usaba
      && !confirm('¿Dejar de pedir número de serie? Solo se puede con stock 0. El historial de sus series queda para consultar.')) return;
    postGrabar({}, listo);
  });
  el('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    var n = el('aNom');
    if (n) n.focus();
  });
  el('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!window.confirm('¿Inhabilitar el artículo ' + val('aCod') + '?')) return;
    setVal('aBaja', true);
    postGrabar({ baja: true }, function () {
      limpiar();
      q.value = '';
      setModo('idle');
      q.focus();
    });
  });
  el('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('alta');
    if (CONF.aut) {
      el('aNom').focus();
      say('Alta: cargá los datos. El código se asigna solo al grabar' + (CONF.tipo === 0 ? '.' : ', según el Grupo.'));
      previewCod();
      return;
    }
    el('aCod').focus();
    say('Alta: cargá los datos. Solo Grabar y Cancelar quedan activos.');
  });
  el('btnAgregarTop').addEventListener('click', function () {
    if (this.disabled) return;
    el('btnAgregar').click();
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    q.value = '';
    setModo('idle');
    q.focus();
  });
  el('aKit').addEventListener('change', function () {
    if (this.checked) {
      setVal('aCosto', '0.00');
      setVal('aMargen', '0.00');
      setVal('aSmin', '0');
    }
    applyFlags();
  });
  el('aNoStock').addEventListener('change', function () {
    if (this.checked) setVal('aSmin', '0');
    applyFlags();
  });
  el('aComodin').addEventListener('change', function () {
    if (this.checked) {
      setVal('aNoStock', true);
      setVal('aKit', false);
      setVal('aSerie', false);
      setVal('aSmin', '0');
      say('Comodín: escribí el código (no usa la numeración automática). En la venta se editan descripción y precio, y no mueve stock.');
    } else if (modo === 'alta' && CONF.aut) {
      setVal('aCod', '');
    }
    applyFlags();
    if (modo === 'alta') {
      el('aCod').disabled = CONF.aut && !isComodin();
      if (isComodin()) {
        el('aCod').placeholder = codPh;
        el('aCod').focus();
      } else previewCod();
    }
  });
  el('aNoGrav').addEventListener('change', function () {
    applyFlags();
    if (this.checked) {
      say('Elegí el concepto no gravado. En Compras, al cargar este artículo, se pide su importe.');
      el('aNoGravCod').focus();
    }
  });
  el('aSerie').addEventListener('change', function () {
    if (!this.checked) return;
    if (modo === 'alta') say('Con número de serie: al comprar, vender o mover stock se piden las series (una por unidad).');
    else if (serie && !serie.usa) {
      var tot = serie.stock.reduce(function (a, s) { return a + Number(s.q); }, 0);
      say(tot ? 'Al grabar vas a cargar las ' + num(tot) + ' series de las unidades en stock.' : 'Sin stock: al grabar queda activo.');
    }
  });
  el('aTipo').addEventListener('change', applyFlags);
  if (el('aUm2On')) el('aUm2On').addEventListener('change', function () {
    if (!this.checked) {
      setVal('aUm2', '');
      setVal('aEq', '');
      setVal('aCoef', '');
    }
    applyFlags();
  });
  ['aEq', 'aUm', 'aUm2'].forEach(function (id) {
    var n = el(id);
    if (n) { n.addEventListener('input', pintarEq); n.addEventListener('change', pintarEq); }
  });
  if (el('aCoef')) el('aCoef').addEventListener('input', function () {
    var v = String(this.value || '').replace(',', '.').replace(/[^0-9.\-]/g, '');
    v = (v.charAt(0) === '-' ? '-' : '') + v.replace(/-/g, '');
    var p = v.split('.');
    if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
    if (this.value !== v) this.value = v;
  });
  [1, 2, 3].forEach(function (n) {
    var s = el('aCl' + n);
    if (s) s.addEventListener('change', function () { cascadeFrom(n); if (n === 1) previewCod(); });
  });
  document.querySelectorAll('#fichaArt input.cli-dec').forEach(function (inp) {
    inp.addEventListener('input', function () {
      var v = String(inp.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
      var p = v.split('.');
      if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
      if (inp.value !== v) inp.value = v;
    });
  });
  el('fichaArt').addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    var n = ev.target;
    if (!n || n.tagName === 'BUTTON' || n.tagName === 'TEXTAREA') return;
    ev.preventDefault();
    nextField(n);
  });
  el('fichaArt').addEventListener('change', function (ev) {
    var n = ev.target;
    if (n && n.tagName === 'SELECT' && n.value) nextField(n);
  });
  loadNivel(1, '', '');
  applyFlags();
  setFichaEdit(false);
  setModo('idle');
  q.focus();
})();
</script>
JS;
}
