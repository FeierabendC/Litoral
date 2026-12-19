<?php

function litoral_home_money($n)
{
    return '$ ' . number_format((float)$n, 2, ',', '.');
}

function litoral_home_int($n)
{
    return number_format((int)$n, 0, ',', '.');
}

function litoral_home_q(PDO $pdo, $sql, array $args = [])
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

function litoral_home_row(PDO $pdo, $sql, array $args = [])
{
    $rows = litoral_home_q($pdo, $sql, $args);
    return $rows[0] ?? [];
}

/**
 * Caja que limita el Inicio: null = Administrador (ve todas);
 * si no, la caja asignada en caja_rel ('' = sin caja → no ve ventas ni caja).
 */
function litoral_home_scope(PDO $pdo)
{
    if (litoral_perm_es_admin()) {
        return null;
    }
    $rel = function_exists('litoral_cj_rel') ? litoral_cj_rel($pdo) : null;
    return $rel ? (string)$rel['nom'] : '';
}

/** Filtro SQL por caja para el Inicio. $col = columna nom_caja o, para VentasCab, 'pedido'. */
function litoral_home_scope_sql($nom, $col, array &$args)
{
    if ($nom === null) {
        return '';
    }
    if ($nom === '') {
        return ' AND 1 = 0';
    }
    $args[] = $nom;
    if ($col === 'pedido') {
        return " AND id IN (SELECT id_pedido FROM caja WHERE id_pedido IS NOT NULL AND RTRIM(ISNULL(nom_caja,'')) = ?)";
    }
    return " AND RTRIM(ISNULL($col,'')) = ?";
}

function litoral_home_num($row, $key)
{
    $v = $row[$key] ?? $row[strtolower($key)] ?? 0;
    return is_numeric($v) ? (float)$v : 0;
}

// El stock vive en stock_art (Articulos.Exist no lo actualiza la web).
function litoral_home_art_sql()
{
    return "(SELECT a.Codigo, a.Descripcion, a.SMin, a.Activo, a.ContStock, a.Kit, ISNULL(s.ex, 0) AS Exist
        FROM Articulos a
        LEFT JOIN (SELECT art_cod, SUM(ISNULL(stock_actual,0)) AS ex FROM stock_art GROUP BY art_cod) s
            ON s.art_cod = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))) z";
}

/** Tarjeta del Inicio → ítem del menú que habilita ver su detalle. */
function litoral_home_det_perm()
{
    return ['ventas' => 'fac-ver', 'caja' => 'caja-detalle', 'bajo' => 'stock-inf-exist', 'sin' => 'stock-inf-exist'];
}

