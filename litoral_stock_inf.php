<?php

function litoral_inf_ids()
{
    return ['stock-inf-mov', 'stock-inf-exist', 'stock-inf-prov', 'stock-inf-salida'];
}

function litoral_inf_ume_sql()
{
    return "CASE WHEN LTRIM(RTRIM(ISNULL(u.ume_Desc,''))) <> '' THEN UPPER(LEFT(LTRIM(u.ume_Desc), 3))
        WHEN a.UnidadMedida IS NULL OR a.UnidadMedida = 7 THEN 'UNI' ELSE LEFT(CAST(a.UnidadMedida AS varchar(10)), 6) END";
}

function litoral_inf_fecha($v, $campo)
{
    $v = trim((string)$v);
    $dt = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$dt || $dt->format('Y-m-d') !== $v) {
        throw new DomainException('La fecha ' . $campo . ' no es válida.');
    }
    return $dt;
}

function litoral_inf_rango_fechas(array $f)
{
    $d = litoral_inf_fecha($f['desde'] ?? '', 'desde');
    $h = litoral_inf_fecha($f['hasta'] ?? '', 'hasta');
    if ($d > $h) {
        throw new DomainException('La fecha desde no puede ser posterior a la fecha hasta.');
    }
    return [$d, $h];
}

// Filtro de sucursal y rango de artículos sobre una columna de art_cod.
function litoral_inf_where_art(array $f, $colSuc, $colArt, array &$args)
{
    $sql = '';
    if (($f['suc'] ?? '') !== '') {
        $sql .= " AND $colSuc = ?";
        $args[] = (int)$f['suc'];
    }
    $ad = litoral_tab_str($f['artDesde'] ?? '');
    $ah = litoral_tab_str($f['artHasta'] ?? '');
    if ($ad !== '') {
        $sql .= " AND LTRIM(RTRIM($colArt)) >= ?";
        $args[] = $ad;
    }
    if ($ah !== '') {
        $sql .= " AND LTRIM(RTRIM($colArt)) <= ?";
        $args[] = $ah;
    }
    return $sql;
}

function litoral_inf_conceptos(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc,'')) AS des FROM Talonarios")->fetchAll() as $r) {
        $out[litoral_tab_str($r['cod'])] = litoral_tab_str($r['des']);
    }
    return $out + ['AJNX' => 'Ajuste', 'FCB' => 'Factura B', 'FCA' => 'Factura A', 'CIX' => 'Comprobante interno'];
}

function litoral_inf_mov_concepto(array $r, array $conceptos)
{
    $nom = litoral_tab_str($r['nombre'] ?? '');
    if ($nom !== '') {
        return $nom;
    }
    $tal = litoral_tab_str($r['tal'] ?? '');
    return $conceptos[$tal] ?? $tal;
}

