<?php

// Compras a proveedores (Visual frm_compras + frm_inf_compras).
// Un comprobante del proveedor graba de una vez: compras (cabecera), lit_compras_det (renglones, tabla web), CtaCteP (si va a cuenta
// corriente: después se paga con orden de pago), IvaComprasDet (lo que leen el Libro IVA Compras y el Digital), mov_stock / stock_art
// y, si se pide, el costo de los artículos con sus listas de precios recalculadas.

const LITORAL_CPR_TASAS = [21.0, 10.5, 27.0];
/** Tipos ARCA de factura (los únicos que actualizan costos). */
const LITORAL_CPR_FC_AFIP = [1, 6, 11];

function litoral_cpr_items()
{
    return ['compras-carga', 'compras-informe'];
}

function litoral_cpr_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'lit_compras_det')) {
        $pdo->exec("CREATE TABLE lit_compras_det (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_compras_det PRIMARY KEY,
            id_compra bigint NOT NULL,
            renglon int NOT NULL,
            art_cod varchar(40) NULL,
            descripcion varchar(150) NULL,
            cantidad float NOT NULL CONSTRAINT DF_lit_compras_det_cant DEFAULT 0,
            costo float NOT NULL CONSTRAINT DF_lit_compras_det_costo DEFAULT 0,
            bonif float NOT NULL CONSTRAINT DF_lit_compras_det_bonif DEFAULT 0,
            tasa float NOT NULL CONSTRAINT DF_lit_compras_det_tasa DEFAULT 0,
            neto float NOT NULL CONSTRAINT DF_lit_compras_det_neto DEFAULT 0,
            iva float NOT NULL CONSTRAINT DF_lit_compras_det_iva DEFAULT 0
        )");
        $pdo->exec('CREATE INDEX IX_lit_compras_det_compra ON lit_compras_det (id_compra)');
    }
    $ok = true;
}

function litoral_cpr_r2($v)
{
    return round((float)$v + 0.0, 2);
}

function litoral_cpr_num($v)
{
    if (is_int($v) || is_float($v)) {
        return (float)$v;
    }
    $s = trim((string)$v);
    if ($s === '') {
        return 0.0;
    }
    if (strpos($s, ',') !== false) {
        $s = str_replace(['.', ','], ['', '.'], $s);
    }
    return is_numeric($s) ? (float)$s : 0.0;
}

function litoral_cpr_tals(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc, '')) AS des, RTRIM(tal_Letra) AS letra, TRY_CAST(cod_tipo_afip AS int) AS afip
        FROM Talonarios WHERE suc_cod = " . (int)LITORAL_FE_SUC . " AND TRY_CAST(cod_tipo_afip AS int) IN (1, 2, 3, 6, 7, 8, 11, 12, 13) ORDER BY tal_Cod") as $r) {
        $afip = (int)$r['afip'];
        $out[$r['cod']] = [
            'cod' => $r['cod'],
            'des' => $r['des'],
            'letra' => strtoupper($r['letra']),
            'nc' => in_array($afip, LITORAL_IVA_NC_AFIP, true),
            'fc' => in_array($afip, LITORAL_CPR_FC_AFIP, true),
            'tipo' => in_array($afip, LITORAL_IVA_NC_AFIP, true) ? 'Nota de crédito' : (in_array($afip, LITORAL_CPR_FC_AFIP, true) ? 'Factura' : 'Nota de débito'),
        ];
    }
    return $out;
}

function litoral_cpr_dias_cc(PDO $pdo)
{
    $d = $pdo->query("SELECT TOP 1 dias_vto FROM condvta WHERE UPPER(descripcion) LIKE 'CUENTA CORRIENTE%' ORDER BY codigo")->fetchColumn();
    return $d !== false && (int)$d > 0 ? (int)$d : 30;
}

function litoral_cpr_prov(PDO $pdo, $cod)
{
    $cod = preg_replace('/\D+/', '', (string)$cod);
    if ($cod === '') {
        return null;
    }
    $st = $pdo->prepare("SELECT p.pro_Cod, RTRIM(ISNULL(p.pro_RazSoc, '')) AS nom, REPLACE(RTRIM(ISNULL(p.pro_CUIT, '')), '-', '') AS cuit,
            RTRIM(ISNULL(p.prosiv_Cod, '')) AS siv, RTRIM(ISNULL(s.siv_Desc, '')) AS siv_des,
            (SELECT ISNULL(SUM(ISaldo), 0) FROM CtaCteP WHERE ccpro_Cod = p.pro_Cod) AS deuda,
            (SELECT ISNULL(SUM(falta_aplicar), 0) FROM CtaCteP WHERE ccpro_Cod = p.pro_Cod) AS favor
        FROM proveedor p LEFT JOIN SitIVA s ON RTRIM(s.siv_Cod) = RTRIM(p.prosiv_Cod)
        WHERE p.pro_Cod = ?");
    $st->execute([(int)$cod]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    return [
        'cod' => (string)(int)$r['pro_Cod'],
        'nom' => litoral_tab_str($r['nom']),
        'cuit' => preg_replace('/\D+/', '', (string)$r['cuit']),
        'siv' => litoral_tab_str($r['siv']),
        'sivDes' => litoral_tab_str($r['siv_des']),
        'deuda' => litoral_cpr_r2($r['deuda']),
        'favor' => litoral_cpr_r2($r['favor']),
        // RI recibe A; monotributo y exento emiten C.
        'talSug' => litoral_tab_str($r['siv']) === '1' ? 'FCA' : 'FCC',
    ];
}

function litoral_cpr_prov_buscar(PDO $pdo, $q)
{
    $sql = "SELECT TOP 30 pro_Cod, RTRIM(ISNULL(pro_RazSoc, '')) AS nom, RTRIM(ISNULL(pro_CUIT, '')) AS cuit FROM proveedor";
    $args = [];
    if ($q !== '') {
        $sql .= ' WHERE pro_RazSoc LIKE ? OR pro_nom LIKE ? OR pro_CUIT LIKE ? OR CAST(pro_Cod AS varchar(20)) = ?';
        $like = '%' . $q . '%';
        $args = [$like, $like, $like, $q];
    }
    $st = $pdo->prepare($sql . ' ORDER BY pro_RazSoc');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['codigo' => (string)(int)$r['pro_Cod'], 'nombre' => litoral_tab_str($r['nom']), 'extra' => 'CUIT ' . litoral_tab_str($r['cuit'])];
    }
    return $out;
}

/** Regímenes de percepción (prg = 1) para "Regímenes especiales", como el buscador del Visual (bregimenes). */
function litoral_cpr_regs(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(codigo) AS cod, RTRIM(ISNULL(articulo, '')) AS art, RTRIM(ISNULL(descripcion, '')) AS des
        FROM regimenes WHERE ISNULL(prg, 0) = 1 ORDER BY codigo, articulo") as $r) {
        $out[] = ['cod' => strtoupper($r['cod']), 'art' => $r['art'], 'des' => litoral_tab_str($r['des'])];
    }
    return $out;
}

function litoral_cpr_art_buscar(PDO $pdo, $q)
{
    $cod = 'LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))';
    $sql = 'SELECT TOP 40 ' . $cod . ' AS codigo, RTRIM(ISNULL(a.Descripcion, \'\')) AS nombre, ISNULL(a.Costo, 0) AS costo, s.stock_actual
        FROM Articulos a
        LEFT JOIN stock_art s ON s.suc_cod = ? AND s.art_cod = ' . $cod . '
        WHERE ISNULL(a.Kit, \'N\') <> \'S\' AND ISNULL(a.Activo, \'S\') <> \'N\'
          AND NOT EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $cod . ')';
    $args = [(int)LITORAL_FE_SUC];
    if ($q !== '') {
        $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(a.CodigoB, \'\') LIKE ?)';
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like);
    }
    $st = $pdo->prepare($sql . ' ORDER BY a.Descripcion');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'codigo' => litoral_tab_str($r['codigo']),
            'nombre' => litoral_tab_str($r['nombre']),
            'extra' => 'Costo $ ' . number_format((float)$r['costo'], 2, ',', '.') . ' · Stock ' . litoral_num_corto($r['stock_actual'] ?? 0),
        ];
    }
    return $out;
}

function litoral_cpr_art(PDO $pdo, $cod)
{
    $a = litoral_kit_art($pdo, $cod);
    if (!$a) {
        return null;
    }
    $ngs = litoral_nograv_lista($pdo, true);
    $st = $pdo->prepare('SELECT TOP 1 ISNULL(TaIva, 0) AS ta, ISNULL(noGrav_Cod, 0) AS ng FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $st->execute([$a['codigo']]);
    $x = $st->fetch();
    $st->closeCursor();
    $ta = (int)($x['ta'] ?? 0);
    $ng = $ngs[(int)($x['ng'] ?? 0)] ?? null;
    $s = litoral_stock_get($pdo, $a['codigo'], LITORAL_FE_SUC);
    return [
        'codigo' => $a['codigo'],
        'nombre' => $a['nombre'],
        'costo' => litoral_cpr_r2(litoral_cpr_num($a['costo'])),
        'tasa' => (float)(litoral_fe_tasas($pdo)[$ta] ?? 0),
        'ng' => $ng,
        'stock' => litoral_num_corto($s ? $s['actual'] : 0),
        'umed' => litoral_stm_umed($pdo, $a['codigo']),
        'kit' => $a['kit'],
        'baja' => $a['baja'],
        'nostock' => $a['nostock'],
        'serie' => litoral_serie_usa($pdo, $a['codigo']),
    ];
}

function litoral_cpr_nro_txt($pv, $nro)
{
    return str_pad((string)(int)$pv, 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)(int)$nro, 8, '0', STR_PAD_LEFT);
}

