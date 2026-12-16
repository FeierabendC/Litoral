<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_fac_emitir.php';
require_once __DIR__ . '/litoral_fac_grabar.php';

// Comprobante de origen → talonario de la nota de crédito (misma letra; el interno PED se devuelve con DVI).
const LITORAL_NC_TAL = ['FCA' => 'NCA', 'FCB' => 'NCB', 'FCC' => 'NCC', 'PED' => 'DVI',
    'HFA' => 'HNA', 'HFB' => 'HNB', 'HFC' => 'HNC', 'EFA' => 'ENA', 'EFB' => 'ENB', 'EFC' => 'ENC'];
const LITORAL_NC_INTERNOS = ['DVI'];
// Tiques de las impresoras fiscales (Hasar H, Epson E): sin CAE; la NC sale por la misma impresora (pantalla Emitir factura fiscal).
const LITORAL_NC_FISCAL = ['HFA', 'HFB', 'HFC', 'EFA', 'EFB', 'EFC'];

/** Clave de asociación como el Visual: tal_cod_anu = talonario de origen, nro_anu = PV (4) + número (8). */
function litoral_nc_clave(array $o)
{
    return [litoral_tab_str($o['tal']), str_pad(preg_replace('/\D+/', '', (string)$o['pv']), 4, '0', STR_PAD_LEFT)
        . str_pad(preg_replace('/\D+/', '', (string)$o['nro']), 8, '0', STR_PAD_LEFT)];
}

function litoral_nc_origen_sql()
{
    $orig = array_keys(LITORAL_NC_TAL);
    $s = litoral_fe_fiscal();
    $orig = $s ? [$s . 'FA', $s . 'FB', $s . 'FC', 'PED'] : array_diff($orig, LITORAL_NC_FISCAL);
    $tals = "'" . implode("','", $orig) . "'";
    $sinCae = "'" . implode("','", array_merge(LITORAL_NC_FISCAL, ['PED'])) . "'";
    return "SELECT id, RTRIM(tal_Cod) AS tal, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv, RTRIM(tal_Nro) AS nro, cli_cod, fecha,
            total, efectivo, ctacte, ISNULL(cheques, 0) AS cheques, ISNULL(otros, 0) AS otros, ISNULL(ncredito, 0) AS transf, ISNULL(tarjeta, 0) AS tarjeta,
            perc_dgr, perc_mun, lista, RTRIM(ISNULL(cli_cuit, '')) AS cuit, RTRIM(ISNULL(CAE, '')) AS cae
        FROM VentasCab
        WHERE RTRIM(tal_Cod) IN ($tals) AND ISNULL(anulado, 0) = 0 AND (RTRIM(tal_Cod) IN ($sinCae) OR RTRIM(ISNULL(CAE, '')) <> '')";
}

