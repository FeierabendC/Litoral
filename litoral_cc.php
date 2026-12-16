<?php
require_once __DIR__ . '/litoral_pago.php';
require_once __DIR__ . '/litoral_rpt.php';

// Cuenta corriente de clientes (Visual: frm_pagosCCC, frm_aplicar_pagos, frm_revertir_rec, frm_abmctacte, frm_infCCc).
// Saldo del cliente = SUM(ctacte.ISaldo) − SUM(ctacte.falta_aplicar): facturas adeudadas menos lo que tiene a favor sin aplicar.
// Recibo (talonario REC): cabrecibo + detalle_rec (una fila por factura imputada) + fila REC en ctacte (IHaber = capital imputado + a cuenta,
// falta_aplicar = a cuenta) + caja + medios (tarj_movim / cheques3 / transferencias con id_rec) + retenciones en IvaVentas (talonarios CG, CIB, CR, CRO).
// Interés punitorio: tasa diaria de tas_int (%), solo a clientes con cob_int; corre desde el vencimiento (o el último pago, si es posterior)
// sobre el saldo de la factura. Va aparte: se cobra en el recibo (pun_cobrados) pero no suma a la deuda ni al haber de la cuenta.
// cabrecibo: ncredito = transferencias (como el Visual), otro = medio Otros. En caja: otros = transferencias, ncredito = Otros (igual que las ventas).

const LITORAL_CC_RET = [
    'CG' => ['nom' => 'Ganancias', 'col' => 'ret_gcias', 'reg' => 'RGCIA'],
    'CIB' => ['nom' => 'Ingresos Brutos', 'col' => 'ret_otros', 'reg' => 'RIBB'],
    'CR' => ['nom' => 'Otras', 'col' => 'ret_otros', 'reg' => ''],
    'CRO' => ['nom' => 'Municipal', 'col' => 'perc_mun_pss', 'reg' => 'RMN'],
];
const LITORAL_CC_MAX = 60;

function litoral_cc_items()
{
    return ['cc-cobro', 'cc-recibos', 'cc-aplicar', 'cc-abm', 'cc-inf'];
}

function litoral_cc_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    foreach (['tarj_movim', 'cheques3', 'transferencias'] as $t) {
        if ($pdo->query("SELECT COL_LENGTH('$t', 'id_rec')")->fetchColumn() === null) {
            $pdo->exec("ALTER TABLE $t ADD id_rec bigint NOT NULL CONSTRAINT DF_{$t}_id_rec DEFAULT 0");
        }
    }
    if (!litoral_tab_exists($pdo, 'lit_rec_ret')) {
        $pdo->exec("CREATE TABLE lit_rec_ret (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_rec_ret PRIMARY KEY,
            id_rec bigint NOT NULL,
            tipo varchar(4) NOT NULL,
            reg_cod varchar(10) NULL,
            nro_cert varchar(30) NULL,
            fecha datetime NULL,
            importe float NOT NULL CONSTRAINT DF_lit_rec_ret_imp DEFAULT 0,
            tal_letra varchar(1) NULL,
            tal_pvta varchar(4) NULL,
            tal_nro varchar(8) NULL,
            iv_Id int NOT NULL CONSTRAINT DF_lit_rec_ret_iv DEFAULT 0
        )");
        $pdo->exec('CREATE INDEX IX_lit_rec_ret_rec ON lit_rec_ret (id_rec)');
    }
    if (!litoral_tab_exists($pdo, 'lit_cc_aplic')) {
        $pdo->exec("CREATE TABLE lit_cc_aplic (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_cc_aplic PRIMARY KEY,
            src_cc bigint NOT NULL,
            dst_cc bigint NOT NULL,
            importe float NOT NULL,
            id_rec bigint NOT NULL CONSTRAINT DF_lit_cc_aplic_rec DEFAULT 0,
            det_rec bigint NOT NULL CONSTRAINT DF_lit_cc_aplic_det DEFAULT 0,
            fecha datetime NOT NULL CONSTRAINT DF_lit_cc_aplic_fec DEFAULT GETDATE(),
            usuario varchar(30) NULL
        )");
        $pdo->exec('CREATE INDEX IX_lit_cc_aplic_src ON lit_cc_aplic (src_cc)');
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM sys.indexes WHERE name = 'IX_detalle_rec_comp'")->fetchColumn()) {
        $pdo->exec('CREATE INDEX IX_detalle_rec_comp ON detalle_rec (comp_id)');
    }
    $ok = true;
}

function litoral_cc_r2($v)
{
    return round((float)$v + 0.0, 2);
}

function litoral_cc_num($v)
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

function litoral_cc_money($n)
{
    return number_format((float)$n, 2, ',', '.');
}

function litoral_cc_fecha($v, $que, $max = true)
{
    $s = trim((string)$v);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || strtotime($s) === false) {
        throw new DomainException('Revisá ' . $que . '.');
    }
    if ($max && $s > date('Y-m-d')) {
        throw new DomainException(ucfirst($que) . ' no puede ser posterior a hoy.');
    }
    return $s;
}

function litoral_cc_d($v)
{
    return $v ? date('Y-m-d', strtotime((string)$v)) : '';
}