function litoral_inf_mov_sql($where)
{
    return 'SELECT m.id, m.suc_cod, LTRIM(RTRIM(m.art_cod)) AS art, m.fecha, RTRIM(ISNULL(m.tal_Cod,\'\')) AS tal,
            RTRIM(ISNULL(m.tal_nro,\'\')) AS nro, RTRIM(ISNULL(m.nombre,\'\')) AS nombre, ISNULL(m.ingresos,0) AS ing,
            ISNULL(m.egresos,0) AS egr, RTRIM(ISNULL(m.usuario,\'\')) AS usu,
            RTRIM(ISNULL(a.Descripcion,\'\')) AS des, ' . litoral_inf_ume_sql() . ' AS ume
        FROM mov_stock m
        LEFT JOIN Articulos a ON ' . litoral_tab_cast('a.Codigo') . ' = LTRIM(RTRIM(m.art_cod))
        LEFT JOIN UniMed u ON u.ume_Cod = a.UnidadMedida
        WHERE ' . $where;
}

// Movimientos de stock: por artículo, saldo anterior + movimientos del período con saldo corrido.
function litoral_inf_mov(PDO $pdo, array $f)
{
    [$d, $h] = litoral_inf_rango_fechas($f);
    $hasta = (clone $h)->modify('+1 day')->format('Ymd');
    $args = [$d->format('Ymd'), $hasta];
    $where = 'm.fecha >= ? AND m.fecha < ?' . litoral_inf_where_art($f, 'm.suc_cod', 'm.art_cod', $args);
    $st = $pdo->prepare(litoral_inf_mov_sql($where) . ' ORDER BY LTRIM(RTRIM(m.art_cod)), m.fecha, m.id');
    $st->execute($args);
    $movs = $st->fetchAll();

    if (!empty($f['resumido'])) {
        $arts = [];
        foreach ($movs as $r) {
            if ((float)$r['egr'] <= 0) {
                continue;
            }
            $k = litoral_tab_str($r['art']);
            if (!isset($arts[$k])) {
                $arts[$k] = ['codigo' => $k, 'nombre' => litoral_tab_str($r['des']), 'ume' => litoral_tab_str($r['ume']), 'veces' => 0, 'sale' => 0];
            }
            $arts[$k]['veces']++;
            $arts[$k]['sale'] += (float)$r['egr'];
        }
        return ['modo' => 'resumido', 'rows' => array_values($arts)];
    }

    $argsAnt = [$d->format('Ymd')];
    $whereAnt = 'fecha < ?' . litoral_inf_where_art($f, 'suc_cod', 'art_cod', $argsAnt);
    $st = $pdo->prepare('SELECT LTRIM(RTRIM(art_cod)) AS art, SUM(ISNULL(ingresos,0)) - SUM(ISNULL(egresos,0)) AS saldo
        FROM mov_stock WHERE ' . $whereAnt . ' GROUP BY LTRIM(RTRIM(art_cod))');
    $st->execute($argsAnt);
    $ant = [];
    foreach ($st->fetchAll() as $r) {
        $ant[litoral_tab_str($r['art'])] = (float)$r['saldo'];
    }

    $conceptos = litoral_inf_conceptos($pdo);
    $grupos = [];
    foreach ($movs as $r) {
        $k = litoral_tab_str($r['art']);
        if (!isset($grupos[$k])) {
            $grupos[$k] = ['codigo' => $k, 'nombre' => litoral_tab_str($r['des']), 'ume' => litoral_tab_str($r['ume']),
                'anterior' => round($ant[$k] ?? 0, 2), 'entra' => 0, 'sale' => 0, 'movs' => []];
            $saldo = $ant[$k] ?? 0;
        }
        $saldo += (float)$r['ing'] - (float)$r['egr'];
        $grupos[$k]['entra'] += (float)$r['ing'];
        $grupos[$k]['sale'] += (float)$r['egr'];
        $grupos[$k]['movs'][] = [
            'fecha' => date('d/m/Y', strtotime((string)$r['fecha'])),
            'cte' => trim(litoral_tab_str($r['tal']) . ' ' . litoral_tab_str($r['nro'])),
            'concepto' => litoral_inf_mov_concepto($r, $conceptos),
            'suc' => (int)$r['suc_cod'],
            'entra' => (float)$r['ing'],
            'sale' => (float)$r['egr'],
            'saldo' => round($saldo, 2),
            'usuario' => litoral_tab_str($r['usu']),
        ];
    }
    foreach ($grupos as &$g) {
        $g['saldo'] = round($g['anterior'] + $g['entra'] - $g['sale'], 2);
    }
    unset($g);
    return ['modo' => 'detalle', 'grupos' => array_values($grupos)];
}

// Base de existencias por artículo (activos, sin kits), opcionalmente de una sucursal.
function litoral_inf_existencias(PDO $pdo, array $f)
{
    $args = [];
    $sub = 'SELECT art_cod, SUM(ISNULL(stock_actual,0)) AS act, SUM(ISNULL(stock_comp,0)) AS comp, MAX(ISNULL(stock_min,0)) AS mn FROM stock_art';
    if (($f['suc'] ?? '') !== '') {
        $sub .= ' WHERE suc_cod = ?';
        $args[] = (int)$f['suc'];
    }
    $sub .= ' GROUP BY art_cod';
    $cod = litoral_tab_cast('a.Codigo');
    $sql = 'SELECT ' . $cod . ' AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre, ' . litoral_inf_ume_sql() . ' AS ume,
            ' . litoral_tab_cast('a.CodP') . ' AS prv, RTRIM(ISNULL(p.pro_RazSoc,\'\')) AS prv_nom, ISNULL(a.Costo,0) AS costo,
            ISNULL(x.act,0) AS act, ISNULL(x.comp,0) AS comp,
            CASE WHEN ISNULL(x.mn,0) > 0 THEN x.mn ELSE ISNULL(a.SMin,0) END AS mn, a.Kit, a.Activo, ISNULL(a.Lis1,0) AS lis1, a.TaIva,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $cod . ') THEN 1 ELSE 0 END AS en_kit_cab
        FROM Articulos a
        LEFT JOIN (' . $sub . ') x ON x.art_cod = ' . $cod . '
        LEFT JOIN proveedor p ON p.pro_Cod = a.CodP
        LEFT JOIN UniMed u ON u.ume_Cod = a.UnidadMedida
        WHERE 1 = 1';
    $ad = litoral_tab_str($f['artDesde'] ?? '');
    $ah = litoral_tab_str($f['artHasta'] ?? '');
    if ($ad !== '') {
        $sql .= ' AND ' . $cod . ' >= ?';
        $args[] = $ad;
    }
    if ($ah !== '') {
        $sql .= ' AND ' . $cod . ' <= ?';
        $args[] = $ah;
    }
    if (($f['prv'] ?? '') !== '') {
        $sql .= ' AND ' . litoral_tab_cast('a.CodP') . ' = ?';
        $args[] = litoral_tab_str($f['prv']);
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $tasas = litoral_fe_tasas($pdo);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        if (litoral_art_sn($r['Kit'] ?? '') || !empty($r['en_kit_cab']) || !litoral_art_sn($r['Activo'] ?? 'S')) {
            continue;
        }
        $act = round((float)$r['act'], 2);
        $mn = round((float)$r['mn'], 2);
        $costo = round((float)$r['costo'], 2);
        if (!empty($f['soloStock']) && $act <= 0) {
            continue;
        }
        if (!empty($f['soloMin']) && $mn <= 0) {
            continue;
        }
        if (!empty($f['bajoMin']) && !($mn > 0 && $act < $mn)) {
            continue;
        }
        $rows[] = [
            'codigo' => litoral_tab_str($r['codigo']),
            'nombre' => litoral_tab_str($r['nombre']),
            'ume' => litoral_tab_str($r['ume']),
            'prv' => litoral_tab_str($r['prv']),
            'prvNom' => litoral_tab_str($r['prv_nom']),
            'actual' => $act,
            'comp' => round((float)$r['comp'], 2),
            'min' => $mn,
            'falta' => $mn > $act ? round($mn - $act, 2) : 0,
            'costo' => $costo,
            'valor' => $act > 0 ? round($act * $costo, 2) : 0,
            'precio' => (float)$r['lis1'] > 0 ? (float)litoral_fe_redondear($pdo, (float)$r['lis1'] * (1 + ($tasas[(int)($r['TaIva'] ?? 0)] ?? 0.0) / 100), 1) : 0,
        ];
    }
    $orden = (string)($f['orden'] ?? 'codigo');
    usort($rows, static function ($a, $b) use ($orden) {
        if ($orden === 'nombre') {
            return strcasecmp($a['nombre'], $b['nombre']) ?: strcmp($a['codigo'], $b['codigo']);
        }
        return strcmp($a['codigo'], $b['codigo']);
    });
    return $rows;
}

function litoral_inf_prov(PDO $pdo, array $f)
{
    $desde = litoral_tab_str($f['prvDesde'] ?? '');
    $hasta = litoral_tab_str($f['prvHasta'] ?? '');
    if ($desde !== '' && $hasta !== '' && (int)$desde > (int)$hasta) {
        [$desde, $hasta] = [$hasta, $desde];
    }
    $rows = litoral_inf_existencias($pdo, ['suc' => $f['suc'] ?? '', 'soloStock' => !empty($f['soloStock'])]);
    $grupos = [];
    foreach ($rows as $r) {
        $p = $r['prv'] === '' ? '0' : $r['prv'];
        if (($desde !== '' && (int)$p < (int)$desde) || ($hasta !== '' && (int)$p > (int)$hasta)) {
            continue;
        }
        if (!isset($grupos[$p])) {
            $grupos[$p] = ['codigo' => $p, 'nombre' => $r['prvNom'] !== '' ? $r['prvNom'] : 'Sin proveedor', 'unidades' => 0, 'valor' => 0, 'rows' => []];
        }
        $grupos[$p]['rows'][] = $r;
        $grupos[$p]['unidades'] += max($r['actual'], 0);
        $grupos[$p]['valor'] += $r['valor'];
    }
    uksort($grupos, static function ($a, $b) {
        return (int)$a <=> (int)$b;
    });
    return array_values($grupos);
}

function litoral_inf_salida(PDO $pdo, array $f)
{
    [$d, $h] = litoral_inf_rango_fechas($f);
    $args = [$d->format('Ymd'), (clone $h)->modify('+1 day')->format('Ymd')];
    $where = 'm.fecha >= ? AND m.fecha < ? AND ISNULL(m.egresos,0) > 0' . litoral_inf_where_art($f, 'm.suc_cod', 'm.art_cod', $args);
    $st = $pdo->prepare(litoral_inf_mov_sql($where) . ' ORDER BY m.fecha, m.tal_Cod, m.tal_nro, m.id');
    $st->execute($args);
    $conceptos = litoral_inf_conceptos($pdo);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = [
            'fecha' => date('d/m/Y', strtotime((string)$r['fecha'])),
            'cte' => trim(litoral_tab_str($r['tal']) . ' ' . litoral_tab_str($r['nro'])),
            'concepto' => litoral_inf_mov_concepto($r, $conceptos),
            'suc' => (int)$r['suc_cod'],
            'codigo' => litoral_tab_str($r['art']),
            'nombre' => litoral_tab_str($r['des']),
            'ume' => litoral_tab_str($r['ume']),
            'cant' => (float)$r['egr'],
            'usuario' => litoral_tab_str($r['usu']),
        ];
    }
    return $rows;
}

function litoral_inf_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ((string)($_GET['ajax'] ?? '') !== 'datos') {
        litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
    }
    $f = $_GET;
    try {
        if ($itemId === 'stock-inf-mov') {
            litoral_json(['ok' => true] + litoral_inf_mov($pdo, $f));
        }
        if ($itemId === 'stock-inf-exist') {
            litoral_json(['ok' => true, 'rows' => litoral_inf_existencias($pdo, $f)]);
        }
        if ($itemId === 'stock-inf-prov') {
            litoral_json(['ok' => true, 'grupos' => litoral_inf_prov($pdo, $f)]);
        }
        if ($itemId === 'stock-inf-salida') {
            litoral_json(['ok' => true, 'rows' => litoral_inf_salida($pdo, $f)]);
        }
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e, 'No se pudo armar el informe: ')]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_inf_sel_suc(array $sucs)
{
    $o = '<option value="">Todas</option>';
    foreach ($sucs as $cod => $nom) {
        $o .= '<option value="' . (int)$cod . '">' . (int)$cod . ' · ' . coscal_h($nom) . '</option>';
    }
    return $o;
}

function litoral_inf_chk($id, $label, $checked = false)
{
    echo '<div class="w3 chk-end"><label class="check"><input type="checkbox" id="' . $id . '"' . ($checked ? ' checked' : '') . '> ' . coscal_h($label) . '</label></div>';
}

function litoral_sim_stock_inf($itemId)
{
    $pdo = litoral_db();
    $sucs = $pdo ? litoral_stm_sucursales($pdo) : [];
    $prvs = $pdo ? litoral_stm_proveedores($pdo) : [];
    $hoy = date('Y-m-d');
    $mes = date('Y-m-d', strtotime('-30 days'));
    $titulos = [
        'stock-inf-mov' => 'Movimientos de stock',
        'stock-inf-exist' => 'Existencias',
        'stock-inf-prov' => 'Artículos por proveedor',
        'stock-inf-salida' => 'Salida de artículos por fecha',
    ];
    $hints = [
        'stock-inf-mov' => 'Kardex por artículo: saldo anterior, cada movimiento del período y saldo corrido.',
        'stock-inf-exist' => 'Stock actual, comprometido y mínimo por artículo, valorizado al costo.',
        'stock-inf-prov' => 'Artículos agrupados por proveedor con su stock y valorización al costo.',
        'stock-inf-salida' => 'Todo lo que salió del stock en el período, día por día o resumido por artículo.',
    ];

    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">' . $hints[$itemId] . '</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Filtro');
    if ($itemId === 'stock-inf-mov' || $itemId === 'stock-inf-salida') {
        echo '<div class="w2"><label for="fDesde">Desde la fecha</label><input id="fDesde" type="date" value="' . $mes . '"></div>';
        echo '<div class="w2"><label for="fHasta">Hasta la fecha</label><input id="fHasta" type="date" value="' . $hoy . '"></div>';
    }
    if ($itemId !== 'stock-inf-prov') {
        echo '<div class="w2"><label for="fArtD">Desde artículo</label><input id="fArtD" type="text" maxlength="20" placeholder="Código"></div>';
        echo '<div class="w2"><label for="fArtH">Hasta artículo</label><input id="fArtH" type="text" maxlength="20" placeholder="Código"></div>';
    }
    echo '<div class="w3"><label for="fSuc">Sucursal</label><select id="fSuc">' . litoral_inf_sel_suc($sucs) . '</select></div>';
    if ($itemId === 'stock-inf-mov') {
        litoral_inf_chk('fResumido', 'Salidas de stock resumido');
    }
    if ($itemId === 'stock-inf-salida') {
        echo '<div class="w3"><label for="fModo">Mostrar</label><select id="fModo">'
            . '<option value="detalle">Detalle día por día</option><option value="articulo">Resumen por artículo</option></select></div>';
    }
    if ($itemId === 'stock-inf-exist') {
        $po = '<option value="">Todos</option>';
        foreach ($prvs as $cod => $nom) {
            $po .= '<option value="' . coscal_h($cod) . '">' . coscal_h($nom) . '</option>';
        }
        echo '<div class="w3"><label for="fPrv">Proveedor</label><select id="fPrv">' . $po . '</select></div>';
        echo '<div class="w2"><label for="fOrden">Ordenar por</label><select id="fOrden"><option value="codigo">Código</option><option value="nombre">Descripción</option></select></div>';
        litoral_inf_chk('fSoloStock', 'Solo con stock', true);
        litoral_inf_chk('fSoloMin', 'Solo con mínimo cargado');
        litoral_inf_chk('fBajoMin', 'Solo bajo el mínimo');
    }
    if ($itemId === 'stock-inf-prov') {
        $byCod = $prvs;
        uksort($byCod, static function ($a, $b) {
            return (int)$a <=> (int)$b;
        });
        $po = '';
        foreach ($byCod as $cod => $nom) {
            $po .= '<option value="' . coscal_h($cod) . '">' . coscal_h($cod . ' · ' . $nom) . '</option>';
        }
        echo '<div class="w4"><label for="fPrvD">Desde proveedor</label><select id="fPrvD"><option value="">(el primero)</option>' . $po . '</select></div>';
        echo '<div class="w4"><label for="fPrvH">Hasta proveedor</label><select id="fPrvH"><option value="">(el último)</option>' . $po . '</select></div>';
        litoral_inf_chk('fSoloStock', 'Solo artículos con stock', true);
    }
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnVer">Ver informe</button>';
    echo '<button type="button" class="btn secondary" id="btnPrint">Imprimir</button>';
    echo '</div></section>';

    echo '<article class="coscal-rpt lit-rpt" id="rptDoc" hidden>';
    echo litoral_rpt_head($pdo, 'Informe de stock', $titulos[$itemId], '<p id="rptEmitido"></p>');
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div>';
    echo '</article>';
    echo '</div>';

    echo '<script>window.LIT_INF = ' . json_encode(['item' => $itemId, 'usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var CFG = window.LIT_INF || {};
  var BASE = 'dashboardLitoral.php?menu=stock&item=' + encodeURIComponent(CFG.item) + '&ajax=datos';
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function chk(id) { var n = el(id); return !!(n && n.checked); }
  function txtSel(id) { var n = el(id); return n && n.selectedOptions[0] ? n.selectedOptions[0].textContent : ''; }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function cant(n) { return Number(n || 0).toLocaleString('es-AR', { maximumFractionDigits: 2 }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function num(cls, v) { return '<td class="num' + (cls ? ' ' + cls : '') + '">' + v + '</td>'; }

  function params() {
    var p = {
      desde: val('fDesde'), hasta: val('fHasta'), suc: val('fSuc'), artDesde: val('fArtD'), artHasta: val('fArtH'),
      resumido: chk('fResumido') ? 1 : '', prv: val('fPrv'), orden: val('fOrden'),
      soloStock: chk('fSoloStock') ? 1 : '', soloMin: chk('fSoloMin') ? 1 : '', bajoMin: chk('fBajoMin') ? 1 : '',
      prvDesde: val('fPrvD'), prvHasta: val('fPrvH')
    };
    return Object.keys(p).filter(function (k) { return p[k] !== '' && p[k] != null; })
      .map(function (k) { return k + '=' + encodeURIComponent(p[k]); }).join('&');
  }
  function textoFiltro() {
    var t = [];
    if (el('fDesde')) t.push(fechaEs(val('fDesde')) + ' al ' + fechaEs(val('fHasta')));
    t.push(val('fSuc') ? 'Sucursal ' + txtSel('fSuc') : 'Todas las sucursales');
    if (val('fArtD') || val('fArtH')) t.push('Artículos ' + (val('fArtD') || 'inicio') + ' a ' + (val('fArtH') || 'fin'));
    if (val('fPrv')) t.push('Proveedor ' + txtSel('fPrv'));
    if (el('fPrvD') && (val('fPrvD') || val('fPrvH'))) t.push('Proveedores ' + (val('fPrvD') || 'primero') + ' a ' + (val('fPrvH') || 'último'));
    if (chk('fResumido')) t.push('Salidas resumido');
    if (el('fModo')) t.push(txtSel('fModo'));
    if (chk('fSoloStock')) t.push('Solo con stock');
    if (chk('fSoloMin')) t.push('Con mínimo');
    if (chk('fBajoMin')) t.push('Bajo el mínimo');
    return t;
  }
  function chips(t) {
    return t.map(function (x) { return '<span>' + esc(x) + '</span>'; }).join('');
  }
  function vacio(cols) { return '<tr><td colspan="' + cols + '">No hay datos para ese filtro.</td></tr>'; }

  function htmlMov(d) {
    if (d.modo === 'resumido') {
      var tot = 0;
      var h = '<table class="coscal-rpt-table"><colgroup><col style="width:90px"><col><col style="width:60px"><col style="width:110px"><col style="width:110px"></colgroup>'
        + '<thead><tr><th>Código</th><th>Artículo</th><th>U.M.</th><th class="num">Salidas</th><th class="num">Unidades</th></tr></thead><tbody>';
      h += d.rows.length ? d.rows.map(function (r) {
        tot += r.sale;
        return '<tr><td>' + esc(r.codigo) + '</td><td class="rpt-nom">' + esc(r.nombre) + '</td><td>' + esc(r.ume) + '</td>'
          + num('', cant(r.veces)) + num('', cant(r.sale)) + '</tr>';
      }).join('') : vacio(5);
      if (d.rows.length) h += '<tr class="rpt-sum"><td colspan="4">Total de unidades salidas · ' + d.rows.length + ' artículo(s)</td>' + num('', cant(tot)) + '</tr>';
      return h + '</tbody></table>';
    }
    var g = d.grupos || [];
    var h = '<table class="coscal-rpt-table"><colgroup><col style="width:86px"><col style="width:150px"><col><col style="width:44px">'
      + '<col style="width:80px"><col style="width:80px"><col style="width:86px"><col style="width:80px"></colgroup>'
      + '<thead><tr><th>Fecha</th><th>Comprobante</th><th>Concepto</th><th>Suc.</th><th class="num">Entra</th><th class="num">Sale</th><th class="num">Saldo</th><th>Usuario</th></tr></thead><tbody>';
    if (!g.length) return h + vacio(8) + '</tbody></table>';
    var te = 0, ts = 0;
    g.forEach(function (a) {
      te += a.entra; ts += a.sale;
      h += '<tr class="rpt-grp"><td>' + esc(a.codigo) + '</td><td colspan="7">' + esc(a.nombre) + (a.ume ? ' · ' + esc(a.ume) : '') + '</td></tr>';
      h += '<tr class="rpt-ant"><td></td><td colspan="5">Saldo anterior</td>' + num('', cant(a.anterior)) + '<td></td></tr>';
      a.movs.forEach(function (m) {
        h += '<tr><td>' + esc(m.fecha) + '</td><td>' + esc(m.cte) + '</td><td class="rpt-nom">' + esc(m.concepto) + '</td><td>' + esc(m.suc) + '</td>'
          + num('', m.entra ? cant(m.entra) : '') + num('', m.sale ? cant(m.sale) : '') + num(m.saldo < 0 ? 'rpt-neg' : '', cant(m.saldo))
          + '<td>' + esc(m.usuario) + '</td></tr>';
      });
      h += '<tr class="rpt-sub"><td colspan="4">Total ' + esc(a.codigo) + '</td>' + num('', cant(a.entra)) + num('', cant(a.sale))
        + num(a.saldo < 0 ? 'rpt-neg' : '', cant(a.saldo)) + '<td></td></tr>';
    });
    h += '<tr class="rpt-sum"><td colspan="4">Total general · ' + g.length + ' artículo(s)</td>' + num('', cant(te)) + num('', cant(ts)) + '<td colspan="2"></td></tr>';
    return h + '</tbody></table>';
  }

  function htmlExist(rows) {
    var h = '<table class="coscal-rpt-table"><colgroup><col style="width:80px"><col><col style="width:48px"><col style="width:76px">'
      + '<col style="width:76px"><col style="width:70px"><col style="width:70px"><col style="width:96px"><col style="width:108px"></colgroup>'
      + '<thead><tr><th>Código</th><th>Artículo</th><th>U.M.</th><th class="num">Actual</th><th class="num">Comprom.</th><th class="num">Mínimo</th>'
      + '<th class="num">Faltante</th><th class="num">Costo</th><th class="num">Valorizado</th></tr></thead><tbody>';
    if (!rows.length) return h + vacio(9) + '</tbody></table>';
    var tu = 0, tv = 0, bajo = 0;
    rows.forEach(function (r) {
      tu += Math.max(r.actual, 0); tv += r.valor; if (r.falta > 0) bajo++;
      h += '<tr><td>' + esc(r.codigo) + '</td><td class="rpt-nom">' + esc(r.nombre) + '</td><td>' + esc(r.ume) + '</td>'
        + num(r.actual < 0 ? 'rpt-neg' : '', cant(r.actual)) + num('', r.comp ? cant(r.comp) : '') + num('', r.min ? cant(r.min) : '')
        + num(r.falta > 0 ? 'rpt-neg' : '', r.falta ? cant(r.falta) : '') + num('', money(r.costo)) + num('', money(r.valor)) + '</tr>';
    });
    h += '<tr class="rpt-sum"><td colspan="3">' + rows.length + ' artículo(s) · ' + bajo + ' bajo el mínimo</td>' + num('', cant(tu))
      + '<td colspan="4"></td>' + num('', '$ ' + money(tv)) + '</tr>';
    return h + '</tbody></table>';
  }

  function htmlProv(g) {
    var h = '<table class="coscal-rpt-table"><colgroup><col style="width:86px"><col><col style="width:50px"><col style="width:86px">'
      + '<col style="width:100px"><col style="width:116px"></colgroup>'
      + '<thead><tr><th>Código</th><th>Artículo</th><th>U.M.</th><th class="num">Stock</th><th class="num">Costo</th><th class="num">Valorizado</th></tr></thead><tbody>';
    if (!g.length) return h + vacio(6) + '</tbody></table>';
    var tu = 0, tv = 0, ta = 0;
    g.forEach(function (p) {
      tu += p.unidades; tv += p.valor; ta += p.rows.length;
      h += '<tr class="rpt-grp"><td>' + esc(p.codigo) + '</td><td colspan="5">' + esc(p.nombre) + '</td></tr>';
      p.rows.forEach(function (r) {
        h += '<tr><td>' + esc(r.codigo) + '</td><td class="rpt-nom">' + esc(r.nombre) + '</td><td>' + esc(r.ume) + '</td>'
          + num(r.actual < 0 ? 'rpt-neg' : '', cant(r.actual)) + num('', money(r.costo)) + num('', money(r.valor)) + '</tr>';
      });
      h += '<tr class="rpt-sub"><td colspan="3">Total ' + esc(p.nombre) + ' · ' + p.rows.length + ' artículo(s)</td>'
        + num('', cant(p.unidades)) + '<td></td>' + num('', money(p.valor)) + '</tr>';
    });
    h += '<tr class="rpt-sum"><td colspan="3">Total general · ' + g.length + ' proveedor(es) · ' + ta + ' artículo(s)</td>'
      + num('', cant(tu)) + '<td></td>' + num('', '$ ' + money(tv)) + '</tr>';
    return h + '</tbody></table>';
  }

  function htmlSalida(rows) {
    if (val('fModo') === 'articulo') {
      var arts = {}, orden = [];
      rows.forEach(function (r) {
        if (!arts[r.codigo]) { arts[r.codigo] = { codigo: r.codigo, nombre: r.nombre, ume: r.ume, veces: 0, cant: 0, ultima: '' }; orden.push(r.codigo); }
        arts[r.codigo].veces++; arts[r.codigo].cant += r.cant; arts[r.codigo].ultima = r.fecha;
      });
      orden.sort();
      var tot = 0;
      var h = '<table class="coscal-rpt-table"><colgroup><col style="width:90px"><col><col style="width:56px"><col style="width:90px"><col style="width:100px"><col style="width:100px"></colgroup>'
        + '<thead><tr><th>Código</th><th>Artículo</th><th>U.M.</th><th class="num">Salidas</th><th class="num">Unidades</th><th>Última</th></tr></thead><tbody>';
      h += orden.length ? orden.map(function (k) {
        var a = arts[k]; tot += a.cant;
        return '<tr><td>' + esc(a.codigo) + '</td><td class="rpt-nom">' + esc(a.nombre) + '</td><td>' + esc(a.ume) + '</td>'
          + num('', cant(a.veces)) + num('', cant(a.cant)) + '<td>' + esc(a.ultima) + '</td></tr>';
      }).join('') : vacio(6);
      if (orden.length) h += '<tr class="rpt-sum"><td colspan="4">Total · ' + orden.length + ' artículo(s)</td>' + num('', cant(tot)) + '<td></td></tr>';
      return h + '</tbody></table>';
    }
    var h = '<table class="coscal-rpt-table"><colgroup><col style="width:150px"><col style="width:110px"><col style="width:80px"><col><col style="width:50px"><col style="width:84px"><col style="width:80px"></colgroup>'
      + '<thead><tr><th>Comprobante</th><th>Concepto</th><th>Código</th><th>Artículo</th><th>U.M.</th><th class="num">Cantidad</th><th>Usuario</th></tr></thead><tbody>';
    if (!rows.length) return h + vacio(7) + '</tbody></table>';
    var dia = null, sub = 0, tot = 0;
    function cierre() { if (dia !== null) h += '<tr class="rpt-sub"><td colspan="5">Total del ' + esc(dia) + '</td>' + num('', cant(sub)) + '<td></td></tr>'; }
    rows.forEach(function (r) {
      if (r.fecha !== dia) { cierre(); dia = r.fecha; sub = 0; h += '<tr class="rpt-grp"><td colspan="7">' + esc(r.fecha) + '</td></tr>'; }
      sub += r.cant; tot += r.cant;
      h += '<tr><td>' + esc(r.cte) + '</td><td class="rpt-nom">' + esc(r.concepto) + '</td><td>' + esc(r.codigo) + '</td><td class="rpt-nom">'
        + esc(r.nombre) + '</td><td>' + esc(r.ume) + '</td>' + num('', cant(r.cant)) + '<td>' + esc(r.usuario) + '</td></tr>';
    });
    cierre();
    h += '<tr class="rpt-sum"><td colspan="5">Total del período · ' + rows.length + ' renglón(es)</td>' + num('', cant(tot)) + '<td></td></tr>';
    return h + '</tbody></table>';
  }

  var ocupado = false;
  function generar(alListo) {
    if (ocupado) return;
    var box = el('infErr');
    box.hidden = true;
    if (el('fDesde') && (!val('fDesde') || !val('fHasta'))) {
      box.innerHTML = '<strong>Revisá el filtro</strong><ul><li>Ingresá las dos fechas.</li></ul>'; box.hidden = false; return;
    }
    ocupado = true;
    el('btnVer').disabled = el('btnPrint').disabled = true;
    el('btnVer').textContent = 'Armando…';
    fetch(BASE + '&' + params(), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { box.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(d.error || 'Error.') + '</li></ul>'; box.hidden = false; return; }
      var html = CFG.item === 'stock-inf-mov' ? htmlMov(d)
        : CFG.item === 'stock-inf-exist' ? htmlExist(d.rows || [])
        : CFG.item === 'stock-inf-prov' ? htmlProv(d.grupos || [])
        : htmlSalida(d.rows || []);
      el('rptCuerpo').innerHTML = html;
      el('rptFiltro').innerHTML = chips(textoFiltro());
      var now = new Date();
      el('rptEmitido').textContent = 'Emitido ' + now.toLocaleDateString('es-AR') + ' ' + now.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' })
        + (CFG.usuario ? ' · ' + CFG.usuario : '');
      el('rptDoc').hidden = false;
      if (alListo) alListo();
      else el('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () {
      box.innerHTML = '<strong>No se pudo armar</strong><ul><li>Error de conexión.</li></ul>'; box.hidden = false;
    }).finally(function () {
      ocupado = false;
      el('btnVer').disabled = el('btnPrint').disabled = false;
      el('btnVer').textContent = 'Ver informe';
    });
  }
  el('btnVer').addEventListener('click', function () { generar(); });
  el('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
  document.querySelectorAll('#infFiltro input, #infFiltro select').forEach(function (n) {
    n.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); generar(); } });
  });
})();
</script>
JS;
}