/** Compra ya cargada: mismo proveedor + talonario + letra + PV + número (también en IVA Compras por CUIT). */
function litoral_cpr_existe(PDO $pdo, $proCod, $tal, $letra, $pv, $nro, $cuit, $lock = false)
{
    $st = $pdo->prepare('SELECT TOP 1 id FROM compras' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . '
        WHERE pro_Cod = ? AND RTRIM(tal_cod) = ? AND RTRIM(Letra) = ? AND RTRIM(pvta) = ? AND RTRIM(Nro) = ?');
    $st->execute([(int)$proCod, $tal, $letra, str_pad((string)(int)$pv, 4, '0', STR_PAD_LEFT), str_pad((string)(int)$nro, 8, '0', STR_PAD_LEFT)]);
    $id = $st->fetchColumn();
    $st->closeCursor();
    if ($id !== false) {
        return 'Ese comprobante ya está cargado en Compras.';
    }
    if ($cuit !== '' && litoral_ivac_existe($pdo, $tal, $letra, litoral_cpr_nro_txt($pv, $nro), $cuit)) {
        return 'Ese comprobante ya figura en IVA Compras (cargado a mano en el ABM). Quitalo de ahí o cargalo solo en Compras.';
    }
    return '';
}

/**
 * Valida y calcula todo del lado del servidor (no se confía en los importes del navegador, salvo el IVA por alícuota que se puede
 * ajustar por redondeo del proveedor dentro de una tolerancia).
 */
function litoral_cpr_calc(PDO $pdo, array $v)
{
    $prov = litoral_cpr_prov($pdo, $v['pro'] ?? '');
    if (!$prov) {
        throw new DomainException('Elegí el proveedor.');
    }
    if (strlen($prov['cuit']) !== 11 || (function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($prov['cuit']))) {
        throw new DomainException('El proveedor ' . $prov['nom'] . ' no tiene un CUIT válido: corregilo en Tablas Generales › Proveedores.');
    }
    $tals = litoral_cpr_tals($pdo);
    $tal = strtoupper(trim((string)($v['tal'] ?? '')));
    if (!isset($tals[$tal])) {
        throw new DomainException('Elegí el tipo de comprobante.');
    }
    $t = $tals[$tal];
    $letra = $t['letra'];
    $discr = $letra === 'A' || $letra === 'M';
    $sg = $t['nc'] ? -1 : 1;
    $pv = preg_replace('/\D+/', '', (string)($v['pv'] ?? ''));
    $nro = preg_replace('/\D+/', '', (string)($v['nro'] ?? ''));
    if ($pv === '' || (int)$pv < 1 || (int)$pv > 9999) {
        throw new DomainException('El punto de venta va de 1 a 9999.');
    }
    if ($nro === '' || (int)$nro < 1 || strlen(ltrim($nro, '0')) > 8) {
        throw new DomainException('El número va de 1 a 99999999.');
    }
    $fecha = litoral_iva_fecha($v['fecha'] ?? '', 'la fecha del comprobante');
    if ($fecha > date('Y-m-d')) {
        throw new DomainException('La fecha del comprobante no puede ser posterior a hoy.');
    }
    $mes = preg_replace('/\D+/', '', (string)($v['mes'] ?? ''));
    if (!preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $mes)) {
        throw new DomainException('Elegí el período del IVA.');
    }
    if ($mes < date('Ym', strtotime($fecha))) {
        throw new DomainException('El período del IVA no puede ser anterior al mes del comprobante.');
    }
    $ctacte = !empty($v['ctacte']) && litoral_plan_completo($pdo);
    $vto = null;
    if ($ctacte) {
        $vto = litoral_iva_fecha($v['vto'] ?? '', 'el vencimiento');
        if ($vto < $fecha) {
            throw new DomainException('El vencimiento no puede ser anterior a la fecha del comprobante.');
        }
    }

    $lineas = [];
    $porTasa = [];
    $exento = 0.0;
    $ngPide = [];
    foreach ((array)($v['arts'] ?? []) as $d) {
        $a = litoral_cpr_art($pdo, $d['codigo'] ?? '');
        if (!$a) {
            throw new DomainException('El artículo ' . ($d['codigo'] ?? '') . ' no existe.');
        }
        if ($a['baja']) {
            throw new DomainException('El artículo ' . $a['codigo'] . ' no está activo.');
        }
        if ($a['kit']) {
            throw new DomainException('El artículo ' . $a['codigo'] . ' es un kit: se compran sus componentes.');
        }
        $cant = round(litoral_cpr_num($d['cant'] ?? 0), 4);
        $costo = round(litoral_cpr_num($d['costo'] ?? 0), 4);
        $bonif = round(litoral_cpr_num($d['bonif'] ?? 0), 2);
        if ($cant <= 0) {
            throw new DomainException('La cantidad de ' . $a['codigo'] . ' tiene que ser mayor a cero.');
        }
        if ($costo < 0) {
            throw new DomainException('El costo de ' . $a['codigo'] . ' no puede ser negativo.');
        }
        if ($bonif < 0 || $bonif >= 100) {
            throw new DomainException('La bonificación de ' . $a['codigo'] . ' va de 0 a 99,99 %.');
        }
        $tasa = $discr ? (float)$a['tasa'] : 0.0;
        if ($discr && $tasa > 0 && !in_array($tasa, LITORAL_CPR_TASAS, true)) {
            throw new DomainException('El artículo ' . $a['codigo'] . ' tiene IVA ' . litoral_iva_tasa_txt($tasa) . ' %: esta pantalla maneja 21, 10,5 y 27 %.');
        }
        $neto = litoral_cpr_r2($cant * $costo * (1 - $bonif / 100));
        $series = !empty($v['stock']) && !$a['nostock'] ? litoral_serie_check($pdo, $a['codigo'], $cant, $d['series'] ?? [], $a['nombre']) : [];
        $lineas[] = ['art' => $a, 'cant' => $cant, 'costo' => $costo, 'bonif' => $bonif, 'tasa' => $tasa, 'neto' => $neto, 'iva' => 0.0, 'op' => 'C', 'series' => $series];
        if ($a['ng']) {
            $ngPide[$a['ng']['cod']] = $a['ng'];
        }
        if ($tasa > 0) {
            $porTasa[litoral_iva_tasa_txt($tasa)] = ($porTasa[litoral_iva_tasa_txt($tasa)] ?? 0) + $neto;
        } else {
            $exento += $neto;
        }
    }
    $otros = (array)($v['otros'] ?? []);
    if ($discr) {
        foreach (LITORAL_CPR_TASAS as $tt) {
            $k = litoral_iva_tasa_txt($tt);
            $o = litoral_cpr_r2(litoral_cpr_num($otros[$k] ?? 0));
            if ($o < 0) {
                throw new DomainException('Los importes van en positivo (la nota de crédito resta sola).');
            }
            if ($o > 0) {
                $lineas[] = ['art' => null, 'cant' => 1, 'costo' => $o, 'bonif' => 0, 'tasa' => $tt, 'neto' => $o, 'iva' => 0.0, 'op' => 'G'];
                $porTasa[$k] = ($porTasa[$k] ?? 0) + $o;
            }
        }
    } else {
        $o = litoral_cpr_r2(array_sum(array_map('litoral_cpr_num', $otros)));
        if ($o < 0) {
            throw new DomainException('Los importes van en positivo (la nota de crédito resta sola).');
        }
        if ($o > 0) {
            $lineas[] = ['art' => null, 'cant' => 1, 'costo' => $o, 'bonif' => 0, 'tasa' => 0.0, 'neto' => $o, 'iva' => 0.0, 'op' => 'G'];
            $exento += $o;
        }
    }

    // IVA por alícuota: el del comprobante (si lo ajustaron) o el calculado; se reparte por renglón y el último absorbe el redondeo.
    $ivaIn = (array)($v['iva'] ?? []);
    $alic = [];
    foreach ($porTasa as $k => $neto) {
        $k = (string)$k;
        $neto = litoral_cpr_r2($neto);
        $calc = litoral_cpr_r2($neto * (float)$k / 100);
        $dado = isset($ivaIn[$k]) && trim((string)$ivaIn[$k]) !== '' ? litoral_cpr_r2(litoral_cpr_num($ivaIn[$k])) : $calc;
        if (abs($dado - $calc) > max(1.0, $calc * 0.01)) {
            throw new DomainException('El IVA ' . str_replace('.', ',', $k) . ' % ($ ' . number_format($dado, 2, ',', '.') . ') no corresponde al neto: debería rondar $ '
                . number_format($calc, 2, ',', '.') . '.');
        }
        $alic[$k] = ['tasa' => (float)$k, 'neto' => $neto, 'iva' => $dado];
        $ult = null;
        $suma = 0.0;
        foreach ($lineas as $i => $l) {
            if ($l['tasa'] > 0 && litoral_iva_tasa_txt($l['tasa']) === $k) {
                $lineas[$i]['iva'] = litoral_cpr_r2($l['neto'] * $l['tasa'] / 100);
                $suma += $lineas[$i]['iva'];
                $ult = $i;
            }
        }
        if ($ult !== null) {
            $lineas[$ult]['iva'] = litoral_cpr_r2($lineas[$ult]['iva'] + $dado - $suma);
        }
    }
    krsort($alic, SORT_NUMERIC);

    $m = [];
    foreach (['exento', 'nograv', 'piva', 'pdgr', 'pmun', 'pnac'] as $k) {
        $m[$k] = litoral_cpr_r2(litoral_cpr_num($v[$k] ?? 0));
        if ($m[$k] < 0) {
            throw new DomainException('Los importes van en positivo (la nota de crédito resta sola).');
        }
    }
    $exentoArt = litoral_cpr_r2($exento);
    $netoGrav = litoral_cpr_r2(array_sum(array_column($alic, 'neto')));
    $iva = litoral_cpr_r2(array_sum(array_column($alic, 'iva')));

    $regs = [];
    if (!empty($v['regs'])) {
        $cat = [];
        foreach (litoral_cpr_regs($pdo) as $r) {
            $cat[$r['cod'] . '|' . $r['art']] = $r;
        }
        foreach ((array)$v['regs'] as $r) {
            $k = strtoupper(trim((string)($r['cod'] ?? ''))) . '|' . trim((string)($r['art'] ?? ''));
            if (!isset($cat[$k])) {
                throw new DomainException('El régimen ' . str_replace('|', ' ', $k) . ' no existe en Regímenes (percepciones).');
            }
            $imp = litoral_cpr_r2(litoral_cpr_num($r['imp'] ?? 0));
            $base = litoral_cpr_r2(litoral_cpr_num($r['base'] ?? 0));
            if ($imp <= 0 || $base < 0) {
                throw new DomainException('Régimen ' . $cat[$k]['cod'] . ': el importe tiene que ser mayor a cero y la base no puede ser negativa.');
            }
            $regs[] = ['cod' => $cat[$k]['cod'], 'art' => $cat[$k]['art'], 'imp' => $imp, 'base' => $base];
        }
    }
    // Conceptos no gravados de los artículos (impuestos internos, etc.): el importe sale de la factura y es obligatorio.
    $ngIn = (array)($v['ngs'] ?? []);
    $ngs = [];
    foreach ($ngPide as $cod => $n) {
        $imp = litoral_cpr_r2(litoral_cpr_num($ngIn[$cod] ?? 0));
        if ($imp <= 0) {
            throw new DomainException('La factura trae artículos con el concepto no gravado ' . $cod . ' · ' . $n['des'] . ': cargá su importe.');
        }
        $ngs[] = ['cod' => $cod, 'des' => $n['des'], 'imp' => $imp, 'interno' => $n['interno']];
    }
    $nogArt = litoral_cpr_r2(array_sum(array_column($ngs, 'imp')));
    $total = litoral_cpr_r2($netoGrav + $iva + $exentoArt + $nogArt + array_sum($m) + array_sum(array_column($regs, 'imp')));
    if ($total <= 0) {
        throw new DomainException('Cargá al menos un artículo o un importe.');
    }
    return [
        'prov' => $prov, 't' => $t, 'tal' => $tal, 'letra' => $letra, 'discr' => $discr, 'sg' => $sg,
        'pv' => str_pad((string)(int)$pv, 4, '0', STR_PAD_LEFT), 'nro' => str_pad((string)(int)$nro, 8, '0', STR_PAD_LEFT),
        'fecha' => $fecha, 'mes' => $mes, 'ctacte' => $ctacte, 'vto' => $vto,
        'stock' => !empty($v['stock']), 'costos' => !empty($v['costos']) && $t['fc'],
        'obs' => mb_substr(trim((string)($v['obs'] ?? '')), 0, 500),
        'lineas' => $lineas, 'alic' => $alic, 'exentoArt' => $exentoArt, 'nogArt' => $nogArt, 'ngs' => $ngs, 'm' => $m, 'regs' => $regs,
        'netoGrav' => $netoGrav, 'iva' => $iva, 'total' => $total,
    ];
}