/** Importe en letras para el recibo: "CIENTO VEINTE MIL TRESCIENTOS CON 50/100". */
function litoral_cc_letras($n)
{
    $n = round(abs((float)$n), 2);
    $ent = (int)floor($n);
    $cent = (int)round(($n - $ent) * 100);
    $u = ['', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE',
        'DIECISEIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE', 'VEINTIUN', 'VEINTIDOS', 'VEINTITRES', 'VEINTICUATRO', 'VEINTICINCO',
        'VEINTISEIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];
    $d = ['', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];
    $c = ['', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS'];
    $tres = function ($x) use ($u, $d, $c) {
        if ($x === 100) {
            return 'CIEN';
        }
        $s = $c[intdiv($x, 100)];
        $r = $x % 100;
        $t = $r < 30 ? $u[$r] : $d[intdiv($r, 10)] . ($r % 10 ? ' Y ' . $u[$r % 10] : '');
        return trim($s . ' ' . $t);
    };
    if ($ent === 0) {
        $txt = 'CERO';
    } else {
        $partes = [];
        $mill = intdiv($ent, 1000000);
        $mil = intdiv($ent % 1000000, 1000);
        $res = $ent % 1000;
        if ($mill) {
            $partes[] = $mill === 1 ? 'UN MILLON' : $tres($mill) . ' MILLONES';
        }
        if ($mil) {
            $partes[] = $mil === 1 ? 'MIL' : $tres($mil) . ' MIL';
        }
        if ($res) {
            $partes[] = $tres($res);
        }
        $txt = implode(' ', $partes);
    }
    return $txt . ' CON ' . str_pad((string)$cent, 2, '0', STR_PAD_LEFT) . '/100';
}

function litoral_cc_cte($tal, $letra, $pv, $nro)
{
    return trim(litoral_tab_str($tal) . ' ' . litoral_tab_str($letra) . litoral_tab_str($pv) . '-' . litoral_tab_str($nro));
}

/** Tasa diaria de interés punitorio (%), Tablas Generales › Tasas de interés. */
function litoral_cc_tasa(PDO $pdo)
{
    static $t = null;
    if ($t === null) {
        $t = (float)$pdo->query('SELECT TOP 1 ISNULL(tasa_int, 0) FROM tas_int')->fetchColumn();
    }
    return $t;
}

function litoral_cc_lock(PDO $pdo, $res)
{
    $st = $pdo->prepare("DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 20000; SELECT @r");
    $st->execute([$res]);
    $r = (int)$st->fetchColumn();
    $st->closeCursor();
    if ($r < 0) {
        throw new DomainException('Hay otro comprobante grabándose en este talonario. Probá de nuevo en unos segundos.');
    }
}

function litoral_cc_tal(PDO $pdo, $cod)
{
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc, '')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv,
            RTRIM(ISNULL(tal_caja, '')) AS caja, tal_ActualNro AS actual
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?");
    $st->execute([LITORAL_FE_SUC, (string)$cod]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    $r['pv'] = substr(str_pad(preg_replace('/\D+/', '', (string)$r['pv']), 4, '0', STR_PAD_LEFT), -4);
    return $r;
}

/** Próximo número de un talonario interno, dentro de la transacción (lock por talonario como las ventas internas). */
function litoral_cc_nro_tomar(PDO $pdo, $cod)
{
    litoral_cc_lock($pdo, 'litoral_int_' . $cod);
    $st = $pdo->prepare('SELECT tal_ActualNro FROM Talonarios WITH (UPDLOCK) WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?');
    $st->execute([LITORAL_FE_SUC, (string)$cod]);
    $n = (int)preg_replace('/\D+/', '', (string)$st->fetchColumn()) + 1;
    $st->closeCursor();
    if ($n > 99999999) {
        throw new DomainException('El talonario ' . $cod . ' llegó al último número.');
    }
    return str_pad((string)$n, 8, '0', STR_PAD_LEFT);
}

function litoral_cc_nro_fijar(PDO $pdo, $cod, $nro)
{
    $pdo->prepare('UPDATE Talonarios SET tal_ActualNro = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?')->execute([$nro, LITORAL_FE_SUC, (string)$cod]);
}

// ---------- Clientes, saldo y deuda ----------

function litoral_cc_cli(PDO $pdo, $cod)
{
    $cod = preg_replace('/\D+/', '', (string)$cod);
    if ($cod === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT TOP 1 cli_cod, RTRIM(ISNULL(cli_razsoc, \'\')) AS nom, RTRIM(ISNULL(cli_cuit, \'\')) AS cuit, RTRIM(ISNULL(cli_tel, \'\')) AS tel,
            RTRIM(ISNULL(cli_direc, \'\')) AS dir, clisiv_cod, clitdc_Cod, RTRIM(ISNULL(cob_int, \'\')) AS cob_int, ISNULL(ctacte, 0) AS ctacte,
            RTRIM(ISNULL(s.siv_Desc, \'\')) AS siv_nom
        FROM clientes c LEFT JOIN SitIVA s ON RTRIM(s.siv_Cod) = CAST(c.clisiv_cod AS varchar(5)) WHERE ' . litoral_cli_cod_expr() . ' = ?');
    $st->execute([$cod]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    $id = (int)round((float)$r['cli_cod']);
    $s = litoral_cc_saldo($pdo, $id);
    return [
        'cod' => (string)$id,
        'nom' => litoral_tab_str($r['nom']),
        'cuit' => preg_replace('/\D+/', '', (string)$r['cuit']),
        'tel' => litoral_tab_str($r['tel']),
        'dir' => litoral_tab_str($r['dir']),
        'siv' => (string)(int)$r['clisiv_cod'],
        'sivNom' => litoral_tab_str($r['siv_nom']),
        'tdo' => (int)$r['clitdc_Cod'],
        'cobInt' => in_array(strtoupper(litoral_tab_str($r['cob_int'])), ['1', 'S'], true),
        'habCc' => (int)$r['ctacte'] !== 0,
        'deuda' => $s['deuda'],
        'favor' => $s['favor'],
        'saldo' => $s['saldo'],
    ];
}

function litoral_cc_saldo(PDO $pdo, $cli)
{
    $st = $pdo->prepare('SELECT ISNULL(SUM(ISaldo), 0) AS d, ISNULL(SUM(falta_aplicar), 0) AS f FROM ctacte WHERE cccli_Cod = ?');
    $st->execute([(int)$cli]);
    $r = $st->fetch();
    $st->closeCursor();
    $d = litoral_cc_r2($r['d']);
    $f = litoral_cc_r2($r['f']);
    return ['deuda' => $d, 'favor' => $f, 'saldo' => litoral_cc_r2($d - $f)];
}

function litoral_cc_cli_buscar(PDO $pdo, $q)
{
    $cod = litoral_cli_cod_expr();
    $sql = "SELECT TOP 40 $cod AS cod, RTRIM(ISNULL(cli_razsoc, '')) AS nom, RTRIM(ISNULL(cli_direc, '')) AS dir, RTRIM(ISNULL(cli_cuit, '')) AS cuit,
            (SELECT ISNULL(SUM(ISaldo), 0) - ISNULL(SUM(falta_aplicar), 0) FROM ctacte WHERE cccli_Cod = CAST(clientes.cli_cod AS bigint)) AS saldo
        FROM clientes";
    $args = [];
    if ($q !== '') {
        $sql .= " WHERE cli_razsoc LIKE ? OR cli_direc LIKE ? OR cli_cuit LIKE ? OR $cod LIKE ?";
        $like = '%' . $q . '%';
        $args = [$like, $like, $like, $like];
    }
    $st = $pdo->prepare($sql . ' ORDER BY cli_cod');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $s = litoral_cc_r2($r['saldo']);
        $out[] = ['codigo' => (string)$r['cod'], 'nombre' => litoral_tab_str($r['nom']),
            'extra' => implode(' · ', array_filter([litoral_tab_str($r['dir']), litoral_tab_str($r['cuit']), $s != 0.0 ? 'Saldo $ ' . litoral_cc_money($s) : '']))];
    }
    return $out;
}

/** Desde cuándo corre el interés: vencimiento (o fecha del comprobante) o el último pago, el que sea posterior. */
function litoral_cc_int_desde(array $r)
{
    $d = litoral_cc_d($r['FVto'] ?: $r['Fecha']);
    $p = litoral_cc_d($r['fecpago'] ?? null);
    return $p !== '' && $p > $d ? $p : $d;
}

function litoral_cc_interes($saldo, $desde, $hasta, $tasa)
{
    if ($tasa <= 0 || $saldo <= 0 || $desde === '' || $hasta <= $desde) {
        return [0, 0.0];
    }
    $dias = (int)round((strtotime($hasta) - strtotime($desde)) / 86400);
    return [$dias, litoral_cc_r2($saldo * $dias * $tasa / 100)];
}

/** Facturas adeudadas (ISaldo > 0) con días de atraso e interés a la fecha, y saldos a favor sin aplicar. */
function litoral_cc_pendientes(PDO $pdo, array $cli, $fecha)
{
    $tasa = $cli['cobInt'] ? litoral_cc_tasa($pdo) : 0.0;
    $st = $pdo->prepare('SELECT cc_ID, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro,
            Fecha, FVto, fecpago, IDebe, IHaber, Pagos, ISaldo, falta_aplicar, pun_cobrados, RTRIM(ISNULL(detalle, \'\')) AS detalle
        FROM ctacte WHERE cccli_Cod = ? AND (ISaldo > 0.005 OR falta_aplicar > 0.005) ORDER BY ISNULL(FVto, Fecha), Fecha, cc_ID');
    $st->execute([(int)$cli['cod']]);
    $deudas = $creditos = [];
    foreach ($st->fetchAll() as $r) {
        $base = ['id' => (int)$r['cc_ID'], 'cte' => litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']), 'tal' => $r['tal'],
            'fecha' => litoral_cc_d($r['Fecha']), 'detalle' => litoral_tab_str($r['detalle'])];
        if ((float)$r['ISaldo'] > 0.005) {
            $saldo = litoral_cc_r2($r['ISaldo']);
            $vto = litoral_cc_d($r['FVto'] ?: $r['Fecha']);
            [$dias, $int] = litoral_cc_interes($saldo, litoral_cc_int_desde($r), $fecha, $tasa);
            $atraso = $vto !== '' && $fecha > $vto ? (int)round((strtotime($fecha) - strtotime($vto)) / 86400) : 0;
            $deudas[] = $base + ['vto' => $vto, 'importe' => litoral_cc_r2($r['IDebe']), 'pagos' => litoral_cc_r2($r['Pagos']), 'saldo' => $saldo,
                'atraso' => $atraso, 'diasInt' => $dias, 'interes' => $int, 'ultPago' => litoral_cc_d($r['fecpago'])];
        }
        if ((float)$r['falta_aplicar'] > 0.005) {
            $creditos[] = $base + ['importe' => litoral_cc_r2($r['IHaber']), 'favor' => litoral_cc_r2($r['falta_aplicar'])];
        }
    }
    return ['deudas' => $deudas, 'creditos' => $creditos, 'tasa' => $tasa];
}

// ---------- Recibo ----------

/** Talonarios de retención que existen (para avisar en pantalla antes de grabar). */
function litoral_cc_ret_tals(PDO $pdo)
{
    $out = [];
    foreach (LITORAL_CC_RET as $cod => $r) {
        $out[] = ['cod' => $cod, 'nom' => $r['nom'], 'ok' => litoral_cc_tal($pdo, $cod) !== null];
    }
    return $out;
}

/**
 * v: cli, fecha, imps [{id, cap, pun}], aCuenta, sinAplic, rets [{tipo, nro, fecha, imp}], pago (como facturación, sin cta. cte.), nota.
 */
function litoral_cc_recibo_grabar(PDO $pdo, array $v)
{
    litoral_cc_ensure($pdo);
    $r2 = 'litoral_cc_r2';
    $cli = litoral_cc_cli($pdo, $v['cli'] ?? '');
    if (!$cli) {
        throw new DomainException('Elegí el cliente.');
    }
    $fecha = litoral_cc_fecha($v['fecha'] ?? '', 'la fecha del recibo');
    $tal = litoral_cc_tal($pdo, 'REC');
    if (!$tal) {
        throw new DomainException('Falta el talonario REC (recibos) en Tablas Generales › Talonarios.');
    }
    $sinAplic = !empty($v['sinAplic']);
    $tasa = $cli['cobInt'] ? litoral_cc_tasa($pdo) : 0.0;

    $imps = [];
    foreach (array_slice((array)($v['imps'] ?? []), 0, LITORAL_CC_MAX * 2) as $x) {
        $id = (int)($x['id'] ?? 0);
        $cap = $r2(litoral_cc_num($x['cap'] ?? 0));
        $pun = $r2(litoral_cc_num($x['pun'] ?? 0));
        if ($cap < 0 || $pun < 0) {
            throw new DomainException('Los importes imputados no pueden ser negativos.');
        }
        if ($id <= 0 || ($cap == 0.0 && $pun == 0.0)) {
            continue;
        }
        if (isset($imps[$id])) {
            throw new DomainException('Hay un comprobante imputado dos veces.');
        }
        $imps[$id] = ['cap' => $cap, 'pun' => $pun];
    }
    if ($sinAplic && $imps) {
        throw new DomainException('Con "sin aplicación" no se imputan facturas: todo el importe queda a cuenta.');
    }
    $aCuenta = $r2(litoral_cc_num($v['aCuenta'] ?? 0));
    if ($aCuenta < 0) {
        throw new DomainException('El importe a cuenta no puede ser negativo.');
    }
    $capT = $r2(array_sum(array_column($imps, 'cap')));
    $punT = $r2(array_sum(array_column($imps, 'pun')));
    $total = $r2($capT + $punT + $aCuenta);
    if ($total <= 0) {
        throw new DomainException('El recibo no tiene importe: imputá facturas o cargá un importe a cuenta.');
    }

    $rets = [];
    $retTals = [];
    foreach (array_values(array_slice((array)($v['rets'] ?? []), 0, 20)) as $i => $x) {
        $n = 'Retención ' . ($i + 1);
        $tipo = strtoupper(trim((string)($x['tipo'] ?? '')));
        if (!isset(LITORAL_CC_RET[$tipo])) {
            throw new DomainException($n . ': elegí el tipo.');
        }
        $imp = $r2(litoral_cc_num($x['imp'] ?? 0));
        if ($imp <= 0) {
            throw new DomainException($n . ': el importe tiene que ser mayor a cero.');
        }
        $nro = mb_substr(trim((string)($x['nro'] ?? '')), 0, 30);
        if ($nro === '') {
            throw new DomainException($n . ': falta el número de certificado.');
        }
        $f = trim((string)($x['fecha'] ?? '')) !== '' ? litoral_cc_fecha($x['fecha'], 'la fecha de la ' . mb_strtolower($n)) : $fecha;
        if (!isset($retTals[$tipo])) {
            $retTals[$tipo] = litoral_cc_tal($pdo, $tipo);
            if (!$retTals[$tipo]) {
                throw new DomainException('Falta el talonario ' . $tipo . ' (retención ' . LITORAL_CC_RET[$tipo]['nom'] . ') en Tablas Generales › Talonarios: '
                    . 'cargalo antes de registrar esa retención.');
            }
        }
        $rets[] = ['tipo' => $tipo, 'imp' => $imp, 'nro' => $nro, 'fecha' => $f];
    }
    $retT = $r2(array_sum(array_column($rets, 'imp')));
    if ($retT > $total + 0.005) {
        throw new DomainException('Las retenciones ($ ' . litoral_cc_money($retT) . ') superan el importe del recibo ($ ' . litoral_cc_money($total) . ').');
    }
    $medios = $r2($total - $retT);
    $pago = litoral_pago_leer($pdo, $v['pago'] ?? [], $medios, ['sinRecargo' => true]);
    if ($pago['ctacte'] > 0) {
        throw new DomainException('Una cuenta corriente no se paga con cuenta corriente.');
    }
    $tarjeta = litoral_pago_tarjeta($pago);
    litoral_cj_exigir_venta($pdo, ['caja' => $tal['caja']]);
    $nota = mb_substr(trim((string)($v['nota'] ?? '')), 0, 500);
    $usu = litoral_usuario();

    $pdo->beginTransaction();
    try {
        $nro = litoral_cc_nro_tomar($pdo, 'REC');
        $nroCte = $tal['letra'] . $tal['pv'] . '-' . $nro;
        $sel = $pdo->prepare('SELECT cc_ID, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro,
                Fecha, FVto, fecpago, ISaldo FROM ctacte WITH (UPDLOCK, HOLDLOCK) WHERE cc_ID = ? AND cccli_Cod = ?');
        foreach ($imps as $id => &$m) {
            $sel->execute([$id, (int)$cli['cod']]);
            $row = $sel->fetch();
            $sel->closeCursor();
            $cte = $row ? litoral_cc_cte($row['tal'], $row['letra'], $row['pv'], $row['nro']) : 'Un comprobante';
            if (!$row || (float)$row['ISaldo'] < $m['cap'] - 0.005) {
                throw new DomainException($cte . ' ya no tiene ese saldo (puede que lo hayan cobrado desde otro puesto). Volvé a elegir el cliente.');
            }
            [, $calc] = litoral_cc_interes(litoral_cc_r2($row['ISaldo']), litoral_cc_int_desde($row), $fecha, $tasa);
            if ($m['pun'] > $calc + 0.005) {
                throw new DomainException($cte . ': el interés cobrado no puede superar el calculado ($ ' . litoral_cc_money($calc) . ').');
            }
            $m['cte'] = $cte;
            $m['calc'] = $calc;
        }
        unset($m);
        $retCol = ['CG' => 0.0, 'CIB' => 0.0, 'CR' => 0.0, 'CRO' => 0.0];
        foreach ($rets as $x) {
            $retCol[$x['tipo']] += $x['imp'];
        }

        $st = $pdo->prepare('INSERT INTO cabrecibo (emp_codigo, tal_cod, tal_letra, tal_pvta, tal_nro, cli_cod, fecha, total, usuario, efectivo, cheque, otro, ncredito, tarjeta,
                nota, CG, CIB, CR, CRO) OUTPUT INSERTED.comp_id VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([LITORAL_PAR_EMP, 'REC', $tal['letra'], $tal['pv'], $nro, (int)$cli['cod'], $fecha, $total, $usu, $pago['efectivo'], $pago['chequesT'],
            $pago['otros'], $pago['transfT'], $tarjeta, $nota !== '' ? $nota : null, $r2($retCol['CG']), $r2($retCol['CIB']), $r2($retCol['CR']), $r2($retCol['CRO'])]);
        $idRec = (int)$st->fetchColumn();
        $st->closeCursor();
        if ($idRec <= 0) {
            throw new RuntimeException('No se obtuvo el id del recibo.');
        }

        $upd = $pdo->prepare('UPDATE ctacte SET Pagos = Pagos + ?, ISaldo = ISaldo - ?, Afectado = ?, punitorios = ?, pun_cobrados = pun_cobrados + ?,
                fecpago = ?, ult_pago = ? WHERE cc_ID = ?');
        $det = $pdo->prepare('INSERT INTO detalle_rec (comp_id, id_pago, m_pago, tipo_comp, nro_comp, pun_cobrados) VALUES (?, ?, ?, 1, ?, ?)');
        foreach ($imps as $id => $m) {
            $upd->execute([$m['cap'], $m['cap'], $idRec, $m['calc'], $m['pun'], $fecha, $m['cap'], $id]);
            $det->execute([$idRec, $id, $m['cap'], mb_substr($m['cte'], 0, 20), $m['pun']]);
        }
        $pdo->prepare('INSERT INTO ctacte (ccemp_codigo, cccvt_Id, cccli_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe,
                Pagos, ISaldo, IHaber, Afectado, ult_pago, falta_aplicar, detalle, sucu, id_fact)
            VALUES (?, ?, ?, \'REC\', ?, ?, ?, ?, ?, \'0\', 0, ?, 0, ?, 0, 0, ?, ?, ?, 0)')
            ->execute([LITORAL_PAR_EMP, $idRec, (int)$cli['cod'], $tal['letra'], $tal['pv'], $nro, $fecha, $fecha, $capT, $r2($capT + $aCuenta), $aCuenta,
                $sinAplic ? 'Recibo sin aplicación' : ($aCuenta > 0 ? 'Recibo (con importe a cuenta)' : 'Recibo'), LITORAL_FE_SUC]);

        $cjNum = 0;
        if ((int)$tal['caja'] === 1 || (int)$tal['caja'] === 2) {
            $cj = litoral_caja_para_venta($pdo, $fecha);
            $cjNum = (int)$cj['num'];
            $sgc = (int)$tal['caja'] === 2 ? -1 : 1;
            $pdo->prepare('INSERT INTO caja (fecha, sucu, conc_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle, num_caja, nom_caja, ingresos, egresos, efectivo, cheques, otros,
                    ncredito, ctacte, tarjeta, total, id_pedido, usuario, hora, descto, turno)
                VALUES (?, ?, ?, \'REC\', ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, 0, ?, ?, 0, ?, GETDATE(), 0, ?)')
                ->execute([$fecha, LITORAL_FE_SUC, $sgc < 0 ? 98 : 2, $tal['letra'], $tal['pv'], $nro, mb_substr('Recibo · ' . $cli['nom'], 0, 250), $cjNum,
                    $cj['nom'] !== '' ? $cj['nom'] : null, $sgc * $medios, $sgc * $pago['efectivo'], $sgc * $pago['chequesT'], $sgc * $pago['transfT'],
                    $sgc * $pago['otros'], $sgc * $tarjeta, $sgc * $medios, $usu, (int)$cj['turno']]);
        }
        litoral_pago_grabar($pdo, $idRec, $pago, ['fecha' => $fecha, 'nroFc' => $nroCte, 'cli' => (int)$cli['cod'], 'cliNom' => $cli['nom'], 'caja' => $cjNum,
            'col' => 'id_rec']);

        if ($rets) {
            $iv = $pdo->prepare('INSERT INTO IvaVentas (ivemp_codigo, ivcvt_Id, ivtal_cod, iv_Letra, iv_pvta, iv_Nro, iv_Fecha, iv_cliente, ivsiv_Cod, iv_tdo, iv_Cuit,
                    Exento, Total, CNoInsc, ImpInt, Gravado, Iva1, Iva2, RetPerIva, RetPerDgr, TasaIva, Codigo, Suc, obser, perc_mun_pss,
                    tal_cod_anu, nro_anu, cuit_anu, ret_otros, ret_gcias)
                OUTPUT INSERTED.iv_Id
                VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 0, 0, 0, 0, 0, 0, 0, 0, ?, ?, ?, ?, \'\', \'\', \'\', ?, ?)');
            $lr = $pdo->prepare('INSERT INTO lit_rec_ret (id_rec, tipo, reg_cod, nro_cert, fecha, importe, tal_letra, tal_pvta, tal_nro, iv_Id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($rets as $x) {
                $t = $retTals[$x['tipo']];
                $rn = litoral_cc_nro_tomar($pdo, $x['tipo']);
                $col = LITORAL_CC_RET[$x['tipo']]['col'];
                $iv->execute([LITORAL_PAR_EMP, $x['tipo'], substr($t['letra'], 0, 1), $t['pv'], $rn, $x['fecha'], mb_substr($cli['nom'], 0, 30), substr($cli['siv'], 0, 1),
                    $cli['tdo'], substr($cli['cuit'], 0, 11), -$x['imp'], (int)$cli['cod'], str_pad((string)LITORAL_FE_SUC, 4, '0', STR_PAD_LEFT), $nro,
                    $col === 'perc_mun_pss' ? -$x['imp'] : 0, $col === 'ret_otros' ? -$x['imp'] : 0, $col === 'ret_gcias' ? -$x['imp'] : 0]);
                $ivId = (int)$iv->fetchColumn();
                $iv->closeCursor();
                $lr->execute([$idRec, $x['tipo'], LITORAL_CC_RET[$x['tipo']]['reg'] ?: null, $x['nro'], $x['fecha'], $x['imp'], substr($t['letra'], 0, 1), $t['pv'], $rn, $ivId]);
                litoral_cc_nro_fijar($pdo, $x['tipo'], $rn);
            }
        }
        litoral_cc_nro_fijar($pdo, 'REC', $nro);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $msg = 'Recibo ' . $nroCte . ' de ' . $cli['nom'] . ' grabado: $ ' . litoral_cc_money($total) . '.';
    if ($aCuenta > 0) {
        $msg .= ' Quedan $ ' . litoral_cc_money($aCuenta) . ' a cuenta.';
    }
    return ['id' => $idRec, 'nro' => $nroCte, 'msg' => $msg];
}

function litoral_cc_recibo_cab(PDO $pdo, $id, $lock = false)
{
    $st = $pdo->prepare('SELECT r.comp_id, RTRIM(r.tal_cod) AS tal, RTRIM(r.tal_letra) AS letra, RTRIM(r.tal_pvta) AS pv, RTRIM(r.tal_nro) AS nro, r.cli_cod, r.fecha,
            r.total, RTRIM(ISNULL(r.usuario, \'\')) AS usuario, r.efectivo, r.cheque, r.otro, r.ncredito, r.tarjeta, CAST(r.nota AS varchar(500)) AS nota,
            r.CG, r.CIB, r.CR, r.CRO, RTRIM(ISNULL(c.cli_razsoc, \'\')) AS cli_nom, RTRIM(ISNULL(c.cli_cuit, \'\')) AS cli_cuit, RTRIM(ISNULL(c.cli_direc, \'\')) AS cli_dir
        FROM cabrecibo r' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . ' LEFT JOIN clientes c ON CAST(c.cli_cod AS bigint) = r.cli_cod WHERE r.comp_id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

function litoral_cc_recibo_ver(PDO $pdo, $id)
{
    litoral_cc_ensure($pdo);
    $c = litoral_cc_recibo_cab($pdo, $id);
    if (!$c) {
        throw new DomainException('Ese recibo ya no existe.');
    }
    $st = $pdo->prepare('SELECT d.id_pago, d.m_pago, d.pun_cobrados, RTRIM(ISNULL(d.nro_comp, \'\')) AS nro_comp, RTRIM(x.cccvttal_Cod) AS tal, RTRIM(x.cccvt_Letra) AS letra,
            RTRIM(x.cccvt_pvta) AS pv, RTRIM(x.cccvt_Nro) AS nro, x.Fecha, x.ISaldo, a.id AS aplic
        FROM detalle_rec d LEFT JOIN ctacte x ON x.cc_ID = d.id_pago LEFT JOIN lit_cc_aplic a ON a.det_rec = d.id
        WHERE d.comp_id = ? ORDER BY d.id');
    $st->execute([(int)$id]);
    $imps = [];
    foreach ($st->fetchAll() as $r) {
        $imps[] = ['cte' => $r['tal'] !== null ? litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']) : litoral_tab_str($r['nro_comp']),
            'fecha' => litoral_cc_d($r['Fecha']), 'cap' => litoral_cc_r2($r['m_pago']), 'pun' => litoral_cc_r2($r['pun_cobrados']),
            'saldo' => litoral_cc_r2($r['ISaldo']), 'aplic' => $r['aplic'] !== null];
    }
    $st = $pdo->prepare('SELECT tipo, nro_cert, fecha, importe, tal_letra, tal_pvta, tal_nro FROM lit_rec_ret WHERE id_rec = ? ORDER BY id');
    $st->execute([(int)$id]);
    $rets = [];
    foreach ($st->fetchAll() as $r) {
        $rets[] = ['tipo' => $r['tipo'], 'nom' => LITORAL_CC_RET[$r['tipo']]['nom'] ?? $r['tipo'], 'nro' => litoral_tab_str($r['nro_cert']),
            'fecha' => litoral_cc_d($r['fecha']), 'imp' => litoral_cc_r2($r['importe']), 'cte' => $r['tipo'] . ' ' . $r['tal_letra'] . $r['tal_pvta'] . '-' . $r['tal_nro']];
    }
    if (!$rets) {
        foreach (['CG', 'CIB', 'CR', 'CRO'] as $k) {
            if ((float)$c[$k] > 0.004) {
                $rets[] = ['tipo' => $k, 'nom' => LITORAL_CC_RET[$k]['nom'], 'nro' => '', 'fecha' => '', 'imp' => litoral_cc_r2($c[$k]), 'cte' => ''];
            }
        }
    }
    $pagos = litoral_pago_detalle($pdo, ['id' => (int)$id, 'efectivo' => $c['efectivo'], 'tarjeta' => $c['tarjeta'], 'cheques' => $c['cheque'],
        'ncredito' => $c['ncredito'], 'otros' => $c['otro'], 'ctacte' => 0], '', 'id_rec');
    $st = $pdo->prepare('SELECT falta_aplicar FROM ctacte WHERE cccli_Cod = ? AND RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?');
    $st->execute([(int)$c['cli_cod'], $c['tal'], $c['pv'], $c['nro']]);
    $falta = $st->fetchColumn();
    $capT = $punT = 0.0;
    foreach ($imps as $x) {
        if (!$x['aplic']) {
            $capT += $x['cap'];
            $punT += $x['pun'];
        }
    }
    $retT = array_sum(array_column($rets, 'imp'));
    return [
        'id' => (int)$c['comp_id'],
        'nro' => $c['letra'] . $c['pv'] . '-' . $c['nro'],
        'fecha' => litoral_cc_d($c['fecha']),
        'cli' => ['cod' => (string)(int)$c['cli_cod'], 'nom' => litoral_tab_str($c['cli_nom']), 'cuit' => preg_replace('/\D+/', '', (string)$c['cli_cuit']),
            'dir' => litoral_tab_str($c['cli_dir'])],
        'total' => litoral_cc_r2($c['total']),
        'capital' => litoral_cc_r2($capT),
        'interes' => litoral_cc_r2($punT),
        'aCuenta' => litoral_cc_r2($c['total'] - $capT - $punT),
        'faltaAplicar' => $falta !== false ? litoral_cc_r2($falta) : 0.0,
        'retenciones' => litoral_cc_r2($retT),
        'medios' => litoral_cc_r2($c['total'] - $retT),
        'usuario' => litoral_tab_str($c['usuario']),
        'nota' => litoral_tab_str($c['nota'] ?? ''),
        'imps' => $imps,
        'rets' => $rets,
        'pagos' => $pagos,
        'letras' => litoral_cc_letras((float)$c['total']),
    ];
}

function litoral_cc_recibos(PDO $pdo, array $f)
{
    $ultimos = !empty($f['ultimos']);
    if (!$ultimos) {
        $desde = litoral_cc_fecha($f['desde'] ?? '', 'la fecha desde', false);
        $hasta = litoral_cc_fecha($f['hasta'] ?? '', 'la fecha hasta', false);
    }
    $sql = 'SELECT TOP ' . ($ultimos ? 5 : 300) . ' r.comp_id, r.fecha, RTRIM(r.tal_letra) AS letra, RTRIM(r.tal_pvta) AS pv, RTRIM(r.tal_nro) AS nro, r.cli_cod, r.total,
            RTRIM(ISNULL(c.cli_razsoc, \'\')) AS cli, RTRIM(ISNULL(r.usuario, \'\')) AS usuario
        FROM cabrecibo r LEFT JOIN clientes c ON CAST(c.cli_cod AS bigint) = r.cli_cod
        WHERE 1 = 1';
    $args = [];
    $cli = (int)preg_replace('/\D+/', '', (string)($f['cli'] ?? ''));
    $nro = preg_replace('/\D+/', '', (string)($f['nro'] ?? ''));
    if ($cli > 0) {
        $sql .= ' AND r.cli_cod = ?';
        $args[] = $cli;
    }
    if ($nro !== '') {
        $sql .= ' AND (r.tal_nro LIKE ? OR RTRIM(r.tal_pvta) + RTRIM(r.tal_nro) LIKE ?)';
        array_push($args, '%' . $nro . '%', '%' . $nro . '%');
    }
    if (!$ultimos && $cli <= 0 && $nro === '') {
        $sql .= ' AND r.fecha >= ? AND r.fecha < DATEADD(day, 1, CAST(? AS date))';
        array_push($args, $desde, $hasta);
    }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (c.cli_razsoc LIKE ? OR r.tal_nro LIKE ? OR CAST(r.cli_cod AS varchar(20)) = ?)';
        array_push($args, '%' . $q . '%', '%' . $q . '%', $q);
    }
    $st = $pdo->prepare($sql . ' ORDER BY r.fecha DESC, r.comp_id DESC');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['comp_id'], 'fecha' => litoral_cc_d($r['fecha']), 'nro' => $r['letra'] . $r['pv'] . '-' . $r['nro'],
            'cli' => (string)(int)$r['cli_cod'] . ' · ' . litoral_tab_str($r['cli']), 'total' => litoral_cc_r2($r['total']), 'usuario' => litoral_tab_str($r['usuario'])];
    }
    return $out;
}

/** Anula el recibo y todo lo que generó: deuda, aplicaciones, caja (contraasiento del día), medios y retenciones. */
function litoral_cc_recibo_anular(PDO $pdo, $id)
{
    litoral_cc_ensure($pdo);
    $id = (int)$id;
    $tal = litoral_cc_tal($pdo, 'REC');
    if ($tal) {
        litoral_cj_exigir_venta($pdo, ['caja' => $tal['caja']]);
    }
    $usu = litoral_usuario();
    $pdo->beginTransaction();
    try {
        $c = litoral_cc_recibo_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('Ese recibo ya no existe.');
        }
        $nroCte = $c['letra'] . $c['pv'] . '-' . $c['nro'];
        $rv = litoral_pago_reversible($pdo, $id, true, 'id_rec');
        if ($rv['pend']['tarjeta'] > 0.005) {
            throw new DomainException('El recibo tiene cupones de tarjeta ya cobrados ($ ' . litoral_cc_money($rv['pend']['tarjeta']) . '): no se puede anular.');
        }
        if ($rv['pend']['cheques'] > 0.005) {
            throw new DomainException('Hay cheques del recibo que ya no están en cartera (depositados, entregados o rechazados, $ '
                . litoral_cc_money($rv['pend']['cheques']) . '): no se puede anular.');
        }
        if ($rv['pend']['transf'] > 0.005) {
            throw new DomainException('El recibo tiene transferencias ya conciliadas en el banco: desconcilialas primero en Bancos › Conciliación bancaria.');
        }
        litoral_pago_revertir($pdo, $id, $rv, 'id_rec');

        $st = $pdo->prepare('SELECT id, id_pago, m_pago, pun_cobrados FROM detalle_rec WHERE comp_id = ?');
        $st->execute([$id]);
        $dets = $st->fetchAll();
        $upd = $pdo->prepare('UPDATE ctacte SET Pagos = Pagos - ?, ISaldo = ISaldo + ?,
                pun_cobrados = CASE WHEN pun_cobrados > ? THEN pun_cobrados - ? ELSE 0 END, Afectado = 0, ult_pago = 0 WHERE cc_ID = ?');
        foreach ($dets as $d) {
            $upd->execute([(float)$d['m_pago'], (float)$d['m_pago'], (float)$d['pun_cobrados'], (float)$d['pun_cobrados'], (int)$d['id_pago']]);
        }
        $pdo->prepare('DELETE FROM lit_cc_aplic WHERE id_rec = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM detalle_rec WHERE comp_id = ?')->execute([$id]);
        if ($dets) {
            $ids = implode(',', array_unique(array_map(function ($d) { return (int)$d['id_pago']; }, $dets)));
            $pdo->exec("UPDATE ctacte SET fecpago = (SELECT MAX(r.fecha) FROM detalle_rec d JOIN cabrecibo r ON r.comp_id = d.comp_id
                WHERE d.id_pago = ctacte.cc_ID AND d.comp_id <> $id) WHERE cc_ID IN ($ids)");
        }
        $pdo->prepare('DELETE FROM ctacte WHERE cccli_Cod = ? AND RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?')
            ->execute([(int)$c['cli_cod'], $c['tal'], $c['pv'], $c['nro']]);

        $st = $pdo->prepare('SELECT iv_Id FROM lit_rec_ret WHERE id_rec = ?');
        $st->execute([$id]);
        $ivs = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($ivs) {
            $in = implode(',', $ivs);
            $pdo->exec("DELETE FROM IvaVentasDet WHERE iv_Id IN ($in)");
            $pdo->exec("DELETE FROM IvaVentas WHERE iv_Id IN ($in)");
        }
        $pdo->prepare('DELETE FROM lit_rec_ret WHERE id_rec = ?')->execute([$id]);

        $st = $pdo->prepare("SELECT TOP 1 * FROM caja WHERE RTRIM(tal_Cod) = ? AND RTRIM(tal_PVta) = ? AND RTRIM(tal_Nro) = ? AND conc_cod IN (2, 98) ORDER BY id");
        $st->execute([$c['tal'], $c['pv'], $c['nro']]);
        $cj0 = $st->fetch();
        $st->closeCursor();
        if ($cj0) {
            $hoy = date('Y-m-d');
            $cj = litoral_caja_para_venta($pdo, $hoy);
            $neg = function ($k) use ($cj0) {
                return -(float)$cj0[$k];
            };
            $pdo->prepare('INSERT INTO caja (fecha, sucu, conc_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle, num_caja, nom_caja, ingresos, egresos, efectivo, cheques, otros,
                    ncredito, ctacte, tarjeta, total, id_pedido, usuario, hora, descto, turno)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, GETDATE(), 0, ?)')
                ->execute([$hoy, LITORAL_FE_SUC, (int)$cj0['conc_cod'] === 2 ? 98 : 2, $c['tal'], $c['letra'], $c['pv'], $c['nro'],
                    mb_substr('Anula recibo ' . $nroCte . ' · ' . litoral_tab_str($c['cli_nom']), 0, 250), (int)$cj['num'], $cj['nom'] !== '' ? $cj['nom'] : null,
                    $neg('ingresos'), $neg('egresos'), $neg('efectivo'), $neg('cheques'), $neg('otros'), $neg('ncredito'), $neg('ctacte'), $neg('tarjeta'), $neg('total'),
                    $usu, (int)$cj['turno']]);
        }
        $pdo->prepare('DELETE FROM cabrecibo WHERE comp_id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Recibo ' . $nroCte . ' de ' . litoral_tab_str($c['cli_nom']) . ' anulado: las facturas vuelven a quedar adeudadas'
        . ($cj0 ? ', la caja tiene el contraasiento' : '') . ($ivs ? ' y se borraron sus retenciones' : '') . '.';
}

// ---------- Aplicar saldos a favor ----------

function litoral_cc_aplic_lista(PDO $pdo, $cli)
{
    $st = $pdo->prepare('SELECT TOP 30 a.id, a.importe, a.fecha, RTRIM(ISNULL(a.usuario, \'\')) AS usuario, a.id_rec,
            RTRIM(s.cccvttal_Cod) AS st, RTRIM(s.cccvt_Letra) AS sl, RTRIM(s.cccvt_pvta) AS sp, RTRIM(s.cccvt_Nro) AS sn,
            RTRIM(d.cccvttal_Cod) AS dt, RTRIM(d.cccvt_Letra) AS dl, RTRIM(d.cccvt_pvta) AS dp, RTRIM(d.cccvt_Nro) AS dn
        FROM lit_cc_aplic a JOIN ctacte s ON s.cc_ID = a.src_cc JOIN ctacte d ON d.cc_ID = a.dst_cc
        WHERE d.cccli_Cod = ? ORDER BY a.id DESC');
    $st->execute([(int)$cli]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['id'], 'fecha' => litoral_cc_d($r['fecha']), 'src' => litoral_cc_cte($r['st'], $r['sl'], $r['sp'], $r['sn']),
            'dst' => litoral_cc_cte($r['dt'], $r['dl'], $r['dp'], $r['dn']), 'imp' => litoral_cc_r2($r['importe']), 'usuario' => litoral_tab_str($r['usuario'])];
    }
    return $out;
}

/** v: src (cc_ID con saldo a favor), imps [{id, imp}] facturas del mismo cliente. */
function litoral_cc_aplicar(PDO $pdo, array $v)
{
    litoral_cc_ensure($pdo);
    $src = (int)($v['src'] ?? 0);
    $imps = [];
    foreach (array_slice((array)($v['imps'] ?? []), 0, LITORAL_CC_MAX) as $x) {
        $id = (int)($x['id'] ?? 0);
        $imp = litoral_cc_r2(litoral_cc_num($x['imp'] ?? 0));
        if ($imp < 0) {
            throw new DomainException('Los importes no pueden ser negativos.');
        }
        if ($id > 0 && $imp > 0) {
            $imps[$id] = ($imps[$id] ?? 0) + $imp;
        }
    }
    if (!$imps) {
        throw new DomainException('Cargá cuánto aplicar a cada factura.');
    }
    $tot = litoral_cc_r2(array_sum($imps));
    $usu = litoral_usuario();
    $pdo->beginTransaction();
    try {
        $sel = $pdo->prepare('SELECT cc_ID, cccli_Cod, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro,
                ISaldo, falta_aplicar FROM ctacte WITH (UPDLOCK, HOLDLOCK) WHERE cc_ID = ?');
        $sel->execute([$src]);
        $s = $sel->fetch();
        $sel->closeCursor();
        if (!$s || (float)$s['falta_aplicar'] <= 0.005) {
            throw new DomainException('Ese comprobante ya no tiene saldo a favor para aplicar.');
        }
        $srcCte = litoral_cc_cte($s['tal'], $s['letra'], $s['pv'], $s['nro']);
        if ($tot > (float)$s['falta_aplicar'] + 0.005) {
            throw new DomainException('Querés aplicar $ ' . litoral_cc_money($tot) . ' y ' . $srcCte . ' tiene $ ' . litoral_cc_money($s['falta_aplicar']) . ' a favor.');
        }
        $idRec = 0;
        if ($s['tal'] === 'REC') {
            $q = $pdo->prepare('SELECT TOP 1 comp_id FROM cabrecibo WHERE cli_cod = ? AND RTRIM(tal_cod) = \'REC\' AND RTRIM(tal_pvta) = ? AND RTRIM(tal_nro) = ?');
            $q->execute([(int)$s['cccli_Cod'], $s['pv'], $s['nro']]);
            $idRec = (int)$q->fetchColumn();
        }
        $upd = $pdo->prepare('UPDATE ctacte SET Pagos = Pagos + ?, ISaldo = ISaldo - ?, Afectado = ? WHERE cc_ID = ?');
        $det = $pdo->prepare('INSERT INTO detalle_rec (comp_id, id_pago, m_pago, tipo_comp, nro_comp, pun_cobrados) OUTPUT INSERTED.id VALUES (?, ?, ?, 1, ?, 0)');
        $ins = $pdo->prepare('INSERT INTO lit_cc_aplic (src_cc, dst_cc, importe, id_rec, det_rec, usuario) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($imps as $id => $imp) {
            $sel->execute([$id]);
            $d = $sel->fetch();
            $sel->closeCursor();
            if (!$d || (int)$d['cccli_Cod'] !== (int)$s['cccli_Cod']) {
                throw new DomainException('Una de las facturas no es de este cliente.');
            }
            $cte = litoral_cc_cte($d['tal'], $d['letra'], $d['pv'], $d['nro']);
            if ((float)$d['ISaldo'] < $imp - 0.005) {
                throw new DomainException($cte . ' tiene saldo $ ' . litoral_cc_money($d['ISaldo']) . ': no se le pueden aplicar $ ' . litoral_cc_money($imp) . '.');
            }
            $upd->execute([$imp, $imp, $src, $id]);
            $detId = 0;
            if ($idRec > 0) {
                $det->execute([$idRec, $id, $imp, mb_substr($cte, 0, 20)]);
                $detId = (int)$det->fetchColumn();
                $det->closeCursor();
            }
            $ins->execute([$src, $id, $imp, $idRec, $detId, $usu]);
        }
        $pdo->prepare('UPDATE ctacte SET falta_aplicar = falta_aplicar - ?, Pagos = Pagos + ?,
                rec_aplicado = CASE WHEN falta_aplicar - ? <= 0.005 THEN 1 ELSE 0 END WHERE cc_ID = ?')->execute([$tot, $tot, $tot, $src]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Se aplicaron $ ' . litoral_cc_money($tot) . ' de ' . $srcCte . ' a ' . count($imps) . ' factura(s).';
}

function litoral_cc_desaplicar(PDO $pdo, $id)
{
    litoral_cc_ensure($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM lit_cc_aplic WITH (UPDLOCK, HOLDLOCK) WHERE id = ?');
        $st->execute([(int)$id]);
        $a = $st->fetch();
        $st->closeCursor();
        if (!$a) {
            throw new DomainException('Esa aplicación ya no existe.');
        }
        $imp = (float)$a['importe'];
        $st = $pdo->prepare('SELECT Pagos FROM ctacte WITH (UPDLOCK, HOLDLOCK) WHERE cc_ID = ?');
        $st->execute([(int)$a['dst_cc']]);
        $pag = $st->fetchColumn();
        $st->closeCursor();
        if ($pag === false || (float)$pag < $imp - 0.005) {
            throw new DomainException('La factura ya no tiene ese pago aplicado.');
        }
        $pdo->prepare('UPDATE ctacte SET Pagos = Pagos - ?, ISaldo = ISaldo + ?, Afectado = 0 WHERE cc_ID = ?')->execute([$imp, $imp, (int)$a['dst_cc']]);
        $pdo->prepare('UPDATE ctacte SET falta_aplicar = falta_aplicar + ?, Pagos = CASE WHEN Pagos > ? THEN Pagos - ? ELSE 0 END, rec_aplicado = 0 WHERE cc_ID = ?')
            ->execute([$imp, $imp, $imp, (int)$a['src_cc']]);
        if ((int)$a['det_rec'] > 0) {
            $pdo->prepare('DELETE FROM detalle_rec WHERE id = ?')->execute([(int)$a['det_rec']]);
        }
        $pdo->prepare('DELETE FROM lit_cc_aplic WHERE id = ?')->execute([(int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Aplicación deshecha: $ ' . litoral_cc_money($imp) . ' volvieron a quedar a favor.';
}

// ---------- Movimientos manuales (ABM ctas. ctes.) ----------

function litoral_cc_tals_abm(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc, '')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv
        FROM Talonarios WHERE suc_cod = " . (int)LITORAL_FE_SUC . " AND RTRIM(tal_Cod) NOT IN ('REC', 'CG', 'CIB', 'CR', 'CRO') ORDER BY tal_Cod") as $r) {
        $out[] = ['cod' => litoral_tab_str($r['cod']), 'des' => litoral_tab_str($r['des']), 'letra' => litoral_tab_str($r['letra']),
            'pv' => substr(str_pad(preg_replace('/\D+/', '', (string)$r['pv']), 4, '0', STR_PAD_LEFT), -4)];
    }
    return $out;
}

function litoral_cc_abm_sig(PDO $pdo, $tal, $pv)
{
    $st = $pdo->prepare('SELECT ISNULL(MAX(TRY_CAST(cccvt_Nro AS bigint)), 0) FROM ctacte WHERE RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_pvta) = ?');
    $st->execute([(string)$tal, (string)$pv]);
    return str_pad((string)((int)$st->fetchColumn() + 1), 8, '0', STR_PAD_LEFT);
}

/** Movimientos cargados a mano (no vienen de una factura ni de un recibo). */
function litoral_cc_abm_lista(PDO $pdo, $cli)
{
    $st = $pdo->prepare("SELECT cc_ID, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro, Fecha, FVto,
            IDebe, IHaber, ISaldo, Pagos, falta_aplicar, Afectado, RTRIM(ISNULL(detalle, '')) AS detalle
        FROM ctacte WHERE cccli_Cod = ? AND cccvt_Id = 0 AND id_fact = 0 AND RTRIM(cccvttal_Cod) <> 'REC' ORDER BY Fecha DESC, cc_ID DESC");
    $st->execute([(int)$cli]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $deb = (float)$r['IDebe'] > 0;
        $tocado = (float)$r['Pagos'] != 0.0 || ($deb ? abs((float)$r['ISaldo'] - (float)$r['IDebe']) > 0.005 : abs((float)$r['falta_aplicar'] - (float)$r['IHaber']) > 0.005);
        $out[] = ['id' => (int)$r['cc_ID'], 'cte' => litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']), 'fecha' => litoral_cc_d($r['Fecha']),
            'vto' => litoral_cc_d($r['FVto']), 'tipo' => $deb ? 'Débito' : 'Crédito', 'imp' => litoral_cc_r2($deb ? $r['IDebe'] : $r['IHaber']),
            'pend' => litoral_cc_r2($deb ? $r['ISaldo'] : $r['falta_aplicar']), 'detalle' => litoral_tab_str($r['detalle']), 'borrable' => !$tocado];
    }
    return $out;
}

/** v: cli, tipo D|C, tal, letra, pv, nro, fecha, vto (vacío = la fecha, como frm_abmctacte), imp, detalle. */
function litoral_cc_abm_grabar(PDO $pdo, array $v)
{
    $cli = litoral_cc_cli($pdo, $v['cli'] ?? '');
    if (!$cli) {
        throw new DomainException('Elegí el cliente.');
    }
    $deb = ($v['tipo'] ?? '') !== 'C';
    $tal = null;
    foreach (litoral_cc_tals_abm($pdo) as $t) {
        if ($t['cod'] === strtoupper(trim((string)($v['tal'] ?? '')))) {
            $tal = $t;
        }
    }
    if (!$tal) {
        throw new DomainException('Elegí el comprobante.');
    }
    if (isset($v['letra'])) {
        $tal['letra'] = strtoupper(trim((string)$v['letra']));
        if (!in_array($tal['letra'], ['A', 'B', 'C', 'X'], true)) {
            throw new DomainException('La letra del comprobante es A, B, C o X.');
        }
    }
    if (isset($v['pv'])) {
        $pvN = (int)preg_replace('/\D+/', '', (string)$v['pv']);
        if ($pvN <= 0 || $pvN > 9999) {
            throw new DomainException('Cargá el punto de venta del comprobante.');
        }
        $tal['pv'] = str_pad((string)$pvN, 4, '0', STR_PAD_LEFT);
    }
    $nroN = (int)preg_replace('/\D+/', '', (string)($v['nro'] ?? ''));
    if ($nroN <= 0 || $nroN > 99999999) {
        throw new DomainException('Cargá el número del comprobante.');
    }
    $nro = str_pad((string)$nroN, 8, '0', STR_PAD_LEFT);
    $fecha = litoral_cc_fecha($v['fecha'] ?? '', 'la fecha');
    $vto = $deb && trim((string)($v['vto'] ?? '')) !== '' ? litoral_cc_fecha($v['vto'], 'el vencimiento', false) : $fecha;
    if ($vto < $fecha) {
        throw new DomainException('El vencimiento no puede ser anterior a la fecha.');
    }
    $imp = litoral_cc_r2(litoral_cc_num($v['imp'] ?? 0));
    if ($imp <= 0) {
        throw new DomainException('El importe tiene que ser mayor a cero.');
    }
    $det = mb_substr(trim((string)($v['detalle'] ?? '')), 0, 50);
    if ($det === '') {
        throw new DomainException('Cargá el detalle (por qué se hace el movimiento).');
    }
    $pdo->beginTransaction();
    try {
        litoral_cc_lock($pdo, 'litoral_ccabm_' . $tal['cod']);
        $st = $pdo->prepare('SELECT COUNT(*) FROM ctacte WHERE RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_Letra) = ? AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?');
        $st->execute([$tal['cod'], $tal['letra'], $tal['pv'], $nro]);
        if ((int)$st->fetchColumn() > 0) {
            throw new DomainException('Ya hay un ' . litoral_cc_cte($tal['cod'], $tal['letra'], $tal['pv'], $nro) . ' en cuenta corriente.');
        }
        $pdo->prepare('INSERT INTO ctacte (ccemp_codigo, cccvt_Id, cccli_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe,
                Pagos, ISaldo, IHaber, Afectado, ult_pago, falta_aplicar, detalle, sucu, id_fact)
            VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?, \'1\', ?, 0, ?, ?, 0, 0, ?, ?, ?, 0)')
            ->execute([LITORAL_PAR_EMP, (int)$cli['cod'], $tal['cod'], $tal['letra'], $tal['pv'], $nro, $fecha, $vto,
                $deb ? $imp : 0, $deb ? $imp : 0, $deb ? 0 : $imp, $deb ? 0 : $imp, $det, LITORAL_FE_SUC]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ($deb ? 'Débito' : 'Crédito') . ' ' . litoral_cc_cte($tal['cod'], $tal['letra'], $tal['pv'], $nro) . ' de $ ' . litoral_cc_money($imp) . ' grabado en la cuenta de ' . $cli['nom'] . '.';
}

function litoral_cc_abm_eliminar(PDO $pdo, $id)
{
    litoral_cc_ensure($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT cc_ID, cccli_Cod, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro,
                IDebe, IHaber, ISaldo, Pagos, falta_aplicar, cccvt_Id, id_fact
            FROM ctacte WITH (UPDLOCK, HOLDLOCK) WHERE cc_ID = ?");
        $st->execute([(int)$id]);
        $r = $st->fetch();
        $st->closeCursor();
        if (!$r || (int)$r['cccvt_Id'] !== 0 || (int)$r['id_fact'] !== 0 || $r['tal'] === 'REC') {
            throw new DomainException('Ese movimiento no existe o no es manual.');
        }
        $deb = (float)$r['IDebe'] > 0;
        $tocado = (float)$r['Pagos'] != 0.0 || ($deb ? abs((float)$r['ISaldo'] - (float)$r['IDebe']) > 0.005 : abs((float)$r['falta_aplicar'] - (float)$r['IHaber']) > 0.005);
        $ref = $pdo->prepare('SELECT (SELECT COUNT(*) FROM detalle_rec WHERE id_pago = ?) + (SELECT COUNT(*) FROM lit_cc_aplic WHERE src_cc = ? OR dst_cc = ?)');
        $ref->execute([(int)$id, (int)$id, (int)$id]);
        if ($tocado || (int)$ref->fetchColumn() > 0) {
            throw new DomainException('Ese movimiento ya tiene pagos o aplicaciones: primero anulá el recibo o deshacé la aplicación.');
        }
        $pdo->prepare('DELETE FROM ctacte WHERE cc_ID = ?')->execute([(int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']) . ' eliminado de la cuenta corriente.';
}

// ---------- Informes ----------

function litoral_cc_inf_mov(PDO $pdo, array $f)
{
    $cli = litoral_cc_cli($pdo, $f['cli'] ?? '');
    if (!$cli) {
        throw new DomainException('Elegí el cliente.');
    }
    $desde = litoral_cc_fecha($f['desde'] ?? '', 'la fecha desde', false);
    $hasta = litoral_cc_fecha($f['hasta'] ?? '', 'la fecha hasta', false);
    if ($desde > $hasta) {
        throw new DomainException('La fecha desde es posterior a la hasta.');
    }
    $st = $pdo->prepare('SELECT ISNULL(SUM(IDebe), 0) - ISNULL(SUM(IHaber), 0) FROM ctacte WHERE cccli_Cod = ? AND Fecha < ?');
    $st->execute([(int)$cli['cod'], $desde]);
    $ant = litoral_cc_r2($st->fetchColumn());
    $st = $pdo->prepare('SELECT c.cc_ID, c.Fecha, c.FVto, RTRIM(c.cccvttal_Cod) AS tal, RTRIM(c.cccvt_Letra) AS letra, RTRIM(c.cccvt_pvta) AS pv, RTRIM(c.cccvt_Nro) AS nro,
            c.IDebe, c.IHaber, RTRIM(ISNULL(c.detalle, \'\')) AS detalle, RTRIM(ISNULL(t.tal_Desc, \'\')) AS tdes,
            r.CG + r.CIB + r.CR + r.CRO AS ret, (SELECT ISNULL(SUM(d.pun_cobrados), 0) FROM detalle_rec d WHERE d.comp_id = r.comp_id) AS pun
        FROM ctacte c
        OUTER APPLY (SELECT TOP 1 tal_Desc FROM Talonarios WHERE RTRIM(tal_Cod) = RTRIM(c.cccvttal_Cod) ORDER BY CASE WHEN suc_cod = ? THEN 0 ELSE 1 END) t
        LEFT JOIN cabrecibo r ON RTRIM(c.cccvttal_Cod) = \'REC\' AND r.cli_cod = c.cccli_Cod AND RTRIM(r.tal_pvta) = RTRIM(c.cccvt_pvta) AND RTRIM(r.tal_nro) = RTRIM(c.cccvt_Nro)
        WHERE c.cccli_Cod = ? AND c.Fecha >= ? AND c.Fecha < DATEADD(day, 1, CAST(? AS date)) ORDER BY c.Fecha, c.cc_ID');
    $st->execute([LITORAL_FE_SUC, (int)$cli['cod'], $desde, $hasta]);
    $rows = [];
    $s = $ant;
    $td = $th = 0.0;
    foreach ($st->fetchAll() as $r) {
        $d = litoral_cc_r2($r['IDebe']);
        $h = litoral_cc_r2($r['IHaber']);
        $s = litoral_cc_r2($s + $d - $h);
        $td += $d;
        $th += $h;
        $det = litoral_tab_str($r['detalle']) !== '' ? litoral_tab_str($r['detalle']) : litoral_tab_str($r['tdes']);
        $extra = [];
        if ((float)$r['ret'] > 0.004) {
            $extra[] = 'retenciones $ ' . litoral_cc_money($r['ret']);
        }
        if ((float)$r['pun'] > 0.004) {
            $extra[] = 'más interés $ ' . litoral_cc_money($r['pun']);
        }
        $rows[] = ['fecha' => litoral_cc_d($r['Fecha']), 'vto' => $d > 0 ? litoral_cc_d($r['FVto']) : '', 'cte' => litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']),
            'detalle' => $det . ($extra ? ' (' . implode(', ', $extra) . ')' : ''), 'debe' => $d, 'haber' => $h, 'saldo' => $s];
    }
    return ['cli' => $cli, 'anterior' => $ant, 'rows' => $rows, 'debe' => litoral_cc_r2($td), 'haber' => litoral_cc_r2($th), 'final' => $s];
}

function litoral_cc_inf_saldos(PDO $pdo, array $f)
{
    $cli = litoral_cc_cli($pdo, $f['cli'] ?? '');
    if (!$cli) {
        throw new DomainException('Elegí el cliente.');
    }
    $fecha = litoral_cc_fecha($f['fecha'] ?? date('Y-m-d'), 'la fecha', false);
    return ['cli' => $cli, 'fecha' => $fecha] + litoral_cc_pendientes($pdo, $cli, $fecha);
}

function litoral_cc_inf_resumen(PDO $pdo, array $f)
{
    $fecha = litoral_cc_fecha($f['fecha'] ?? date('Y-m-d'), 'la fecha', false);
    $soloVenc = !empty($f['vencidos']);
    $tasa = litoral_cc_tasa($pdo);
    $cod = 'CAST(c.cli_cod AS bigint)';
    $st = $pdo->query("SELECT x.cccli_Cod AS cli, SUM(x.ISaldo) AS deuda, SUM(x.falta_aplicar) AS favor,
            MAX(CASE WHEN x.IDebe > 0 THEN x.Fecha END) AS ult_compra, MAX(CASE WHEN RTRIM(x.cccvttal_Cod) = 'REC' THEN x.Fecha END) AS ult_pago
        FROM ctacte x GROUP BY x.cccli_Cod HAVING ABS(SUM(x.ISaldo) - SUM(x.falta_aplicar)) > 0.005 OR SUM(x.ISaldo) > 0.005");
    $tot = [];
    foreach ($st->fetchAll() as $r) {
        $tot[(int)$r['cli']] = $r;
    }
    if (!$tot) {
        return ['rows' => [], 'fecha' => $fecha];
    }
    $in = implode(',', array_keys($tot));
    $cli = [];
    foreach ($pdo->query("SELECT $cod AS cod, RTRIM(ISNULL(c.cli_razsoc, '')) AS nom, RTRIM(ISNULL(c.cli_tel, '')) AS tel, RTRIM(ISNULL(c.cob_int, '')) AS cob_int
        FROM clientes c WHERE $cod IN ($in)") as $r) {
        $cli[(int)$r['cod']] = $r;
    }
    $venc = $mora = $int = [];
    foreach ($pdo->query("SELECT cccli_Cod AS cli, Fecha, FVto, fecpago, ISaldo FROM ctacte WHERE ISaldo > 0.005 AND cccli_Cod IN ($in)") as $r) {
        $k = (int)$r['cli'];
        $vto = litoral_cc_d($r['FVto'] ?: $r['Fecha']);
        if ($vto < $fecha) {
            $venc[$k] = ($venc[$k] ?? 0) + (float)$r['ISaldo'];
            $d = (int)round((strtotime($fecha) - strtotime($vto)) / 86400);
            $mora[$k] = max($mora[$k] ?? 0, $d);
        }
        $c = $cli[$k] ?? null;
        if ($c && in_array(strtoupper(litoral_tab_str($c['cob_int'])), ['1', 'S'], true)) {
            [, $i] = litoral_cc_interes(litoral_cc_r2($r['ISaldo']), litoral_cc_int_desde($r), $fecha, $tasa);
            $int[$k] = ($int[$k] ?? 0) + $i;
        }
    }
    $rows = [];
    foreach ($tot as $k => $r) {
        if ($soloVenc && empty($venc[$k])) {
            continue;
        }
        $c = $cli[$k] ?? ['nom' => '(cliente inexistente)', 'tel' => ''];
        $rows[] = ['cod' => (string)$k, 'nom' => litoral_tab_str($c['nom']), 'tel' => litoral_tab_str($c['tel']),
            'deuda' => litoral_cc_r2($r['deuda']), 'favor' => litoral_cc_r2($r['favor']), 'saldo' => litoral_cc_r2((float)$r['deuda'] - (float)$r['favor']),
            'vencido' => litoral_cc_r2($venc[$k] ?? 0), 'mora' => (int)($mora[$k] ?? 0), 'interes' => litoral_cc_r2($int[$k] ?? 0),
            'ultCompra' => litoral_cc_d($r['ult_compra']), 'ultPago' => litoral_cc_d($r['ult_pago'])];
    }
    $orden = (string)($f['orden'] ?? 'nom');
    usort($rows, function ($a, $b) use ($orden) {
        if ($orden === 'saldo') {
            return $b['saldo'] <=> $a['saldo'];
        }
        if ($orden === 'mora') {
            return $b['mora'] <=> $a['mora'];
        }
        return strcasecmp($a['nom'], $b['nom']);
    });
    return ['rows' => $rows, 'fecha' => $fecha];
}

// ---------- Ajax ----------

function litoral_cc_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $body = $post ? litoral_body() : [];
    try {
        litoral_cc_ensure($pdo);
        if (!litoral_plan_completo($pdo)) {
            throw new DomainException('El plan Básico no tiene cuenta corriente (Configuración › Parámetros generales).');
        }
        if ($ajax === 'cli-buscar') {
            litoral_json(['ok' => true, 'items' => litoral_cc_cli_buscar($pdo, trim((string)($_GET['q'] ?? '')))]);
        }
        if ($ajax === 'cli') {
            $cli = litoral_cc_cli($pdo, $_GET['id'] ?? '');
            if (!$cli) {
                litoral_json(['ok' => false, 'error' => 'No existe ese cliente.']);
            }
            $fecha = trim((string)($_GET['fecha'] ?? '')) !== '' ? litoral_cc_fecha($_GET['fecha'], 'la fecha', false) : date('Y-m-d');
            $out = ['ok' => true, 'cli' => $cli] + litoral_cc_pendientes($pdo, $cli, $fecha);
            if ($itemId === 'cc-aplicar') {
                $out['aplic'] = litoral_cc_aplic_lista($pdo, $cli['cod']);
            }
            if ($itemId === 'cc-abm') {
                $out['manuales'] = litoral_cc_abm_lista($pdo, $cli['cod']);
            }
            litoral_json($out);
        }
        if (in_array($ajax, ['ver', 'recibo'], true)) {
            litoral_json(['ok' => true, 'row' => litoral_cc_recibo_ver($pdo, (int)($_GET['id'] ?? 0))]);
        }
        if ($itemId === 'cc-cobro' && $ajax === 'grabar' && $post) {
            litoral_json(['ok' => true] + litoral_cc_recibo_grabar($pdo, (array)($body['values'] ?? [])));
        }
        if ($itemId === 'cc-recibos') {
            if ($ajax === 'lista') {
                litoral_json(['ok' => true, 'rows' => litoral_cc_recibos($pdo, $_GET)]);
            }
            if ($ajax === 'anular' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_cc_recibo_anular($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'cc-aplicar') {
            if ($ajax === 'aplicar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_cc_aplicar($pdo, (array)($body['values'] ?? []))]);
            }
            if ($ajax === 'desaplicar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_cc_desaplicar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'cc-abm') {
            if ($ajax === 'sig') {
                litoral_json(['ok' => true, 'nro' => litoral_cc_abm_sig($pdo, strtoupper(trim((string)($_GET['tal'] ?? ''))), preg_replace('/\D+/', '', (string)($_GET['pv'] ?? '')))]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_cc_abm_grabar($pdo, (array)($body['values'] ?? []))]);
            }
            if ($ajax === 'eliminar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_cc_abm_eliminar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'cc-inf') {
            if ($ajax === 'mov') {
                litoral_json(['ok' => true] + litoral_cc_inf_mov($pdo, $_GET));
            }
            if ($ajax === 'saldos') {
                litoral_json(['ok' => true] + litoral_cc_inf_saldos($pdo, $_GET));
            }
            if ($ajax === 'resumen') {
                litoral_json(['ok' => true] + litoral_cc_inf_resumen($pdo, $_GET));
            }
        }
        litoral_json(['ok' => false, 'error' => 'Acción desconocida.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}
