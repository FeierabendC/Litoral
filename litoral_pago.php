<?php
require_once __DIR__ . '/litoral_db.php';

// Medios de pago de ventas (Visual frm_carga_pago, frm_carga_cupon, frm_cargacheques3, frm_cargaTranf) y movimientos de banco compartidos.
// Los importes que carga la pantalla son sin recargo. El recargo de tarjeta (interés del plan) sube los precios de los renglones con un
// coeficiente, como el Visual: tarjeta = cupones + recargo y el total de la factura queda igual a la suma de los medios.
// Columnas: VentasCab.otros = medio Otros, VentasCab.ncredito = transferencias (como el Visual); en caja otros = transferencias y ncredito = Otros.

const LITORAL_MB_DEPOSITO = '2';
const LITORAL_MB_TRANSF_REC = '3';
const LITORAL_MB_TRANSF_REAL = '4';
const LITORAL_MB_CHEQUE_LIB = '6';
const LITORAL_CH3_ESTADOS = [1 => 'En cartera', 2 => 'Depositado', 3 => 'Canjeado', 4 => 'Entregado', 5 => 'Rechazado', 6 => 'Sin datos'];
const LITORAL_PAGO_MAX = 20;
/** Origen de los movimientos de banco que genera el sistema (CtaCtebcos.origen): no se editan a mano. */
const LITORAL_BCO_ORIGEN = ['TRF' => 'Transferencia de una venta', 'DEP' => 'Depósito de cheques', 'OPC' => 'Cheque de una orden de pago',
    'OPT' => 'Transferencia de una orden de pago'];

function litoral_pago_r2($n)
{
    return round((float)$n + 0.0, 2);
}

function litoral_pago_num($v)
{
    $s = str_replace(',', '.', trim((string)$v));
    return is_numeric($s) ? (float)$s : 0.0;
}

function litoral_pago_money($n)
{
    return number_format((float)$n, 2, ',', '.');
}

function litoral_pago_fecha($v)
{
    $s = trim((string)$v);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false ? $s : '';
}

function litoral_pago_planes(PDO $pdo)
{
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $c = [];
    foreach ($pdo->query('SELECT p.id, p.tar_cod, RTRIM(ISNULL(t.tar_desc, \'\')) AS tar, p.cuotas, p.interes
        FROM tarj_planes p LEFT JOIN ttarjetas t ON t.tar_cod = p.tar_cod ORDER BY t.tar_desc, p.cuotas') as $r) {
        $cuo = (int)$r['cuotas'];
        $int = round((float)$r['interes'], 2);
        $c[(int)$r['id']] = [
            'id' => (int)$r['id'],
            'tar' => (int)$r['tar_cod'],
            'tarNom' => litoral_tab_str($r['tar']),
            'cuotas' => $cuo,
            'interes' => $int,
            'nom' => litoral_tab_str($r['tar']) . ' ' . ($cuo <= 1 ? '1 pago' : $cuo . ' cuotas') . ($int > 0 ? ' (+' . str_replace('.', ',', (string)$int) . ' %)' : ''),
        ];
    }
    return $c;
}

/** Bancos habilitados (cod => nombre). */
function litoral_pago_bancos(PDO $pdo)
{
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $c = [];
    foreach ($pdo->query('SELECT RTRIM(bco_codigo) AS cod, RTRIM(ISNULL(bco_descrip, \'\')) AS nom FROM Bancos WHERE bco_habili = 1 ORDER BY bco_codigo') as $r) {
        $c[litoral_tab_str($r['cod'])] = litoral_tab_str($r['nom']);
    }
    return $c;
}

/** Columnas de la web en CtaBan (Bancos › Cuentas bancarias): lit_trf_cli = acredita transferencias de clientes, lit_pagos = se usa para pagar a proveedores. */
function litoral_ctb_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    foreach (['lit_trf_cli', 'lit_pagos'] as $c) {
        if ($pdo->query("SELECT COL_LENGTH('CtaBan', '$c')")->fetchColumn() === null) {
            $pdo->exec("ALTER TABLE CtaBan ADD $c bit NOT NULL CONSTRAINT DF_CtaBan_$c DEFAULT 1");
        }
    }
    $ok = true;
}