function litoral_home_det_ajax()
{
    $k = (string)($_GET['homedet'] ?? '');
    $perm = litoral_home_det_perm();
    if (!isset($perm[$k])) {
        litoral_json(['ok' => false, 'error' => 'Detalle desconocido.']);
    }
    if (!litoral_perm_puede($perm[$k])) {
        litoral_json(['ok' => false, 'error' => 'Tu perfil no tiene acceso a este detalle.']);
    }
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $n = function ($v) { return round((float)$v, 2); };
    $s = function ($v) { return trim((string)$v); };
    $hoy = 'CAST(fecha AS date) = CAST(GETDATE() AS date)';
    $scope = litoral_home_scope($pdo);
    try {
        if ($k === 'ventas') {
            $id = (int)($_GET['id'] ?? 0);
            if ($id > 0) {
                $args = [$id];
                $w = litoral_home_scope_sql($scope, 'pedido', $args);
                $st = $pdo->prepare('SELECT art_cod, art_des, ISNULL(cant,0) AS cant, ISNULL(punit,0) AS punit,
                        ISNULL(p_descu,0) AS dto, ISNULL(total,0) AS total
                    FROM VentasDet WHERE id_ped = ? AND id_ped IN (SELECT id FROM VentasCab WHERE 1 = 1' . $w . ') ORDER BY id');
                $st->execute($args);
                $out = [];
                foreach ($st->fetchAll() as $r) {
                    $out[] = ['cod' => $s($r['art_cod']), 'des' => $s($r['art_des']), 'cant' => $n($r['cant']),
                        'punit' => $n($r['punit']), 'dto' => $n($r['dto']), 'total' => $n($r['total'])];
                }
                litoral_json(['ok' => true, 'items' => $out]);
            }
            $out = [];
            $args = [];
            $w = litoral_home_scope_sql($scope, 'pedido', $args);
            foreach (litoral_home_q($pdo, "SELECT id, CONVERT(char(5), hora, 108) AS hora, tal_Cod, tal_Letra, tal_PVta, tal_Nro,
                    cli_cod, cli_razsoc, usuario, ISNULL(total,0) AS total, ISNULL(efectivo,0) AS efe, ISNULL(ctacte,0) AS cc,
                    ISNULL(tarjeta,0) AS tarj, ISNULL(cheques,0) AS cheq, ISNULL(anulado,0) AS anul, ISNULL(CAE,'') AS cae
                FROM VentasCab WHERE $hoy$w AND RTRIM(tal_Cod) <> 'PRE' ORDER BY hora, id", $args) as $r) {
                $tal = $s($r['tal_Cod']);
                $out[] = ['id' => (int)$r['id'], 'hora' => $s($r['hora']),
                    'comp' => $tal . ' ' . $s($r['tal_Letra']) . ' ' . $s($r['tal_PVta']) . '-' . $s($r['tal_Nro']),
                    'cli' => $s($r['cli_cod']) . ' · ' . $s($r['cli_razsoc']), 'usu' => $s($r['usuario']),
                    'total' => $n($r['total']), 'efe' => $n($r['efe']), 'cc' => $n($r['cc']), 'tarj' => $n($r['tarj']),
                    'cheq' => $n($r['cheq']), 'anul' => (int)$r['anul'] === 1, 'nc' => stripos($tal, 'NC') === 0,
                    'cae' => $s($r['cae']) !== ''];
            }
            litoral_json(['ok' => true, 'items' => $out]);
        }
        if ($k === 'caja') {
            $cabs = [];
            $args = [];
            $w = litoral_home_scope_sql($scope, 'nom_caja', $args);
            foreach (litoral_home_q($pdo, "SELECT nom_caja, ISNULL(num_caja,0) AS num, estado, ISNULL(efe_apert,0) AS apert, usuario
                FROM caja_cab WHERE $hoy$w ORDER BY nom_caja, id", $args) as $r) {
                $cabs[] = ['nom' => $s($r['nom_caja']), 'num' => (int)$r['num'], 'abierta' => (int)$r['estado'] === 0,
                    'apert' => $n($r['apert']), 'usu' => $s($r['usuario'])];
            }
            $movs = [];
            foreach (litoral_home_q($pdo, "SELECT CONVERT(char(5), hora, 108) AS hora, nom_caja, ISNULL(num_caja,0) AS num,
                    tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle, usuario, ISNULL(ingresos,0) AS ing, ISNULL(egresos,0) AS egr,
                    ISNULL(efectivo,0) AS efe, ISNULL(ctacte,0) AS cc, ISNULL(tarjeta,0) AS tarj, ISNULL(cheques,0) AS cheq
                FROM caja WHERE $hoy$w ORDER BY nom_caja, hora, id", $args) as $r) {
                $nro = $s($r['tal_Nro']);
                $movs[] = ['hora' => $s($r['hora']), 'nom' => $s($r['nom_caja']), 'num' => (int)$r['num'],
                    'comp' => trim($s($r['tal_Cod']) . ' ' . ($nro !== '' ? $s($r['tal_PVta']) . '-' . $nro : '')),
                    'det' => $s($r['detalle']), 'usu' => $s($r['usuario']), 'ing' => $n($r['ing']), 'egr' => $n($r['egr']),
                    'efe' => $n($r['efe']), 'cc' => $n($r['cc']), 'tarj' => $n($r['tarj']), 'cheq' => $n($r['cheq'])];
            }
            litoral_json(['ok' => true, 'cabs' => $cabs, 'movs' => $movs]);
        }
        $cond = $k === 'sin' ? 'Exist <= 0' : 'Exist <= ISNULL(SMin,0)';
        $out = [];
        foreach (litoral_home_q($pdo, 'SELECT Codigo, Descripcion, Exist, SMin FROM ' . litoral_home_art_sql() . "
            WHERE Activo = 'S' AND ISNULL(ContStock,'S') = 'S' AND ISNULL(Kit,'N') <> 'S'
              AND ISNULL(SMin,0) > 0 AND $cond
            ORDER BY (Exist - ISNULL(SMin,0)) ASC, Exist ASC, Codigo") as $r) {
            $out[] = ['cod' => $s($r['Codigo']), 'des' => $s($r['Descripcion']), 'exist' => $n($r['Exist']), 'smin' => $n($r['SMin'])];
        }
        litoral_json(['ok' => true, 'items' => $out]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e, 'Error leyendo la base: ')]);
    }
}

function litoral_home_data(PDO $pdo = null)
{
    $d = [
        'ventas_n' => 0,
        'ventas_neto' => 0.0,
        'ventas_anul' => 0,
        'efe' => 0.0,
        'tarj' => 0.0,
        'cc' => 0.0,
        'cheq' => 0.0,
        'trf' => 0.0,
        'mp' => null,
        'caja_estado' => 'sin',
        'caja_apert' => 0.0,
        'caja_cierre' => 0.0,
        'caja_ing' => 0.0,
        'caja_egr' => 0.0,
        'caja_n' => 0,
        'bajo_n' => 0,
        'sin_n' => 0,
        'bajo' => [],
        'mov_ing' => 0.0,
        'mov_egr' => 0.0,
        'mov_n' => 0,
        'origen_vta' => '',
        'che3' => [],
        'mes_n' => 0,
        'mes_neto' => 0.0,
        'mes_dias' => 0,
        'obj_dia' => 0.0,
    ];
    if (!$pdo) {
        return $d;
    }
    $scope = litoral_home_scope($pdo);
    $d['scope'] = $scope;
    $aV = [];
    $wV = litoral_home_scope_sql($scope, 'pedido', $aV);
    $aC = [];
    $wC = litoral_home_scope_sql($scope, 'nom_caja', $aC);

    $vta = litoral_home_row($pdo, "
        SELECT
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 WHEN tal_Cod LIKE 'NC%' THEN 0 ELSE 1 END) AS n,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 WHEN tal_Cod LIKE 'NC%' THEN -ISNULL(total,0) ELSE ISNULL(total,0) END) AS neto,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 1 ELSE 0 END) AS anul,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 ELSE ISNULL(efectivo,0) END) AS efe,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 ELSE ISNULL(tarjeta,0) END) AS tarj,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 ELSE ISNULL(ctacte,0) END) AS cc,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 ELSE ISNULL(cheques,0) END) AS cheq,
            SUM(CASE WHEN ISNULL(anulado,0) = 1 THEN 0 ELSE ISNULL(ncredito,0) END) AS trf
        FROM VentasCab
        WHERE CAST(fecha AS date) = CAST(GETDATE() AS date)$wV
          AND RTRIM(tal_Cod) <> 'PRE'
    ", $aV);
    $d['ventas_n'] = (int)litoral_home_num($vta, 'n');
    $d['ventas_neto'] = litoral_home_num($vta, 'neto');
    $d['ventas_anul'] = (int)litoral_home_num($vta, 'anul');
    $d['efe'] = litoral_home_num($vta, 'efe');
    $d['tarj'] = litoral_home_num($vta, 'tarj');
    $d['cc'] = litoral_home_num($vta, 'cc');
    $d['cheq'] = litoral_home_num($vta, 'cheq');
    $d['trf'] = litoral_home_num($vta, 'trf');
    if ($d['ventas_n'] > 0 || $d['ventas_neto'] != 0.0) {
        $d['origen_vta'] = 'VentasCab';
    } elseif ($scope === null) {
        $iva = litoral_home_row($pdo, "
            SELECT
                COUNT(*) AS n,
                SUM(CASE WHEN ivtal_cod LIKE 'NC%' THEN -ISNULL(Total,0) ELSE ISNULL(Total,0) END) AS neto
            FROM IvaVentas
            WHERE CAST(iv_Fecha AS date) = CAST(GETDATE() AS date)
              AND (tal_cod_anu IS NULL OR RTRIM(tal_cod_anu) = '')
              AND RTRIM(ivtal_cod) NOT IN ('CG', 'CIB', 'CR', 'CRO')
        ");
        $d['ventas_n'] = (int)litoral_home_num($iva, 'n');
        $d['ventas_neto'] = litoral_home_num($iva, 'neto');
        if ($d['ventas_n'] > 0) {
            $d['origen_vta'] = 'IvaVentas';
        }
    }

    // Mes en curso (del 1 a hoy): mismas reglas que el día. Días con ventas = días con al menos un comprobante no anulado.
    $mes = litoral_home_row($pdo, "
        SELECT
            SUM(CASE WHEN tal_Cod LIKE 'NC%' THEN 0 ELSE 1 END) AS n,
            SUM(CASE WHEN tal_Cod LIKE 'NC%' THEN -ISNULL(total,0) ELSE ISNULL(total,0) END) AS neto,
            COUNT(DISTINCT CAST(fecha AS date)) AS dias
        FROM VentasCab
        WHERE ISNULL(anulado,0) = 0
          AND RTRIM(tal_Cod) <> 'PRE'
          AND fecha >= DATEFROMPARTS(YEAR(GETDATE()), MONTH(GETDATE()), 1)
          AND fecha < DATEADD(day, 1, CAST(GETDATE() AS date))$wV
    ", $aV);
    if ($d['origen_vta'] === 'IvaVentas') {
        $mes = litoral_home_row($pdo, "
            SELECT
                SUM(CASE WHEN ivtal_cod LIKE 'NC%' THEN 0 ELSE 1 END) AS n,
                SUM(CASE WHEN ivtal_cod LIKE 'NC%' THEN -ISNULL(Total,0) ELSE ISNULL(Total,0) END) AS neto,
                COUNT(DISTINCT CAST(iv_Fecha AS date)) AS dias
            FROM IvaVentas
            WHERE iv_Fecha >= DATEFROMPARTS(YEAR(GETDATE()), MONTH(GETDATE()), 1)
              AND iv_Fecha < DATEADD(day, 1, CAST(GETDATE() AS date))
              AND (tal_cod_anu IS NULL OR RTRIM(tal_cod_anu) = '')
              AND RTRIM(ivtal_cod) NOT IN ('CG', 'CIB', 'CR', 'CRO')
        ");
    }
    $d['mes_n'] = (int)litoral_home_num($mes, 'n');
    $d['mes_neto'] = litoral_home_num($mes, 'neto');
    $d['mes_dias'] = (int)litoral_home_num($mes, 'dias');
    $d['obj_dia'] = 0.0;
    if (function_exists('litoral_par_get')) {
        try {
            $d['obj_dia'] = (float)litoral_par_get($pdo)['obj_dia'];
        } catch (Throwable $e) {
            $d['obj_dia'] = 0.0;
        }
    }

    $cab = litoral_home_row($pdo, "
        SELECT TOP 1 estado, efe_apert, efe_cierre
        FROM caja_cab
        WHERE CAST(fecha AS date) = CAST(GETDATE() AS date)$wC
        ORDER BY id DESC
    ", $aC);
    if ($cab) {
        $est = (int)litoral_home_num($cab, 'estado');
        $d['caja_apert'] = litoral_home_num($cab, 'efe_apert');
        $d['caja_cierre'] = litoral_home_num($cab, 'efe_cierre');
        $d['caja_estado'] = $est === 0 ? 'abierta' : 'cerrada';
    }
    $cj = litoral_home_row($pdo, "
        SELECT
            COUNT(*) AS n,
            SUM(ISNULL(ingresos,0)) AS ing,
            SUM(ISNULL(egresos,0)) AS egr,
            SUM(ISNULL(efectivo,0)) AS efe,
            SUM(ISNULL(tarjeta,0)) AS tarj,
            SUM(ISNULL(ctacte,0)) AS cc,
            SUM(ISNULL(cheques,0)) AS cheq,
            SUM(ISNULL(otros,0)) AS trf
        FROM caja
        WHERE CAST(fecha AS date) = CAST(GETDATE() AS date)$wC
    ", $aC);
    $d['caja_n'] = (int)litoral_home_num($cj, 'n');
    $d['caja_ing'] = litoral_home_num($cj, 'ing');
    $d['caja_egr'] = litoral_home_num($cj, 'egr');
    if ($d['caja_n'] > 0) {
        $d['efe'] = litoral_home_num($cj, 'efe');
        $d['tarj'] = litoral_home_num($cj, 'tarj');
        $d['cc'] = litoral_home_num($cj, 'cc');
        $d['cheq'] = litoral_home_num($cj, 'cheq');
        $d['trf'] = litoral_home_num($cj, 'trf');
    }

    // Parte de las transferencias de hoy que entró por Mercado Pago (cuenta configurada en Mercado Pago › Cuenta y cajas QR).
    $mpCtb = 0;
    try {
        $mpCtb = (int)($pdo->query("SELECT CASE WHEN OBJECT_ID('dbo.lit_mp_cfg', 'U') IS NULL THEN 0 ELSE 1 END")->fetchColumn()
            ? $pdo->query('SELECT ISNULL(ctb_id, 0) FROM lit_mp_cfg WHERE id = 1')->fetchColumn() : 0);
    } catch (Throwable $e) {
        $mpCtb = 0;
    }
    if ($mpCtb > 0) {
        $aM = [$mpCtb];
        $wM = '';
        if ($scope === '') {
            $wM = ' AND 1 = 0';
        } elseif ($scope !== null) {
            $wM = " AND t.id_fact IN (SELECT id_pedido FROM caja WHERE id_pedido IS NOT NULL AND RTRIM(ISNULL(nom_caja,'')) = ?)";
            $aM[] = $scope;
        }
        $mp = litoral_home_row($pdo, "
            SELECT COUNT(*) AS n, SUM(ISNULL(t.importe,0)) AS imp
            FROM transferencias t
            WHERE t.cc = ? AND CAST(t.fecha AS date) = CAST(GETDATE() AS date)$wM
        ", $aM);
        $d['mp'] = ['n' => (int)litoral_home_num($mp, 'n'), 'imp' => litoral_home_num($mp, 'imp')];
    }

    $art = litoral_home_art_sql();
    $stk = litoral_home_row($pdo, "
        SELECT
            SUM(CASE WHEN Activo = 'S' AND ISNULL(ContStock,'S') = 'S' AND ISNULL(Kit,'N') <> 'S'
                      AND ISNULL(SMin,0) > 0 AND Exist <= ISNULL(SMin,0) THEN 1 ELSE 0 END) AS bajo,
            SUM(CASE WHEN Activo = 'S' AND ISNULL(ContStock,'S') = 'S' AND ISNULL(Kit,'N') <> 'S'
                      AND ISNULL(SMin,0) > 0 AND Exist <= 0 THEN 1 ELSE 0 END) AS sin
        FROM $art
    ");
    $d['bajo_n'] = (int)litoral_home_num($stk, 'bajo');
    $d['sin_n'] = (int)litoral_home_num($stk, 'sin');
    foreach (litoral_home_q($pdo, "
        SELECT TOP 8 Codigo, Descripcion, Exist, SMin
        FROM $art
        WHERE Activo = 'S'
          AND ISNULL(ContStock,'S') = 'S'
          AND ISNULL(Kit,'N') <> 'S'
          AND ISNULL(SMin,0) > 0
          AND Exist <= ISNULL(SMin,0)
        ORDER BY (Exist - ISNULL(SMin,0)) ASC, Exist ASC, Codigo
    ") as $r) {
        $d['bajo'][] = [
            'codigo' => litoral_sim_val($r['Codigo'] ?? $r['codigo'] ?? ''),
            'nom' => litoral_sim_val($r['Descripcion'] ?? $r['descripcion'] ?? ''),
            'exist' => litoral_home_num($r, 'Exist'),
            'smin' => litoral_home_num($r, 'SMin'),
        ];
    }

    $mov = litoral_home_row($pdo, "
        SELECT COUNT(*) AS n, SUM(ISNULL(ingresos,0)) AS ing, SUM(ISNULL(egresos,0)) AS egr
        FROM mov_stock
        WHERE CAST(fecha AS date) = CAST(GETDATE() AS date)
    ");
    $d['mov_n'] = (int)litoral_home_num($mov, 'n');
    $d['mov_ing'] = litoral_home_num($mov, 'ing');
    $d['mov_egr'] = litoral_home_num($mov, 'egr');

    $d['che3'] = [];
    foreach (litoral_home_q($pdo, "
        SELECT ch.ch3_Vto, ch.ch3_Imp, RTRIM(ISNULL(ch.ch3_Nro, '')) AS nro, RTRIM(ISNULL(b.bco_descrip, ch.ch3bco_Codigo)) AS bco,
            RTRIM(ISNULL(c.cli_razsoc, '')) AS cli, DATEDIFF(day, CAST(GETDATE() AS date), ch.ch3_Vto) AS dias
        FROM cheques3 ch
        LEFT JOIN Bancos b ON b.bco_codigo = ch.ch3bco_Codigo
        LEFT JOIN clientes c ON CAST(c.cli_cod AS bigint) = ch.ch3cli_Cod
        WHERE ch.ch3_Estado = 1 AND ch.ch3_Vto >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND ch.ch3_Vto < DATEADD(day, 6, CAST(GETDATE() AS date))
        ORDER BY ch.ch3_Vto, ch.ch3_Id
    ") as $r) {
        $d['che3'][] = ['vto' => substr((string)$r['ch3_Vto'], 0, 10), 'imp' => litoral_home_num($r, 'ch3_Imp'), 'nro' => litoral_sim_val($r['nro']),
            'bco' => litoral_sim_val($r['bco']), 'cli' => litoral_sim_val($r['cli']), 'dias' => (int)$r['dias']];
    }

    return $d;
}

function litoral_home_kpi($label, $value, $sub = '', $warn = false, $det = '')
{
    $perm = litoral_home_det_perm();
    $click = $det !== '' && isset($perm[$det]) && litoral_perm_puede($perm[$det]);
    $tag = $click ? 'button' : 'article';
    echo '<' . $tag . ' class="lit-kpi' . ($warn ? ' is-warn' : '') . ($click ? ' is-click' : '') . '"'
        . ($click ? ' type="button" data-det="' . coscal_h($det) . '" title="Ver detalle"' : '') . '>';
    echo '<span class="lit-kpi-k">' . coscal_h($label) . '</span>';
    echo '<strong class="lit-kpi-v">' . coscal_h($value) . '</strong>';
    if ($sub !== '') {
        echo '<span class="lit-kpi-s">' . coscal_h($sub) . '</span>';
    }
    if ($click) {
        echo '<span class="lit-kpi-go">Ver detalle ›</span>';
    }
    echo '</' . $tag . '>';
}

function litoral_home_det_modal()
{
    echo '<div id="homeDet" class="fe-modal" hidden><div class="fe-modal-box lit-det-box" role="dialog" aria-modal="true" aria-labelledby="homeDetTit">';
    echo '<div class="lit-det-head"><h3 id="homeDetTit"></h3><button type="button" class="btn ghost" id="homeDetX">Cerrar (Esc)</button></div>';
    echo '<div id="homeDetBody"></div></div></div>';
    $links = [
        'ventas' => 'dashboardLitoral.php?menu=facturacion&item=fac-ver',
        'caja' => 'dashboardLitoral.php?menu=cajas&item=caja-detalle',
        'bajo' => 'dashboardLitoral.php?menu=stock&item=stock-inf-exist',
        'sin' => 'dashboardLitoral.php?menu=stock&item=stock-inf-exist',
    ];
    echo '<script>window.LIT_DET_LINKS = ' . json_encode($links, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var modal = document.getElementById('homeDet'), body = document.getElementById('homeDetBody'), tit = document.getElementById('homeDetTit');
  if (!modal) return;
  var URL = 'dashboardLitoral.php?homedet=', LINKS = window.LIT_DET_LINKS || {}, origen = null;
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); };
  var m = function (n) { return '$ ' + Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  var q = function (n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 0, maximumFractionDigits: 2 }); };
  var TIT = { ventas: 'Ventas del día', caja: 'Caja del día', bajo: 'Artículos bajo stock mínimo', sin: 'Artículos sin stock' };
  var MOD = { ventas: 'Ver facturas emitidas', caja: 'Detalle de caja', bajo: 'Existencias', sin: 'Existencias' };

  function getJ(u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function pie(k) { return LINKS[k] ? '<p class="lit-det-foot"><a class="back-link" href="' + esc(LINKS[k]) + '">Ir a ' + esc(MOD[k]) + ' ›</a></p>' : ''; }

  function ventas(d) {
    if (!d.items.length) return '<p class="lit-empty">No hay comprobantes de hoy.</p>' + pie('ventas');
    var t = { total: 0, efe: 0, cc: 0, tarj: 0 }, h = '';
    d.items.forEach(function (r) {
      var sg = r.nc ? -1 : 1;
      if (!r.anul) { t.total += sg * r.total; t.efe += r.efe; t.cc += r.cc; t.tarj += r.tarj + r.cheq; }
      h += '<tr class="lit-det-row' + (r.anul ? ' is-anul' : '') + '" tabindex="0" data-id="' + r.id + '">'
        + '<td>' + esc(r.hora) + '</td><td><span class="lit-det-caret">▸</span> ' + esc(r.comp) + (r.anul ? ' <em class="lit-tag">ANULADO</em>' : '') + '</td>'
        + '<td>' + esc(r.cli) + '</td><td>' + esc(r.usu) + '</td>'
        + '<td class="num">' + m(r.efe) + '</td><td class="num">' + m(r.cc) + '</td><td class="num">' + m(r.tarj + r.cheq) + '</td>'
        + '<td class="num"><strong>' + (r.nc ? '− ' : '') + m(r.total) + '</strong></td>'
        + '<td>' + (r.cae ? '<a class="lit-det-pdf" target="_blank" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=pdf&id=' + r.id + '">PDF</a>' : '') + '</td></tr>';
    });
    return '<p class="lit-panel-hint">Tocá un comprobante (o Enter) para ver sus artículos. Los anulados no suman.</p>'
      + '<div class="cat-scroll"><table class="cat-det"><thead><tr><th>Hora</th><th>Comprobante</th><th>Cliente</th><th>Usuario</th>'
      + '<th class="num">Efectivo</th><th class="num">Cta. cte.</th><th class="num">Tarj./Cheq.</th><th class="num">Total</th><th></th></tr></thead><tbody>' + h
      + '</tbody><tfoot><tr><th colspan="4">' + d.items.length + ' comprobantes</th><th class="num">' + m(t.efe) + '</th><th class="num">' + m(t.cc)
      + '</th><th class="num">' + m(t.tarj) + '</th><th class="num">' + m(t.total) + '</th><th></th></tr></tfoot></table></div>' + pie('ventas');
  }

  function verArts(tr) {
    var sig = tr.nextElementSibling;
    if (sig && sig.classList.contains('lit-det-sub')) { sig.remove(); tr.classList.remove('is-open'); return; }
    tr.classList.add('is-open');
    var sub = document.createElement('tr');
    sub.className = 'lit-det-sub';
    sub.innerHTML = '<td colspan="9">Cargando…</td>';
    tr.after(sub);
    getJ(URL + 'ventas&id=' + tr.getAttribute('data-id')).then(function (d) {
      if (!d.ok) { sub.firstChild.textContent = d.error || 'No se pudo leer.'; return; }
      sub.firstChild.innerHTML = d.items.length
        ? '<table class="cat-det lit-det-arts"><thead><tr><th>Código</th><th>Artículo</th><th class="num">Cant.</th><th class="num">P. unit.</th><th class="num">Bonif.</th><th class="num">Total</th></tr></thead><tbody>'
          + d.items.map(function (a) {
              return '<tr><td>' + esc(a.cod) + '</td><td>' + esc(a.des) + '</td><td class="num">' + q(a.cant) + '</td><td class="num">' + m(a.punit)
                + '</td><td class="num">' + (a.dto ? q(a.dto) + ' %' : '') + '</td><td class="num">' + m(a.total) + '</td></tr>';
            }).join('') + '</tbody></table>'
        : 'Sin renglones.';
    });
  }

  function caja(d) {
    if (!d.cabs.length && !d.movs.length) return '<p class="lit-empty">No hay cajas abiertas ni movimientos hoy.</p>' + pie('caja');
    var noms = [];
    d.cabs.forEach(function (c) { if (noms.indexOf(c.nom) < 0) noms.push(c.nom); });
    d.movs.forEach(function (r) { if (noms.indexOf(r.nom) < 0) noms.push(r.nom); });
    return noms.map(function (nom) {
      var cab = d.cabs.filter(function (c) { return c.nom === nom; }).pop();
      var movs = d.movs.filter(function (r) { return r.nom === nom; });
      var t = { ing: 0, egr: 0, efe: 0, cc: 0, tarj: 0 };
      var h = movs.map(function (r) {
        t.ing += r.ing; t.egr += r.egr; t.efe += r.efe; t.cc += r.cc; t.tarj += r.tarj + r.cheq;
        return '<tr><td>' + esc(r.hora) + '</td><td>' + esc(r.comp) + '</td><td>' + esc(r.det) + '</td><td>' + esc(r.usu) + '</td>'
          + '<td class="num">' + (r.ing ? m(r.ing) : '') + '</td><td class="num">' + (r.egr ? m(r.egr) : '') + '</td>'
          + '<td class="num">' + m(r.efe) + '</td><td class="num">' + m(r.cc) + '</td><td class="num">' + m(r.tarj + r.cheq) + '</td></tr>';
      }).join('');
      var head = '<h4 class="lit-det-caja">' + esc(nom || 'Sin caja') + (cab ? ' Nº ' + cab.num + ' · <span class="' + (cab.abierta ? 'is-ok' : '') + '">'
        + (cab.abierta ? 'Abierta' : 'Cerrada') + '</span> · apertura ' + m(cab.apert) + ' · abrió ' + esc(cab.usu) : '') + '</h4>';
      return head + (movs.length
        ? '<div class="cat-scroll"><table class="cat-det"><thead><tr><th>Hora</th><th>Comprobante</th><th>Detalle</th><th>Usuario</th><th class="num">Ingreso</th>'
          + '<th class="num">Egreso</th><th class="num">Efectivo</th><th class="num">Cta. cte.</th><th class="num">Tarj./Cheq.</th></tr></thead><tbody>' + h
          + '</tbody><tfoot><tr><th colspan="4">' + movs.length + ' movimientos</th><th class="num">' + m(t.ing) + '</th><th class="num">' + m(t.egr)
          + '</th><th class="num">' + m(t.efe) + '</th><th class="num">' + m(t.cc) + '</th><th class="num">' + m(t.tarj) + '</th></tr></tfoot></table></div>'
        : '<p class="lit-empty">Sin movimientos.</p>');
    }).join('') + pie('caja');
  }

  function stock(d, k) {
    if (!d.items.length) return '<p class="lit-empty">' + (k === 'sin' ? 'No hay artículos sin stock.' : 'Nada bajo el mínimo.') + '</p>' + pie(k);
    return '<p class="lit-panel-hint">Solo artículos activos, que controlan stock y tienen mínimo cargado. Los kits no cuentan.</p>'
      + '<div class="cat-scroll"><table class="cat-det lit-stock"><thead><tr><th>Código</th><th>Artículo</th><th class="num">Exist.</th><th class="num">Mín.</th><th class="num">Faltan</th></tr></thead><tbody>'
      + d.items.map(function (r) {
          return '<tr' + (r.exist <= 0 ? ' class="is-out"' : '') + '><td>' + esc(r.cod) + '</td><td>' + esc(r.des) + '</td><td class="num">' + q(r.exist)
            + '</td><td class="num">' + q(r.smin) + '</td><td class="num">' + q(Math.max(r.smin - r.exist, 0)) + '</td></tr>';
        }).join('') + '</tbody><tfoot><tr><th colspan="5">' + d.items.length + ' artículos</th></tr></tfoot></table></div>' + pie(k);
  }

  function abrir(k, btn) {
    origen = btn || null;
    tit.textContent = TIT[k] || 'Detalle';
    body.innerHTML = '<p class="lit-empty">Cargando…</p>';
    modal.hidden = false;
    document.getElementById('homeDetX').focus();
    getJ(URL + encodeURIComponent(k)).then(function (d) {
      if (!d.ok) { body.innerHTML = '<p class="lit-empty">' + esc(d.error || 'No se pudo leer.') + '</p>'; return; }
      body.innerHTML = k === 'ventas' ? ventas(d) : (k === 'caja' ? caja(d) : stock(d, k));
      var first = body.querySelector('.lit-det-row');
      if (first) first.focus();
    }).catch(function () { body.innerHTML = '<p class="lit-empty">No se pudo leer el detalle.</p>'; });
  }
  function cerrar() { modal.hidden = true; body.innerHTML = ''; if (origen) origen.focus(); }

  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-det]');
    if (b) { abrir(b.getAttribute('data-det'), b); return; }
    if (e.target === modal || e.target.id === 'homeDetX') { cerrar(); return; }
    var tr = e.target.closest('.lit-det-row');
    if (tr && !e.target.closest('a')) verArts(tr);
  });
  document.addEventListener('keydown', function (e) {
    if (modal.hidden) return;
    if (e.key === 'Escape') { e.preventDefault(); cerrar(); return; }
    var tr = e.target.closest ? e.target.closest('.lit-det-row') : null;
    if (!tr) return;
    if (e.key === 'Enter') { e.preventDefault(); verArts(tr); }
    else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      var rows = Array.prototype.slice.call(body.querySelectorAll('.lit-det-row'));
      var i = rows.indexOf(tr) + (e.key === 'ArrowDown' ? 1 : -1);
      if (rows[i]) rows[i].focus();
    }
  });
})();
</script>
JS;
}

/** Sinónimos por pantalla para encontrarla aunque no se sepa el nombre del menú. */
function litoral_home_claves()
{
    return [
        'clientes' => 'cliente cuit dni razon social cuenta corriente deudor',
        'proveedores' => 'proveedor compras',
        'vendedores' => 'vendedor comision',
        'cobradores' => 'cobrador cobranza',
        'usuarios' => 'usuario login clave contraseña vendedor asignado',
        'perfiles' => 'permisos roles acceso',
        'empresa' => 'cuit razon social iva domicilio logo monotributo inscripto',
        'correo-envio' => 'mail email smtp envio pdf',
        'sucursales' => 'deposito local',
        'puntos-venta' => 'pv punto de venta electronica',
        'condiciones-venta' => 'contado cuenta corriente tarjeta cheque',
        'zonas' => 'zona',
        'tarjetas' => 'cuotas planes interes credito debito',
        'tasas-iva' => 'iva alicuota 21 10,5',
        'imp-arca' => 'minimo consumidor final identificar',
        'no-gravado' => 'exento',
        'regimenes' => 'percepcion iibb ingresos brutos municipal retencion',
        'dolar' => 'cotizacion usd moneda extranjera',
        'monedas' => 'usd pesos',
        'localidades' => 'ciudad codigo postal',
        'conceptos' => 'caja ingresos egresos',
        'tasas-interes' => 'mora recargo',
        'talonarios' => 'numeracion comprobante factura remito nota de credito tipo letra',
        'articulos-abm' => 'producto codigo precio costo stock minimo',
        'clasificacion' => 'rubro subrubro marca familia',
        'kits' => 'combo conjunto',
        'etiquetas' => 'etiqueta gondola a4 imprimir barras precio kit',
        'unidades' => 'unidad medida litros kilos',
        'listas' => 'lista precios margen mayorista',
        'listas-costos' => 'aumento costo porcentaje',
        'listas-precios' => 'aumento precio porcentaje',
        'listas-imprimir' => 'pdf impresion lista',
        'stock-ingreso' => 'entrada ajuste',
        'stock-egreso' => 'salida ajuste baja',
        'stock-sucursales' => 'transferencia traspaso',
        'stock-modifica' => 'corregir anular movimiento',
        'stock-cero' => 'inventario reset',
        'stock-control' => 'control toma inventario conteo apk autorizar diferencias',
        'stock-inf-mov' => 'informe',
        'stock-inf-exist' => 'informe inventario',
        'stock-inf-prov' => 'informe proveedor',
        'stock-inf-salida' => 'informe ventas',
        'fac-emitir' => 'factura venta vender cobrar fca fcb fcc nota de credito nc remito cae',
        'fac-registrar' => 'cargar comprobante manual cae existente',
        'fac-ver' => 'reimprimir pdf anular consultar historial nota de credito remitos',
        'certificado' => 'cert clave afip wsfe conexion',
        'iva-ventas-abm' => 'iva ventas alicuota ajuste corregir comprobante manual',
        'iva-ventas-libro' => 'libro iva ventas subdiario mensual periodo imprimir hojas',
        'iva-ventas-digital' => 'libro iva digital ventas arca afip txt cbte alicuotas importar exportar',
        'compras-carga' => 'compra factura proveedor nota de credito debito costo ingreso mercaderia cuenta corriente percepcion gasto',
        'compras-informe' => 'informe compras proveedor periodo saldo a pagar',
        'iva-compras-abm' => 'abm iva compras proveedores credito fiscal carga manual gastos servicios corregir',
        'iva-compras-libro' => 'libro iva compras proveedores credito fiscal imprimir hojas',
        'iva-compras-digital' => 'libro iva digital compras proveedores arca afip txt cbte alicuotas credito fiscal',
        'iva-perc-dgr' => 'archivo percepciones dgr iibb ingresos brutos misiones perc_dgr nc_dgr',
        'iva-ret-dgr' => 'archivo retenciones dgr iibb ingresos brutos misiones ret_dgr orden de pago certificado',
        'iva-perc-mun' => 'archivo percepcion municipal municipalidad posadas perc_pss',
        'iva-ret-mun' => 'archivo retencion municipal municipalidad posadas ret_pss orden de pago constancia',
        'caja-apertura' => 'abrir cerrar caja cierre rendir efectivo arqueo billetes faltante sobrante diferencia',
        'caja-mov' => 'movimiento manual gasto retiro rendicion caja central pase cheques transferencias comprobante',
        'caja-comprobantes' => 'comprobante reimprimir rendicion cierre caja pdf respaldo faltante sobrante',
        'parametros' => 'configuracion descuento maximo modificar precio controla stock',
        'bancos-tab' => 'banco bcra codigo cheques transferencias entidad',
        'bco-ctas' => 'cuenta bancaria banco cbu saldo transferencias acreditacion',
        'bco-che3' => 'cheque terceros cartera rechazado canjeado banco vencimiento',
        'bco-che3-inf' => 'informe cheques terceros cartera vencimientos',
        'mp-config' => 'mercado pago mercadopago token credenciales qr cajas sucursal',
        'mp-prueba' => 'mercado pago mercadopago cobro qr prueba devolver',
        'mp-validar' => 'mercado pago mercadopago numero operacion comprobante validar transferencia',
        'mp-movs' => 'mercado pago mercadopago movimientos pagos recibidos neto comision',
    ];
}

function litoral_home_buscador()
{
    $claves = litoral_home_claves();
    $mods = [];
    foreach (litoral_menu() as $secId => $sec) {
        foreach ($sec['items'] as $it) {
            $id = (string)($it['id'] ?? '');
            $mods[] = [
                'lbl' => (string)$it['label'],
                'sec' => (string)$sec['label'],
                'grp' => (string)($it['group'] ?? ''),
                'tags' => $claves[$id] ?? '',
                'href' => 'dashboardLitoral.php?menu=' . rawurlencode($secId) . '&item=' . rawurlencode($id),
            ];
        }
    }
    echo '<section class="lit-find" aria-label="Buscar módulo">';
    echo '<label class="lit-find-lbl" for="litFind">Buscar módulo</label>';
    echo '<input id="litFind" type="search" autocomplete="off" autofocus placeholder="Escribí qué querés hacer: factura, cliente, percepción, stock…">';
    echo '<ul id="litFindRes" class="lit-find-res" role="listbox" hidden></ul>';
    echo '</section>';
    echo '<script>window.LIT_MODS = ' . json_encode($mods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var inp = document.getElementById('litFind'), ul = document.getElementById('litFindRes');
  if (!inp || !ul) return;
  var norm = function (s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); };
  var mods = (window.LIT_MODS || []).map(function (m) {
    m.nLbl = norm(m.lbl); m.nAll = norm([m.lbl, m.grp, m.sec, m.tags].join(' '));
    return m;
  });
  var hits = [], sel = 0;
  function pintar() {
    var q = norm(inp.value).trim();
    if (!q) { ul.hidden = true; ul.innerHTML = ''; hits = []; return; }
    var ws = q.split(/\s+/);
    hits = mods.filter(function (m) { return ws.every(function (w) { return m.nAll.indexOf(w) >= 0; }); })
      .sort(function (a, b) {
        var pa = a.nLbl.indexOf(q) === 0 ? 0 : (a.nLbl.indexOf(q) > 0 ? 1 : 2);
        var pb = b.nLbl.indexOf(q) === 0 ? 0 : (b.nLbl.indexOf(q) > 0 ? 1 : 2);
        return pa - pb || a.lbl.localeCompare(b.lbl);
      });
    sel = 0;
    ul.hidden = false;
    ul.innerHTML = hits.length
      ? hits.map(function (m, i) {
          return '<li role="option"' + (i === sel ? ' class="is-sel" aria-selected="true"' : '') + '><a href="' + esc(m.href) + '">'
            + '<strong>' + esc(m.lbl) + '</strong><span>' + esc(m.sec + (m.grp ? ' › ' + m.grp : '')) + '</span></a></li>';
        }).join('')
      : '<li class="lit-find-none">No encontré ningún módulo con «' + esc(inp.value.trim()) + '».</li>';
  }
  function marcar() {
    Array.prototype.forEach.call(ul.querySelectorAll('li[role=option]'), function (li, i) {
      li.classList.toggle('is-sel', i === sel);
      li.setAttribute('aria-selected', i === sel ? 'true' : 'false');
      if (i === sel) li.scrollIntoView({ block: 'nearest' });
    });
  }
  inp.addEventListener('input', pintar);
  inp.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown' && hits.length) { e.preventDefault(); sel = (sel + 1) % hits.length; marcar(); }
    else if (e.key === 'ArrowUp' && hits.length) { e.preventDefault(); sel = (sel - 1 + hits.length) % hits.length; marcar(); }
    else if (e.key === 'Enter' && hits[sel]) { e.preventDefault(); location.href = hits[sel].href; }
    else if (e.key === 'Escape') { inp.value = ''; pintar(); }
  });
})();
</script>
JS;
}

