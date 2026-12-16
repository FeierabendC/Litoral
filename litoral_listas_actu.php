<?php
require_once __DIR__ . '/litoral_db.php';

function litoral_lp_ids()
{
    return ['listas-costos', 'listas-precios', 'listas-imprimir'];
}

function litoral_lp_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'lit_precio_log')) {
        $pdo->exec('CREATE TABLE lit_precio_log (
            id bigint IDENTITY(1,1) NOT NULL PRIMARY KEY,
            lote varchar(20) NOT NULL,
            fecha datetime NOT NULL,
            usuario varchar(30) NULL,
            proceso varchar(30) NOT NULL,
            cod_art varchar(40) NOT NULL,
            campo varchar(10) NOT NULL,
            antes float NULL,
            despues float NULL
        )');
        $pdo->exec('CREATE INDEX IX_lit_precio_log_lote ON lit_precio_log (lote)');
    }
    $ok = true;
}

function litoral_lp_listas(PDO $pdo)
{
    litoral_listas_ensure($pdo);
    $fmt = litoral_fe_listas($pdo);
    $out = [];
    foreach ($pdo->query('SELECT l.lista, ISNULL(l.porc, 0) AS porc, RTRIM(ISNULL(l.signo, \'+\')) AS signo,
            RTRIM(ISNULL(p.lista_tipoCal, \'\')) AS calc
        FROM listas l LEFT JOIN paramListas p ON p.lista_nro = l.lista
        WHERE ISNULL(l.habilitado, 1) = 1 AND l.lista BETWEEN 1 AND ' . LITORAL_LISTAS_MAX . ' ORDER BY l.lista')->fetchAll() as $r) {
        $id = (string)(int)$r['lista'];
        if (!isset($fmt[$id])) {
            continue;
        }
        $porc = abs((float)$r['porc']);
        $var = $r['signo'] === '-' ? -$porc : $porc;
        $sobreL1 = $id !== '1' && $r['calc'] === 'Precio Venta';
        $out[$id] = $fmt[$id] + [
            'var' => $var,
            'sobreL1' => $sobreL1,
            'desc' => ($sobreL1 ? 'sobre lista 1' : 'sobre costo + margen') . ($var ? ', ' . ($var > 0 ? '+' : '') . litoral_num_corto($var) . ' %' : '') . ', ' . $fmt[$id]['regla'],
        ];
    }
    return $out;
}

function litoral_lp_filtro(array $f)
{
    return [
        'artD' => litoral_tab_str($f['artD'] ?? ''),
        'artH' => litoral_tab_str($f['artH'] ?? ''),
        'prvD' => litoral_tab_str($f['prvD'] ?? ''),
        'prvH' => litoral_tab_str($f['prvH'] ?? ''),
        'nodo' => litoral_tab_str($f['nodo'] ?? ''),
    ];
}

function litoral_lp_arts(PDO $pdo, array $f, $conKits = false)
{
    $f = litoral_lp_filtro($f);
    $cod = 'LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))';
    $sql = 'SELECT ' . $cod . ' AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre, a.CodP, RTRIM(ISNULL(p.pro_RazSoc,\'\')) AS prv_nom,
            ISNULL(a.Costo, 0) AS costo, ISNULL(a.PLi1, 0) AS margen, ISNULL(a.TaIva, 0) AS taiva,
            a.Lis1, a.Lis2, a.Lis3, a.Lis4, a.Lis5, a.Lis6, a.Kit,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $cod . ') THEN 1 ELSE 0 END AS en_kit
        FROM Articulos a LEFT JOIN proveedor p ON p.pro_Cod = a.CodP
        WHERE ISNULL(a.Activo, \'S\') <> \'N\'';
    $args = [];
    if ($f['artD'] !== '') {
        $sql .= ' AND ' . $cod . ' >= ?';
        $args[] = $f['artD'];
    }
    if ($f['artH'] !== '') {
        $sql .= ' AND ' . $cod . ' <= ?';
        $args[] = $f['artH'];
    }
    if ($f['prvD'] !== '') {
        $sql .= ' AND a.CodP >= ?';
        $args[] = (int)$f['prvD'];
    }
    if ($f['prvH'] !== '') {
        $sql .= ' AND a.CodP <= ?';
        $args[] = (int)$f['prvH'];
    }
    $st = $pdo->prepare($sql . ' ORDER BY ' . $cod);
    $st->execute($args);
    $enNodo = $f['nodo'] !== '' ? litoral_stm_clasif_codigos($f['nodo']) : null;
    $tasas = litoral_fe_tasas($pdo);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $c = litoral_tab_str($r['codigo']);
        if ($enNodo !== null && !isset($enNodo[$c])) {
            continue;
        }
        $kit = (int)$r['en_kit'] === 1 || strtoupper(litoral_tab_str($r['Kit'] ?? '')) === 'S';
        if ($kit && !$conKits) {
            continue;
        }
        $lis = [];
        for ($i = 1; $i <= LITORAL_LISTAS_MAX; $i++) {
            $lis[$i] = (float)($r['Lis' . $i] ?? 0);
        }
        $out[] = [
            'codigo' => $c,
            'nombre' => litoral_tab_str($r['nombre']),
            'prv' => $r['CodP'] === null ? '' : (string)(int)$r['CodP'],
            'prv_nom' => litoral_tab_str($r['prv_nom']),
            'costo' => (float)$r['costo'],
            'margen' => (float)$r['margen'],
            'tasa' => $tasas[(int)$r['taiva']] ?? 0.0,
            'lis' => $lis,
            'kit' => $kit,
        ];
    }
    return $out;
}

function litoral_lp_pct($v)
{
    $s = str_replace(',', '.', trim((string)$v));
    if ($s === '' || !is_numeric($s)) {
        throw new DomainException('Ingresá el porcentaje.');
    }
    $p = (float)$s;
    if ($p == 0) {
        throw new DomainException('El porcentaje no puede ser 0.');
    }
    if ($p <= -100 || $p > 1000) {
        throw new DomainException('El porcentaje va de -99,99 a 1000.');
    }
    return $p;
}

// Precio final con IVA de una lista, igual que el Visual: base × variación, redondeo de la lista.
function litoral_lp_final(PDO $pdo, array $a, array $l, $lis1Neto)
{
    $t = 1 + $a['tasa'] / 100;
    if ($l['sobreL1']) {
        if ($lis1Neto <= 0) {
            return null;
        }
        $base = $lis1Neto * $t;
    } else {
        if ($a['costo'] <= 0) {
            return null;
        }
        $base = $a['costo'] * (1 + $a['margen'] / 100) * $t;
    }
    return litoral_fe_redondear($pdo, $base * (1 + $l['var'] / 100), $l['id']);
}

function litoral_lp_final_actual(PDO $pdo, array $a, $lista)
{
    $n = $a['lis'][(int)$lista] ?? 0;
    return $n > 0 ? litoral_fe_redondear($pdo, $n * (1 + $a['tasa'] / 100), $lista) : null;
}

function litoral_lp_listas_sel(array $todas, $v)
{
    $ids = array_values(array_filter(array_map('strval', (array)$v), static function ($x) use ($todas) {
        return isset($todas[$x]);
    }));
    if (!$ids) {
        throw new DomainException('Elegí al menos una lista.');
    }
    sort($ids, SORT_NUMERIC);
    return $ids;
}

function litoral_lp_costos_calc(PDO $pdo, array $f)
{
    $p = litoral_lp_pct($f['porc'] ?? '');
    $rows = [];
    $omit = 0;
    foreach (litoral_lp_arts($pdo, $f) as $a) {
        if ($a['costo'] <= 0) {
            $omit++;
            continue;
        }
        $rows[] = $a + ['nuevo' => round($a['costo'] * (1 + $p / 100), 2)];
    }
    return ['rows' => $rows, 'omit' => $omit, 'porc' => $p];
}

function litoral_lp_precios_calc(PDO $pdo, array $f, array $arts = null)
{
    $todas = litoral_lp_listas($pdo);
    $ids = litoral_lp_listas_sel($todas, $f['listas'] ?? []);
    $rows = [];
    $omit = 0;
    foreach ($arts ?? litoral_lp_arts($pdo, $f) as $a) {
        $lis1 = $a['lis'][1];
        $res = [];
        foreach ($ids as $id) {
            $nuevo = litoral_lp_final($pdo, $a, $todas[$id], $lis1);
            if ($nuevo === null) {
                continue;
            }
            $res[$id] = ['antes' => litoral_lp_final_actual($pdo, $a, $id), 'nuevo' => $nuevo, 'neto' => $nuevo / (1 + $a['tasa'] / 100)];
            if ($id === '1') {
                $lis1 = $res[$id]['neto'];
            }
        }
        if (!$res) {
            $omit++;
            continue;
        }
        $rows[] = $a + ['res' => $res];
    }
    return ['rows' => $rows, 'omit' => $omit, 'listas' => $ids];
}

function litoral_lp_firma(array $rows, $campo)
{
    $s = '';
    foreach ($rows as $r) {
        $s .= $r['codigo'] . ':' . ($campo === 'costo' ? $r['costo'] : json_encode(array_map(static function ($x) {
            return $x['antes'];
        }, $r['res']))) . ';';
    }
    return sha1($s);
}

function litoral_lp_log(PDO $pdo, $lote, $proceso, $cod, $campo, $antes, $despues)
{
    static $st = null;
    if ($st === null) {
        $st = $pdo->prepare('INSERT INTO lit_precio_log (lote, fecha, usuario, proceso, cod_art, campo, antes, despues) VALUES (?, GETDATE(), ?, ?, ?, ?, ?, ?)');
    }
    $st->execute([$lote, litoral_usuario(), $proceso, $cod, $campo, $antes, $despues]);
}

function litoral_lp_aplicar_precios(PDO $pdo, $lote, array $rows)
{
    $sets = [];
    $n = 0;
    foreach ($rows as $r) {
        $cols = [];
        $vals = [];
        foreach ($r['res'] as $id => $x) {
            $cols[] = 'Lis' . (int)$id . ' = ?';
            $vals[] = $x['neto'];
            litoral_lp_log($pdo, $lote, 'precios', $r['codigo'], 'Lis' . (int)$id, $r['lis'][(int)$id], $x['neto']);
        }
        $key = implode(',', $cols);
        if (!isset($sets[$key])) {
            $sets[$key] = $pdo->prepare('UPDATE Articulos SET ' . $key . ', FechaMod = GETDATE() WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
        }
        $vals[] = $r['codigo'];
        $sets[$key]->execute($vals);
        $n++;
    }
    return $n;
}

function litoral_lp_ajax($itemId)
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    try {
        litoral_lp_ensure($pdo);
        $post = $_SERVER['REQUEST_METHOD'] === 'POST';
        $f = $post ? (litoral_body()['f'] ?? []) : $_GET;
        if ($itemId === 'listas-costos') {
            $calc = litoral_lp_costos_calc($pdo, $f);
            $firma = litoral_lp_firma($calc['rows'], 'costo');
            if ($ajax === 'previa') {
                litoral_json(['ok' => true, 'firma' => $firma, 'omit' => $calc['omit'], 'total' => count($calc['rows']), 'rows' => array_slice(array_map(static function ($r) {
                    return ['codigo' => $r['codigo'], 'nombre' => $r['nombre'], 'prv' => $r['prv_nom'], 'antes' => $r['costo'], 'nuevo' => $r['nuevo']];
                }, $calc['rows']), 0, 500)]);
            }
            if ($ajax === 'aplicar' && $post) {
                if (!$calc['rows']) {
                    throw new DomainException('No hay artículos para actualizar con ese filtro.');
                }
                if ((string)(litoral_body()['firma'] ?? '') !== $firma) {
                    throw new DomainException('Los costos cambiaron desde la vista previa (¿ya se aplicó?). Volvé a generarla.');
                }
                $lote = 'C' . date('YmdHis');
                $pdo->beginTransaction();
                $up = $pdo->prepare('UPDATE Articulos SET Costo = ?, FechaMod = GETDATE() WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
                foreach ($calc['rows'] as $r) {
                    $up->execute([$r['nuevo'], $r['codigo']]);
                    litoral_lp_log($pdo, $lote, 'costos', $r['codigo'], 'Costo', $r['costo'], $r['nuevo']);
                }
                $msg = count($calc['rows']) . ' costo(s) actualizados (' . ($calc['porc'] > 0 ? '+' : '') . litoral_num_corto($calc['porc']) . ' %).';
                $etiquetas = null;
                if (!empty($f['recalc'])) {
                    $arts = array_map(static function ($r) {
                        $r['costo'] = $r['nuevo'];
                        return $r;
                    }, $calc['rows']);
                    $f['listas'] = array_keys(litoral_lp_listas($pdo));
                    $pc = litoral_lp_precios_calc($pdo, $f, $arts);
                    $msg .= ' Listas recalculadas en ' . litoral_lp_aplicar_precios($pdo, $lote, $pc['rows']) . ' artículo(s).';
                    if ($pc['rows']) {
                        $etiquetas = [
                            'lista' => (string)($pc['listas'][0] ?? '1'),
                            'codigos' => array_values(array_map(static function ($r) {
                                return $r['codigo'];
                            }, $pc['rows'])),
                        ];
                    }
                }
                $pdo->commit();
                litoral_json(['ok' => true, 'msg' => $msg . ' Lote ' . $lote . '.', 'etiquetas' => $etiquetas]);
            }
        }
        if ($itemId === 'listas-precios') {
            $calc = litoral_lp_precios_calc($pdo, $f);
            $firma = litoral_lp_firma($calc['rows'], 'precios');
            if ($ajax === 'previa') {
                litoral_json(['ok' => true, 'firma' => $firma, 'omit' => $calc['omit'], 'total' => count($calc['rows']), 'listas' => $calc['listas'],
                    'rows' => array_slice(array_map(static function ($r) {
                        $res = [];
                        foreach ($r['res'] as $id => $x) {
                            $res[$id] = ['antes' => $x['antes'], 'nuevo' => $x['nuevo']];
                        }
                        return ['codigo' => $r['codigo'], 'nombre' => $r['nombre'], 'costo' => $r['costo'], 'margen' => $r['margen'], 'res' => $res];
                    }, $calc['rows']), 0, 500)]);
            }
            if ($ajax === 'aplicar' && $post) {
                if (!$calc['rows']) {
                    throw new DomainException('No hay artículos para actualizar con ese filtro.');
                }
                if ((string)(litoral_body()['firma'] ?? '') !== $firma) {
                    throw new DomainException('Los precios cambiaron desde la vista previa (¿ya se aplicó?). Volvé a generarla.');
                }
                $lote = 'P' . date('YmdHis');
                $pdo->beginTransaction();
                $n = litoral_lp_aplicar_precios($pdo, $lote, $calc['rows']);
                $pdo->commit();
                litoral_json([
                    'ok' => true,
                    'msg' => 'Precios actualizados en ' . $n . ' artículo(s), listas ' . implode(', ', $calc['listas']) . '. Lote ' . $lote . '.',
                    'etiquetas' => [
                        'lista' => (string)($calc['listas'][0] ?? '1'),
                        'codigos' => array_values(array_map(static function ($r) {
                            return $r['codigo'];
                        }, $calc['rows'])),
                    ],
                ]);
            }
        }
        if ($itemId === 'listas-imprimir' && $ajax === 'datos') {
            $todas = litoral_lp_listas($pdo);
            $ids = litoral_lp_listas_sel($todas, explode(',', (string)($f['listas'] ?? '')));
            if (count($ids) > 4) {
                throw new DomainException('Elegí hasta 4 listas para que entren en la hoja.');
            }
            $clasif = litoral_clasif_load();
            $byId = [];
            foreach ($clasif['items'] as $it) {
                $byId[(string)$it['id']] = $it;
            }
            $ruta = static function ($cod) use ($clasif, $byId) {
                $cur = (string)($clasif['articulos'][$cod] ?? '');
                $p = [];
                for ($g = 0; $cur !== '' && isset($byId[$cur]) && $g < 4; $g++) {
                    array_unshift($p, (string)$byId[$cur]['nom']);
                    $cur = (string)($byId[$cur]['padre'] ?? '');
                }
                return $p ? implode(' › ', $p) : '';
            };
            $grupos = [];
            foreach (litoral_lp_arts($pdo, $f) as $a) {
                $precios = [];
                $alguno = false;
                foreach ($ids as $id) {
                    $precios[$id] = litoral_lp_final_actual($pdo, $a, $id);
                    $alguno = $alguno || $precios[$id] !== null;
                }
                if (!$alguno && !empty($f['soloPrecio'])) {
                    continue;
                }
                $g = !empty($f['agrupar']) ? ($ruta($a['codigo']) ?: 'Sin clasificar') : '';
                $grupos[$g][] = ['codigo' => $a['codigo'], 'nombre' => $a['nombre'], 'precios' => $precios];
            }
            ksort($grupos, SORT_NATURAL | SORT_FLAG_CASE);
            if (isset($grupos['Sin clasificar'])) {
                $sc = $grupos['Sin clasificar'];
                unset($grupos['Sin clasificar']);
                $grupos['Sin clasificar'] = $sc;
            }
            $out = [];
            foreach ($grupos as $nom => $rows) {
                if (($f['orden'] ?? '') === 'nombre') {
                    usort($rows, static function ($x, $y) {
                        return strcasecmp($x['nombre'], $y['nombre']);
                    });
                }
                $out[] = ['nombre' => $nom, 'rows' => $rows];
            }
            litoral_json(['ok' => true, 'grupos' => $out, 'listas' => array_map(static function ($id) use ($todas) {
                return ['id' => $id, 'nom' => $todas[$id]['nom']];
            }, $ids)]);
        }
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_lp_filtros_html(PDO $pdo)
{
    $prvs = litoral_stm_proveedores($pdo);
    uksort($prvs, static function ($a, $b) {
        return (int)$a <=> (int)$b;
    });
    $po = '';
    foreach ($prvs as $cod => $nom) {
        $po .= '<option value="' . coscal_h($cod) . '">' . coscal_h($cod . ' · ' . $nom) . '</option>';
    }
    $co = '<option value="">Todas</option>';
    foreach (litoral_stm_clasif_opciones() as $o) {
        $co .= '<option value="' . coscal_h($o[0]) . '">' . coscal_h($o[1]) . '</option>';
    }
    echo '<div class="w2"><label for="fArtD">Desde artículo</label><input id="fArtD" type="text" maxlength="20" placeholder="Código"></div>';
    echo '<div class="w2"><label for="fArtH">Hasta artículo</label><input id="fArtH" type="text" maxlength="20" placeholder="Código"></div>';
    echo '<div class="w4"><label for="fPrvD">Desde proveedor</label><select id="fPrvD"><option value="">(el primero)</option>' . $po . '</select></div>';
    echo '<div class="w4"><label for="fPrvH">Hasta proveedor</label><select id="fPrvH"><option value="">(el último)</option>' . $po . '</select></div>';
    echo '<div class="w6"><label for="fNodo">Clasificación (incluye las de abajo)</label><select id="fNodo">' . $co . '</select></div>';
}

function litoral_lp_listas_html(array $listas, $todas = true)
{
    echo '<div class="w12"><div class="lp-checks">';
    foreach ($listas as $l) {
        echo '<label class="check" title="' . coscal_h($l['desc']) . '"><input type="checkbox" class="lp-lis" value="' . coscal_h($l['id']) . '"' . ($todas || $l['id'] === '1' ? ' checked' : '') . '> '
            . coscal_h($l['id'] . ' · ' . $l['nom']) . ' <small>(' . coscal_h($l['desc']) . ')</small></label>';
    }
    if (!$listas) {
        echo '<span class="abm-hint">No hay listas habilitadas (Artículos › Definición de listas).</span>';
    }
    echo '</div></div>';
}

function litoral_sim_listas_actu($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    litoral_lp_ensure($pdo);
    $listas = litoral_lp_listas($pdo);
    $costos = $itemId === 'listas-costos';
    $imprimir = $itemId === 'listas-imprimir';
    $hints = [
        'listas-costos' => 'Sube o baja el costo de los artículos filtrados un porcentaje. Los precios de venta no cambian hasta Actualizar lista de precios (o tildando recalcular).',
        'listas-precios' => 'Recalcula el precio de las listas elegidas desde costo + margen (o desde la lista 1), con la variación y el redondeo de cada lista.',
        'listas-imprimir' => 'Lista de precios finales con IVA, como se cobran en Emitir factura.',
    ];

    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">' . coscal_h($hints[$itemId]) . ' Los kits no se tocan acá: su precio sale de los componentes.</p>';
    echo '<section class="abm-ficha no-print" id="lpFiltro">';
    litoral_cli_sec_open('Filtro');
    litoral_lp_filtros_html($pdo);
    if ($imprimir) {
        echo '<div class="w2"><label for="fOrden">Ordenar por</label><select id="fOrden"><option value="codigo">Código</option><option value="nombre">Descripción</option></select></div>';
        litoral_inf_chk('fAgrupar', 'Agrupar por clasificación', true);
        echo '<div class="w1"></div>';
    }
    litoral_cli_sec_close();
    if (!$costos) {
        litoral_cli_sec_open($imprimir ? 'Listas a imprimir (hasta 4)' : 'Listas a actualizar');
        litoral_lp_listas_html($listas, !$imprimir);
        if ($imprimir) {
            litoral_inf_chk('fSoloPrecio', 'Solo artículos con precio', true);
        }
        litoral_cli_sec_close();
    } else {
        litoral_cli_sec_open('Actualización');
        echo '<div class="w2"><label for="fPorc">Porcentaje</label><input id="fPorc" type="text" inputmode="decimal" class="fe-num" autocomplete="off" placeholder="Ej. 8 o -5"></div>';
        echo '<div class="w6 chk-end"><label class="check"><input type="checkbox" id="fRecalc"> Recalcular también las listas de precios de estos artículos</label></div>';
        litoral_cli_sec_close();
    }
    echo '<div id="lpErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    if ($imprimir) {
        echo '<button type="button" class="btn" id="btnVer">Ver lista</button>';
        echo '<button type="button" class="btn secondary" id="btnPrint">Imprimir</button>';
    } else {
        echo '<button type="button" class="btn secondary" id="btnVer">Vista previa</button>';
        echo '<button type="button" class="btn" id="btnAplicar" disabled>Aplicar</button>';
    }
    echo '</div></section>';

    if ($imprimir) {
        echo '<article class="coscal-rpt lit-rpt" id="rptDoc" hidden>';
        echo litoral_rpt_head($pdo, 'Artículos', 'Lista de precios', '<p id="rptEmitido"></p>');
        echo litoral_rpt_chips();
        echo '<div class="coscal-rpt-body" id="rptCuerpo"></div>';
        echo '</article>';
    } else {
        echo '<section class="abm-ficha" id="lpPrev" hidden>';
        litoral_cli_sec_open('Vista previa');
        echo '<p class="abm-hint w12" id="lpResumen"></p>';
        echo '<div class="w12"><div class="cat-scroll lp-scroll"><table class="cat-det fe-det" id="lpTabla"><thead></thead><tbody></tbody></table></div></div>';
        litoral_cli_sec_close();
        echo '</section>';
    }
    echo '</div>';

    echo '<script>window.LIT_LP = ' . json_encode(['item' => $itemId, 'usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var CFG = window.LIT_LP || {};
  var BASE = 'dashboardLitoral.php?menu=articulos&item=' + encodeURIComponent(CFG.item) + '&ajax=';
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 3200); }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function chk(id) { var n = el(id); return !!(n && n.checked); }
  function txtSel(id) { var n = el(id); return n && n.selectedOptions[0] ? n.selectedOptions[0].textContent : ''; }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function money(n) { return n == null ? '' : Number(n).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function listas() { return [].slice.call(document.querySelectorAll('.lp-lis:checked')).map(function (n) { return n.value; }); }
  function filtro() {
    return { artD: val('fArtD'), artH: val('fArtH'), prvD: val('fPrvD'), prvH: val('fPrvH'), nodo: val('fNodo'),
      porc: val('fPorc'), recalc: chk('fRecalc') ? 1 : '', listas: listas(),
      orden: val('fOrden'), agrupar: chk('fAgrupar') ? 1 : '', soloPrecio: chk('fSoloPrecio') ? 1 : '' };
  }
  function qs(f) {
    return Object.keys(f).filter(function (k) { return f[k] !== '' && f[k] != null; }).map(function (k) {
      var v = f[k];
      if (Array.isArray(v)) return v.map(function (x) { return k + '[]=' + encodeURIComponent(x); }).join('&');
      return k + '=' + encodeURIComponent(v);
    }).join('&');
  }
  function textoFiltro() {
    var t = [];
    if (val('fArtD') || val('fArtH')) t.push('Artículos ' + (val('fArtD') || 'inicio') + ' a ' + (val('fArtH') || 'fin'));
    if (val('fPrvD') || val('fPrvH')) t.push('Proveedores ' + (val('fPrvD') || 'primero') + ' a ' + (val('fPrvH') || 'último'));
    if (val('fNodo')) t.push(txtSel('fNodo').replace(/—\s*/g, '').trim());
    if (!t.length) t.push('Todos los artículos activos');
    return t;
  }
  function fallo(msg) {
    var box = el('lpErr');
    box.innerHTML = '<strong>Revisá</strong><ul><li>' + esc(msg) + '</li></ul>';
    box.hidden = false;
  }
  function getJ(url) { return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }

  if (CFG.item === 'listas-imprimir') {
    var ocupado = false;
    var generar = function (alListo) {
      if (ocupado) return;
      el('lpErr').hidden = true;
      var f = filtro();
      if (!f.listas.length) { fallo('Elegí al menos una lista.'); return; }
      if (f.listas.length > 4) { fallo('Elegí hasta 4 listas para que entren en la hoja.'); return; }
      ocupado = true;
      el('btnVer').disabled = el('btnPrint').disabled = true;
      getJ(BASE + 'datos&listas=' + encodeURIComponent(f.listas.join(',')) + '&' + qs({ artD: f.artD, artH: f.artH, prvD: f.prvD, prvH: f.prvH, nodo: f.nodo, orden: f.orden, agrupar: f.agrupar, soloPrecio: f.soloPrecio }))
        .then(function (d) {
          if (!d.ok) { fallo(d.error || 'Error.'); return; }
          var L = d.listas, cols = '<col style="width:90px"><col>' + L.map(function () { return '<col style="width:120px">'; }).join('');
          var h = '<table class="coscal-rpt-table"><colgroup>' + cols + '</colgroup><thead><tr><th>Código</th><th>Artículo</th>'
            + L.map(function (l) { return '<th class="num">Lista ' + esc(l.id) + '<br>' + esc(l.nom) + '</th>'; }).join('') + '</tr></thead><tbody>';
          var tot = 0;
          d.grupos.forEach(function (g) {
            if (g.nombre) h += '<tr class="rpt-grp"><td colspan="' + (2 + L.length) + '">' + esc(g.nombre) + ' · ' + g.rows.length + '</td></tr>';
            g.rows.forEach(function (r) {
              tot++;
              h += '<tr><td>' + esc(r.codigo) + '</td><td class="rpt-nom">' + esc(r.nombre) + '</td>'
                + L.map(function (l) { var p = r.precios[l.id]; return '<td class="num">' + (p == null ? '—' : money(p)) + '</td>'; }).join('') + '</tr>';
            });
          });
          if (!tot) h += '<tr><td colspan="' + (2 + L.length) + '">No hay artículos para ese filtro.</td></tr>';
          else h += '<tr class="rpt-sum"><td colspan="' + (2 + L.length) + '">' + tot + ' artículo(s) · precios finales con IVA</td></tr>';
          el('rptCuerpo').innerHTML = h + '</tbody></table>';
          el('rptFiltro').innerHTML = textoFiltro().concat(L.map(function (l) { return 'Lista ' + l.id + ' · ' + l.nom; }))
            .map(function (x) { return '<span>' + esc(x) + '</span>'; }).join('');
          var now = new Date();
          el('rptEmitido').textContent = 'Emitido ' + now.toLocaleDateString('es-AR') + ' ' + now.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) + (CFG.usuario ? ' · ' + CFG.usuario : '');
          el('rptDoc').hidden = false;
          if (alListo) alListo(); else el('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }).catch(function () { fallo('Error de conexión.'); })
        .finally(function () { ocupado = false; el('btnVer').disabled = el('btnPrint').disabled = false; });
    };
    el('btnVer').addEventListener('click', function () { generar(); });
    el('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
    return;
  }

  var firma = null;
  function invalidar() { firma = null; el('btnAplicar').disabled = true; }
  document.querySelectorAll('#lpFiltro input, #lpFiltro select').forEach(function (n) {
    n.addEventListener('change', invalidar);
    n.addEventListener('input', invalidar);
  });
  var pctIn = el('fPorc');
  if (pctIn) pctIn.addEventListener('input', function () {
    var v = this.value.replace(',', '.').replace(/[^0-9.\-]/g, '').replace(/(?!^)-/g, '');
    var p = v.split('.');
    if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
    if (this.value !== v) this.value = v;
  });

  function pintarCostos(d) {
    el('lpTabla').querySelector('thead').innerHTML = '<tr><th>Código</th><th>Artículo</th><th>Proveedor</th><th>Costo actual</th><th>Costo nuevo</th></tr>';
    el('lpTabla').querySelector('tbody').innerHTML = d.rows.map(function (r) {
      return '<tr><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + '</td><td>' + esc(r.prv) + '</td><td>' + money(r.antes) + '</td><td><strong>' + money(r.nuevo) + '</strong></td></tr>';
    }).join('') || '<tr><td colspan="5">No hay artículos con costo para ese filtro.</td></tr>';
  }
  function pintarPrecios(d) {
    el('lpTabla').querySelector('thead').innerHTML = '<tr><th>Código</th><th>Artículo</th><th>Costo</th><th>Margen %</th>'
      + d.listas.map(function (id) { return '<th>Lista ' + esc(id) + ' actual</th><th>Lista ' + esc(id) + ' nueva</th>'; }).join('') + '</tr>';
    el('lpTabla').querySelector('tbody').innerHTML = d.rows.map(function (r) {
      return '<tr><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + '</td><td>' + money(r.costo) + '</td><td>' + money(r.margen) + '</td>'
        + d.listas.map(function (id) {
          var x = r.res[id];
          if (!x) return '<td>—</td><td>—</td>';
          var cambia = x.antes == null || Math.abs(x.antes - x.nuevo) >= 0.005;
          return '<td>' + (x.antes == null ? '—' : money(x.antes)) + '</td><td>' + (cambia ? '<strong>' + money(x.nuevo) + '</strong>' : money(x.nuevo)) + '</td>';
        }).join('') + '</tr>';
    }).join('') || '<tr><td colspan="' + (4 + d.listas.length * 2) + '">No hay artículos para ese filtro.</td></tr>';
  }

  el('btnVer').addEventListener('click', function () {
    el('lpErr').hidden = true;
    invalidar();
    var btn = this;
    btn.disabled = true;
    getJ(BASE + 'previa&' + qs(filtro())).then(function (d) {
      if (!d.ok) { fallo(d.error || 'Error.'); return; }
      if (CFG.item === 'listas-costos') pintarCostos(d); else pintarPrecios(d);
      el('lpResumen').innerHTML = '<strong>' + d.total + ' artículo(s)</strong> a actualizar'
        + (d.omit ? ' · ' + d.omit + ' sin ' + (CFG.item === 'listas-costos' ? 'costo' : 'costo/precio base') + ', quedan como están' : '')
        + (d.total > d.rows.length ? ' · se muestran los primeros ' + d.rows.length : '')
        + '. Revisá y tocá Aplicar.';
      el('lpPrev').hidden = false;
      firma = d.total ? d.firma : null;
      el('btnAplicar').disabled = !firma;
    }).catch(function () { fallo('Error de conexión.'); }).finally(function () { btn.disabled = false; });
  });

  el('btnAplicar').addEventListener('click', function () {
    if (this.disabled || !firma) return;
    var f = filtro();
    var txt = CFG.item === 'listas-costos'
      ? '¿Aplicar ' + f.porc + ' % al costo de los artículos de la vista previa?' + (f.recalc ? ' También se recalculan sus listas.' : '')
      : '¿Grabar los precios nuevos de las listas ' + f.listas.join(', ') + '?';
    if (!window.confirm(txt)) return;
    var btn = this;
    btn.disabled = true;
    fetch(BASE + 'aplicar', {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ f: f, firma: firma })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { fallo(d.error || 'No se aplicó.'); btn.disabled = false; return; }
      firma = null;
      say(d.msg);
      el('lpResumen').innerHTML = '<strong>Aplicado.</strong> ' + esc(d.msg) + ' Para otra actualización generá la vista previa de nuevo.';
      var e = d.etiquetas;
      if (e && e.codigos && e.codigos.length
          && window.confirm('Se actualizaron ' + e.codigos.length + ' artículo(s). ¿Querés imprimir las etiquetas con el precio nuevo?')) {
        try {
          sessionStorage.setItem('litoral_eti_carga', JSON.stringify({ lista: e.lista || '1', codigos: e.codigos }));
        } catch (err) {}
        location.href = 'dashboardLitoral.php?menu=articulos&item=etiquetas';
        return;
      }
      btn.disabled = false;
    }).catch(function () { fallo('Error de conexión.'); btn.disabled = false; });
  });
})();
</script>
JS;
}