/** Cuentas bancarias (ctb_Id => datos). $uso: 'trf' = acreditan transferencias de clientes, 'pagos' = pagos a proveedores. */
function litoral_pago_cuentas(PDO $pdo, $soloActivas = true, $uso = '')
{
    litoral_ctb_ensure($pdo);
    $out = [];
    foreach ($pdo->query('SELECT c.ctb_Id, RTRIM(c.ctbbco_Cod) AS bco, RTRIM(ISNULL(b.bco_descrip, \'\')) AS bnom, RTRIM(ISNULL(c.ctbbco_suc, \'\')) AS suc,
            RTRIM(ISNULL(c.ctb_cod, \'\')) AS cta, RTRIM(ISNULL(c.ctb_Desc, \'\')) AS des, RTRIM(ISNULL(c.ctb_Moneda, \'\')) AS mon, RTRIM(ISNULL(c.ctb_cbu, \'\')) AS cbu,
            c.ctb_SaldoI, c.ctb_Fecha, ISNULL(c.ctb_activo, 0) AS activo, c.lit_trf_cli, c.lit_pagos
        FROM CtaBan c LEFT JOIN Bancos b ON b.bco_codigo = c.ctbbco_Cod ORDER BY c.ctb_Desc, c.ctb_Id') as $r) {
        if ($soloActivas && !(int)$r['activo']) {
            continue;
        }
        if (($uso === 'trf' && !(int)$r['lit_trf_cli']) || ($uso === 'pagos' && !(int)$r['lit_pagos'])) {
            continue;
        }
        $id = (int)$r['ctb_Id'];
        $out[$id] = [
            'id' => $id,
            'bco' => litoral_tab_str($r['bco']),
            'bnom' => litoral_tab_str($r['bnom']),
            'suc' => litoral_tab_str($r['suc']),
            'cta' => litoral_tab_str($r['cta']),
            'des' => litoral_tab_str($r['des']),
            'mon' => litoral_tab_str($r['mon']),
            'cbu' => litoral_tab_str($r['cbu']),
            'saldoI' => litoral_pago_r2($r['ctb_SaldoI']),
            'fecha' => $r['ctb_Fecha'] ? substr((string)$r['ctb_Fecha'], 0, 10) : '',
            'activo' => (int)$r['activo'] === 1,
            'nom' => trim(litoral_tab_str($r['des']) . ' · ' . litoral_tab_str($r['bnom']) . ' ' . litoral_tab_str($r['cta'])),
        ];
    }
    return $out;
}

/** Saldo de la cuenta: saldo inicial + haber − debe (sin las filas "Saldo Ant" del Visual, conciliado = -1). */
function litoral_bco_saldo(PDO $pdo, $ctb, $antesDe = null)
{
    $sql = 'SELECT ISNULL(SUM(ccb_haber), 0) - ISNULL(SUM(ccb_debe), 0) FROM CtaCtebcos WHERE ccbctb_Id = ? AND conciliado <> -1';
    $args = [(int)$ctb];
    if ($antesDe) {
        $sql .= ' AND ccb_fecha < ?';
        $args[] = $antesDe;
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $mov = (float)$st->fetchColumn();
    $st = $pdo->prepare('SELECT ISNULL(ctb_SaldoI, 0) FROM CtaBan WHERE ctb_Id = ?');
    $st->execute([(int)$ctb]);
    return litoral_pago_r2((float)$st->fetchColumn() + $mov);
}

function litoral_bco_mov(PDO $pdo, $ctb, $fecha, $cod, $desc, $nro, $debe, $haber, $origen = null, $idOrigen = null)
{
    $st = $pdo->prepare('INSERT INTO CtaCtebcos (ccbctb_Id, ccb_fecha, ccb_codMB, ccb_descripcion, ccb_nrocompte, ccb_debe, ccb_haber, conciliado, origen, id_origen)
        OUTPUT INSERTED.ccb_Id VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)');
    $st->execute([(int)$ctb, $fecha, (string)$cod, mb_substr((string)$desc, 0, 20), mb_substr((string)$nro, 0, 20),
        litoral_pago_r2($debe), litoral_pago_r2($haber), $origen, $idOrigen]);
    $id = (int)$st->fetchColumn();
    $st->closeCursor();
    return $id;
}

/** Borra los movimientos de banco de un comprobante; si alguno ya está conciliado no se puede. */
function litoral_bco_borrar_origen(PDO $pdo, $origen, array $ids, $que)
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return;
    }
    $in = implode(',', $ids);
    $n = (int)$pdo->query("SELECT COUNT(*) FROM CtaCtebcos WHERE origen = '" . $origen . "' AND id_origen IN ($in) AND conciliado = 1")->fetchColumn();
    if ($n > 0) {
        throw new DomainException($que . ' tiene movimientos de banco ya conciliados: desconcilialos primero en Bancos › Conciliación bancaria.');
    }
    $pdo->exec("DELETE FROM CtaCtebcos WHERE origen = '" . $origen . "' AND id_origen IN ($in)");
}

function litoral_pago_cuit_txt($v)
{
    return preg_replace('/\D+/', '', (string)$v);
}

/**
 * Lee y valida los medios que manda la pantalla contra el total sin recargo.
 * ctx: sinCobro (remito), sinRecargo (registrar: los precios ya vienen con el recargo), soloEfeCta (comprobante de crédito registrado),
 *      soloEfe (comprobante interno PED / FC1),
 *      forzar (tique ya impreso: no bloquea por cheque repetido), cliNom, cliCuit.
 */
function litoral_pago_leer(PDO $pdo, $pago, $base, array $ctx = [])
{
    $pago = is_array($pago) ? $pago : [];
    $out = ['efectivo' => 0.0, 'ctacte' => 0.0, 'dias' => 0, 'otros' => 0.0, 'cupones' => [], 'cheques' => [], 'transf' => [],
        'tarjeta' => 0.0, 'chequesT' => 0.0, 'transfT' => 0.0, 'interes' => 0.0, 'recargo' => 0.0];
    if (!empty($ctx['sinCobro'])) {
        return $out;
    }
    $r2 = 'litoral_pago_r2';
    $out['efectivo'] = $r2(litoral_pago_num($pago['efectivo'] ?? 0));
    $out['ctacte'] = $r2(litoral_pago_num($pago['ctacte'] ?? 0));
    $out['otros'] = $r2(litoral_pago_num($pago['otros'] ?? 0));
    $out['dias'] = max(0, min(365, (int)($pago['dias'] ?? 0)));
    if ($out['efectivo'] < 0 || $out['ctacte'] < 0 || $out['otros'] < 0) {
        throw new DomainException('Los importes de pago no pueden ser negativos.');
    }
    $cup = is_array($pago['cupones'] ?? null) ? $pago['cupones'] : [];
    $che = is_array($pago['cheques'] ?? null) ? $pago['cheques'] : [];
    $tra = is_array($pago['transf'] ?? null) ? $pago['transf'] : [];
    if (count($cup) > LITORAL_PAGO_MAX || count($che) > LITORAL_PAGO_MAX || count($tra) > LITORAL_PAGO_MAX) {
        throw new DomainException('Demasiados cupones, cheques o transferencias (hasta ' . LITORAL_PAGO_MAX . ' de cada uno).');
    }
    if (!empty($ctx['soloEfeCta']) && ($cup || $che || $tra || $out['otros'] > 0)) {
        throw new DomainException('Un comprobante de crédito solo se devuelve en efectivo o en cuenta corriente.');
    }
    if (!empty($ctx['soloEfe']) && ($cup || $che || $tra || $out['otros'] > 0 || $out['ctacte'] > 0)) {
        throw new DomainException('El comprobante interno (FC1) se cobra solo en efectivo.');
    }

    $planes = $cup ? litoral_pago_planes($pdo) : [];
    foreach (array_values($cup) as $i => $c) {
        $n = 'Tarjeta ' . ($i + 1);
        $plan = $planes[(int)($c['plan'] ?? 0)] ?? null;
        if (!$plan) {
            throw new DomainException($n . ': el plan no existe (Tablas Generales › Tarjetas).');
        }
        $monto = $r2(litoral_pago_num($c['monto'] ?? 0));
        if ($monto <= 0) {
            throw new DomainException($n . ': el importe tiene que ser mayor a cero.');
        }
        $rec = !empty($ctx['sinRecargo']) ? 0.0 : $r2($monto * $plan['interes'] / 100);
        $out['cupones'][] = [
            'plan' => $plan['id'], 'tar' => $plan['tar'], 'tarNom' => $plan['tarNom'], 'cuotas' => $plan['cuotas'], 'nom' => $plan['nom'],
            'monto' => $monto, 'recargo' => $rec, 'total' => $r2($monto + $rec),
            'cupon' => substr(preg_replace('/\D+/', '', (string)($c['cupon'] ?? '')), 0, 20),
            'lote' => substr(preg_replace('/\D+/', '', (string)($c['lote'] ?? '')), 0, 20),
            'auto' => substr(preg_replace('/[^0-9A-Za-z]+/', '', (string)($c['auto'] ?? '')), 0, 20),
        ];
        $out['tarjeta'] += $monto;
        $out['interes'] += $rec;
    }

    $bancos = $che || $tra ? litoral_pago_bancos($pdo) : [];
    $vistos = [];
    $dup = $pdo->prepare('SELECT COUNT(*) FROM cheques3 WHERE RTRIM(ch3bco_Codigo) = ? AND RTRIM(ch3_Cta) = ? AND RTRIM(ch3_Nro) = ? AND ch3_Estado = 1');
    foreach (array_values($che) as $i => $c) {
        $n = 'Cheque ' . ($i + 1);
        $bco = litoral_tab_str($c['banco'] ?? '');
        if (!isset($bancos[$bco])) {
            throw new DomainException($n . ': el banco no existe o está inhabilitado (Tablas Generales › Bancos).');
        }
        $cta = mb_substr(litoral_tab_str($c['cuenta'] ?? ''), 0, 20);
        $nro = mb_substr(preg_replace('/\s+/', '', (string)($c['nro'] ?? '')), 0, 20);
        $vto = litoral_pago_fecha($c['vto'] ?? '');
        $imp = $r2(litoral_pago_num($c['importe'] ?? 0));
        $tit = mb_substr(litoral_tab_str($c['titular'] ?? ''), 0, 50);
        $cuit = litoral_pago_cuit_txt($c['cuit'] ?? '');
        if ($cta === '') {
            throw new DomainException($n . ': falta el número de cuenta del cheque.');
        }
        if (!preg_match('/^\d{1,8}$/', $nro) || (int)$nro === 0) {
            throw new DomainException($n . ': el número del cheque son 8 dígitos.');
        }
        $nro = str_pad($nro, 8, '0', STR_PAD_LEFT);
        if ($vto === '') {
            throw new DomainException($n . ': la fecha de vencimiento no es válida.');
        }
        if ($imp <= 0) {
            throw new DomainException($n . ': el importe tiene que ser mayor a cero.');
        }
        if ($tit === '') {
            throw new DomainException($n . ': falta el titular.');
        }
        if ($cuit !== '' && !litoral_fe_cuit_ok($cuit)) {
            throw new DomainException($n . ': el CUIT del titular no es válido.');
        }
        $k = $bco . '|' . $cta . '|' . $nro;
        if (isset($vistos[$k])) {
            throw new DomainException($n . ': está cargado dos veces.');
        }
        $vistos[$k] = true;
        if (empty($ctx['forzar'])) {
            $dup->execute([$bco, $cta, $nro]);
            if ((int)$dup->fetchColumn() > 0) {
                throw new DomainException($n . ' (' . $bancos[$bco] . ' cta. ' . $cta . ' nº ' . $nro . '): ya está en la cartera.');
            }
        }
        $out['cheques'][] = ['banco' => $bco, 'bancoNom' => $bancos[$bco], 'suc' => mb_substr(litoral_tab_str($c['suc'] ?? ''), 0, 20), 'cuenta' => $cta,
            'nro' => $nro, 'vto' => $vto, 'importe' => $imp, 'titular' => $tit, 'cuit' => $cuit];
        $out['chequesT'] += $imp;
    }

    // Transferencia: alcanza con el importe. Con cuenta de destino además entra al banco (Bancos › Movimientos).
    $ctas = $tra ? litoral_pago_cuentas($pdo, true, 'trf') : [];
    foreach (array_values($tra) as $i => $t) {
        $n = 'Transferencia ' . ($i + 1);
        $ctb = (int)($t['cuenta'] ?? 0);
        if ($ctb > 0 && !isset($ctas[$ctb])) {
            throw new DomainException($n . ': la cuenta de destino no existe, no está activa o no acredita transferencias de clientes (Bancos › Cuentas bancarias).');
        }
        $bco = litoral_tab_str($t['banco'] ?? '');
        if ($bco !== '' && !isset($bancos[$bco])) {
            throw new DomainException($n . ': el banco de origen no existe o está inhabilitado.');
        }
        $fecTxt = trim((string)($t['fecha'] ?? ''));
        $fec = litoral_pago_fecha($fecTxt);
        $nro = mb_substr(litoral_tab_str($t['nro'] ?? ''), 0, 20);
        $imp = $r2(litoral_pago_num($t['importe'] ?? 0));
        if ($fecTxt !== '' && $fec === '') {
            throw new DomainException($n . ': la fecha no es válida.');
        }
        if ($fec > date('Y-m-d')) {
            throw new DomainException($n . ': la fecha no puede ser posterior a hoy.');
        }
        if ($imp <= 0) {
            throw new DomainException($n . ': el importe tiene que ser mayor a cero.');
        }
        // Con número de operación de Mercado Pago: se valida contra Mercado Pago y entra a la cuenta configurada.
        $mp = preg_replace('/\D/', '', (string)($t['mp'] ?? ''));
        if ($mp !== '') {
            if (!function_exists('litoral_mp_cobro_ok')) {
                throw new DomainException($n . ': Mercado Pago no está disponible.');
            }
            if (isset($vistos['mp' . $mp])) {
                throw new DomainException($n . ': la operación ' . $mp . ' de Mercado Pago está cargada dos veces.');
            }
            $vistos['mp' . $mp] = true;
            $ok = litoral_mp_cobro_ok($pdo, $mp, $imp);
            $ctb = $ok['ctb'];
            $nro = $ok['id'];
            $bco = '';
            if (!isset($ctas[$ctb])) {
                throw new DomainException($n . ': la cuenta de Mercado Pago no está activa o no acredita transferencias de clientes (Bancos › Cuentas bancarias).');
            }
        }
        $out['transf'][] = ['cuenta' => $ctb, 'cuentaNom' => $ctb > 0 ? $ctas[$ctb]['nom'] : '', 'banco' => $bco, 'bancoNom' => $bco !== '' ? $bancos[$bco] : '',
            'fecha' => $fec, 'nro' => $nro, 'importe' => $imp, 'mp' => $mp !== ''];
        $out['transfT'] += $imp;
    }

    foreach (['tarjeta', 'chequesT', 'transfT', 'interes'] as $k) {
        $out[$k] = $r2($out[$k]);
    }
    $suma = $r2($out['efectivo'] + $out['ctacte'] + $out['otros'] + $out['tarjeta'] + $out['chequesT'] + $out['transfT']);
    if (abs($suma - (float)$base) > 0.005) {
        throw new DomainException('Lo cobrado ($ ' . litoral_pago_money($suma) . ') tiene que ser igual al total ($ ' . litoral_pago_money($base) . ').');
    }
    return $out;
}

/** Reparte el recargo real (total final − total sin recargo) entre los cupones con interés; el último absorbe el redondeo. */
function litoral_pago_recargo(array &$p, $recargo)
{
    $recargo = litoral_pago_r2($recargo);
    $p['recargo'] = $recargo;
    $con = array_keys(array_filter($p['cupones'], static function ($c) {
        return $c['recargo'] > 0;
    }));
    $acum = 0.0;
    foreach ($con as $j => $i) {
        $parte = $j === count($con) - 1 ? litoral_pago_r2($recargo - $acum) : litoral_pago_r2($recargo * $p['cupones'][$i]['recargo'] / $p['interes']);
        $acum += $parte;
        $p['cupones'][$i]['recargo'] = $parte;
        $p['cupones'][$i]['total'] = litoral_pago_r2($p['cupones'][$i]['monto'] + $parte);
    }
}

/** Total de tarjeta con recargo (lo que va a VentasCab.tarjeta y caja.tarjeta). */
function litoral_pago_tarjeta(array $p)
{
    return litoral_pago_r2($p['tarjeta'] + $p['recargo']);
}

/** Columna que vincula cupones, cheques y transferencias con su comprobante: id_fact (VentasCab) o id_rec (cabrecibo). */
function litoral_pago_col($col)
{
    return $col === 'id_rec' ? 'id_rec' : 'id_fact';
}

/**
 * Graba cupones, cheques en cartera y transferencias de una venta (dentro de la transacción de la factura).
 * doc: fecha, nroFc (B0003-00001234), cli, cliNom, caja; col = 'id_rec' si $idFact es un recibo.
 */
function litoral_pago_grabar(PDO $pdo, $idFact, array $p, array $doc)
{
    $col = litoral_pago_col($doc['col'] ?? '');
    if ($p['cupones']) {
        $st = $pdo->prepare("INSERT INTO tarj_movim (suc_cod, fecha, id_plan, tar_cod, cuotas, nro_fc, nro_cupon, importe, cobrado, neto, $col, nro_lote, nro_auto)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?)");
        foreach ($p['cupones'] as $c) {
            $st->execute([LITORAL_FE_SUC, $doc['fecha'], $c['plan'], $c['tar'], $c['cuotas'], substr($doc['nroFc'], 0, 14), $c['cupon'], $c['total'], (int)$idFact,
                $c['lote'] !== '' ? $c['lote'] : null, $c['auto'] !== '' ? $c['auto'] : null]);
        }
    }
    if ($p['cheques']) {
        $st = $pdo->prepare("INSERT INTO cheques3 (ch3emp_Codigo, ch3bco_Codigo, ch3_Suc, ch3_Cta, ch3_Nro, ch3_FIng, ch3_Vto, ch3_Imp, ch3cli_Cod, ch3cvt_Id,
                ch3_Estado, ch3_ctbId, caja_nro, titular, cuittitular, $col)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1, 0, ?, ?, ?, ?)");
        foreach ($p['cheques'] as $c) {
            $st->execute([LITORAL_PAR_EMP, $c['banco'], $c['suc'], $c['cuenta'], $c['nro'], $doc['fecha'], $c['vto'], $c['importe'], (int)$doc['cli'],
                (int)($doc['caja'] ?? 0), $c['titular'], $c['cuit'] !== '' ? $c['cuit'] : null, (int)$idFact]);
        }
    }
    if ($p['transf']) {
        $st = $pdo->prepare("INSERT INTO transferencias (fecha, bco_codigo, nro_tt, cli_cod, cli_razsoc, importe, cc, cont, estado, $col)
            OUTPUT INSERTED.id VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1, ?)");
        $usada = $pdo->prepare('SELECT COUNT(*) FROM transferencias WITH (UPDLOCK, HOLDLOCK) WHERE RTRIM(nro_tt) = ?');
        foreach ($p['transf'] as $t) {
            if (!empty($t['mp'])) {
                $usada->execute([$t['nro']]);
                if ((int)$usada->fetchColumn() > 0) {
                    throw new DomainException('La operación ' . $t['nro'] . ' de Mercado Pago ya se usó en otro comprobante.');
                }
            }
            $fec = $t['fecha'] !== '' ? $t['fecha'] : $doc['fecha'];
            $st->execute([$fec, $t['banco'], $t['nro'], (int)$doc['cli'], mb_substr((string)$doc['cliNom'], 0, 50), $t['importe'], $t['cuenta'], (int)$idFact]);
            $idT = (int)$st->fetchColumn();
            $st->closeCursor();
            if ($t['cuenta'] > 0) {
                litoral_bco_mov($pdo, $t['cuenta'], $fec, LITORAL_MB_TRANSF_REC, 'Trf ' . $doc['nroFc'], $t['nro'], 0, $t['importe'], 'TRF', $idT);
            }
        }
    }
}

/**
 * Lo que una nota de crédito total puede devolver por cada medio del comprobante: cupones sin cobrar, cheques en cartera y
 * transferencias sin conciliar. Lo que ya no está disponible se devuelve en efectivo.
 */
function litoral_pago_reversible(PDO $pdo, $idFact, $lock = false, $col = 'id_fact')
{
    $h = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    $id = (int)$idFact;
    $col = litoral_pago_col($col);
    $t = $pdo->query("SELECT ISNULL(SUM(importe), 0) AS tot, ISNULL(SUM(CASE WHEN cobrado = 0 THEN importe ELSE 0 END), 0) AS rev FROM tarj_movim$h WHERE $col = $id")->fetch();
    $c = $pdo->query("SELECT ISNULL(SUM(ch3_Imp), 0) AS tot, ISNULL(SUM(CASE WHEN ch3_Estado = 1 THEN ch3_Imp ELSE 0 END), 0) AS rev FROM cheques3$h WHERE $col = $id")->fetch();
    $x = $pdo->query("SELECT ISNULL(SUM(t.importe), 0) AS tot, ISNULL(SUM(CASE WHEN b.n IS NULL THEN t.importe ELSE 0 END), 0) AS rev
        FROM transferencias t$h
        LEFT JOIN (SELECT id_origen, COUNT(*) AS n FROM CtaCtebcos WHERE origen = 'TRF' AND conciliado = 1 GROUP BY id_origen) b ON b.id_origen = t.id
        WHERE t.$col = $id")->fetch();
    $out = ['tarjeta' => litoral_pago_r2($t['rev']), 'cheques' => litoral_pago_r2($c['rev']), 'transf' => litoral_pago_r2($x['rev']), 'notas' => [],
        'pend' => ['tarjeta' => litoral_pago_r2((float)$t['tot'] - (float)$t['rev']), 'cheques' => litoral_pago_r2((float)$c['tot'] - (float)$c['rev']),
            'transf' => litoral_pago_r2((float)$x['tot'] - (float)$x['rev'])]];
    if ((float)$t['tot'] - (float)$t['rev'] > 0.005) {
        $out['notas'][] = 'Hay cupones ya cobrados ($ ' . litoral_pago_money((float)$t['tot'] - (float)$t['rev']) . '): esa parte se devuelve en efectivo.';
    }
    if ((float)$c['tot'] - (float)$c['rev'] > 0.005) {
        $out['notas'][] = 'Hay cheques que ya no están en cartera ($ ' . litoral_pago_money((float)$c['tot'] - (float)$c['rev']) . '): esa parte se devuelve en efectivo.';
    }
    if ((float)$x['tot'] - (float)$x['rev'] > 0.005) {
        $out['notas'][] = 'Hay transferencias ya conciliadas ($ ' . litoral_pago_money((float)$x['tot'] - (float)$x['rev']) . '): esa parte se devuelve en efectivo.';
    }
    return $out;
}

/** Anula los medios del comprobante (NC total). Si cambiaron desde que se armó la NC, no graba. */
function litoral_pago_revertir(PDO $pdo, $idFact, array $esperado, $col = 'id_fact')
{
    $id = (int)$idFact;
    $col = litoral_pago_col($col);
    $rv = litoral_pago_reversible($pdo, $id, true, $col);
    foreach (['tarjeta', 'cheques', 'transf'] as $k) {
        if (abs($rv[$k] - (float)($esperado[$k] ?? 0)) > 0.005) {
            throw new DomainException('Cambiaron los cupones, cheques o transferencias del comprobante mientras lo anulabas. Volvé a elegirlo.');
        }
    }
    $pdo->exec("DELETE FROM tarj_movim WHERE $col = $id AND cobrado = 0");
    $pdo->exec("DELETE FROM cheques3 WHERE $col = $id AND ch3_Estado = 1");
    $libres = "SELECT t.id FROM transferencias t WHERE t.$col = $id
        AND NOT EXISTS (SELECT 1 FROM CtaCtebcos b WHERE b.origen = 'TRF' AND b.id_origen = t.id AND b.conciliado = 1)";
    $pdo->exec("DELETE FROM CtaCtebcos WHERE origen = 'TRF' AND id_origen IN ($libres)");
    $pdo->exec("DELETE FROM transferencias WHERE id IN ($libres)");
}

/** Pagos para la impresora fiscal (Hasar 2G, CodigoFormaPago). Las tarjetas van una por cupón con sus cuotas. */
function litoral_pago_fis(array $f)
{
    $out = [];
    if (($f['efectivo'] ?? 0) > 0.004) {
        $out[] = ['Efectivo', $f['efectivo'], 'Efectivo', 0];
    }
    foreach ($f['pago']['cupones'] ?? [] as $c) {
        $deb = stripos($c['tarNom'], 'debito') !== false || stripos($c['tarNom'], 'débito') !== false;
        $out[] = [mb_substr($c['tarNom'], 0, 30), $c['total'], $deb ? 'TarjetaDeDebito' : 'TarjetaDeCredito', $c['cuotas']];
    }
    if (($f['cheques'] ?? 0) > 0.004) {
        $out[] = ['Cheques', $f['cheques'], 'Cheque', 0];
    }
    if (($f['transf'] ?? 0) > 0.004) {
        $out[] = ['Transferencia', $f['transf'], 'TransferenciaBancaria', 0];
    }
    if (($f['otros'] ?? 0) > 0.004) {
        $out[] = ['Otros', $f['otros'], 'OtrosMediosPago', 0];
    }
    if (($f['ctacte'] ?? 0) > 0.004) {
        $out[] = ['Cuenta corriente', $f['ctacte'], 'CuentaCorriente', 0];
    }
    return $out;
}

/**
 * Formas de pago de un comprobante para mostrar e imprimir: [{nom, imp, corto}].
 * $c = fila de VentasCab (efectivo, tarjeta, cheques, ncredito = transferencias, otros, ctacte); $ccVto = vencimiento de la cta. cte.
 */
function litoral_pago_detalle(PDO $pdo, array $c, $ccVto = '', $col = 'id_fact')
{
    $id = (int)$c['id'];
    $col = litoral_pago_col($col);
    $out = [];
    $add = function ($nom, $imp, $corto) use (&$out) {
        if ((float)$imp > 0.004) {
            $out[] = ['nom' => $nom, 'imp' => litoral_pago_r2($imp), 'corto' => $corto];
        }
    };
    $add('Efectivo', $c['efectivo'] ?? 0, 'Contado');
    $tar = (float)($c['tarjeta'] ?? 0);
    if ($tar > 0.004) {
        $cup = $pdo->query("SELECT RTRIM(ISNULL(t.tar_desc, '')) AS tar, m.cuotas, m.importe, RTRIM(ISNULL(m.nro_cupon, '')) AS cupon
            FROM tarj_movim m LEFT JOIN ttarjetas t ON t.tar_cod = m.tar_cod WHERE m.$col = $id ORDER BY m.id")->fetchAll();
        $sum = 0.0;
        foreach ($cup as $r) {
            $cuo = (int)$r['cuotas'];
            $nom = trim(litoral_tab_str($r['tar']) ?: 'Tarjeta') . ' ' . ($cuo > 1 ? $cuo . ' cuotas' : '1 pago') . ($r['cupon'] !== '' ? ' (cupón ' . $r['cupon'] . ')' : '');
            $add($nom, $r['importe'], 'Tarjeta');
            $sum += (float)$r['importe'];
        }
        $add('Tarjeta', $tar - $sum, 'Tarjeta');
    }
    $che = (float)($c['cheques'] ?? 0);
    if ($che > 0.004) {
        $chs = $pdo->query("SELECT RTRIM(ISNULL(b.bco_descrip, '')) AS bco, RTRIM(ISNULL(h.ch3_Nro, '')) AS nro, h.ch3_Vto, h.ch3_Imp
            FROM cheques3 h LEFT JOIN Bancos b ON b.bco_codigo = h.ch3bco_Codigo WHERE h.$col = $id ORDER BY h.ch3_Id")->fetchAll();
        $sum = 0.0;
        foreach ($chs as $r) {
            $add('Cheque ' . litoral_tab_str($r['bco']) . ' nº ' . $r['nro'] . ($r['ch3_Vto'] ? ' vto. ' . date('d/m/Y', strtotime((string)$r['ch3_Vto'])) : ''), $r['ch3_Imp'], 'Cheque');
            $sum += (float)$r['ch3_Imp'];
        }
        $add('Cheques', $che - $sum, 'Cheque');
    }
    $add('Transferencia', $c['ncredito'] ?? 0, 'Transferencia');
    $add('Otros', $c['otros'] ?? 0, 'Otros');
    $add('Cuenta corriente' . ($ccVto ? ' (vence ' . date('d/m/Y', strtotime($ccVto)) . ')' : ''), $c['ctacte'] ?? 0, 'Cta. cte.');
    return $out;
}

/** Condición de venta corta para la cabecera del comprobante: "Contado / Tarjeta / Cta. cte.". */
function litoral_pago_condicion(array $pagos)
{
    $c = array_values(array_unique(array_column($pagos, 'corto')));
    return $c ? implode(' / ', $c) : 'Contado';
}

/** Catálogos que usa la pantalla de cobro. */
function litoral_pago_cfg(PDO $pdo)
{
    $b = [];
    foreach (litoral_pago_bancos($pdo) as $cod => $nom) {
        $b[] = [$cod, $nom];
    }
    $c = [];
    foreach (litoral_pago_cuentas($pdo, true, 'trf') as $x) {
        $c[] = ['id' => $x['id'], 'nom' => $x['nom']];
    }
    return ['planes' => array_values(litoral_pago_planes($pdo)), 'bancos' => $b, 'cuentas' => $c];
}