function litoral_cpr_grabar(PDO $pdo, array $v)
{
    litoral_cpr_ensure($pdo);
    $c = litoral_cpr_calc($pdo, $v);
    $p = $c['prov'];
    $sg = $c['sg'];
    $nroTxt = $c['pv'] . '-' . $c['nro'];
    $kardexNro = $c['letra'] . $nroTxt;
    $hoy = date('Y-m-d');
    $actualizados = 0;

    $pdo->beginTransaction();
    try {
        $dup = litoral_cpr_existe($pdo, $p['cod'], $c['tal'], $c['letra'], $c['pv'], $c['nro'], $p['cuit'], true);
        if ($dup !== '') {
            throw new DomainException($dup . ' (' . $c['tal'] . ' ' . $nroTxt . ' de ' . $p['nom'] . ')');
        }
        $st = $pdo->prepare('INSERT INTO compras (fec_carga, fec_fact, fec_llegada, fec_vto, pro_Cod, tal_cod, Letra, pvta, Nro, total, descuento, cobrada, fecha_cobro, cuotas, notas)
            OUTPUT INSERTED.id VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 1, ?)');
        $st->execute([$c['fecha'], $c['fecha'], $hoy, $c['vto'] ?? $c['fecha'], (int)$p['cod'], $c['tal'], $c['letra'], $c['pv'], $c['nro'], $sg * $c['total'],
            $c['ctacte'] ? 0 : 1, $c['ctacte'] ? null : $c['fecha'], $c['obs'] !== '' ? $c['obs'] : null]);
        $id = (int)$st->fetchColumn();
        $st->closeCursor();

        $insD = $pdo->prepare('INSERT INTO lit_compras_det (id_compra, renglon, art_cod, descripcion, cantidad, costo, bonif, tasa, neto, iva) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($c['lineas'] as $i => $l) {
            $des = $l['art'] ? $l['art']['nombre'] : ($c['discr'] ? 'Otros conceptos ' . str_replace('.', ',', litoral_iva_tasa_txt($l['tasa'])) . ' %' : 'Otros conceptos');
            $insD->execute([$id, $i + 1, $l['art'] ? $l['art']['codigo'] : null, mb_substr($des, 0, 150), $l['cant'], $l['costo'], $l['bonif'], $l['tasa'], $l['neto'], $l['iva']]);
        }

        if ($c['ctacte']) {
            $pdo->prepare('INSERT INTO CtaCteP (ccemp_codigo, gast_Id, ccpro_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe, IHaber, ISaldo, Pagos, falta_aplicar)
                VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)')
                ->execute($sg > 0
                    ? [LITORAL_PAR_EMP, (int)$p['cod'], $c['tal'], $c['letra'], $c['pv'], $c['nro'], $c['fecha'], $c['vto'], '1', $c['total'], 0, $c['total'], 0]
                    : [LITORAL_PAR_EMP, (int)$p['cod'], $c['tal'], $c['letra'], $c['pv'], $c['nro'], $c['fecha'], null, '0', 0, $c['total'], 0, $c['total']]);
        }

        $ins = $pdo->prepare('INSERT INTO IvaComprasDet (Tipo, Letra, Operacion, Nro, TasaIva, Fecha, MesLista, pro_cod, Provee, CIva, TDo, Cuit, Total, no_gravadoCod,
                base_imponible, Tasa, Imp_iva, gravado, art_cod, cod_gasto, regArt_cod, reg_cod, cai)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 80, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, \'\')');
        $put = function ($op, $tasa, $tot, $ngc, $base, $iva, $grav, $art, $reg, $regArt = null) use ($ins, $c, $p, $sg, $nroTxt) {
            $ins->execute([$c['tal'], $c['letra'], $op, $nroTxt, $tasa, $c['fecha'], $c['mes'], substr($p['cod'], 0, 6), mb_substr($p['nom'], 0, 60), substr($p['siv'], 0, 1), $p['cuit'],
                $sg * $tot, $ngc, $sg * $base, litoral_iva_tasa_txt($tasa), $sg * $iva, $sg * $grav, $art, $regArt, $reg]);
        };
        foreach ($c['lineas'] as $l) {
            if ($l['neto'] == 0.0 && $l['iva'] == 0.0) {
                continue;
            }
            $put($l['op'], $l['tasa'], litoral_cpr_r2($l['neto'] + $l['iva']), null, $l['neto'], $l['iva'], $l['tasa'] > 0 ? $l['neto'] : 0, $l['art'] ? $l['art']['codigo'] : null, null);
        }
        if ($c['m']['exento'] > 0) {
            $put('G', 0, $c['m']['exento'], null, $c['m']['exento'], 0, 0, null, null);
        }
        if ($c['m']['nograv'] > 0) {
            $put('N', 0, $c['m']['nograv'], 1, 0, 0, 0, null, null);
        }
        foreach ($c['ngs'] as $n) {
            $put('N', 0, $n['imp'], $n['cod'], 0, 0, 0, null, null);
        }
        foreach (['piva' => 'PIVA', 'pdgr' => 'PIBB', 'pmun' => 'RG16', 'pnac' => 'PNAC'] as $k => $reg) {
            if ($c['m'][$k] > 0) {
                $put('R', 0, $c['m'][$k], null, $c['netoGrav'], 0, 0, null, $reg);
            }
        }
        foreach ($c['regs'] as $r) {
            $put('R', 0, $r['imp'], null, $r['base'], 0, 0, null, $r['cod'], $r['art'] !== '' ? $r['art'] : null);
        }

        if ($c['stock']) {
            $items = [];
            foreach ($c['lineas'] as $l) {
                if ($l['art'] && !$l['art']['nostock']) {
                    $items[$l['art']['codigo']] = ($items[$l['art']['codigo']] ?? 0) + $l['cant'];
                }
            }
            if ($items) {
                $delta = [];
                foreach ($items as $cod => $q) {
                    $delta[LITORAL_FE_SUC . '|' . $cod] = $sg * $q;
                }
                litoral_stm_aplicar($pdo, $delta);
                $mv = $pdo->prepare('INSERT INTO mov_stock (suc_cod, art_cod, fecha, tal_Cod, tal_nro, nombre, pro_cod, ingresos, egresos, umed, usuario, id_ingreso, id_egreso, cli_cod, ven_cod)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0)');
                foreach ($items as $cod => $q) {
                    $mv->execute([LITORAL_FE_SUC, $cod, $c['fecha'], $c['tal'], $kardexNro, mb_substr($p['nom'], 0, 50), (int)$p['cod'],
                        $sg > 0 ? $q : 0, $sg > 0 ? 0 : $q, litoral_stm_umed($pdo, $cod), litoral_usuario(), $id]);
                }
                $porArt = [];
                foreach ($c['lineas'] as $l) {
                    if (!empty($l['series'])) {
                        litoral_serie_acumular($porArt, $l['art']['codigo'], $l['series']);
                    }
                }
                $ref = ['origen' => 'CMP', 'id' => $id, 'cte' => $c['tal'] . ' ' . $nroTxt, 'quien' => $p['nom']];
                foreach ($porArt as $cod => $x) {
                    if ($sg > 0) {
                        litoral_serie_ingresar($pdo, $cod, LITORAL_FE_SUC, $x['series'], $ref);
                    } else {
                        litoral_serie_egresar($pdo, $cod, LITORAL_FE_SUC, $x['series'], $ref);
                    }
                }
            }
        }

        if ($c['costos']) {
            $nuevos = [];
            foreach ($c['lineas'] as $l) {
                if ($l['art'] && $l['costo'] > 0) {
                    $nuevos[$l['art']['codigo']] = round($l['costo'] * (1 - $l['bonif'] / 100), 2);
                }
            }
            $actualizados = litoral_cpr_costos($pdo, $nuevos, $c['fecha'], $c['tal'] . ' ' . $nroTxt);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $msg = ($c['t']['tipo']) . ' ' . $c['tal'] . ' ' . $nroTxt . ' de ' . $p['nom'] . ' grabada: $ ' . number_format($sg * $c['total'], 2, ',', '.')
        . ($c['ctacte'] ? ' en cuenta corriente' : ' de contado') . '.';
    if ($actualizados) {
        $msg .= ' Costo y precios actualizados en ' . $actualizados . ' artículo(s).';
    }
    return ['id' => $id, 'msg' => $msg];
}

/** Nuevo costo de los artículos comprados + listas recalculadas con su margen (log en lit_precio_log, lote K…). */
function litoral_cpr_costos(PDO $pdo, array $nuevos, $fecha, $cte)
{
    if (!$nuevos) {
        return 0;
    }
    litoral_lp_ensure($pdo);
    $lote = 'K' . date('ymdHis');
    $get = $pdo->prepare('SELECT TOP 1 ISNULL(Costo, 0) AS costo, ISNULL(Lis1, 0) AS lis1 FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $up = $pdo->prepare('UPDATE Articulos SET Costo = ?, FecUltCompra = ?, FechaMod = GETDATE() WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $fec = $pdo->prepare('UPDATE Articulos SET FecUltCompra = ? WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $cambiados = [];
    foreach ($nuevos as $cod => $costo) {
        $get->execute([$cod]);
        $art = $get->fetch() ?: ['costo' => 0, 'lis1' => 0];
        $get->closeCursor();
        $antes = round((float)$art['costo'], 2);
        if (abs($antes - $costo) < 0.005) {
            $fec->execute([$fecha, $cod]);
            // Artículo nuevo comprado al costo del alta: todavía no tiene precio de venta, se arman las listas igual.
            if ((float)$art['lis1'] <= 0) {
                $cambiados[] = $cod;
            }
            continue;
        }
        $up->execute([$costo, $fecha, $cod]);
        litoral_lp_log($pdo, $lote, 'compra ' . substr($cte, 0, 22), $cod, 'Costo', $antes, $costo);
        $cambiados[] = $cod;
    }
    $listas = array_keys(litoral_lp_listas($pdo));
    if ($cambiados && $listas) {
        $arts = [];
        foreach ($cambiados as $cod) {
            foreach (litoral_lp_arts($pdo, ['artD' => $cod, 'artH' => $cod]) as $a) {
                if ($a['codigo'] === $cod) {
                    $arts[] = $a;
                }
            }
        }
        if ($arts) {
            $calc = litoral_lp_precios_calc($pdo, ['listas' => $listas], $arts);
            litoral_lp_aplicar_precios($pdo, $lote, $calc['rows']);
        }
    }
    return count($cambiados);
}

function litoral_cpr_cab(PDO $pdo, $id, $lock = false)
{
    $st = $pdo->prepare('SELECT c.id, c.fec_carga, c.fec_vto, c.pro_Cod, RTRIM(c.tal_cod) AS tal, RTRIM(c.Letra) AS letra, RTRIM(c.pvta) AS pv, RTRIM(c.Nro) AS nro,
            c.total, CAST(c.notas AS varchar(500)) AS notas, RTRIM(ISNULL(p.pro_RazSoc, \'\')) AS prov, REPLACE(RTRIM(ISNULL(p.pro_CUIT, \'\')), \'-\', \'\') AS cuit
        FROM compras c' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . ' LEFT JOIN proveedor p ON p.pro_Cod = c.pro_Cod WHERE c.id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

function litoral_cpr_ctacte(PDO $pdo, array $cab)
{
    $st = $pdo->prepare('SELECT ccp_ID, FVto, IDebe, IHaber, ISaldo, Pagos, Afectado, falta_aplicar FROM CtaCteP
        WHERE ccpro_Cod = ? AND RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_Letra) = ? AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?');
    $st->execute([(int)$cab['pro_Cod'], $cab['tal'], $cab['letra'], $cab['pv'], $cab['nro']]);
    return $st->fetchAll();
}

function litoral_cpr_ver(PDO $pdo, $id)
{
    litoral_cpr_ensure($pdo);
    $cab = litoral_cpr_cab($pdo, $id);
    if (!$cab) {
        throw new DomainException('Esa compra ya no existe.');
    }
    $st = $pdo->prepare('SELECT art_cod, descripcion, cantidad, costo, bonif, tasa, neto, iva FROM lit_compras_det WHERE id_compra = ? ORDER BY renglon');
    $st->execute([(int)$id]);
    $dets = [];
    foreach ($st->fetchAll() as $d) {
        $dets[] = ['codigo' => litoral_tab_str($d['art_cod'] ?? ''), 'nombre' => litoral_tab_str($d['descripcion']), 'cant' => litoral_num_corto($d['cantidad']),
            'costo' => (float)$d['costo'], 'bonif' => (float)$d['bonif'], 'tasa' => (float)$d['tasa'], 'neto' => (float)$d['neto'], 'iva' => (float)$d['iva']];
    }
    $iva = null;
    $g = litoral_ivac_agrupar($pdo, "RTRIM(d.Tipo) = ? AND RTRIM(d.Letra) = ? AND RTRIM(d.Nro) = ? AND REPLACE(ISNULL(d.Cuit, ''), '-', '') = ?",
        [$cab['tal'], $cab['letra'], $cab['pv'] . '-' . $cab['nro'], $cab['cuit']]);
    if ($g) {
        $iva = litoral_ivac_r2(reset($g));
        $iva['alic'] = array_values($iva['alic']);
        unset($iva['ids']);
    }
    $cc = litoral_cpr_ctacte($pdo, $cab);
    $st = $pdo->prepare('SELECT LTRIM(RTRIM(art_cod)) AS cod, SUM(ingresos) AS ing, SUM(egresos) AS egr FROM mov_stock
        WHERE id_ingreso = ? AND pro_cod = ? AND RTRIM(tal_Cod) = ? GROUP BY LTRIM(RTRIM(art_cod))');
    $st->execute([(int)$id, (int)$cab['pro_Cod'], $cab['tal']]);
    $stock = [];
    $series = litoral_serie_de_ref($pdo, 'CMP', (int)$id);
    foreach ($st->fetchAll() as $r) {
        $cod = litoral_tab_str($r['cod']);
        $stock[] = $cod . ' ' . ((float)$r['ing'] > 0 ? '+' . litoral_num_corto($r['ing']) : '−' . litoral_num_corto($r['egr']))
            . (!empty($series[$cod]) ? ' (' . litoral_serie_txt($series[$cod]) . ')' : '');
    }
    $estado = 'Contado';
    if ($cc) {
        $x = $cc[0];
        if ((float)$x['IDebe'] > 0) {
            $estado = 'Cuenta corriente · vence ' . ($x['FVto'] ? date('d/m/Y', strtotime((string)$x['FVto'])) : '—') . ' · saldo $ ' . number_format((float)$x['ISaldo'], 2, ',', '.');
        } else {
            $estado = 'Cuenta corriente · a favor sin aplicar $ ' . number_format((float)$x['falta_aplicar'], 2, ',', '.');
        }
    }
    return [
        'id' => (int)$cab['id'],
        'cte' => $cab['tal'] . ' ' . $cab['pv'] . '-' . $cab['nro'],
        'fecha' => date('Y-m-d', strtotime((string)$cab['fec_carga'])),
        'prov' => litoral_tab_str($cab['prov']),
        'total' => (float)$cab['total'],
        'obs' => litoral_tab_str($cab['notas'] ?? ''),
        'dets' => $dets,
        'iva' => $iva,
        'pago' => $estado,
        'stock' => $stock,
    ];
}

function litoral_cpr_lista(PDO $pdo, array $f)
{
    $desde = litoral_iva_fecha($f['desde'] ?? '', 'la fecha desde');
    $hasta = litoral_iva_fecha($f['hasta'] ?? '', 'la fecha hasta');
    $sql = 'SELECT TOP 300 c.id, c.fec_carga, RTRIM(c.tal_cod) AS tal, RTRIM(c.pvta) AS pv, RTRIM(c.Nro) AS nro, c.total, RTRIM(ISNULL(p.pro_RazSoc, \'\')) AS prov,
            (SELECT TOP 1 1 FROM CtaCteP x WHERE x.ccpro_Cod = c.pro_Cod AND RTRIM(x.cccvttal_Cod) = RTRIM(c.tal_cod) AND RTRIM(x.cccvt_Letra) = RTRIM(c.Letra)
                AND RTRIM(x.cccvt_pvta) = RTRIM(c.pvta) AND RTRIM(x.cccvt_Nro) = RTRIM(c.Nro)) AS cc
        FROM compras c LEFT JOIN proveedor p ON p.pro_Cod = c.pro_Cod
        WHERE c.fec_carga >= ? AND c.fec_carga < DATEADD(day, 1, CAST(? AS date))';
    $args = [$desde, $hasta];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (p.pro_RazSoc LIKE ? OR c.Nro LIKE ? OR c.tal_cod LIKE ?)';
        array_push($args, '%' . $q . '%', '%' . $q . '%', '%' . $q . '%');
    }
    $st = $pdo->prepare($sql . ' ORDER BY c.fec_carga DESC, c.id DESC');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['id'], 'fecha' => date('Y-m-d', strtotime((string)$r['fec_carga'])), 'cte' => $r['tal'] . ' ' . $r['pv'] . '-' . $r['nro'],
            'prov' => litoral_tab_str($r['prov']), 'total' => litoral_cpr_r2($r['total']), 'cc' => (int)$r['cc'] === 1];
    }
    return $out;
}

/** Borra la compra y todo lo que generó. No deja si ya tiene pagos u otra aplicación en la cuenta corriente. Los costos no vuelven atrás. */
function litoral_cpr_eliminar(PDO $pdo, $id)
{
    litoral_cpr_ensure($pdo);
    $pdo->beginTransaction();
    try {
        $cab = litoral_cpr_cab($pdo, $id, true);
        if (!$cab) {
            throw new DomainException('Esa compra ya no existe.');
        }
        foreach (litoral_cpr_ctacte($pdo, $cab) as $x) {
            $tocada = (float)$x['Pagos'] != 0.0 || (int)$x['Afectado'] !== 0
                || ((float)$x['IDebe'] > 0 && abs((float)$x['ISaldo'] - (float)$x['IDebe']) > 0.005)
                || ((float)$x['IHaber'] > 0 && abs((float)$x['falta_aplicar'] - (float)$x['IHaber']) > 0.005);
            if ($tocada) {
                throw new DomainException('Esa compra ya tiene pagos o aplicaciones en la cuenta corriente del proveedor: primero hay que anular la orden de pago.');
            }
        }
        $st = $pdo->prepare('SELECT id, LTRIM(RTRIM(art_cod)) AS cod, suc_cod, ingresos, egresos FROM mov_stock WHERE id_ingreso = ? AND pro_cod = ? AND RTRIM(tal_Cod) = ?');
        $st->execute([(int)$id, (int)$cab['pro_Cod'], $cab['tal']]);
        $movs = $st->fetchAll();
        litoral_serie_revertir($pdo, 'CMP', (int)$id);
        if ($movs) {
            $delta = [];
            foreach ($movs as $mv) {
                $k = (int)$mv['suc_cod'] . '|' . litoral_tab_str($mv['cod']);
                $delta[$k] = ($delta[$k] ?? 0) - (float)$mv['ingresos'] + (float)$mv['egresos'];
            }
            litoral_stm_aplicar($pdo, $delta);
            $pdo->exec('DELETE FROM mov_stock WHERE id IN (' . implode(',', array_map(function ($mv) { return (int)$mv['id']; }, $movs)) . ')');
        }
        $g = litoral_ivac_agrupar($pdo, "RTRIM(d.Tipo) = ? AND RTRIM(d.Letra) = ? AND RTRIM(d.Nro) = ? AND REPLACE(ISNULL(d.Cuit, ''), '-', '') = ?",
            [$cab['tal'], $cab['letra'], $cab['pv'] . '-' . $cab['nro'], $cab['cuit']]);
        foreach ($g as $grp) {
            $pdo->exec('DELETE FROM IvaComprasDet WHERE id IN (' . implode(',', array_map('intval', $grp['ids'])) . ')');
        }
        $pdo->prepare('DELETE FROM CtaCteP WHERE ccpro_Cod = ? AND RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_Letra) = ? AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?')
            ->execute([(int)$cab['pro_Cod'], $cab['tal'], $cab['letra'], $cab['pv'], $cab['nro']]);
        $pdo->prepare('DELETE FROM lit_compras_det WHERE id_compra = ?')->execute([(int)$id]);
        $pdo->prepare('DELETE FROM compras WHERE id = ?')->execute([(int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $cab['tal'] . ' ' . $cab['pv'] . '-' . $cab['nro'] . ' de ' . litoral_tab_str($cab['prov']) . ' eliminada' . ($movs ? '; el stock volvió atrás' : '') . '.';
}

// ---------- Informe ----------

function litoral_cpr_informe(PDO $pdo, array $f)
{
    $desde = litoral_iva_fecha($f['desde'] ?? '', 'la fecha desde');
    $hasta = litoral_iva_fecha($f['hasta'] ?? '', 'la fecha hasta');
    if ($hasta < $desde) {
        throw new DomainException('La fecha hasta es anterior a la desde.');
    }
    $pd = preg_replace('/\D+/', '', (string)($f['provD'] ?? ''));
    $ph = preg_replace('/\D+/', '', (string)($f['provH'] ?? ''));
    $where = 'c.fec_carga >= ? AND c.fec_carga < DATEADD(day, 1, CAST(? AS date))';
    $args = [$desde, $hasta];
    if ($pd !== '') {
        $where .= ' AND c.pro_Cod >= ?';
        $args[] = (int)$pd;
    }
    if ($ph !== '') {
        $where .= ' AND c.pro_Cod <= ?';
        $args[] = (int)$ph;
    }
    $st = $pdo->prepare('SELECT c.id, c.fec_carga, c.pro_Cod, RTRIM(ISNULL(p.pro_RazSoc, \'\')) AS prov, REPLACE(RTRIM(ISNULL(p.pro_CUIT, \'\')), \'-\', \'\') AS cuit,
            RTRIM(c.tal_cod) AS tal, RTRIM(c.Letra) AS letra, RTRIM(c.pvta) AS pv, RTRIM(c.Nro) AS nro, c.total, cc.FVto, cc.ISaldo, cc.falta_aplicar, cc.ccp_ID
        FROM compras c LEFT JOIN proveedor p ON p.pro_Cod = c.pro_Cod
        OUTER APPLY (SELECT TOP 1 x.ccp_ID, x.FVto, x.ISaldo, x.falta_aplicar FROM CtaCteP x WHERE x.ccpro_Cod = c.pro_Cod AND RTRIM(x.cccvttal_Cod) = RTRIM(c.tal_cod)
            AND RTRIM(x.cccvt_Letra) = RTRIM(c.Letra) AND RTRIM(x.cccvt_pvta) = RTRIM(c.pvta) AND RTRIM(x.cccvt_Nro) = RTRIM(c.Nro)) cc
        WHERE ' . $where . ' ORDER BY p.pro_RazSoc, c.pro_Cod, c.fec_carga, c.id');
    $st->execute($args);
    $rows = $st->fetchAll();

    // Desglose de IVA de esas compras (mismas claves que IVA Compras).
    $desg = [];
    if ($rows) {
        $st = $pdo->prepare('SELECT RTRIM(d.Tipo) AS tal, RTRIM(d.Letra) AS letra, RTRIM(d.Nro) AS nro, REPLACE(ISNULL(d.Cuit, \'\'), \'-\', \'\') AS cuit,
                UPPER(RTRIM(d.Operacion)) AS op, d.Total, d.base_imponible, d.gravado, d.Imp_iva
            FROM IvaComprasDet d WHERE ' . litoral_ivac_sin_ret() . ' AND d.Fecha >= ? AND d.Fecha < DATEADD(day, 1, CAST(? AS date))');
        $st->execute([$desde, $hasta]);
        foreach ($st->fetchAll() as $d) {
            $k = $d['cuit'] . '|' . $d['tal'] . '|' . $d['letra'] . '|' . $d['nro'];
            $x = &$desg[$k];
            $x = $x ?? ['neto' => 0.0, 'iva' => 0.0, 'exento' => 0.0, 'perc' => 0.0];
            if ($d['op'] === 'R') {
                $x['perc'] += (float)$d['Total'];
            } elseif ($d['op'] === 'N') {
                $x['exento'] += (float)$d['Total'];
            } elseif (abs((float)$d['Imp_iva']) >= 0.005) {
                $x['neto'] += (float)($d['base_imponible'] ?: $d['gravado']);
                $x['iva'] += (float)$d['Imp_iva'];
            } else {
                $x['exento'] += (float)$d['base_imponible'];
            }
            unset($x);
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $k = $r['cuit'] . '|' . $r['tal'] . '|' . $r['letra'] . '|' . $r['pv'] . '-' . $r['nro'];
        $x = $desg[$k] ?? null;
        $total = litoral_cpr_r2($r['total']);
        $neto = $x ? litoral_cpr_r2($x['neto']) : 0.0;
        $iva = $x ? litoral_cpr_r2($x['iva']) : 0.0;
        $perc = $x ? litoral_cpr_r2($x['perc']) : 0.0;
        $exento = $x ? litoral_cpr_r2($x['exento']) : litoral_cpr_r2($total);
        if ($x && in_array(strtoupper($r['letra']), ['B', 'C'], true)) {
            $exento = litoral_cpr_r2($exento + $neto + $iva);
            $neto = $iva = 0.0;
        }
        $pago = 'Contado';
        $saldo = 0.0;
        if ($r['ccp_ID'] !== null) {
            if ($total >= 0) {
                $saldo = litoral_cpr_r2($r['ISaldo']);
                $pago = 'Cta. cte.' . ($r['FVto'] ? ' vence ' . date('d/m/Y', strtotime((string)$r['FVto'])) : '');
            } else {
                $saldo = -litoral_cpr_r2($r['falta_aplicar']);
                $pago = 'Cta. cte. a favor';
            }
        }
        $out[] = [
            'id' => (int)$r['id'], 'proCod' => (string)(int)$r['pro_Cod'], 'prov' => litoral_tab_str($r['prov']), 'cuit' => $r['cuit'],
            'fecha' => date('Y-m-d', strtotime((string)$r['fec_carga'])), 'cte' => $r['tal'] . ' ' . $r['pv'] . '-' . $r['nro'],
            'neto' => $neto, 'iva' => $iva, 'exento' => $exento, 'perc' => $perc, 'total' => $total, 'pago' => $pago, 'saldo' => $saldo,
            'sinIva' => $x === null,
        ];
    }
    return ['rows' => $out];
}

function litoral_cpr_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $body = $post ? litoral_body() : [];
    try {
        litoral_cpr_ensure($pdo);
        if ($itemId === 'compras-carga') {
            if ($ajax === 'prov-buscar') {
                litoral_json(['ok' => true, 'items' => litoral_cpr_prov_buscar($pdo, trim((string)($_GET['q'] ?? '')))]);
            }
            if ($ajax === 'prov') {
                $p = litoral_cpr_prov($pdo, $_GET['id'] ?? '');
                litoral_json($p ? ['ok' => true, 'row' => $p] : ['ok' => false, 'error' => 'No existe ese proveedor.']);
            }
            if ($ajax === 'art-buscar') {
                litoral_json(['ok' => true, 'items' => litoral_cpr_art_buscar($pdo, trim((string)($_GET['q'] ?? '')))]);
            }
            if ($ajax === 'art') {
                $a = litoral_cpr_art($pdo, $_GET['id'] ?? '');
                if (!$a) {
                    litoral_json(['ok' => false, 'error' => 'No existe ese artículo.']);
                }
                if ($a['baja'] || $a['kit']) {
                    litoral_json(['ok' => false, 'error' => $a['kit'] ? 'Es un kit: se compran sus componentes.' : 'Ese artículo no está activo.']);
                }
                litoral_json(['ok' => true, 'row' => $a]);
            }
            if ($ajax === 'series-disp') {
                litoral_json(['ok' => true, 'items' => litoral_serie_stock($pdo, (string)($_GET['id'] ?? ''), LITORAL_FE_SUC)]);
            }
            if ($ajax === 'existe') {
                $p = litoral_cpr_prov($pdo, $_GET['pro'] ?? '');
                $tals = litoral_cpr_tals($pdo);
                $tal = strtoupper(trim((string)($_GET['tal'] ?? '')));
                $pv = preg_replace('/\D+/', '', (string)($_GET['pv'] ?? ''));
                $nro = preg_replace('/\D+/', '', (string)($_GET['nro'] ?? ''));
                $msg = $p && isset($tals[$tal]) && (int)$pv > 0 && (int)$nro > 0
                    ? litoral_cpr_existe($pdo, $p['cod'], $tal, $tals[$tal]['letra'], $pv, $nro, $p['cuit']) : '';
                litoral_json(['ok' => true, 'msg' => $msg]);
            }
            if ($ajax === 'lista') {
                litoral_json(['ok' => true, 'rows' => litoral_cpr_lista($pdo, $_GET)]);
            }
            if ($ajax === 'ver') {
                litoral_json(['ok' => true, 'row' => litoral_cpr_ver($pdo, (int)($_GET['id'] ?? 0))]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true] + litoral_cpr_grabar($pdo, (array)($body['values'] ?? [])));
            }
            if ($ajax === 'eliminar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_cpr_eliminar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'compras-informe' && $ajax === 'datos') {
            litoral_json(['ok' => true] + litoral_cpr_informe($pdo, $_GET));
        }
        if ($itemId === 'compras-informe' && $ajax === 'ver') {
            litoral_json(['ok' => true, 'row' => litoral_cpr_ver($pdo, (int)($_GET['id'] ?? 0))]);
        }
        if ($itemId === 'compras-informe' && $ajax === 'eliminar' && $post) {
            if (!litoral_perm_puede('compras-carga')) {
                throw new DomainException('Tu perfil no puede eliminar compras (necesita "Cargar comprobante de proveedor").');
            }
            litoral_json(['ok' => true, 'msg' => litoral_cpr_eliminar($pdo, (int)($body['id'] ?? 0))]);
        }
        litoral_json(['ok' => false, 'error' => 'Acción desconocida.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}

// ---------- Pantallas ----------

function litoral_sim_compras($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    litoral_cpr_ensure($pdo);
    if ($itemId === 'compras-informe') {
        litoral_sim_cpr_informe($pdo);
        return;
    }
    litoral_sim_cpr_carga($pdo);
}

function litoral_sim_cpr_carga(PDO $pdo)
{
    $tals = litoral_cpr_tals($pdo);
    echo '<div class="cli-abm lit-cpr lit-iva">';
    echo '<p class="abm-hint">Factura, nota de débito o de crédito de un proveedor. Al grabar quedan la compra, su IVA Compras, '
        . 'la cuenta corriente del proveedor (para pagarla después con una orden de pago), el stock y, si lo tildás, el costo de los artículos con sus precios de venta.</p>';
    echo '<section class="abm-ficha" id="fichaCpr">';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio</p>';
    litoral_cli_sec_open('Proveedor y comprobante');
    echo '<div class="w3">';
    litoral_cli_lbl('cProv', 'Proveedor', true);
    echo '<div class="live-search"><input id="cProv" type="text" autocomplete="off" maxlength="40" placeholder="Código, nombre o CUIT"><div id="suggestCprProv" class="suggest" hidden></div></div></div>';
    echo '<div class="w5"><label for="cProvNom">Razón social</label><input id="cProvNom" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w2"><label for="cCuit">CUIT</label><input id="cCuit" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAgregarTop" data-espejo>Agregar</button></div>';
    echo '<p class="abm-hint w12" id="cSaldo"></p>';
    $to = '';
    foreach ($tals as $t) {
        $to .= '<option value="' . coscal_h($t['cod']) . '" data-letra="' . coscal_h($t['letra']) . '" data-nc="' . ($t['nc'] ? 1 : 0) . '" data-fc="' . ($t['fc'] ? 1 : 0) . '">'
            . coscal_h($t['tipo'] . ' ' . $t['letra'] . ' (' . $t['cod'] . ')') . '</option>';
    }
    echo '<div class="w3">';
    litoral_cli_lbl('cTal', 'Comprobante', true);
    echo '<select id="cTal">' . $to . '</select></div>';
    echo '<div class="w1">';
    litoral_cli_lbl('cPv', 'P. venta', true);
    echo '<input id="cPv" type="text" inputmode="numeric" maxlength="5" data-pad="5" class="fe-num" autocomplete="off" placeholder="00000"></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('cNro', 'Número', true);
    echo '<input id="cNro" type="text" inputmode="numeric" maxlength="8" data-pad="8" class="fe-num" autocomplete="off" placeholder="00000000"></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('cFec', 'Fecha', true);
    echo '<input id="cFec" type="date"></div>';
    echo '<div class="w2"><label for="cSiv">Condición IVA</label><input id="cSiv" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w2">';
    litoral_cli_lbl('cMes', 'Período IVA', true);
    echo '<input id="cMes" type="month"></div>';
    $cc = litoral_plan_completo($pdo);
    echo '<div class="w4"' . ($cc ? '' : ' hidden') . '><label for="cPago">Pago</label><select id="cPago">'
        . ($cc ? '<option value="cc">Cuenta corriente (se paga con orden de pago)</option>' : '') . '<option value="contado">Contado</option></select></div>';
    echo '<div class="w2"' . ($cc ? '' : ' hidden') . '><label for="cVto">Vence</label><input id="cVto" type="date"></div>';
    echo '<p class="cli-err w6" id="cDup" hidden></p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Artículos');
    echo '<div class="w12 cpr-art-top"><p class="abm-hint">Si el comprobante es de servicios o gastos sin artículos, salteá esta parte y cargá el importe abajo en "Otros conceptos".</p>'
        . '<label class="check"><input type="checkbox" id="cStock" checked> <span id="cStockTxt">Actualiza stock</span></label>'
        . '<label class="check"><input type="checkbox" id="cCostos" checked> Actualizar costo y recalcular precios de venta</label></div>';
    echo '<div class="w12 cpr-carga"><div class="cpr-carga-tit">Cargar renglón <small>buscá el artículo, completá cantidad y costo, y tocá Sumar (o Enter en Bonif.)</small></div><div class="cli-grid">';
    echo '<div class="w3"><label for="cArt">Artículo</label><div class="live-search"><input id="cArt" type="text" autocomplete="off" maxlength="40" placeholder="Código o descripción">'
        . '<div id="suggestCprArt" class="suggest" hidden></div></div></div>';
    echo '<div class="w3"><label for="cArtNom">Descripción</label><input id="cArtNom" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w1"><label for="cArtIva">IVA</label><input id="cArtIva" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w1"><label for="cCan">Cantidad</label><input id="cCan" type="text" inputmode="decimal" class="cli-dec fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="cCos">Costo unit. (neto)</label><input id="cCos" type="text" inputmode="decimal" class="cli-dec fe-num" autocomplete="off"></div>';
    echo '<div class="w1"><label for="cBon">Bonif. %</label><input id="cBon" type="text" inputmode="decimal" class="cli-dec fe-num" autocomplete="off"></div>';
    echo '<div class="w1 chk-end"><button type="button" class="btn" id="btnAddDet">Sumar</button></div>';
    echo '</div></div>';
    echo '<div class="w12 cpr-grilla"><div class="cpr-grilla-tit"><span>Renglones del comprobante</span><span id="cprCuenta">0 artículos</span></div>'
        . '<div class="cat-scroll"><table class="cat-det" id="tblCpr"><thead><tr><th class="cpr-n">#</th><th>Código</th><th>Artículo</th><th class="num">Cant.</th><th class="num">Costo unit.</th>'
        . '<th class="num">Bonif.</th><th class="num">IVA</th><th class="num">Subtotal neto</th><th class="num">Costo actual</th><th></th></tr></thead><tbody></tbody>'
        . '<tfoot><tr><td colspan="7">Total artículos (neto)</td><td class="num" id="cprTotDet">0,00</td><td colspan="2"></td></tr></tfoot></table></div></div>';
    echo '<p class="abm-hint w12">Enter en el artículo vacío: si no hay renglones lista todo; si ya hay, pasa a los importes. Doble click en un renglón lo sube para corregirlo.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Importes del comprobante');
    echo '<div class="w12"><table class="cat-det cpr-alic" id="tblAlic"><thead><tr><th></th>';
    foreach (LITORAL_CPR_TASAS as $i => $t) {
        echo '<th class="num cpr-col' . $i . '" id="hAlic' . $i . '">Neto ' . str_replace('.', ',', litoral_iva_tasa_txt($t)) . ' %</th>';
    }
    echo '</tr></thead><tbody>';
    echo '<tr><td>Artículos</td>';
    foreach (LITORAL_CPR_TASAS as $i => $t) {
        echo '<td class="num cpr-col' . $i . '" id="aArt' . $i . '">0,00</td>';
    }
    echo '</tr><tr><td>Otros conceptos <small>(fletes, servicios, gastos)</small></td>';
    foreach (LITORAL_CPR_TASAS as $i => $t) {
        echo '<td class="num cpr-col' . $i . '"><input id="aOtr' . $i . '" type="text" inputmode="decimal" class="cli-dec fe-num cpr-imp" autocomplete="off" placeholder="0,00"></td>';
    }
    echo '</tr><tr class="cpr-sub"><td>Neto gravado</td>';
    foreach (LITORAL_CPR_TASAS as $i => $t) {
        echo '<td class="num cpr-col' . $i . '" id="aNet' . $i . '">0,00</td>';
    }
    echo '</tr><tr id="rowIva"><td>IVA <small>(se calcula; corregilo si el comprobante redondea distinto)</small></td>';
    foreach (LITORAL_CPR_TASAS as $i => $t) {
        echo '<td class="num cpr-col' . $i . '"><input id="aIva' . $i . '" type="text" inputmode="decimal" class="cli-dec fe-num cpr-imp" autocomplete="off" placeholder="0,00"></td>';
    }
    echo '</tr></tbody></table></div>';
    echo '<div class="w12 cpr-ngc" id="cNgCon" hidden></div>';
    foreach ([['iEx', 'Exento'], ['iNg', 'No gravado'], ['iPiva', 'Percep. IVA'], ['iPdgr', 'Percep. IIBB'], ['iPmun', 'Percep. municipal'], ['iPnac', 'Otros tributos']] as $c) {
        echo '<div class="w2"><label for="' . $c[0] . '">' . $c[1] . '</label><input id="' . $c[0] . '" type="text" inputmode="decimal" class="cli-dec fe-num cpr-imp" autocomplete="off" placeholder="0,00"></div>';
    }
    $ro = '<option value="">Elegí el régimen…</option>';
    foreach (litoral_cpr_regs($pdo) as $i => $r) {
        $ro .= '<option value="' . $i . '">' . coscal_h($r['cod'] . ($r['art'] !== '' ? ' · art. ' . $r['art'] : '') . ' — ' . $r['des']) . '</option>';
    }
    echo '<div class="w12 cpr-reg"><div class="cpr-reg-tit"><span>Regímenes especiales <small>percepciones con su código de régimen (Reg. Espec. del Visual)</small></span>'
        . '<span>Total $ <strong id="regTot">0,00</strong></span></div><div class="cli-grid">';
    echo '<div class="w5"><label for="rSel">Régimen</label><select id="rSel">' . $ro . '</select></div>';
    echo '<div class="w2"><label for="rImp">Importe</label><input id="rImp" type="text" inputmode="decimal" class="cli-dec fe-num cpr-imp" autocomplete="off" placeholder="0,00"></div>';
    echo '<div class="w3"><label for="rBase">Base imponible</label><input id="rBase" type="text" inputmode="decimal" class="cli-dec fe-num cpr-imp" autocomplete="off" placeholder="neto gravado"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAddReg">Sumar</button></div>';
    echo '<div class="w12"><table class="cat-det" id="tblReg"><thead><tr><th>Código</th><th>Artículo</th><th>Descripción</th><th class="num">Importe</th><th class="num">Base imponible</th><th></th></tr></thead>'
        . '<tbody></tbody></table></div></div></div>';
    echo '<div class="w12"><label for="cObs">Observaciones</label><input id="cObs" type="text" maxlength="500" autocomplete="off"></div>';
    echo '<div class="w12"><div class="fe-tot"><p class="fe-tot-note" id="cTotNota"></p>'
        . '<div><span>Neto gravado</span><strong id="tNeto">0,00</strong></div><div><span>IVA</span><strong id="tIva">0,00</strong></div>'
        . '<div><span>Exento / otros</span><strong id="tOtros">0,00</strong></div><div class="fe-tot-big"><span>Total</span><strong id="tTotal">0,00</strong></div></div></div>';
    litoral_cli_sec_close();

    echo '<div id="cprErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';

    echo '<script>window.LIT_CPR = ' . json_encode([
        'base' => 'dashboardLitoral.php?menu=compras&item=compras-carga&ajax=',
        'tasas' => LITORAL_CPR_TASAS,
        'dias' => litoral_cpr_dias_cc($pdo),
        'cc' => $cc,
        'regs' => litoral_cpr_regs($pdo),
    ], JSON_UNESCAPED_SLASHES) . ';</script>';
    echo '<script src="litoral_serie.js?v=3"></script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CPR, B = C.base, TASAS = C.tasas;
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 4000); }
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(s) { s = String(s == null ? '' : s).trim(); if (s.indexOf(',') >= 0) s = s.replace(/\./g, '').replace(',', '.'); var v = parseFloat(s); return isNaN(v) ? 0 : v; }
  function r2(n) { return Math.round((n + Number.EPSILON) * 100) / 100; }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function pad(s, n) { s = String(s || ''); while (s.length < n) s = '0' + s; return s; }
  function hoy() { var d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1, 2) + '-' + pad(d.getDate(), 2); }
  function sumaDias(iso, n) { var d = new Date(iso + 'T12:00:00'); d.setDate(d.getDate() + n); return d.getFullYear() + '-' + pad(d.getMonth() + 1, 2) + '-' + pad(d.getDate(), 2); }
  function tasaTxt(t) { return String(t).replace('.', ','); }
  function getJ(u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function postJ(u, b) { return fetch(u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(b) }).then(function (r) { return r.json(); }); }

  var editando = false, prov = null, dets = [], pending = null, ivaManual = {}, ultimo = null, regs = [], ngVal = {}, ngKey = '';
  var CAMPOS = ['cProv','cTal','cPv','cNro','cFec','cMes','cPago','cVto','cArt','cCan','cCos','cBon','cStock','cCostos','iEx','iNg','iPiva','iPdgr','iPmun','iPnac','rSel','rImp','rBase','cObs']
    .concat(TASAS.map(function (t, i) { return 'aOtr' + i; })).concat(TASAS.map(function (t, i) { return 'aIva' + i; }));
  var OTROS = ['iEx','iNg','iPiva','iPdgr','iPmun','iPnac'];

  var PROPIOS = ['cProv','cArt','cCan','cCos','cBon','rSel','rImp','rBase'];
  function siguiente(desde) {
    var ids = CAMPOS.filter(function (id) { var n = $(id); return n && ['cCan','cCos','cBon'].indexOf(id) < 0 && !n.disabled && !n.readOnly && n.type !== 'checkbox' && n.offsetParent !== null; });
    ids.sort(function (a, b) { return $(a).compareDocumentPosition($(b)) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1; });
    var i = ids.indexOf(desde.id), n = i >= 0 && i < ids.length - 1 ? $(ids[i + 1]) : $('btnGrabar');
    n.focus();
    if (n.tagName === 'INPUT' && n.type === 'text') n.select();
  }
  document.querySelector('.lit-cpr').addEventListener('keydown', function (e) {
    var n = e.target;
    if (e.key !== 'Enter' || e.defaultPrevented || !editando || CAMPOS.indexOf(n.id) < 0 || PROPIOS.indexOf(n.id) >= 0 || n.type === 'checkbox') return;
    e.preventDefault();
    siguiente(n);
  });
  ['cTal','cPago'].forEach(function (id) {
    var porTecla = false;
    $(id).addEventListener('keydown', function (e) { porTecla = e.key !== 'Enter' && e.key !== 'Tab'; });
    $(id).addEventListener('change', function () { if (!porTecla) setTimeout(function () { siguiente($(id)); }, 0); porTecla = false; });
  });

  function talOpt() { return $('cTal').selectedOptions[0] || null; }
  function letra() { var o = talOpt(); return o ? o.getAttribute('data-letra') : ''; }
  function esNC() { var o = talOpt(); return !!(o && o.getAttribute('data-nc') === '1'); }
  function esFC() { var o = talOpt(); return !!(o && o.getAttribute('data-fc') === '1'); }
  function discr() { return letra() === 'A' || letra() === 'M'; }

  function setEdit(on) {
    editando = on;
    CAMPOS.forEach(function (id) { $(id).disabled = !on; });
    $('btnAddDet').disabled = !on; $('btnAddReg').disabled = !on;
    $('btnAgregar').disabled = on; $('btnGrabar').disabled = !on; $('btnCancelar').disabled = !on;
    if (on) { pagoCambio(); tipoCambio(); }
    pintarRegs();
    pintarDets();
  }
  function limpiarArt() { pending = null; ['cArt','cArtNom','cArtIva','cCan','cCos','cBon'].forEach(function (id) { $(id).value = ''; }); }
  function limpiar() {
    prov = null; dets = []; ivaManual = {}; regs = []; ngVal = {}; ngKey = '';
    $('rSel').value = ''; $('rImp').value = ''; $('rBase').value = '';
    limpiarArt();
    ['cProv','cProvNom','cCuit','cSiv','cPv','cNro','cFec','cMes','cVto','cObs'].concat(OTROS).forEach(function (id) { $(id).value = ''; });
    TASAS.forEach(function (t, i) { $('aOtr' + i).value = ''; $('aIva' + i).value = ''; });
    $('cTal').selectedIndex = 0; $('cPago').value = C.cc ? 'cc' : 'contado';
    $('cStock').checked = true; $('cCostos').checked = true;
    $('cSaldo').textContent = ''; $('cDup').hidden = true; $('cprErr').hidden = true;
    pintarDets();
  }
  function cerrar() { limpiar(); setEdit(false); $('btnAgregar').focus(); }

  var ultNc = null;
  function tipoCambio() {
    var nc = esNC(), d = discr();
    if (ultNc !== null && ultNc !== nc && dets.some(function (r) { return r.serie && r.series.length; })) {
      dets.forEach(function (r) { if (r.serie) r.series = []; });
      pintarDets();
      say('Cambió el tipo de comprobante: volvé a cargar las series de los artículos.');
    }
    ultNc = nc;
    $('cStockTxt').textContent = nc ? 'Actualiza stock (sale: devolución)' : 'Actualiza stock';
    if (!esFC()) $('cCostos').checked = false;
    $('cCostos').disabled = !editando || !esFC();
    TASAS.forEach(function (t, i) {
      document.querySelectorAll('.cpr-col' + i).forEach(function (n) { n.hidden = !d && i > 0; });
    });
    $('hAlic0').textContent = d ? 'Neto ' + tasaTxt(TASAS[0]) + ' %' : 'Importe (sin IVA discriminado)';
    $('rowIva').hidden = !d;
    $('cTotNota').textContent = d ? '' : 'Comprobante ' + letra() + ': no discrimina IVA, va todo como no gravado en el libro (sin crédito fiscal).';
    if (nc && C.cc) { $('cPago').value = 'cc'; }
    pagoCambio();
    totales();
  }
  function pagoCambio() {
    var cc = $('cPago').value === 'cc';
    $('cVto').disabled = !editando || !cc || esNC();
    if (!cc || esNC()) $('cVto').value = '';
    else if (!$('cVto').value && $('cFec').value) $('cVto').value = sumaDias($('cFec').value, C.dias);
  }

  function netoDet(r) { return r2(num(r.cant) * num(r.costo) * (1 - num(r.bonif) / 100)); }
  function pintarDets() {
    var tb = $('tblCpr').querySelector('tbody');
    tb.innerHTML = dets.length ? dets.map(function (r, i) {
      var nuevo = r2(num(r.costo) * (1 - num(r.bonif) / 100)), dif = Math.abs(nuevo - r.costoAct) >= 0.005;
      return '<tr data-i="' + i + '"' + (r === ultimo ? ' class="cpr-nuevo"' : '') + '><td class="cpr-n">' + (i + 1) + '</td><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + serieRen(r) + '</td><td class="num">' + esc(r.cant) + '</td><td class="num">' + money(num(r.costo))
        + '</td><td class="num">' + (num(r.bonif) ? esc(tasaTxt(r.bonif)) + ' %' : '') + '</td><td class="num">' + (discr() ? esc(tasaTxt(r.tasa)) + ' %' : '—') + (r.ng ? ' <span class="cpr-ng" title="' + esc('No gravado: ' + r.ng.cod + ' · ' + r.ng.des) + '">+ NG</span>' : '') + '</td><td class="num"><strong>'
        + money(netoDet(r)) + '</strong></td><td class="num' + (dif ? ' cpr-dif' : '') + '" title="' + (dif ? 'Cambia a ' + money(nuevo) : '') + '">' + money(r.costoAct) + '</td><td>'
        + (editando ? '<button type="button" class="btn ghost btnQuitar">Quitar</button>' : '') + '</td></tr>';
    }).join('') : '<tr class="cpr-vacio"><td colspan="10">' + (editando ? 'Todavía no cargaste artículos. Buscá uno en "Cargar renglón" y tocá Sumar.' : 'Sin artículos.') + '</td></tr>';
    ultimo = null;
    $('cprCuenta').textContent = dets.length + (dets.length === 1 ? ' artículo' : ' artículos');
    $('cprTotDet').textContent = money(dets.reduce(function (a, r) { return a + netoDet(r); }, 0));
    totales();
  }
  function totales() {
    var d = discr(), tN = 0, tI = 0, tO = 0;
    TASAS.forEach(function (t, i) {
      var art = 0;
      dets.forEach(function (r) { if (d ? Math.abs(r.tasa - t) < 0.001 : i === 0) art += netoDet(r); });
      var otr = d ? num($('aOtr' + i).value) : TASAS.reduce(function (a, x, j) { return a + num($('aOtr' + j).value); }, 0);
      if (!d && i > 0) { art = 0; otr = 0; }
      var neto = r2(art + otr);
      $('aArt' + i).textContent = money(art); $('aNet' + i).textContent = money(neto);
      if (d) {
        if (!ivaManual[i]) $('aIva' + i).value = neto ? money(r2(neto * t / 100)) : '';
        tN += neto; tI += num($('aIva' + i).value);
      } else if (i === 0) tO += neto;
    });
    if (d) dets.forEach(function (r) { if (!(r.tasa > 0)) tO += netoDet(r); });
    OTROS.forEach(function (id) { tO += num($(id).value); });
    regs.forEach(function (r) { tO += r.imp; });
    var ngs = pintarNg();
    Object.keys(ngs).forEach(function (k) { tO += num(ngVal[k] || ''); });
    $('tNeto').textContent = money(tN); $('tIva').textContent = money(tI); $('tOtros').textContent = money(tO);
    $('tTotal').textContent = (esNC() ? '− ' : '') + money(r2(tN + tI + tO));
  }

  // --- conceptos no gravados de los artículos (tabla NoGravado): un importe obligatorio por concepto
  function ngConceptos() {
    var out = {};
    dets.forEach(function (r) {
      if (!r.ng) return;
      var k = String(r.ng.cod), c = out[k] = out[k] || { ng: r.ng, cant: 0, neto: 0, arts: [] };
      c.cant += num(r.cant); c.neto += netoDet(r);
      if (c.arts.indexOf(r.codigo) < 0) c.arts.push(r.codigo);
    });
    return out;
  }
  function ngSugerido(c) {
    if (c.ng.mod === 3 && c.ng.monto > 0) return r2(c.cant * c.ng.monto);
    if (c.ng.mod === 1 && c.ng.tasa > 0) return r2(c.neto * c.ng.tasa / 100);
    return 0;
  }
  function pintarNg() {
    var cs = ngConceptos(), ks = Object.keys(cs), box = $('cNgCon'), key = ks.join(',') + '|' + (editando ? 1 : 0);
    box.hidden = !ks.length;
    if (key !== ngKey) {
      ngKey = key;
      box.innerHTML = ks.length ? '<div class="cpr-ngc-tit">Conceptos no gravados de los artículos <small>importe que trae la factura (obligatorio)</small></div><div class="cli-grid">'
        + ks.map(function (k) {
          var c = cs[k];
          return '<div class="w4"><label for="ng_' + k + '">' + esc(k + ' · ' + c.ng.des) + (c.ng.interno ? ' <small>(imp. internos)</small>' : '') + ' <span class="req">*</span></label>'
            + '<input id="ng_' + k + '" data-cod="' + k + '" type="text" inputmode="decimal" class="cli-dec fe-num cpr-ngi" autocomplete="off"' + (editando ? '' : ' disabled') + ' value="' + esc(ngVal[k] || '') + '">'
            + '<small class="cpr-ngc-art" id="ngA_' + k + '"></small></div>';
        }).join('') + '</div>' : '';
    }
    ks.forEach(function (k) {
      var c = cs[k], s = ngSugerido(c), n = $('ngA_' + k);
      if (n) n.textContent = 'Artículos: ' + c.arts.join(', ') + (s ? ' · sugerido $ ' + money(s) + ' (doble clic)' : '');
      if ($('ng_' + k)) $('ng_' + k).setAttribute('data-sug', s || '');
    });
    return cs;
  }
  $('cNgCon').addEventListener('input', function (e) {
    var n = e.target; if (!n.classList.contains('cpr-ngi')) return;
    n.value = n.value.replace(/[^\d,.]/g, '');
    ngVal[n.getAttribute('data-cod')] = n.value;
    totales();
  });
  $('cNgCon').addEventListener('focusout', function (e) {
    var n = e.target; if (!n.classList.contains('cpr-ngi') || !n.value) return;
    n.value = money(num(n.value)); ngVal[n.getAttribute('data-cod')] = n.value;
  });
  $('cNgCon').addEventListener('dblclick', function (e) {
    var n = e.target; if (!n.classList.contains('cpr-ngi') || n.disabled || !n.getAttribute('data-sug')) return;
    n.value = money(+n.getAttribute('data-sug')); ngVal[n.getAttribute('data-cod')] = n.value; totales();
  });
  $('cNgCon').addEventListener('keydown', function (e) {
    var n = e.target; if (e.key !== 'Enter' || !n.classList.contains('cpr-ngi')) return;
    e.preventDefault();
    var all = Array.prototype.slice.call($('cNgCon').querySelectorAll('.cpr-ngi')), i = all.indexOf(n);
    if (i < all.length - 1) { all[i + 1].focus(); all[i + 1].select(); } else $('iEx').focus();
  });

  // --- proveedor
  function suggest(inp, box, url, elegir) {
    var t = null;
    function pintar(items) {
      box.innerHTML = items.map(function (it) {
        return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '"><strong>' + esc(it.codigo + ' · ' + it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
      }).join('');
      box.hidden = !items.length;
    }
    var pedido = 0;
    function buscar(v) {
      var n = ++pedido;
      getJ(B + url + '&q=' + encodeURIComponent(v)).then(function (d) { if (d.ok && n === pedido) pintar(d.items || []); });
    }
    function cerrarBox() { clearTimeout(t); pedido++; box.hidden = true; }
    inp.addEventListener('input', function () {
      clearTimeout(t);
      var v = inp.value.trim();
      if (!v) { cerrarBox(); return; }
      t = setTimeout(function () { buscar(v); }, 220);
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var v = inp.value.trim();
      if (!v && inp.id === 'cArt' && dets.length) { cerrarBox(); siguiente(inp); return; }
      if (!v) { clearTimeout(t); buscar(''); return; }
      var first = box.hidden ? null : box.querySelector('.suggest-item');
      cerrarBox();
      elegir(first ? first.getAttribute('data-cod') : v);
    });
    box.addEventListener('click', function (e) { var b = e.target.closest('.suggest-item'); if (b) { cerrarBox(); elegir(b.getAttribute('data-cod')); } });
  }
  document.addEventListener('click', function (e) { if (!e.target.closest('.live-search')) document.querySelectorAll('.lit-cpr .suggest').forEach(function (b) { b.hidden = true; }); });

  function elegirProv(cod) {
    $('suggestCprProv').hidden = true;
    getJ(B + 'prov&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error); return; }
      prov = d.row;
      $('cProv').value = prov.cod; $('cProvNom').value = prov.nom; $('cCuit').value = prov.cuit; $('cSiv').value = prov.sivDes;
      var s = 'Cuenta corriente: debe $ ' + money(prov.deuda);
      if (prov.favor > 0) s += ' · notas de crédito sin aplicar $ ' + money(prov.favor);
      $('cSaldo').textContent = s;
      if ($('cTal').querySelector('option[value="' + prov.talSug + '"]')) { $('cTal').value = prov.talSug; tipoCambio(); }
      pintarDets();
      $('cPv').focus(); $('cPv').select();
      chequearDup();
    });
  }
  suggest($('cProv'), $('suggestCprProv'), 'prov-buscar', elegirProv);
  $('cProv').addEventListener('input', function () { if (prov && $('cProv').value.trim() !== prov.cod) { prov = null; $('cProvNom').value = $('cCuit').value = $('cSiv').value = ''; $('cSaldo').textContent = ''; } });

  function chequearDup() {
    var b = $('cDup');
    if (!prov || !$('cPv').value || !$('cNro').value) { b.hidden = true; return; }
    getJ(B + 'existe&pro=' + encodeURIComponent(prov.cod) + '&tal=' + encodeURIComponent($('cTal').value) + '&pv=' + encodeURIComponent($('cPv').value)
      + '&nro=' + encodeURIComponent($('cNro').value)).then(function (d) {
      b.textContent = d.ok && d.msg ? d.msg : ''; b.hidden = !(d.ok && d.msg);
    });
  }
  $('cPv').addEventListener('blur', function () { if ($('cPv').value) $('cPv').value = pad($('cPv').value.replace(/\D/g, ''), 5); chequearDup(); });
  $('cNro').addEventListener('blur', function () { if ($('cNro').value) $('cNro').value = pad($('cNro').value.replace(/\D/g, ''), 8); chequearDup(); });
  $('cTal').addEventListener('change', function () { tipoCambio(); pintarDets(); chequearDup(); });
  $('cFec').addEventListener('change', function () {
    var f = $('cFec').value;
    if (!f) return;
    $('cMes').value = f.slice(0, 7);
    if ($('cPago').value === 'cc' && !esNC()) $('cVto').value = sumaDias(f, C.dias);
  });
  $('cPago').addEventListener('change', pagoCambio);

  // --- artículos
  function loadArt(cod) {
    $('suggestCprArt').hidden = true;
    if (!cod) return;
    getJ(B + 'art&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error); limpiarArt(); return; }
      pending = d.row;
      $('cArt').value = d.row.codigo; $('cArtNom').value = d.row.nombre; $('cArtIva').value = tasaTxt(d.row.tasa) + ' %' + (d.row.ng ? ' + NG' : '');
      if (!$('cCos').value) $('cCos').value = d.row.costo ? money(d.row.costo) : '';
      $('cCan').focus();
    });
  }
  suggest($('cArt'), $('suggestCprArt'), 'art-buscar', loadArt);
  $('cArt').addEventListener('input', function () { pending = null; });
  function addDet() {
    if (!editando) return;
    var cod = $('cArt').value.trim();
    if (!pending || pending.codigo !== cod) { if (cod) loadArt(cod); else say('Buscá un artículo.'); return; }
    var can = num($('cCan').value), cos = num($('cCos').value), bon = num($('cBon').value);
    if (can <= 0) { say('La cantidad tiene que ser mayor a cero.'); $('cCan').focus(); return; }
    if (cos < 0) { say('El costo no puede ser negativo.'); $('cCos').focus(); return; }
    if (bon < 0 || bon >= 100) { say('La bonificación va de 0 a 99,99 %.'); $('cBon').focus(); return; }
    if (discr() && pending.tasa > 0 && TASAS.indexOf(pending.tasa) < 0) { say('Ese artículo tiene IVA ' + tasaTxt(pending.tasa) + ' %: acá se manejan 21, 10,5 y 27 %.'); return; }
    var r = { codigo: pending.codigo, nombre: pending.nombre, tasa: pending.tasa, ng: pending.ng || null, costoAct: pending.costo, cant: String(can), costo: cos, bonif: bon,
      serie: !!pending.serie, series: [] };
    var pos = pending.pos;
    var meter = function () {
      if (pos != null) dets.splice(pos, 0, r); else dets.push(r);
      ultimo = r; ivaManual = {};
      limpiarArt();
      pintarDets();
      var nv = document.querySelector('#tblCpr tr.cpr-nuevo'); if (nv) nv.scrollIntoView({ block: 'nearest' });
      $('cArt').focus();
    };
    if (!r.serie || !$('cStock').checked) { meter(); return; }
    if (Math.round(can) !== can) { say(r.codigo + ' usa número de serie: la cantidad tiene que ser entera.'); $('cCan').focus(); return; }
    pedirSeries(r, pending.series || []).then(function (l) {
      if (!l) { say('Sin series no se suma el renglón: cada unidad necesita la suya.'); $('cCan').focus(); return; }
      r.series = l;
      meter();
    });
  }
  // Números de serie: la factura de compra las carga (entran); la nota de crédito elige entre las que hay en stock (vuelven al proveedor).
  function pedirSeries(r, actuales) {
    var cant = Math.round(num(r.cant));
    if (!esNC()) {
      return LitSerie.pedir({ titulo: 'Series que entran', cod: r.codigo, nombre: r.nombre, cant: cant, modo: 'cargar', actuales: actuales });
    }
    return getJ(B + 'series-disp&id=' + encodeURIComponent(r.codigo)).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudieron leer las series.'); return null; }
      var usadas = [];
      dets.forEach(function (x) { if (x !== r && x.codigo === r.codigo && x.series) usadas = usadas.concat(x.series); });
      return LitSerie.pedir({ titulo: 'Series que vuelven al proveedor', cod: r.codigo, nombre: r.nombre, cant: cant, modo: 'elegir', actuales: actuales,
        disponibles: d.items.filter(function (s) { return usadas.indexOf(s) < 0; }) });
    });
  }
  function serieRen(r) {
    if (!r.serie || !$('cStock').checked) return '';
    var n = (r.series || []).length, falta = n !== Math.round(num(r.cant));
    return (n ? '<div class="ser-txt-ren">S/N: ' + esc(r.series.join(', ')) + '</div>' : '')
      + (editando ? '<button type="button" class="ser-btn btnSeries' + (falta ? ' is-falta' : '') + '">' + (falta ? 'Cargar series (' + n + ' de ' + esc(r.cant) + ')' : 'Cambiar series') + '</button>' : '');
  }
  $('tblCpr').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSeries'); if (!b || !editando) return;
    var r = dets[+b.closest('tr').getAttribute('data-i')];
    if (r) pedirSeries(r, r.series).then(function (l) { if (l) { r.series = l; pintarDets(); } });
  });
  $('btnAddDet').addEventListener('click', addDet);
  $('cStock').addEventListener('change', pintarDets);
  $('cCan').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('cCos').focus(); $('cCos').select(); } });
  $('cCos').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('cBon').focus(); } });
  $('cBon').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addDet(); } });
  $('tblCpr').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitar'); if (!b || !editando) return;
    dets.splice(+b.closest('tr').getAttribute('data-i'), 1); ivaManual = {}; pintarDets();
  });
  $('tblCpr').addEventListener('dblclick', function (e) {
    if (!editando) return;
    var tr = e.target.closest('tbody tr[data-i]'); if (!tr) return;
    if (pending) { say('Primero sumá o borrá el artículo que está a medio cargar.'); return; }
    var i = +tr.getAttribute('data-i'), r = dets.splice(i, 1)[0];
    pending = { codigo: r.codigo, nombre: r.nombre, tasa: r.tasa, ng: r.ng, costo: r.costoAct, pos: i, serie: r.serie, series: r.series || [] };
    $('cArt').value = r.codigo; $('cArtNom').value = r.nombre; $('cArtIva').value = tasaTxt(r.tasa) + ' %' + (r.ng ? ' + NG' : '');
    $('cCan').value = r.cant; $('cCos').value = money(r.costo); $('cBon').value = r.bonif ? tasaTxt(r.bonif) : '';
    pintarDets();
    $('cCan').focus();
  });

  // --- importes
  document.querySelectorAll('.lit-cpr .cpr-imp').forEach(function (n) {
    n.addEventListener('input', function () {
      n.value = n.value.replace(/[^\d,.]/g, '');
      if (/^aIva/.test(n.id)) ivaManual[+n.id.slice(4)] = n.value !== '';
      if (/^aOtr/.test(n.id)) ivaManual[+n.id.slice(4)] = false;
      totales();
    });
    n.addEventListener('blur', function () { if (n.value) n.value = money(num(n.value)); });
  });

  // --- regímenes especiales (percepciones con código, como frm_cargaRegimen del Visual)
  function pintarRegs() {
    $('tblReg').querySelector('tbody').innerHTML = regs.length ? regs.map(function (r, i) {
      return '<tr data-i="' + i + '"><td>' + esc(r.cod) + '</td><td>' + esc(r.art) + '</td><td>' + esc(r.des) + '</td><td class="num">' + money(r.imp) + '</td><td class="num">' + money(r.base)
        + '</td><td>' + (editando ? '<button type="button" class="btn ghost btnQuitarReg">Quitar</button>' : '') + '</td></tr>';
    }).join('') : '<tr><td colspan="6">Sin regímenes especiales.</td></tr>';
    $('regTot').textContent = money(regs.reduce(function (a, r) { return a + r.imp; }, 0));
    totales();
  }
  function addReg() {
    var r = C.regs[+$('rSel').value], imp = r2(num($('rImp').value)), base = r2(num($('rBase').value.trim() ? $('rBase').value : $('tNeto').textContent));
    if ($('rSel').value === '' || !r) { say('Elegí el régimen.'); $('rSel').focus(); return; }
    if (imp <= 0) { say('Cargá el importe del régimen.'); $('rImp').focus(); return; }
    var i = -1;
    regs.forEach(function (x, j) { if (x.cod === r.cod && x.art === r.art) i = j; });
    if (i >= 0 && !window.confirm('El régimen ' + r.cod + (r.art ? ' art. ' + r.art : '') + ' ya está cargado. ¿Reemplazarlo?')) return;
    var fila = { cod: r.cod, art: r.art, des: r.des, imp: imp, base: base };
    if (i >= 0) regs[i] = fila; else regs.push(fila);
    $('rSel').value = ''; $('rImp').value = ''; $('rBase').value = '';
    pintarRegs();
    $('rSel').focus();
  }
  $('btnAddReg').addEventListener('click', addReg);
  $('rSel').addEventListener('change', function () {
    if ($('rSel').value !== '' && !$('rBase').value) $('rBase').value = money(num($('tNeto').textContent));
  });
  $('rSel').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    if ($('rSel').value === '') siguiente($('rBase')); else $('rImp').focus();
  });
  $('rImp').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('rBase').focus(); $('rBase').select(); } });
  $('rBase').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addReg(); } });
  $('tblReg').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitarReg'); if (!b || !editando) return;
    regs.splice(+b.closest('tr').getAttribute('data-i'), 1); pintarRegs();
  });
  $('tblReg').addEventListener('dblclick', function (e) {
    var tr = e.target.closest('tbody tr[data-i]'); if (!tr || !editando) return;
    var r = regs.splice(+tr.getAttribute('data-i'), 1)[0], k = -1;
    C.regs.forEach(function (x, j) { if (x.cod === r.cod && x.art === r.art) k = j; });
    $('rSel').value = k >= 0 ? String(k) : ''; $('rImp').value = money(r.imp); $('rBase').value = money(r.base);
    pintarRegs(); $('rImp').focus();
  });

  function errores(msgs, bad) {
    var b = $('cprErr');
    document.querySelectorAll('.is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
    b.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
    b.hidden = false;
    (bad || []).forEach(function (id) { if ($(id)) $(id).classList.add('is-bad'); });
    if (bad && bad[0] && $(bad[0])) $(bad[0]).focus(); else b.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }
  $('btnAgregar').addEventListener('click', function () {
    limpiar(); setEdit(true);
    $('cFec').value = hoy(); $('cMes').value = hoy().slice(0, 7); pagoCambio();
    $('cProv').focus();
  });
  $('btnCancelar').addEventListener('click', function () {
    if ((dets.length || prov) && !window.confirm('¿Descartar lo cargado?')) return;
    cerrar();
  });
  $('btnGrabar').addEventListener('click', function () {
    if (pending) { errores(['Hay un artículo a medio cargar: sumalo o borralo.']); return; }
    var msgs = [], bad = [];
    function f(id, m) { msgs.push(m); if (id) bad.push(id); }
    if (!prov) f('cProv', 'Elegí el proveedor.');
    var pvN = +$('cPv').value.replace(/\D/g, '');
    if (!pvN) f('cPv', 'Cargá el punto de venta.');
    else if (pvN > 9999) f('cPv', 'El punto de venta va de 1 a 9999.');
    if (!+$('cNro').value.replace(/\D/g, '')) f('cNro', 'Cargá el número.');
    if (!$('cFec').value) f('cFec', 'Cargá la fecha.');
    else if ($('cFec').value > new Date().toISOString().slice(0, 10)) f('cFec', 'La fecha no puede ser futura.');
    if (!$('cMes').value) f('cMes', 'Elegí el período del IVA.');
    if ($('cPago').value === 'cc' && !esNC() && !$('cVto').value) f('cVto', 'Cargá el vencimiento.');
    else if ($('cVto').value && $('cFec').value && $('cVto').value < $('cFec').value) f('cVto', 'El vencimiento no puede ser anterior a la fecha.');
    if ($('cStock').checked) dets.forEach(function (r) {
      if (r.serie && (r.series || []).length !== Math.round(num(r.cant))) f('', r.codigo + ' usa número de serie: cargá ' + r.cant + ' serie(s) en su renglón.');
    });
    var ngs = ngConceptos(), ngOut = {};
    Object.keys(ngs).forEach(function (k) {
      ngOut[k] = num(ngVal[k] || '');
      if (!(ngOut[k] > 0)) f('ng_' + k, 'Cargá el importe del no gravado ' + k + ' · ' + ngs[k].ng.des + ' (lo traen ' + ngs[k].arts.join(', ') + ').');
    });
    if (msgs.length) { errores(msgs, bad); return; }
    $('cprErr').hidden = true;
    var otros = {}, iva = {};
    TASAS.forEach(function (t, i) { var k = String(t); otros[k] = num($('aOtr' + i).value); iva[k] = discr() ? $('aIva' + i).value : ''; });
    var v = {
      pro: prov.cod, tal: $('cTal').value, pv: $('cPv').value, nro: $('cNro').value, fecha: $('cFec').value, mes: $('cMes').value.replace('-', ''),
      ctacte: $('cPago').value === 'cc', vto: $('cVto').value, stock: $('cStock').checked, costos: $('cCostos').checked, obs: $('cObs').value,
      arts: dets.map(function (r) { return { codigo: r.codigo, cant: num(r.cant), costo: num(r.costo), bonif: num(r.bonif), series: r.series || [] }; }),
      otros: otros, iva: iva,
      exento: num($('iEx').value), nograv: num($('iNg').value), piva: num($('iPiva').value), pdgr: num($('iPdgr').value), pmun: num($('iPmun').value), pnac: num($('iPnac').value),
      regs: regs.map(function (r) { return { cod: r.cod, art: r.art, imp: r.imp, base: r.base }; }),
      ngs: ngOut
    };
    var txt = '¿Grabar ' + talOpt().textContent + ' ' + $('cPv').value + '-' + $('cNro').value + ' de ' + prov.nom + ' por $ ' + $('tTotal').textContent + '?'
      + '\n\n' + ($('cPago').value === 'cc' ? 'Va a la cuenta corriente del proveedor.' : 'De contado (no queda deuda).')
      + (dets.length && $('cStock').checked ? '\n' + (esNC() ? 'Los artículos salen del stock.' : 'Los artículos entran al stock.') : '')
      + (dets.length && $('cCostos').checked ? '\nSe actualizan costos y precios de venta.' : '');
    if (!window.confirm(txt)) return;
    $('btnGrabar').disabled = true;
    postJ(B + 'grabar', { values: v }).then(function (d) {
      if (!d.ok) { errores([d.error || 'No se pudo grabar.']); $('btnGrabar').disabled = false; return; }
      say(d.msg);
      cerrar();
    }).catch(function () { errores(['No se pudo grabar (conexión).']); $('btnGrabar').disabled = false; });
  });

  limpiar();
  setEdit(false);
  $('btnAgregar').focus();
})();
</script>
JS;
}