/** Lo ya acreditado por NC/devoluciones vigentes de ese comprobante: importes y cantidades por artículo. */
function litoral_nc_acreditado(PDO $pdo, array $o)
{
    [$tal, $nro] = litoral_nc_clave($o);
    $ncs = "'" . implode("','", array_values(LITORAL_NC_TAL)) . "'";
    $st = $pdo->prepare("SELECT id, total, efectivo, ctacte, perc_dgr, perc_mun FROM VentasCab
        WHERE RTRIM(tal_Cod) IN ($ncs) AND RTRIM(ISNULL(tal_cod_anu, '')) = ? AND RTRIM(ISNULL(nro_anu, '')) = ? AND cli_cod = ? AND ISNULL(anulado, 0) = 0");
    $st->execute([$tal, $nro, (int)$o['cli_cod']]);
    $out = ['total' => 0.0, 'efectivo' => 0.0, 'ctacte' => 0.0, 'dgr' => 0.0, 'mun' => 0.0, 'cant' => [], 'n' => 0];
    $ids = [];
    foreach ($st->fetchAll() as $r) {
        $ids[] = (int)$r['id'];
        $out['total'] += (float)$r['total'];
        $out['efectivo'] += (float)$r['efectivo'];
        $out['ctacte'] += (float)$r['ctacte'];
        $out['dgr'] += (float)$r['perc_dgr'];
        $out['mun'] += (float)$r['perc_mun'];
    }
    $out['n'] = count($ids);
    if ($ids) {
        litoral_um2_ensure($pdo);
        $q = $pdo->query('SELECT LTRIM(RTRIM(d.art_cod)) AS cod, ISNULL(u.equiv, 1) AS eq, SUM(d.cant) AS cant FROM VentasDet d
            LEFT JOIN lit_ventas_um u ON u.id_det = d.id
            WHERE d.id_ped IN (' . implode(',', $ids) . ') AND ISNULL(d.desc_extra, \'\') <> \'kit\' GROUP BY LTRIM(RTRIM(d.art_cod)), ISNULL(u.equiv, 1)');
        foreach ($q->fetchAll() as $r) {
            $k = litoral_nc_clave_cant($r['cod'], $r['eq']);
            $out['cant'][$k] = ($out['cant'][$k] ?? 0) + (float)$r['cant'];
        }
    }
    foreach (['total', 'efectivo', 'ctacte', 'dgr', 'mun'] as $k) {
        $out[$k] = litoral_fg_r2($out[$k]);
    }
    return $out;
}

/** Lo acreditado se cuenta por artículo y unidad: 2 kg y 50 clavos del mismo código no se mezclan. */
function litoral_nc_clave_cant($cod, $eq)
{
    return $cod . '|' . rtrim(rtrim(number_format((float)$eq, 6, '.', ''), '0'), '.');
}

/** Renglones del origen (sin las filas de componentes) con lo que queda por acreditar de cada uno. */
function litoral_nc_lineas(PDO $pdo, array $o, array $acr)
{
    $st = $pdo->prepare('SELECT id, LTRIM(RTRIM(art_cod)) AS cod, RTRIM(ISNULL(art_des, \'\')) AS des, cant, RTRIM(ISNULL(umed, \'\')) AS umed,
            punit, total, tasa_iva, p_descu, i_descu, RTRIM(ISNULL(desc_extra, \'\')) AS extra
        FROM VentasDet WHERE id_ped = ? ORDER BY id');
    $st->execute([(int)$o['id']]);
    $filas = $st->fetchAll();
    $eqs = litoral_um2_dets($pdo, array_column($filas, 'id'));
    $lineas = [];
    $resto = $acr['cant'];
    foreach ($filas as $r) {
        $comp = $r['extra'] === 'kit' && abs((float)$r['total']) < 0.005;
        if ($comp) {
            if ($lineas && $lineas[count($lineas) - 1]['kit']) {
                $k = &$lineas[count($lineas) - 1];
                $k['comps'][] = ['codigo' => $r['cod'], 'nombre' => $r['des'], 'umed' => $r['umed'],
                    'cant' => (float)$k['cant'] > 0 ? (float)$r['cant'] / (float)$k['cant'] : 0];
                unset($k);
            }
            continue;
        }
        $cant = (float)$r['cant'];
        $eq = $eqs[(int)$r['id']] ?? 1.0;
        $kc = litoral_nc_clave_cant($r['cod'], $eq);
        $ya = min($cant, max(0, $resto[$kc] ?? 0));
        $resto[$kc] = ($resto[$kc] ?? 0) - $ya;
        $lineas[] = [
            'idx' => count($lineas),
            'codigo' => $r['cod'],
            'nombre' => $r['des'],
            'umed' => $r['umed'],
            'cant' => $cant,
            'eq' => $eq,
            'pu' => litoral_fg_r2($r['punit']),
            'total' => litoral_fg_r2($r['total']),
            'tasa' => (float)$r['tasa_iva'],
            'p_descu' => (float)$r['p_descu'],
            'i_descu' => (float)$r['i_descu'],
            'kit' => $r['extra'] === 'kitcab' || $r['extra'] === 'kit',
            'extra' => in_array($r['extra'], ['kit', 'kitcab'], true) ? '' : $r['extra'],
            'comps' => [],
            'disp' => round($cant - $ya, 6),
        ];
    }
    foreach ($lineas as &$l) {
        if ($l['kit'] && !$l['comps']) {
            $q = $pdo->prepare('SELECT LTRIM(RTRIM(d.art_cod)) AS cod, d.cant, RTRIM(ISNULL(a.Descripcion, \'\')) AS des FROM kit_det d
                LEFT JOIN Articulos a ON LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) = LTRIM(RTRIM(d.art_cod))
                WHERE LTRIM(RTRIM(d.kit_cod)) = ? ORDER BY d.art_cod');
            $q->execute([$l['codigo']]);
            foreach ($q->fetchAll() as $c) {
                $l['comps'][] = ['codigo' => $c['cod'], 'nombre' => litoral_tab_str($c['des']), 'umed' => litoral_stm_umed($pdo, $c['cod']), 'cant' => (float)$c['cant']];
            }
        }
    }
    unset($l);
    return $lineas;
}

/** Alícuotas de un renglón ya grabado; un kit con componentes de distinta tasa se reparte por su precio de lista. */
function litoral_nc_partes(PDO $pdo, array $ol, array $tasas)
{
    $partes = [['t' => $ol['tasa'], 'p' => 1]];
    if ($ol['kit'] && $ol['comps']) {
        $porK = [];
        foreach ($ol['comps'] as $c) {
            $b = litoral_fe_art_base($pdo, $c['codigo'], 'Lis1');
            $k = (string)($tasas[(int)($b['TaIva'] ?? 0)] ?? $ol['tasa']);
            $porK[$k] = ($porK[$k] ?? 0) + max(0.0001, (float)($b['lis'] ?? 0)) * $c['cant'];
        }
        if (count($porK) > 1) {
            $sum = array_sum($porK);
            $partes = [];
            foreach ($porK as $k => $v) {
                $partes[] = ['t' => (float)$k, 'p' => $v / $sum];
            }
        }
    }
    return $partes;
}

function litoral_nc_origen(PDO $pdo, $id, $cliCod)
{
    $st = $pdo->prepare(litoral_nc_origen_sql() . ' AND id = ? AND cli_cod = ?');
    $st->execute([(int)$id, (int)$cliCod]);
    $o = $st->fetch();
    $st->closeCursor();
    if (!$o) {
        throw new DomainException('Ese comprobante no se puede acreditar (no es del cliente, está anulado o no tiene CAE).');
    }
    return $o;
}

/** Comprobantes del cliente con saldo para nota de crédito (lista del F10). */
function litoral_nc_origenes(PDO $pdo, $cliCod)
{
    $st = $pdo->prepare(litoral_nc_origen_sql() . ' AND cli_cod = ? ORDER BY fecha DESC, id DESC');
    $st->execute([(int)$cliCod]);
    $out = [];
    foreach ($st->fetchAll() as $o) {
        $acr = litoral_nc_acreditado($pdo, $o);
        $disp = litoral_fg_r2((float)$o['total'] - $acr['total']);
        if ($disp <= 0.005) {
            continue;
        }
        $out[] = [
            'id' => (int)$o['id'],
            'fecha' => substr((string)$o['fecha'], 0, 10),
            'tal' => $o['tal'],
            'nro' => $o['letra'] . ' ' . $o['pv'] . '-' . $o['nro'],
            'nc' => LITORAL_NC_TAL[$o['tal']],
            'total' => litoral_fg_r2($o['total']),
            'acreditado' => $acr['total'],
            'disp' => $disp,
        ];
        if (count($out) >= 60) {
            break;
        }
    }
    return $out;
}

/** Detalle del origen para cargar la NC en pantalla. */
function litoral_nc_detalle(PDO $pdo, $id, $cliCod)
{
    $o = litoral_nc_origen($pdo, $id, $cliCod);
    $acr = litoral_nc_acreditado($pdo, $o);
    $ncTal = litoral_fg_talonario($pdo, LITORAL_NC_TAL[$o['tal']]);
    if (!$ncTal) {
        throw new DomainException('Falta el talonario ' . LITORAL_NC_TAL[$o['tal']] . ' en la sucursal ' . LITORAL_FE_SUC . ' (Tablas Generales › Talonarios).');
    }
    $vuelven = litoral_serie_para_nc($pdo, litoral_serie_refs_venta($pdo, (int)$o['id']));
    $lineas = array_map(static function ($l) use ($pdo, $vuelven) {
        $l['serie'] = litoral_serie_usa($pdo, $l['codigo']);
        $l['seriesDisp'] = $l['serie'] ? ($vuelven[$l['codigo']] ?? []) : [];
        // Kit: por cada componente con serie, cuántas por kit y cuáles pueden volver.
        $l['compSerie'] = [];
        foreach ($l['kit'] ? $l['comps'] : [] as $c) {
            if (litoral_serie_usa($pdo, $c['codigo'])) {
                $l['compSerie'][] = ['codigo' => $c['codigo'], 'nombre' => $c['nombre'], 'cant' => (float)$c['cant'], 'disp' => $vuelven[$c['codigo']] ?? []];
            }
        }
        unset($l['comps']);
        return $l;
    }, litoral_nc_lineas($pdo, $o, $acr));
    return [
        'id' => (int)$o['id'],
        'tal' => $o['tal'],
        'nro' => $o['letra'] . ' ' . $o['pv'] . '-' . $o['nro'],
        'fecha' => substr((string)$o['fecha'], 0, 10),
        'total' => litoral_fg_r2($o['total']),
        'acreditado' => $acr['total'],
        'nc' => ['cod' => $ncTal['cod'], 'letra' => $ncTal['letra'], 'pv' => $ncTal['pv'], 'interno' => in_array($ncTal['cod'], LITORAL_NC_INTERNOS, true)],
        'lineas' => $lineas,
    ];
}

/**
 * Recalcula la NC en el servidor. Renglones = los del origen a su precio original; cantidades hasta lo que queda.
 * Percepciones y forma de devolución proporcionales al origen (lo que fue a cta. cte. vuelve a cta. cte., el efectivo se devuelve en efectivo).
 */
function litoral_nc_calc(PDO $pdo, array $in, $conSeries = true)
{
    $conf = litoral_fe_conf($pdo);
    $cliCod = trim((string)($in['cli'] ?? ''));
    $cli = litoral_fg_cliente($pdo, $cliCod);
    if (!$cli) {
        throw new DomainException('El código de cliente no existe.');
    }
    $o = litoral_nc_origen($pdo, $in['nc'] ?? 0, $cliCod);
    $acr = litoral_nc_acreditado($pdo, $o);
    $origLineas = litoral_nc_lineas($pdo, $o, $acr);
    $talCod = LITORAL_NC_TAL[$o['tal']];
    $tal = litoral_fg_talonario($pdo, $talCod);
    if (!$tal) {
        throw new DomainException('Falta el talonario ' . $talCod . ' en la sucursal ' . LITORAL_FE_SUC . ' (Tablas Generales › Talonarios).');
    }
    $interno = in_array($talCod, LITORAL_NC_INTERNOS, true);
    $origTal = litoral_fg_talonario($pdo, $o['tal']);
    if (!$interno) {
        if ((int)$tal['afip'] <= 0 || trim((string)$tal['pv_fe']) === '') {
            throw new DomainException('El talonario ' . $talCod . ' no tiene código ARCA o punto de venta electrónico.');
        }
        if (!$origTal || (int)$origTal['afip'] <= 0) {
            throw new DomainException('El talonario de origen ' . $o['tal'] . ' no tiene código ARCA.');
        }
    }
    $ven = litoral_fe_vendedor_grabar($pdo, $conf, $cli['ven_cod'] ?? 0);

    $fecha = (string)($in['fecha'] ?? '');
    $ts = strtotime($fecha);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || $ts === false) {
        throw new DomainException('La fecha no es válida.');
    }
    if ($ts < strtotime(substr((string)$o['fecha'], 0, 10))) {
        throw new DomainException('La nota de crédito no puede tener fecha anterior al comprobante que acredita.');
    }
    $dif = (int)round(($ts - strtotime(date('Y-m-d'))) / 86400);
    if (!$interno && ($dif < -5 || $dif > 5)) {
        throw new DomainException('ARCA solo acepta notas de crédito con fecha hasta 5 días antes o después de hoy.');
    }

    $dets = is_array($in['dets'] ?? null) ? $in['dets'] : [];
    if (!$dets) {
        throw new DomainException('La nota de crédito no tiene renglones.');
    }
    $tasas = litoral_fe_tasas($pdo);
    $lineas = [];
    $porT = [];
    $total = 0.0;
    $necesita = [];
    $usados = [];
    $completa = true;
    $pedidas = [];
    $seriesIn = [];
    $compSerIn = [];
    $serComp = [];
    foreach ($dets as $d) {
        $pedidas[(int)($d['idx'] ?? -1)] = litoral_fg_num($d['cant'] ?? 0);
        $seriesIn[(int)($d['idx'] ?? -1)] = $d['series'] ?? [];
        $compSerIn[(int)($d['idx'] ?? -1)] = $d['compSer'] ?? [];
    }
    foreach ($origLineas as $ol) {
        $cant = $pedidas[$ol['idx']] ?? 0.0;
        if ($cant < $ol['disp'] - 0.000001) {
            $completa = false;
        }
        if (!isset($pedidas[$ol['idx']])) {
            continue;
        }
        $n = $ol['idx'] + 1;
        $usados[$ol['idx']] = true;
        if ($cant <= 0) {
            throw new DomainException('Renglón ' . $n . ' (' . $ol['codigo'] . '): la cantidad tiene que ser mayor a cero.');
        }
        if ($cant > $ol['disp'] + 0.000001) {
            throw new DomainException('Renglón ' . $n . ' (' . $ol['codigo'] . '): se pueden acreditar hasta ' . litoral_num_corto($ol['disp']) . '.');
        }
        $tot = abs($cant - $ol['cant']) < 0.000001 ? $ol['total'] : litoral_fg_r2($ol['pu'] * $cant);
        $total += $tot;
        $partes = litoral_nc_partes($pdo, $ol, $tasas);
        foreach ($partes as $p) {
            $k = (string)$p['t'];
            $porT[$k] = ($porT[$k] ?? 0) + $tot * $p['p'];
        }
        $necesita[$ol['codigo']] = $necesita[$ol['codigo']] ?? ['cant' => 0, 'ctrl' => false, 'nom' => $ol['nombre'], 'comps' => $ol['kit'] ? $ol['comps'] : []];
        $necesita[$ol['codigo']]['cant'] += $cant * $ol['eq'];
        $series = $conSeries ? litoral_serie_check($pdo, $ol['codigo'], $cant, $seriesIn[$ol['idx']] ?? [], 'renglón ' . $n) : [];
        litoral_serie_acumular($necesita, $ol['codigo'], $series);
        $compSer = $conSeries && $ol['kit'] ? litoral_serie_check_kit($pdo, $ol['comps'], $cant, $compSerIn[$ol['idx']] ?? [], 'kit ' . $ol['codigo'] . ', renglón ' . $n) : [];
        foreach ($compSer as $cc => $l) {
            litoral_serie_acumular($serComp, $cc, $l);
        }
        $lineas[] = [
            'codigo' => $ol['codigo'],
            'nombre' => mb_substr($ol['nombre'], 0, 50),
            'umed' => substr($ol['umed'], 0, 6),
            'cant' => $cant,
            'eq' => $ol['eq'],
            'pu' => $ol['pu'],
            'total' => $tot,
            'tasa' => count($partes) === 1 ? (float)$partes[0]['t'] : 0.0,
            'p_descu' => $ol['p_descu'],
            'i_descu' => $ol['cant'] > 0 ? litoral_fg_r2($ol['i_descu'] * $cant / $ol['cant']) : 0,
            'kit' => $ol['kit'],
            'comps' => $ol['kit'] ? $ol['comps'] : [],
            'extra' => $ol['extra'],
            'series' => $series,
            'compSer' => $compSer,
        ];
    }
    if (count($usados) !== count($pedidas)) {
        throw new DomainException('Hay renglones que no pertenecen al comprobante de origen.');
    }
    $vuelven = litoral_serie_para_nc($pdo, litoral_serie_refs_venta($pdo, (int)$o['id']));
    foreach ($serComp as $cc => $x) {
        $rep = array_intersect($x['series'], $necesita[$cc]['series'] ?? []);
        if ($rep) {
            throw new DomainException('La serie ' . reset($rep) . ' de ' . $cc . ' está en un renglón suelto y en un kit.');
        }
    }
    litoral_serie_validar_venta($pdo, $necesita, true, LITORAL_FE_SUC, $vuelven);
    litoral_serie_validar_venta($pdo, $serComp, true, LITORAL_FE_SUC, $vuelven);
    $total = litoral_fg_r2($total);
    if ($total <= 0) {
        throw new DomainException('El total tiene que ser mayor a cero.');
    }

    ['iva' => $iva, 'neto' => $neto, 'exento' => $exento, 'netoPerc' => $netoPerc] = litoral_fg_netos($porT, $total, $tal['letra'] === 'C' || $interno);

    // Percepciones: la parte proporcional del origen; la NC que completa el saldo se lleva lo que quede.
    $origItems = litoral_fg_r2((float)$o['total'] - (float)$o['perc_dgr'] - (float)$o['perc_mun']);
    $perc = [];
    $percDgr = $percMun = 0.0;
    if (!$interno) {
        foreach (['dgr' => (float)$o['perc_dgr'], 'mun' => (float)$o['perc_mun']] as $k => $orig) {
            if ($orig <= 0) {
                continue;
            }
            $queda = litoral_fg_r2($orig - $acr[$k]);
            $imp = $completa ? $queda : min($queda, litoral_fg_r2($origItems > 0 ? $orig * $total / $origItems : 0));
            if ($imp <= 0) {
                continue;
            }
            $perc[] = ['tipo' => $k, 'id' => LITORAL_PERC_TRIB[$k], 'desc' => $k === 'dgr' ? 'Percepción IIBB' : 'Percepción municipal',
                'base' => $netoPerc, 'alic' => $netoPerc > 0 ? round($imp / $netoPerc * 100, 2) : 0, 'importe' => $imp];
            if ($k === 'dgr') {
                $percDgr = $imp;
            } else {
                $percMun = $imp;
            }
        }
    }
    $totalItems = $total;
    $total = litoral_fg_r2($total + $percDgr + $percMun);
    $dispOrig = litoral_fg_r2((float)$o['total'] - $acr['total']);
    if ($total > $dispOrig + 0.005) {
        throw new DomainException('La nota de crédito (' . number_format($total, 2, ',', '.') . ') supera lo que queda por acreditar del comprobante ('
            . number_format($dispOrig, 2, ',', '.') . ').');
    }

    // Devolución igual que se cobró el origen. La NC total (sin parciales antes) anula cupones, cheques y transferencias por el mismo medio;
    // la parcial devuelve en efectivo lo que no fue a cuenta corriente.
    $origCta = (float)$o['ctacte'];
    if ($completa) {
        $cta = litoral_fg_r2(max(0, $origCta - $acr['ctacte']));
        $cta = min($cta, $total);
    } else {
        $cta = (float)$o['total'] > 0 ? litoral_fg_r2($total * $origCta / (float)$o['total']) : 0.0;
    }
    $medios = ['tarjeta' => 0.0, 'cheques' => 0.0, 'transf' => 0.0, 'otros' => 0.0];
    $notas = [];
    $otrosMedios = (float)$o['tarjeta'] + (float)$o['cheques'] + (float)$o['transf'] + (float)$o['otros'] > 0.005;
    $revertir = $completa && $acr['n'] === 0 && abs($total - $dispOrig) < 0.01 && $otrosMedios;
    if ($revertir) {
        $rv = litoral_pago_reversible($pdo, (int)$o['id']);
        $medios = ['tarjeta' => $rv['tarjeta'], 'cheques' => $rv['cheques'], 'transf' => $rv['transf'], 'otros' => litoral_fg_r2($o['otros'])];
        $notas = $rv['notas'];
    } elseif ($otrosMedios) {
        $notas[] = $completa
            ? 'El comprobante ya tuvo notas de crédito parciales: sus cupones, cheques y transferencias no se anulan (revisalos en Cupones y en Cartera de cheques).'
            : 'Parcial: los cupones, cheques y transferencias del comprobante quedan como están.';
    }
    $efe = litoral_fg_r2($total - $cta - array_sum($medios));
    if ($efe < -0.005) {
        throw new LogicException('La devolución por medio de pago supera el total de la nota de crédito.');
    }
    $efe = max(0.0, $efe);

    if ($interno) {
        $doc = [99, '0'];
        $condIva = 0;
    } else {
        $rec = litoral_fe_cond_receptor($pdo, $cli['clisiv_cod']);
        if (!in_array($rec, LITORAL_FE_COND_A, true) && !in_array($rec, LITORAL_FE_COND_B, true)) {
            throw new DomainException('La condición IVA del cliente no tiene una condición ARCA vigente. Corregila en la ficha del cliente.');
        }
        $condIva = $rec;
        $doc = litoral_fg_doc($cli, $condIva);
    }
    [$talAnu, $nroAnu] = litoral_nc_clave($o);

    return [
        'conf' => $conf,
        'cliCod' => (int)$cliCod,
        'cli' => $cli,
        'tal' => $tal,
        'ven' => $ven,
        'lista' => (int)$o['lista'],
        'fecha' => $fecha,
        'g' => 0,
        'descGral' => 0,
        'lineas' => $lineas,
        'necesita' => $necesita,
        'serComp' => $serComp,
        'total' => $total,
        'totalItems' => $totalItems,
        'perc' => $perc,
        'percDgr' => litoral_fg_r2($percDgr),
        'percMun' => litoral_fg_r2($percMun),
        'neto' => $neto,
        'exento' => $exento,
        'iva' => $iva,
        'efectivo' => $efe,
        'ctacte' => $cta,
        'dias' => 0,
        'tarjeta' => $medios['tarjeta'],
        'cheques' => $medios['cheques'],
        'transf' => $medios['transf'],
        'otros' => $medios['otros'],
        'intTarjeta' => 0,
        'pago' => null,
        'notas' => $notas,
        'doc' => $doc,
        'condIva' => $condIva,
        'interno' => $interno,
        'nc' => [
            'revertir' => $revertir,
            'rv' => $medios,
            'id' => (int)$o['id'],
            'talAnu' => $talAnu,
            'nroAnu' => $nroAnu,
            'cuitAnu' => substr(preg_replace('/\D+/', '', $o['cuit']), 0, 16),
            'completa' => $completa && abs($total - $dispOrig) < 0.01,
            'asoc' => $interno ? null : ['tipo' => (int)$origTal['afip'], 'ptoVta' => (int)$origTal['pv_fe'], 'nro' => (int)$o['nro'],
                'cuit' => '', 'fecha' => substr((string)$o['fecha'], 0, 10), 'pvOrig' => (int)$o['pv']],
        ],
    ];
}

/** Vista previa de la NC (mismos cálculos que el grabado) para la pantalla. */
function litoral_nc_preview(PDO $pdo, array $in)
{
    $f = litoral_nc_calc($pdo, $in, false);
    return [
        'totalItems' => $f['totalItems'],
        'percDgr' => $f['percDgr'],
        'percMun' => $f['percMun'],
        'total' => $f['total'],
        'efectivo' => $f['efectivo'],
        'ctacte' => $f['ctacte'],
        'tarjeta' => $f['tarjeta'],
        'cheques' => $f['cheques'],
        'transf' => $f['transf'],
        'otros' => $f['otros'],
        'notas' => $f['notas'],
        'completa' => $f['nc']['completa'],
    ];
}