function litoral_sim_home($usuario)
{
    $pdo = litoral_db();
    $d = litoral_home_data($pdo);
    $cajaLbl = ['sin' => 'Sin caja', 'abierta' => 'Abierta', 'cerrada' => 'Cerrada'][$d['caja_estado']];
    $cajaSub = $d['caja_estado'] === 'sin'
        ? 'No hay apertura de hoy'
        : ('Apertura ' . litoral_home_money($d['caja_apert']));
    if ($d['caja_n'] > 0) {
        $cajaSub .= ' · ' . litoral_home_int($d['caja_n']) . ' mov.';
    }
    $cajaWarn = $d['caja_estado'] === 'sin';
    $info = null;
    if ($pdo && function_exists('litoral_cj_info')) {
        try {
            $info = litoral_cj_info($pdo);
        } catch (Throwable $e) {
            $info = null;
        }
    }
    if ($info && $info['rel']) {
        $cab = $info['cab'];
        $tot = $info['tot'] ?? ['n' => 0];
        $cajaLbl = $cab ? 'Abierta' : 'Cerrada';
        $cajaSub = $info['rel']['nom'] . ($cab ? ' Nº ' . $cab['num'] . ' · Apertura ' . litoral_home_money($cab['apert']) : ' · sin abrir hoy');
        if (($tot['n'] ?? 0) > 0) {
            $cajaSub .= ' · ' . litoral_home_int($tot['n']) . ' mov.';
        }
        $cajaWarn = !$cab;
    } elseif ($info) {
        $cajaSub = 'Tu usuario no tiene caja asignada';
    }

    $vtaSub = $d['ventas_n'] === 0
        ? 'Sin comprobantes de hoy'
        : (litoral_home_int($d['ventas_n']) . ' comprobantes');
    if ($d['ventas_anul'] > 0) {
        $vtaSub .= ' · ' . litoral_home_int($d['ventas_anul']) . ' anulados';
    }
    $scope = $d['scope'] ?? null;
    if ($scope !== null && $scope !== '') {
        $vtaSub .= ' · ' . $scope;
    }

    litoral_home_buscador();

    $obj = $d['obj_dia'];
    $pct = static function ($v) use ($obj) {
        return (string)round($v / $obj * 100) . ' % del objetivo';
    };
    if ($obj > 0) {
        $vtaSub .= ' · ' . $pct($d['ventas_neto']);
    }
    $prom = $d['mes_dias'] > 0 ? $d['mes_neto'] / $d['mes_dias'] : 0.0;
    $mesSub = $d['mes_n'] === 0 ? 'Sin comprobantes este mes'
        : litoral_home_int($d['mes_n']) . ' comprobantes en ' . litoral_home_int($d['mes_dias']) . ($d['mes_dias'] === 1 ? ' día' : ' días') . ' con ventas';
    $promSub = $d['mes_dias'] > 0
        ? number_format($d['mes_n'] / $d['mes_dias'], 1, ',', '.') . ' comprobantes por día'
        : 'Todavía no hay ventas este mes';
    if ($obj > 0) {
        $promSub .= ' · objetivo ' . litoral_home_money($obj) . ($d['mes_dias'] > 0 ? ' (' . $pct($prom) . ')' : '');
    }

    echo '<section class="lit-kpis" aria-label="Indicadores del día">';
    litoral_home_kpi('Ventas del día', litoral_home_money($d['ventas_neto']), $vtaSub, false, 'ventas');
    litoral_home_kpi('Ventas del mes', litoral_home_money($d['mes_neto']), $mesSub);
    litoral_home_kpi('Promedio por día', litoral_home_money($prom), $promSub, $obj > 0 && $d['mes_dias'] > 0 && $prom < $obj);
    litoral_home_kpi('Caja', $cajaLbl, $cajaSub, $cajaWarn, 'caja');
    litoral_home_kpi('Bajo stock', litoral_home_int($d['bajo_n']), 'Existencia ≤ mínimo', $d['bajo_n'] > 0, 'bajo');
    litoral_home_kpi('Sin stock', litoral_home_int($d['sin_n']), 'Existencia en cero o menos', $d['sin_n'] > 0, 'sin');
    echo '</section>';
    litoral_home_det_modal();

    echo '<div class="lit-board">';

    echo '<section class="lit-panel">';
    echo '<h2>Caja y cobros</h2>';
    echo '<p class="lit-panel-hint">' . ($scope === null
        ? 'Movimientos de hoy de todas las cajas. Si no hay caja, los cobros salen de las ventas.'
        : ($scope === '' ? 'Tu usuario no tiene caja asignada (Cajas › ABM Cajas).' : 'Movimientos de hoy de ' . coscal_h($scope) . '.')) . '</p>';
    echo '<dl class="lit-dl">';
    echo '<div><dt>Efectivo</dt><dd>' . coscal_h(litoral_home_money($d['efe'])) . '</dd></div>';
    echo '<div><dt>Tarjeta</dt><dd>' . coscal_h(litoral_home_money($d['tarj'])) . '</dd></div>';
    $pdoP = litoral_db();
    if (!$pdoP || litoral_plan_completo($pdoP)) {
        echo '<div><dt>Cuenta corriente</dt><dd>' . coscal_h(litoral_home_money($d['cc'])) . '</dd></div>';
    }
    echo '<div><dt>Cheques</dt><dd>' . coscal_h(litoral_home_money($d['cheq'])) . '</dd></div>';
    echo '<div><dt>Transferencias</dt><dd>' . coscal_h(litoral_home_money($d['trf'])) . '</dd></div>';
    if ($d['mp'] !== null) {
        echo '<div><dt>· por Mercado Pago</dt><dd>' . coscal_h(litoral_home_money($d['mp']['imp']))
            . ($d['mp']['n'] ? ' <small>(' . coscal_h(litoral_home_int($d['mp']['n'])) . ')</small>' : '') . '</dd></div>';
    }
    echo '<div><dt>Ingresos caja</dt><dd>' . coscal_h(litoral_home_money($d['caja_ing'])) . '</dd></div>';
    echo '<div><dt>Egresos caja</dt><dd>' . coscal_h(litoral_home_money($d['caja_egr'])) . '</dd></div>';
    echo '</dl>';
    echo '<p class="lit-panel-hint">Stock del día: ' . coscal_h(litoral_home_int($d['mov_n'])) . ' movimientos · entra '
        . coscal_h(number_format($d['mov_ing'], 2, ',', '.')) . ' · sale '
        . coscal_h(number_format($d['mov_egr'], 2, ',', '.')) . '.</p>';
    echo '</section>';

    echo '<section class="lit-panel">';
    echo '<div class="lit-panel-head">';
    echo '<h2>Artículos bajo mínimo</h2>';
    echo '<a class="back-link" href="dashboardLitoral.php?menu=articulos&amp;item=articulos-abm">Ir a artículos</a>';
    echo '</div>';
    if (!$d['bajo']) {
        echo '<p class="lit-empty">Nada bajo el mínimo (solo se listan los que tienen stock mínimo cargado).</p>';
    } else {
        echo '<div class="cat-scroll"><table class="cat-det lit-stock">';
        echo '<thead><tr><th>Código</th><th>Artículo</th><th class="num">Exist.</th><th class="num">Mín.</th></tr></thead><tbody>';
        foreach ($d['bajo'] as $r) {
            $cls = $r['exist'] <= 0 ? ' class="is-out"' : '';
            echo '<tr' . $cls . '><td>' . coscal_h($r['codigo']) . '</td><td>' . coscal_h($r['nom']) . '</td>';
            echo '<td class="num">' . coscal_h(number_format($r['exist'], 2, ',', '.')) . '</td>';
            echo '<td class="num">' . coscal_h(number_format($r['smin'], 2, ',', '.')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($d['bajo_n'] > count($d['bajo'])) {
            echo '<p class="lit-panel-hint">Mostrando los 8 más críticos de ' . coscal_h(litoral_home_int($d['bajo_n'])) . '.';
            if (litoral_perm_puede('stock-inf-exist')) {
                echo ' <button type="button" class="link-btn" data-det="bajo">Ver todos</button>';
            }
            echo '</p>';
        }
    }
    echo '</section>';

    if (litoral_perm_puede('bco-che3')) {
        echo '<section class="lit-panel">';
        echo '<div class="lit-panel-head">';
        echo '<h2>Cheques de terceros por vencer</h2>';
        echo '<a class="back-link" href="dashboardLitoral.php?menu=bancos&amp;item=bco-che3">Ir a la cartera</a>';
        echo '</div>';
        if (!$d['che3']) {
            echo '<p class="lit-empty lit-empty-rojo">No hay cheques en cartera que venzan en los próximos 5 días.</p>';
        } else {
            $tot = 0.0;
            echo '<div class="cat-scroll"><table class="cat-det lit-stock">';
            echo '<thead><tr><th>Vence</th><th>Banco · Nº</th><th>Cliente</th><th class="num">Importe</th></tr></thead><tbody>';
            foreach ($d['che3'] as $r) {
                $tot += $r['imp'];
                $cuando = $r['dias'] < 0 ? 'vencido hace ' . (-$r['dias']) . ' d' : ($r['dias'] === 0 ? 'hoy' : ($r['dias'] === 1 ? 'mañana' : 'en ' . $r['dias'] . ' días'));
                echo '<tr' . ($r['dias'] <= 0 ? ' class="is-out"' : '') . '><td>' . coscal_h(date('d/m', strtotime($r['vto']))) . ' <small>' . coscal_h($cuando) . '</small></td>';
                echo '<td>' . coscal_h($r['bco'] . ' · ' . $r['nro']) . '</td><td>' . coscal_h($r['cli']) . '</td>';
                echo '<td class="num">' . coscal_h(litoral_home_money($r['imp'])) . '</td></tr>';
            }
            echo '</tbody><tfoot><tr><td colspan="3">' . coscal_h(litoral_home_int(count($d['che3']))) . ' cheques</td><td class="num">' . coscal_h(litoral_home_money($tot)) . '</td></tr></tfoot></table></div>';
            echo '<p class="lit-panel-hint">En cartera, que vencen hasta dentro de 5 días. En rojo los que vencen hoy o ya vencieron sin depositar (hasta 30 días atrás, que todavía se pueden cobrar).</p>';
        }
        echo '</section>';
    }

    echo '</div>';
}