function litoral_sim_cpr_informe(PDO $pdo)
{
    $prov = [];
    foreach ($pdo->query("SELECT pro_Cod, RTRIM(ISNULL(pro_RazSoc, '')) AS nom FROM proveedor ORDER BY pro_Cod") as $r) {
        $prov[] = ['cod' => (string)(int)$r['pro_Cod'], 'nom' => litoral_tab_str($r['nom'])];
    }
    $opts = function ($sel) use ($prov) {
        $h = '';
        foreach ($prov as $p) {
            $h .= '<option value="' . coscal_h($p['cod']) . '"' . ($p['cod'] === $sel ? ' selected' : '') . '>' . coscal_h($p['cod'] . ' · ' . $p['nom']) . '</option>';
        }
        return $h;
    };
    $primero = $prov ? $prov[0]['cod'] : '';
    $ultimo = $prov ? $prov[count($prov) - 1]['cod'] : '';
    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">Compras a proveedores entre dos fechas, agrupadas por proveedor: neto gravado, IVA, exento, percepciones, total y lo que queda por pagar '
        . 'en cuenta corriente. Las notas de crédito restan. Clic en un comprobante para ver su detalle' . (litoral_perm_puede('compras-carga') ? ' o eliminarlo' : '') . '.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w2"><label for="fDes">Desde fecha</label><input id="fDes" type="date" value="' . date('Y-m-01') . '"></div>';
    echo '<div class="w2"><label for="fHas">Hasta fecha</label><input id="fHas" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w4"><label for="fPd">Desde proveedor</label><select id="fPd">' . $opts($primero) . '</select></div>';
    echo '<div class="w4"><label for="fPh">Hasta proveedor</label><select id="fPh">' . $opts($ultimo) . '</select></div>';
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnVer">Ver informe</button>';
    echo '<button type="button" class="btn secondary" id="btnPrint">Imprimir</button>';
    echo '</div></section>';
    echo '<article class="coscal-rpt lit-rpt lit-iva-rpt" id="rptDoc" hidden>';
    echo litoral_rpt_head($pdo, 'Compras', 'Informe de compras', '<p id="rptPer"></p><p id="rptEmitido"></p>');
    echo '<style>@page{size:A4 landscape}</style>';
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div>';
    echo '</article></div>';
    echo '<script>window.LIT_CPRI = ' . json_encode(['base' => 'dashboardLitoral.php?menu=compras&item=compras-informe&ajax=', 'usuario' => litoral_usuario(),
        'borrar' => litoral_perm_puede('compras-carga')],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CPRI, B = C.base;
  function el(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function m0(n) { return n ? money(n) : ''; }
  function td(v, cls) { return '<td class="num' + (cls ? ' ' + cls : '') + '">' + v + '</td>'; }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function err(t) { var b = el('infErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }
  var K = ['neto', 'iva', 'exento', 'perc', 'total', 'saldo'];
  function cero() { var o = {}; K.forEach(function (k) { o[k] = 0; }); return o; }
  function sumar(a, r) { K.forEach(function (k) { a[k] += r[k] || 0; }); }
  function fila(cls, label, t, cols) {
    return '<tr class="' + cls + '"><td colspan="' + cols + '">' + label + '</td>' + K.map(function (k) { return td(money(t[k])); }).join('') + '<td></td></tr>';
  }
  function armar(R) {
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Fecha</th><th>Comprobante</th><th class="num">Neto gravado</th><th class="num">IVA</th>'
      + '<th class="num">Exento / no grav.</th><th class="num">Percep.</th><th class="num">Total</th><th class="num">Saldo a pagar</th><th>Pago</th></tr></thead><tbody>';
    if (!R.length) return h + '<tr><td colspan="9">No hay compras con ese filtro.</td></tr></tbody></table>';
    var T = cero(), G = null, act = null, n = 0;
    R.forEach(function (r) {
      if (r.proCod !== act) {
        if (G) h += fila('rpt-sub', 'Subtotal · ' + n + ' comprobante(s)', G, 2);
        act = r.proCod; G = cero(); n = 0;
        h += '<tr class="rpt-grp"><td colspan="9">' + esc(r.proCod + ' · ' + r.prov) + (r.cuit ? ' · CUIT ' + esc(r.cuit) : '') + '</td></tr>';
      }
      sumar(G, r); sumar(T, r); n++;
      var neg = r.total < 0 ? 'rpt-neg' : '';
      h += '<tr class="cpri-row" tabindex="0" data-id="' + r.id + '" title="Ver detalle"><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td>' + td(m0(r.neto), neg) + td(m0(r.iva), neg) + td(m0(r.exento), neg) + td(m0(r.perc), neg)
        + td(money(r.total), neg) + td(m0(r.saldo), neg) + '<td>' + esc(r.pago) + (r.sinIva ? ' · sin IVA cargado' : '') + '</td></tr>';
    });
    h += fila('rpt-sub', 'Subtotal · ' + n + ' comprobante(s)', G, 2);
    h += fila('rpt-sum', 'Total general · ' + R.length + ' comprobante(s)', T, 2);
    return h + '</tbody></table>';
  }
  var ocupado = false;
  function generar(alListo) {
    if (ocupado) return;
    el('infErr').hidden = true;
    if (!el('fDes').value || !el('fHas').value) { err('Elegí las fechas.'); return; }
    if (el('fPd').value && el('fPh').value && +el('fPd').value > +el('fPh').value) { err('El proveedor desde es mayor que el hasta.'); return; }
    ocupado = true; el('btnVer').disabled = el('btnPrint').disabled = true; el('btnVer').textContent = 'Armando…';
    fetch(B + 'datos&desde=' + encodeURIComponent(el('fDes').value) + '&hasta=' + encodeURIComponent(el('fHas').value) + '&provD=' + encodeURIComponent(el('fPd').value)
      + '&provH=' + encodeURIComponent(el('fPh').value), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (d) {
        if (!d.ok) { err(d.error || 'Error.'); return; }
        el('rptCuerpo').innerHTML = armar(d.rows || []);
        el('rptPer').textContent = 'Del ' + fechaEs(el('fDes').value) + ' al ' + fechaEs(el('fHas').value);
        var pd = el('fPd').selectedOptions[0], ph = el('fPh').selectedOptions[0];
        el('rptFiltro').innerHTML = '<span>Proveedor desde ' + esc(pd ? pd.textContent : '') + '</span><span>hasta ' + esc(ph ? ph.textContent : '') + '</span>';
        var now = new Date();
        el('rptEmitido').textContent = 'Emitido ' + now.toLocaleDateString('es-AR') + ' ' + now.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) + (C.usuario ? ' · ' + C.usuario : '');
        el('rptDoc').hidden = false;
        if (alListo) alListo(); else el('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
      }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; el('btnVer').disabled = el('btnPrint').disabled = false; el('btnVer').textContent = 'Ver informe'; });
  }
  function tasaTxt(t) { return String(t).replace('.', ','); }
  function cerrarVer() {
    document.querySelectorAll('#rptCuerpo .cpri-ver').forEach(function (x) { x.remove(); });
    document.querySelectorAll('#rptCuerpo .cpri-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
  }
  function ver(tr) {
    var abierto = tr.classList.contains('is-sel');
    cerrarVer();
    if (abierto) return;
    tr.classList.add('is-sel');
    fetch(B + 'ver&id=' + tr.getAttribute('data-id'), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { err(d.error || 'Error.'); return; }
      var x = d.row, h = '<div class="cpr-ver"><h4>' + esc(x.cte + ' · ' + x.prov + ' · ' + fechaEs(x.fecha)) + '</h4><p>' + esc(x.pago) + (x.stock.length ? ' · Stock: ' + esc(x.stock.join(', ')) : '') + '</p>';
      if (x.dets.length) {
        h += '<table class="cat-det"><thead><tr><th>Código</th><th>Detalle</th><th class="num">Cant.</th><th class="num">Costo unit.</th><th class="num">Bonif.</th><th class="num">IVA</th><th class="num">Neto</th></tr></thead><tbody>'
          + x.dets.map(function (r) {
            return '<tr><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre) + '</td><td class="num">' + esc(r.cant) + '</td><td class="num">' + money(r.costo) + '</td><td class="num">'
              + (r.bonif ? esc(tasaTxt(r.bonif)) + ' %' : '') + '</td><td class="num">' + (r.tasa ? esc(tasaTxt(r.tasa)) + ' %' : '—') + '</td><td class="num">' + money(r.neto) + '</td></tr>';
          }).join('') + '</tbody></table>';
      }
      if (x.iva) {
        var i = x.iva, partes = (i.alic || []).map(function (a) { return 'Neto ' + tasaTxt(a.tasa) + ' % $ ' + money(a.neto) + ' + IVA $ ' + money(a.iva); });
        if (i.exento) partes.push('Exento $ ' + money(i.exento));
        if (i.nograv) partes.push('No gravado $ ' + money(i.nograv));
        if (i.impint) partes.push('Imp. internos $ ' + money(i.impint));
        if (i.piva) partes.push('Perc. IVA $ ' + money(i.piva));
        if (i.pdgr) partes.push('Perc. IIBB $ ' + money(i.pdgr));
        if (i.pmun) partes.push('Perc. mun. $ ' + money(i.pmun));
        if (i.pnac) partes.push('Otros $ ' + money(i.pnac));
        h += '<p>IVA Compras (período ' + esc(i.mes.slice(4) + '/' + i.mes.slice(0, 4)) + '): ' + esc(partes.join(' · ')) + '</p>';
      } else h += '<p>No tiene IVA Compras cargado.</p>';
      if (x.obs) h += '<p>Obs.: ' + esc(x.obs) + '</p>';
      h += '<p><strong>Total $ ' + (x.total < 0 ? '− ' : '') + money(Math.abs(x.total)) + '</strong></p>';
      h += '<div class="form-actions">' + (C.borrar ? '<button type="button" class="btn ghost cpri-del">Eliminar esta compra</button>' : '')
        + '<button type="button" class="btn secondary cpri-cerrar">Cerrar</button></div></div>';
      var fila = document.createElement('tr');
      fila.className = 'cpri-ver no-print';
      fila.innerHTML = '<td colspan="9">' + h + '</td>';
      tr.parentNode.insertBefore(fila, tr.nextSibling);
      fila.querySelector('.cpri-cerrar').addEventListener('click', function () { cerrarVer(); tr.focus(); });
      var del = fila.querySelector('.cpri-del');
      if (del) del.addEventListener('click', function () {
        if (!window.confirm('¿Eliminar ' + x.cte + ' de ' + x.prov + '?\n\nSe borran la compra, su IVA Compras y la deuda en cuenta corriente, y el stock vuelve atrás. Los costos de los artículos no cambian.')) return;
        del.disabled = true;
        fetch(B + 'eliminar', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: x.id }) })
          .then(function (r) { return r.json(); }).then(function (res) {
            if (!res.ok) { window.alert(res.error || 'No se pudo eliminar.'); del.disabled = false; return; }
            window.alert(res.msg); generar(function () {});
          }).catch(function () { window.alert('Error de conexión.'); del.disabled = false; });
      });
    }).catch(function () { err('Error de conexión.'); });
  }
  el('rptCuerpo').addEventListener('click', function (e) {
    if (e.target.closest('.cpri-ver')) return;
    var tr = e.target.closest('.cpri-row'); if (tr) ver(tr);
  });
  el('rptCuerpo').addEventListener('keydown', function (e) {
    var tr = e.target.closest('.cpri-row'); if (tr && e.key === 'Enter') { e.preventDefault(); ver(tr); }
  });
  el('btnVer').addEventListener('click', function () { generar(); });
  el('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
  document.querySelectorAll('#infFiltro input, #infFiltro select').forEach(function (n) {
    n.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); generar(); } });
  });
})();
</script>
JS;
}
