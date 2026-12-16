<?php
require_once __DIR__ . '/litoral_cc.php';

// Cuenta corriente de proveedores (Visual: frm_ordpago, frm_aplica_op, frm_anula_FcOp, frm_abmctactep, frm_resccp, frm_inf_pago_cp, resumenCtaCteProv).
// Saldo a pagar = SUM(CtaCteP.ISaldo) − SUM(CtaCteP.falta_aplicar).
// Orden de pago (talonario OP): OPCab + detalle_op (una fila por factura imputada) + fila OP en CtaCteP (IHaber = neto pagado, como el Visual;
// Pagos = imputado; falta_aplicar = a cuenta) + medios: efectivo y cheques de 3ros salen de caja (conc 3), cheques propios a ChequesP + banco
// (débito al vencimiento), transferencias al banco (origen OPT). Retenciones (RIBB / RMN / RGCIA) en retencion_dgr / retencion / retencion_gcias
// con certificado de los talonarios RDG / RMU / RGC, renglón R en IvaComprasDet (Tipo OP) y vínculo en lit_op_ret.
// Lo que cancela una OP en la cuenta = neto + retenciones (las retenciones salen de OPCab.dgr / munic / gcias).

const LITORAL_CCP_RET = [
    'dgr' => ['nom' => 'Ingresos Brutos (DGR)', 'reg' => 'RIBB', 'tal' => 'RDG', 'tabla' => 'retencion_dgr', 'flag' => 'dgr', 'vto' => 'vto_dgr', 'col' => 'dgr'],
    'mun' => ['nom' => 'Municipal', 'reg' => 'RMN', 'tal' => 'RMU', 'tabla' => 'retencion', 'flag' => 'muni', 'vto' => 'vto_muni', 'col' => 'munic'],
    'gan' => ['nom' => 'Ganancias', 'reg' => 'RGCIA', 'tal' => 'RGC', 'tabla' => 'retencion_gcias', 'flag' => 'ganancias', 'vto' => 'vto_ganan', 'col' => 'gcias'],
];
const LITORAL_CCP_IVA = 1.21;
const LITORAL_CCP_CAJA_CONC = 3;

function litoral_ccp_items()
{
    return ['ccp-op', 'ccp-aplicar', 'ccp-anular', 'ccp-abm', 'ccp-inf', 'ccp-pagos', 'ccp-resumen'];
}

function litoral_ccp_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'lit_op_ret')) {
        $pdo->exec("CREATE TABLE lit_op_ret (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_op_ret PRIMARY KEY,
            op_id bigint NOT NULL,
            tipo varchar(4) NOT NULL,
            ret_id bigint NOT NULL CONSTRAINT DF_lit_op_ret_ret DEFAULT 0,
            ivc_id bigint NOT NULL CONSTRAINT DF_lit_op_ret_ivc DEFAULT 0,
            certificado varchar(20) NULL,
            base float NOT NULL CONSTRAINT DF_lit_op_ret_base DEFAULT 0,
            alicuota float NOT NULL CONSTRAINT DF_lit_op_ret_alic DEFAULT 0,
            importe float NOT NULL CONSTRAINT DF_lit_op_ret_imp DEFAULT 0
        )");
        $pdo->exec('CREATE INDEX IX_lit_op_ret_op ON lit_op_ret (op_id)');
    }
    if (!litoral_tab_exists($pdo, 'lit_ccp_aplic')) {
        $pdo->exec("CREATE TABLE lit_ccp_aplic (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_ccp_aplic PRIMARY KEY,
            src_ccp bigint NOT NULL,
            dst_ccp bigint NOT NULL,
            importe float NOT NULL,
            op_id bigint NOT NULL CONSTRAINT DF_lit_ccp_aplic_op DEFAULT 0,
            det_op bigint NOT NULL CONSTRAINT DF_lit_ccp_aplic_det DEFAULT 0,
            fecha datetime NOT NULL CONSTRAINT DF_lit_ccp_aplic_fec DEFAULT GETDATE(),
            usuario varchar(30) NULL
        )");
        $pdo->exec('CREATE INDEX IX_lit_ccp_aplic_src ON lit_ccp_aplic (src_ccp)');
    }
    if (!litoral_tab_exists($pdo, 'lit_ccp_man')) {
        $pdo->exec("CREATE TABLE lit_ccp_man (
            ccp_id bigint NOT NULL CONSTRAINT PK_lit_ccp_man PRIMARY KEY,
            detalle varchar(50) NULL,
            usuario varchar(30) NULL,
            fecha datetime NOT NULL CONSTRAINT DF_lit_ccp_man_fec DEFAULT GETDATE()
        )");
    }
    if (!(int)$pdo->query("SELECT COUNT(*) FROM sys.indexes WHERE name = 'IX_detalle_op_comp'")->fetchColumn()) {
        $pdo->exec('CREATE INDEX IX_detalle_op_comp ON detalle_op (comp_id)');
    }
    $ok = true;
}

function litoral_ccp_r2($v)
{
    return litoral_cc_r2($v);
}

function litoral_ccp_money($n)
{
    return litoral_cc_money($n);
}

// ---------- Proveedores, saldo y deuda ----------

function litoral_ccp_saldo(PDO $pdo, $pro)
{
    $st = $pdo->prepare('SELECT ISNULL(SUM(ISaldo), 0) AS d, ISNULL(SUM(falta_aplicar), 0) AS f FROM CtaCteP WHERE ccpro_Cod = ?');
    $st->execute([(int)$pro]);
    $r = $st->fetch();
    $st->closeCursor();
    $d = litoral_ccp_r2($r['d']);
    $f = litoral_ccp_r2($r['f']);
    return ['deuda' => $d, 'favor' => $f, 'saldo' => litoral_ccp_r2($d - $f)];
}

function litoral_ccp_pro(PDO $pdo, $cod)
{
    $cod = preg_replace('/\D+/', '', (string)$cod);
    if ($cod === '') {
        return null;
    }
    $st = $pdo->prepare("SELECT p.pro_Cod, RTRIM(ISNULL(p.pro_RazSoc, '')) AS nom, REPLACE(RTRIM(ISNULL(p.pro_CUIT, '')), '-', '') AS cuit,
            RTRIM(ISNULL(p.pro_Direc, '')) AS dir, RTRIM(ISNULL(p.pro_Tel, '')) AS tel, RTRIM(ISNULL(p.prosiv_Cod, '')) AS siv,
            ISNULL(p.dgr, 0) AS dgr, ISNULL(p.muni, 0) AS muni, ISNULL(p.ganancias, 0) AS ganancias, p.vto_dgr, p.vto_muni, p.vto_ganan
        FROM proveedor p WHERE p.pro_Cod = ?");
    $st->execute([(int)$cod]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    $id = (int)$r['pro_Cod'];
    $s = litoral_ccp_saldo($pdo, $id);
    return [
        'cod' => (string)$id,
        'nom' => litoral_tab_str($r['nom']),
        'cuit' => preg_replace('/\D+/', '', (string)$r['cuit']),
        'dir' => litoral_tab_str($r['dir']),
        'tel' => litoral_tab_str($r['tel']),
        'siv' => litoral_tab_str($r['siv']),
        'flags' => ['dgr' => (int)$r['dgr'] === 1, 'muni' => (int)$r['muni'] === 1, 'ganancias' => (int)$r['ganancias'] === 1],
        'vtos' => ['vto_dgr' => litoral_cc_d($r['vto_dgr']), 'vto_muni' => litoral_cc_d($r['vto_muni']), 'vto_ganan' => litoral_cc_d($r['vto_ganan'])],
        'deuda' => $s['deuda'],
        'favor' => $s['favor'],
        'saldo' => $s['saldo'],
    ];
}

function litoral_ccp_pro_buscar(PDO $pdo, $q)
{
    $sql = "SELECT TOP 40 p.pro_Cod, RTRIM(ISNULL(p.pro_RazSoc, '')) AS nom, RTRIM(ISNULL(p.pro_Direc, '')) AS dir, RTRIM(ISNULL(p.pro_CUIT, '')) AS cuit,
            (SELECT ISNULL(SUM(ISaldo), 0) - ISNULL(SUM(falta_aplicar), 0) FROM CtaCteP WHERE ccpro_Cod = p.pro_Cod) AS saldo
        FROM proveedor p";
    $args = [];
    if ($q !== '') {
        $sql .= ' WHERE p.pro_RazSoc LIKE ? OR p.pro_nom LIKE ? OR p.pro_Direc LIKE ? OR p.pro_CUIT LIKE ? OR CAST(p.pro_Cod AS varchar(20)) LIKE ?';
        $like = '%' . $q . '%';
        $args = [$like, $like, $like, $like, $like];
    }
    $st = $pdo->prepare($sql . ' ORDER BY p.pro_Cod');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $s = litoral_ccp_r2($r['saldo']);
        $out[] = ['codigo' => (string)(int)$r['pro_Cod'], 'nombre' => litoral_tab_str($r['nom']),
            'extra' => implode(' · ', array_filter([litoral_tab_str($r['dir']), litoral_tab_str($r['cuit']), $s != 0.0 ? 'Saldo $ ' . litoral_ccp_money($s) : '']))];
    }
    return $out;
}

/** Facturas a pagar (ISaldo > 0) con días de atraso, y saldos a favor (OP a cuenta, NC, créditos manuales). */
function litoral_ccp_pendientes(PDO $pdo, $pro, $fecha = null)
{
    $fecha = $fecha ?: date('Y-m-d');
    $st = $pdo->prepare('SELECT c.ccp_ID, RTRIM(c.cccvttal_Cod) AS tal, RTRIM(c.cccvt_Letra) AS letra, RTRIM(c.cccvt_pvta) AS pv, RTRIM(c.cccvt_Nro) AS nro,
            c.Fecha, c.FVto, c.IDebe, c.IHaber, c.Pagos, c.ISaldo, c.falta_aplicar, RTRIM(ISNULL(m.detalle, \'\')) AS detalle
        FROM CtaCteP c LEFT JOIN lit_ccp_man m ON m.ccp_id = c.ccp_ID
        WHERE c.ccpro_Cod = ? AND (c.ISaldo > 0.005 OR c.falta_aplicar > 0.005) ORDER BY ISNULL(c.FVto, c.Fecha), c.Fecha, c.ccp_ID');
    $st->execute([(int)$pro]);
    $deudas = $creditos = [];
    foreach ($st->fetchAll() as $r) {
        $base = ['id' => (int)$r['ccp_ID'], 'cte' => litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']), 'tal' => $r['tal'],
            'fecha' => litoral_cc_d($r['Fecha']), 'detalle' => litoral_tab_str($r['detalle'])];
        if ((float)$r['ISaldo'] > 0.005) {
            $vto = litoral_cc_d($r['FVto'] ?: $r['Fecha']);
            $deudas[] = $base + ['vto' => $vto, 'importe' => litoral_ccp_r2($r['IDebe']), 'pagos' => litoral_ccp_r2($r['Pagos']), 'saldo' => litoral_ccp_r2($r['ISaldo']),
                'atraso' => $vto !== '' && $fecha > $vto ? (int)round((strtotime($fecha) - strtotime($vto)) / 86400) : 0];
        }
        if ((float)$r['falta_aplicar'] > 0.005) {
            $creditos[] = $base + ['importe' => litoral_ccp_r2($r['IHaber']), 'favor' => litoral_ccp_r2($r['falta_aplicar'])];
        }
    }
    return ['deudas' => $deudas, 'creditos' => $creditos];
}

// ---------- Retenciones ----------

function litoral_ccp_regs(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(codigo) AS c, ISNULL(met_calculo, 0) AS met, ISNULL(imp_minimo, 0) AS min, ISNULL(porcentaje, 0) AS pct,
            RTRIM(ISNULL(descripcion, '')) AS des FROM regimenes WHERE ISNULL(RTRIM(articulo), '') = ''") as $r) {
        $out[$r['c']] = ['met' => (int)$r['met'], 'min' => (float)$r['min'], 'pct' => (float)$r['pct'], 'des' => litoral_tab_str($r['des'])];
    }
    return $out;
}

/** Talonarios de la OP: el propio y los de certificados de retención. */
function litoral_ccp_tals(PDO $pdo)
{
    $op = litoral_cc_tal($pdo, 'OP');
    $fis = 0;
    if ($op) {
        $st = $pdo->prepare("SELECT ISNULL(tal_Fiscal, 0) FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = 'OP'");
        $st->execute([LITORAL_FE_SUC]);
        $fis = (int)$st->fetchColumn();
    }
    $ret = [];
    foreach (LITORAL_CCP_RET as $k => $d) {
        $ret[$k] = litoral_cc_tal($pdo, $d['tal']) !== null;
    }
    return ['op' => $op, 'fiscal' => $fis === 1, 'ret' => $ret];
}

/**
 * Retención sugerida como frm_ordpago.calc_retenciones: base = aplicado / 1,21. RIBB (met. 2) y RMN si base > mínimo; RGCIA si base >= mínimo.
 * Solo si el talonario OP es fiscal y el proveedor tiene marcado el impuesto; un vencimiento de exclusión posterior a la fecha lo exime.
 */
function litoral_ccp_ret_calc(PDO $pdo, array $pro, $aplicado, $fecha, $fiscal)
{
    $regs = litoral_ccp_regs($pdo);
    $base = litoral_ccp_r2($aplicado / LITORAL_CCP_IVA);
    $out = [];
    foreach (LITORAL_CCP_RET as $k => $d) {
        $reg = $regs[$d['reg']] ?? null;
        $x = ['nom' => $d['nom'], 'base' => $base, 'alic' => $reg ? $reg['pct'] : 0.0, 'min' => $reg ? $reg['min'] : 0.0, 'sug' => 0.0, 'motivo' => ''];
        $vto = $pro['vtos'][$d['vto']] ?? '';
        if (!$fiscal) {
            $x['motivo'] = 'El talonario OP no es fiscal: no retiene.';
        } elseif (empty($pro['flags'][$d['flag']])) {
            $x['motivo'] = 'El proveedor no es agente pasible.';
        } elseif (!$reg) {
            $x['motivo'] = 'Falta el régimen ' . $d['reg'] . ' en Regímenes especiales.';
        } elseif ($vto !== '' && $vto > $fecha) {
            $x['motivo'] = 'Exento hasta ' . date('d/m/Y', strtotime($vto)) . '.';
        } elseif ($k === 'dgr' && $reg['met'] !== 2) {
            $x['motivo'] = 'El régimen RIBB no es de retención (método de cálculo distinto de 2).';
        } elseif ($k === 'gan' ? $base < $reg['min'] : $base <= $reg['min']) {
            $x['motivo'] = 'No supera el mínimo ($ ' . litoral_ccp_money($reg['min']) . ').';
        } else {
            $x['sug'] = litoral_ccp_r2($base * $reg['pct'] / 100);
        }
        $out[$k] = $x;
    }
    return $out;
}

// ---------- Orden de pago ----------

/** Cheques de terceros en cartera (estado 1) para entregar. */
function litoral_ccp_cartera(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT ch.ch3_Id, RTRIM(ISNULL(ch.ch3bco_Codigo, '')) AS bco, RTRIM(ISNULL(b.bco_descrip, '')) AS bnom, RTRIM(ISNULL(ch.ch3_Nro, '')) AS nro,
            ch.ch3_Vto, ch.ch3_Imp, RTRIM(ISNULL(ch.titular, '')) AS tit, ch.ch3cli_Cod, RTRIM(ISNULL(c.cli_razsoc, '')) AS cli
        FROM cheques3 ch LEFT JOIN Bancos b ON b.bco_codigo = ch.ch3bco_Codigo LEFT JOIN clientes c ON CAST(c.cli_cod AS bigint) = ch.ch3cli_Cod
        WHERE ch.ch3_Estado = 1 ORDER BY ch.ch3_Vto, ch.ch3_Id") as $r) {
        $out[] = ['id' => (int)$r['ch3_Id'], 'banco' => trim(litoral_tab_str($r['bco']) . ' ' . litoral_tab_str($r['bnom'])), 'nro' => litoral_tab_str($r['nro']),
            'vto' => litoral_cc_d($r['ch3_Vto']), 'imp' => litoral_ccp_r2($r['ch3_Imp']),
            'de' => litoral_tab_str($r['tit']) !== '' ? litoral_tab_str($r['tit']) : litoral_tab_str($r['cli'])];
    }
    return $out;
}

function litoral_ccp_fecha_ok($v, $que)
{
    return litoral_cc_fecha($v, $que, false);
}

/**
 * v: pro, fecha, imps [{id, imp}], aCuenta, rets {dgr, mun, gan}, nota,
 *    pago {efectivo, chp [{cta, nro, vto, tipo, imp, concepto}], ch3 [ids], transf [{cta, fecha, nro, imp}]}.
 */
function litoral_ccp_op_grabar(PDO $pdo, array $v)
{
    litoral_ccp_ensure($pdo);
    $r2 = 'litoral_ccp_r2';
    $pro = litoral_ccp_pro($pdo, $v['pro'] ?? '');
    if (!$pro) {
        throw new DomainException('Elegí el proveedor.');
    }
    $fecha = litoral_cc_fecha($v['fecha'] ?? '', 'la fecha de la orden de pago');
    $tals = litoral_ccp_tals($pdo);
    if (!$tals['op']) {
        throw new DomainException('Falta el talonario OP (órdenes de pago) en Tablas Generales › Talonarios.');
    }
    $tal = $tals['op'];

    $imps = [];
    foreach (array_slice((array)($v['imps'] ?? []), 0, LITORAL_CC_MAX * 2) as $x) {
        $id = (int)($x['id'] ?? 0);
        $imp = $r2(litoral_cc_num($x['imp'] ?? 0));
        if ($imp < 0) {
            throw new DomainException('Los importes imputados no pueden ser negativos.');
        }
        if ($id <= 0 || $imp == 0.0) {
            continue;
        }
        if (isset($imps[$id])) {
            throw new DomainException('Hay una factura imputada dos veces.');
        }
        $imps[$id] = $imp;
    }
    $aCuenta = $r2(litoral_cc_num($v['aCuenta'] ?? 0));
    if ($aCuenta < 0) {
        throw new DomainException('El importe a cuenta no puede ser negativo.');
    }
    $impT = $r2(array_sum($imps));
    $aplicado = $r2($impT + $aCuenta);
    if ($aplicado <= 0) {
        throw new DomainException('La orden de pago no tiene importe: imputá facturas o cargá un importe a cuenta.');
    }

    $calc = litoral_ccp_ret_calc($pdo, $pro, $aplicado, $fecha, $tals['fiscal']);
    $rets = [];
    foreach (LITORAL_CCP_RET as $k => $d) {
        $imp = $r2(litoral_cc_num($v['rets'][$k] ?? 0));
        if ($imp < 0) {
            throw new DomainException('La retención ' . $d['nom'] . ' no puede ser negativa.');
        }
        if ($imp > 0 && !$tals['ret'][$k]) {
            throw new DomainException('Falta el talonario ' . $d['tal'] . ' (certificados de retención ' . $d['nom'] . ') en Tablas Generales › Talonarios.');
        }
        $rets[$k] = $imp;
    }
    $retT = $r2(array_sum($rets));
    if ($retT >= $aplicado) {
        throw new DomainException('Las retenciones ($ ' . litoral_ccp_money($retT) . ') no pueden igualar ni superar lo que se paga ($ ' . litoral_ccp_money($aplicado) . ').');
    }
    $neto = $r2($aplicado - $retT);

    $p = (array)($v['pago'] ?? []);
    $efe = $r2(litoral_cc_num($p['efectivo'] ?? 0));
    if ($efe < 0) {
        throw new DomainException('El efectivo no puede ser negativo.');
    }
    $cuentas = litoral_pago_cuentas($pdo, true, 'pagos');
    $chp = [];
    foreach (array_values(array_slice((array)($p['chp'] ?? []), 0, 30)) as $i => $c) {
        $n = 'Cheque propio ' . ($i + 1);
        $cta = (int)($c['cta'] ?? 0);
        if (!isset($cuentas[$cta])) {
            throw new DomainException($n . ': elegí la cuenta bancaria.');
        }
        $nro = preg_replace('/\D+/', '', (string)($c['nro'] ?? ''));
        if (!preg_match('/^\d{1,8}$/', $nro) || (int)$nro < 1) {
            throw new DomainException($n . ': el número va de 1 a 8 dígitos.');
        }
        $nro = str_pad($nro, 8, '0', STR_PAD_LEFT);
        $vto = litoral_ccp_fecha_ok($c['vto'] ?? '', 'el vencimiento del ' . mb_strtolower($n));
        $imp = $r2(litoral_cc_num($c['imp'] ?? 0));
        if ($imp <= 0) {
            throw new DomainException($n . ': el importe tiene que ser mayor a cero.');
        }
        $tipo = (string)($c['tipo'] ?? '1') === '2' ? '2' : '1';
        $chp[] = ['cta' => $cta, 'nro' => $nro, 'vto' => $vto, 'imp' => $imp, 'tipo' => $tipo, 'concepto' => mb_substr(trim((string)($c['concepto'] ?? '')), 0, 100)];
    }
    $ch3 = array_values(array_unique(array_filter(array_map('intval', array_slice((array)($p['ch3'] ?? []), 0, 60)))));
    $trf = [];
    foreach (array_values(array_slice((array)($p['transf'] ?? []), 0, 20)) as $i => $t) {
        $n = 'Transferencia ' . ($i + 1);
        $cta = (int)($t['cta'] ?? 0);
        if (!isset($cuentas[$cta])) {
            throw new DomainException($n . ': elegí la cuenta bancaria de origen.');
        }
        $imp = $r2(litoral_cc_num($t['imp'] ?? 0));
        if ($imp <= 0) {
            throw new DomainException($n . ': el importe tiene que ser mayor a cero.');
        }
        $f = trim((string)($t['fecha'] ?? '')) !== '' ? litoral_ccp_fecha_ok($t['fecha'], 'la fecha de la ' . mb_strtolower($n)) : $fecha;
        $trf[] = ['cta' => $cta, 'imp' => $imp, 'fecha' => $f, 'nro' => mb_substr(trim((string)($t['nro'] ?? '')), 0, 20)];
    }
    $chpT = $r2(array_sum(array_column($chp, 'imp')));
    $trfT = $r2(array_sum(array_column($trf, 'imp')));
    $nota = mb_substr(trim((string)($v['nota'] ?? '')), 0, 500);
    $usu = litoral_usuario();
    if ($efe > 0 || $ch3) {
        litoral_cj_exigir_venta($pdo, ['caja' => 1]);
    }

    $pdo->beginTransaction();
    try {
        $ch3T = 0.0;
        $ch3Rows = [];
        if ($ch3) {
            $st = $pdo->query('SELECT ch3_Id, ch3_Imp, ch3_Estado, RTRIM(ISNULL(ch3_Nro, \'\')) AS nro FROM cheques3 WITH (UPDLOCK, HOLDLOCK) WHERE ch3_Id IN (' . implode(',', $ch3) . ')');
            foreach ($st->fetchAll() as $r) {
                $ch3Rows[(int)$r['ch3_Id']] = $r;
            }
            foreach ($ch3 as $id) {
                if (!isset($ch3Rows[$id]) || (int)$ch3Rows[$id]['ch3_Estado'] !== 1) {
                    throw new DomainException('Un cheque de terceros elegido ya no está en cartera (lo usaron desde otro puesto). Volvé a elegirlos.');
                }
                $ch3T += (float)$ch3Rows[$id]['ch3_Imp'];
            }
        }
        $ch3T = $r2($ch3T);
        $medios = $r2($efe + $chpT + $ch3T + $trfT);
        if (abs($medios - $neto) > 0.005) {
            throw new DomainException('Los medios de pago ($ ' . litoral_ccp_money($medios) . ') tienen que sumar el neto a pagar ($ ' . litoral_ccp_money($neto) . ').');
        }
        $sel = $pdo->prepare('SELECT ccp_ID, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro, ISaldo
            FROM CtaCteP WITH (UPDLOCK, HOLDLOCK) WHERE ccp_ID = ? AND ccpro_Cod = ?');
        $ctes = [];
        foreach ($imps as $id => $imp) {
            $sel->execute([$id, (int)$pro['cod']]);
            $row = $sel->fetch();
            $sel->closeCursor();
            $cte = $row ? litoral_cc_cte($row['tal'], $row['letra'], $row['pv'], $row['nro']) : 'Una factura';
            if (!$row || (float)$row['ISaldo'] < $imp - 0.005) {
                throw new DomainException($cte . ' ya no tiene ese saldo (puede que la hayan pagado desde otro puesto). Volvé a elegir el proveedor.');
            }
            $ctes[$id] = $cte;
        }

        $nro = litoral_cc_nro_tomar($pdo, 'OP');
        $opNro = $tal['pv'] . '-' . $nro;
        $st = $pdo->prepare('INSERT INTO OPCab (emp_cod, pro_cod, op_fecha, op_nro, op_efectivo, op_cheques, op_cheques3, op_otros, op_total, tipo_op, obser, neto, munic, dgr, gcias)
            OUTPUT INSERTED.op_id VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([LITORAL_PAR_EMP, (int)$pro['cod'], $fecha, $opNro, $efe, $chpT, $ch3T, $trfT, $neto, $imps ? 0 : 1, $nota !== '' ? $nota : null, $neto,
            $rets['mun'], $rets['dgr'], $rets['gan']]);
        $opId = (int)$st->fetchColumn();
        $st->closeCursor();
        if ($opId <= 0) {
            throw new RuntimeException('No se obtuvo el id de la orden de pago.');
        }

        $upd = $pdo->prepare('UPDATE CtaCteP SET Pagos = Pagos + ?, ISaldo = ISaldo - ?, Afectado = ? WHERE ccp_ID = ?');
        $det = $pdo->prepare('INSERT INTO detalle_op (comp_id, id_pago, m_pago, tipo_comp, nro_comp) VALUES (?, ?, ?, 1, ?)');
        foreach ($imps as $id => $imp) {
            $upd->execute([$imp, $imp, $opId, $id]);
            $det->execute([$opId, $id, $imp, mb_substr($ctes[$id], 0, 20)]);
        }
        $pdo->prepare('INSERT INTO CtaCteP (ccemp_codigo, gast_Id, ccpro_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe, Pagos, ISaldo, IHaber,
                Afectado, id_gasto, falta_aplicar)
            VALUES (?, 0, ?, \'OP\', ?, ?, ?, ?, ?, \'0\', 0, ?, 0, ?, 0, 0, ?)')
            ->execute([LITORAL_PAR_EMP, (int)$pro['cod'], substr($tal['letra'], 0, 1), $tal['pv'], $nro, $fecha, $fecha, $impT, $neto, $aCuenta]);

        $nroCte = 'OP ' . $opNro;
        if ($chp) {
            $ins = $pdo->prepare('INSERT INTO ChequesP (emp_Codigo, chpbco_Cod, chpbco_Suc, chpctb_Cod, chp_FVto, chp_NroCheq, chptch_Cod, chp_FEnt, chp_Importe, chp_Edo,
                    chppro_Cod, chp_Concepto, chpop_id) OUTPUT INSERTED.chp_ID VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'1\', ?, ?, ?)');
            foreach ($chp as $c) {
                $cta = $cuentas[$c['cta']];
                $ins->execute([LITORAL_PAR_EMP, $cta['bco'], mb_substr($cta['suc'], 0, 30), mb_substr($cta['cta'], 0, 30), $c['vto'], $c['nro'], $c['tipo'], $fecha, $c['imp'],
                    (string)$pro['cod'], $c['concepto'] !== '' ? $c['concepto'] : $nroCte, $opId]);
                $chpId = (int)$ins->fetchColumn();
                $ins->closeCursor();
                litoral_bco_mov($pdo, $c['cta'], $c['vto'], LITORAL_MB_CHEQUE_LIB, 'Ch ' . $nroCte, $c['nro'], $c['imp'], 0, 'CHP', $chpId);
            }
        }
        if ($ch3) {
            $u = $pdo->prepare('UPDATE cheques3 SET ch3_Estado = 4, ch3_destino = ?, ch3_FecDestino = ?, ch3op_id = ? WHERE ch3_Id = ? AND ch3_Estado = 1');
            foreach ($ch3 as $id) {
                $u->execute([mb_substr($pro['nom'], 0, 50), $fecha, $opId, $id]);
                if ($u->rowCount() !== 1) {
                    throw new DomainException('Un cheque de terceros elegido ya no está en cartera. Volvé a elegirlos.');
                }
            }
        }
        foreach ($trf as $t) {
            litoral_bco_mov($pdo, $t['cta'], $t['fecha'], LITORAL_MB_TRANSF_REAL, 'Trf ' . $nroCte, $t['nro'] !== '' ? $t['nro'] : $opNro, $t['imp'], 0, 'OPT', $opId);
        }
        $caja = $r2($efe + $ch3T);
        if ($caja > 0.004) {
            $cj = litoral_caja_para_venta($pdo, $fecha);
            $pdo->prepare('INSERT INTO caja (fecha, sucu, conc_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle, num_caja, nom_caja, ingresos, egresos, efectivo, cheques, otros,
                    ncredito, ctacte, tarjeta, total, id_pedido, usuario, hora, descto, turno)
                VALUES (?, ?, ?, \'OP\', ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, 0, 0, 0, ?, 0, ?, GETDATE(), 0, ?)')
                ->execute([$fecha, LITORAL_FE_SUC, LITORAL_CCP_CAJA_CONC, substr($tal['letra'], 0, 1), $tal['pv'], $nro, mb_substr('Orden de pago · ' . $pro['nom'], 0, 250),
                    (int)$cj['num'], $cj['nom'] !== '' ? $cj['nom'] : null, $caja, -$efe, -$ch3T, -$caja, $usu, (int)$cj['turno']]);
        }

        if ($retT > 0) {
            $ivc = $pdo->prepare('INSERT INTO IvaComprasDet (Tipo, Letra, Operacion, Nro, TasaIva, Fecha, MesLista, pro_cod, Provee, CIva, TDo, Cuit, Total, no_gravadoCod,
                    base_imponible, Tasa, Imp_iva, gravado, art_cod, cod_gasto, regArt_cod, reg_cod, cai)
                OUTPUT INSERTED.id VALUES (\'OP\', ?, \'R\', ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, 0, 0, NULL, NULL, \'\', ?, \'\')');
            $lnk = $pdo->prepare('INSERT INTO lit_op_ret (op_id, tipo, ret_id, ivc_id, certificado, base, alicuota, importe) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach (LITORAL_CCP_RET as $k => $d) {
                if ($rets[$k] <= 0) {
                    continue;
                }
                $rt = litoral_cc_tal($pdo, $d['tal']);
                $rn = litoral_cc_nro_tomar($pdo, $d['tal']);
                $cert = $rt['pv'] . '-' . $rn;
                $alic = $calc[$k]['alic'];
                $baseR = $calc[$k]['base'];
                $cols = 'emp_codigo, certificado, fecha, proveedor, cuit, domicilio, nro_fac, importe, retenido';
                $vals = [LITORAL_PAR_EMP, $cert, $fecha, mb_substr($pro['nom'], 0, 50), substr($pro['cuit'], 0, 13), mb_substr($pro['dir'], 0, 100), $nro,
                    $k === 'gan' ? $baseR : $aplicado, $rets[$k]];
                if ($k !== 'mun') {
                    $cols .= ', alicuota';
                    $vals[] = $alic;
                }
                if ($k === 'gan') {
                    $cols .= ', id_opago, regimen';
                    $vals[] = $opId;
                    $vals[] = mb_substr(litoral_ccp_regs($pdo)['RGCIA']['des'] ?? 'RETENCION GANANCIAS', 0, 50);
                }
                $st = $pdo->prepare('INSERT INTO ' . $d['tabla'] . ' (' . $cols . ') OUTPUT INSERTED.id VALUES (' . implode(', ', array_fill(0, count($vals), '?')) . ')');
                $st->execute($vals);
                $retId = (int)$st->fetchColumn();
                $st->closeCursor();
                $ivc->execute([substr($tal['letra'], 0, 1), $nro, $fecha, date('Ym', strtotime($fecha)), substr($pro['cod'], 0, 6), mb_substr($pro['nom'], 0, 60),
                    substr($pro['siv'], 0, 1), $k === 'gan' ? '' : '1', $pro['cuit'], $rets[$k], $neto, $k === 'gan' ? litoral_iva_tasa_txt($alic) : '0', $d['reg']]);
                $ivcId = (int)$ivc->fetchColumn();
                $ivc->closeCursor();
                $lnk->execute([$opId, $k, $retId, $ivcId, $cert, $baseR, $alic, $rets[$k]]);
                litoral_cc_nro_fijar($pdo, $d['tal'], $rn);
            }
        }
        litoral_cc_nro_fijar($pdo, 'OP', $nro);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $msg = 'Orden de pago ' . $opNro . ' a ' . $pro['nom'] . ' grabada: cancela $ ' . litoral_ccp_money($aplicado) . ', neto pagado $ ' . litoral_ccp_money($neto) . '.';
    if ($retT > 0) {
        $msg .= ' Retenciones $ ' . litoral_ccp_money($retT) . '.';
    }
    if ($aCuenta > 0) {
        $msg .= ' Quedan $ ' . litoral_ccp_money($aCuenta) . ' a cuenta.';
    }
    return ['id' => $opId, 'nro' => $opNro, 'msg' => $msg];
}

function litoral_ccp_op_cab(PDO $pdo, $id, $lock = false)
{
    $st = $pdo->prepare('SELECT o.op_id, o.pro_cod, o.op_fecha, RTRIM(o.op_nro) AS op_nro, o.op_efectivo, o.op_cheques, o.op_cheques3, o.op_otros, o.op_total, o.tipo_op,
            CAST(o.obser AS varchar(500)) AS obser, o.neto, ISNULL(o.munic, 0) AS munic, ISNULL(o.dgr, 0) AS dgr, ISNULL(o.gcias, 0) AS gcias,
            RTRIM(ISNULL(p.pro_RazSoc, \'\')) AS pro_nom, REPLACE(RTRIM(ISNULL(p.pro_CUIT, \'\')), \'-\', \'\') AS pro_cuit, RTRIM(ISNULL(p.pro_Direc, \'\')) AS pro_dir
        FROM OPCab o' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . ' LEFT JOIN proveedor p ON p.pro_Cod = o.pro_cod WHERE o.op_id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    $parts = explode('-', $r['op_nro']);
    $r['pv'] = count($parts) > 1 ? substr(str_pad(preg_replace('/\D+/', '', $parts[0]), 4, '0', STR_PAD_LEFT), -4) : '0001';
    $r['nro'] = str_pad(preg_replace('/\D+/', '', end($parts)), 8, '0', STR_PAD_LEFT);
    return $r;
}

/** Retenciones de la OP: las vinculadas en lit_op_ret o, para las del Visual, por número de OP y CUIT. */
function litoral_ccp_op_rets(PDO $pdo, array $c)
{
    $out = [];
    $st = $pdo->prepare('SELECT tipo, ret_id, ivc_id, certificado, base, alicuota, importe FROM lit_op_ret WHERE op_id = ? ORDER BY id');
    $st->execute([(int)$c['op_id']]);
    foreach ($st->fetchAll() as $r) {
        $d = LITORAL_CCP_RET[$r['tipo']] ?? null;
        if ($d) {
            $out[] = ['tipo' => $r['tipo'], 'nom' => $d['nom'], 'tabla' => $d['tabla'], 'id' => (int)$r['ret_id'], 'ivc' => (int)$r['ivc_id'],
                'cert' => litoral_tab_str($r['certificado']), 'base' => litoral_ccp_r2($r['base']), 'alic' => (float)$r['alicuota'], 'imp' => litoral_ccp_r2($r['importe'])];
        }
    }
    if ($out) {
        return $out;
    }
    foreach (LITORAL_CCP_RET as $k => $d) {
        if ((float)$c[$d['col']] <= 0.004) {
            continue;
        }
        $st = $pdo->prepare('SELECT TOP 1 id, RTRIM(certificado) AS cert, importe, retenido' . ($k !== 'mun' ? ', alicuota' : '') . ' FROM ' . $d['tabla']
            . " WHERE RTRIM(nro_fac) IN (?, ?) AND REPLACE(RTRIM(ISNULL(cuit, '')), '-', '') = ? ORDER BY id DESC");
        $st->execute([$c['nro'], ltrim($c['nro'], '0'), $c['pro_cuit']]);
        $r = $st->fetch();
        $st->closeCursor();
        $out[] = ['tipo' => $k, 'nom' => $d['nom'], 'tabla' => $d['tabla'], 'id' => $r ? (int)$r['id'] : 0, 'ivc' => 0, 'cert' => $r ? litoral_tab_str($r['cert']) : '',
            'base' => $r ? litoral_ccp_r2($k === 'gan' ? $r['importe'] : (float)$r['importe'] / LITORAL_CCP_IVA) : 0.0,
            'alic' => $r && isset($r['alicuota']) ? (float)$r['alicuota'] : 0.0, 'imp' => litoral_ccp_r2($c[$d['col']])];
    }
    return $out;
}

function litoral_ccp_op_ver(PDO $pdo, $id)
{
    litoral_ccp_ensure($pdo);
    $c = litoral_ccp_op_cab($pdo, $id);
    if (!$c) {
        throw new DomainException('Esa orden de pago ya no existe.');
    }
    $st = $pdo->prepare('SELECT d.id, d.id_pago, d.m_pago, RTRIM(ISNULL(d.nro_comp, \'\')) AS nro_comp, RTRIM(x.cccvttal_Cod) AS tal, RTRIM(x.cccvt_Letra) AS letra,
            RTRIM(x.cccvt_pvta) AS pv, RTRIM(x.cccvt_Nro) AS nro, x.Fecha, x.ISaldo, a.id AS aplic
        FROM detalle_op d LEFT JOIN CtaCteP x ON x.ccp_ID = d.id_pago LEFT JOIN lit_ccp_aplic a ON a.det_op = d.id
        WHERE d.comp_id = ? ORDER BY d.id');
    $st->execute([(int)$id]);
    $imps = [];
    $impT = 0.0;
    foreach ($st->fetchAll() as $r) {
        $imps[] = ['cte' => $r['tal'] !== null ? litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']) : litoral_tab_str($r['nro_comp']),
            'fecha' => litoral_cc_d($r['Fecha']), 'imp' => litoral_ccp_r2($r['m_pago']), 'saldo' => litoral_ccp_r2($r['ISaldo']), 'aplic' => $r['aplic'] !== null];
        if ($r['aplic'] === null) {
            $impT += (float)$r['m_pago'];
        }
    }
    $rets = litoral_ccp_op_rets($pdo, $c);
    $retT = litoral_ccp_r2(array_sum(array_column($rets, 'imp')));
    $pagos = [];
    if ((float)$c['op_efectivo'] > 0.004) {
        $pagos[] = ['nom' => 'Efectivo', 'det' => '', 'imp' => litoral_ccp_r2($c['op_efectivo'])];
    }
    $st = $pdo->prepare('SELECT ch.chp_NroCheq, ch.chp_FVto, ch.chp_Importe, ch.chptch_Cod, RTRIM(ISNULL(b.bco_descrip, ch.chpbco_Cod)) AS bnom, RTRIM(ch.chpctb_Cod) AS cta
        FROM ChequesP ch LEFT JOIN Bancos b ON b.bco_codigo = ch.chpbco_Cod WHERE ch.chpop_id = ? ORDER BY ch.chp_ID');
    $st->execute([(int)$id]);
    foreach ($st->fetchAll() as $r) {
        $pagos[] = ['nom' => 'Cheque propio', 'det' => litoral_tab_str($r['bnom']) . ' cta. ' . litoral_tab_str($r['cta']) . ' nº ' . litoral_tab_str($r['chp_NroCheq'])
            . ' vto. ' . date('d/m/Y', strtotime((string)$r['chp_FVto'])) . ((string)$r['chptch_Cod'] === '2' ? ' (diferido)' : ''), 'imp' => litoral_ccp_r2($r['chp_Importe'])];
    }
    $st = $pdo->prepare('SELECT ch.ch3_Nro, ch.ch3_Vto, ch.ch3_Imp, RTRIM(ISNULL(b.bco_descrip, ch.ch3bco_Codigo)) AS bnom, RTRIM(ISNULL(ch.titular, \'\')) AS tit
        FROM cheques3 ch LEFT JOIN Bancos b ON b.bco_codigo = ch.ch3bco_Codigo WHERE ch.ch3op_id = ? ORDER BY ch.ch3_Id');
    $st->execute([(int)$id]);
    foreach ($st->fetchAll() as $r) {
        $pagos[] = ['nom' => 'Cheque de terceros', 'det' => litoral_tab_str($r['bnom']) . ' nº ' . litoral_tab_str($r['ch3_Nro']) . ' vto. ' . litoral_cc_d($r['ch3_Vto'])
            . (litoral_tab_str($r['tit']) !== '' ? ' · ' . litoral_tab_str($r['tit']) : ''), 'imp' => litoral_ccp_r2($r['ch3_Imp'])];
    }
    $st = $pdo->prepare("SELECT b.ccb_debe, b.ccb_fecha, RTRIM(ISNULL(b.ccb_nrocompte, '')) AS nro, RTRIM(ISNULL(c.ctb_Desc, '')) AS cta
        FROM CtaCtebcos b LEFT JOIN CtaBan c ON c.ctb_Id = b.ccbctb_Id WHERE b.origen = 'OPT' AND b.id_origen = ? ORDER BY b.ccb_Id");
    $st->execute([(int)$id]);
    $trfVis = 0.0;
    foreach ($st->fetchAll() as $r) {
        $trfVis += (float)$r['ccb_debe'];
        $pagos[] = ['nom' => 'Transferencia', 'det' => litoral_tab_str($r['cta']) . ($r['nro'] !== '' ? ' · op. ' . litoral_tab_str($r['nro']) : ''), 'imp' => litoral_ccp_r2($r['ccb_debe'])];
    }
    if ((float)$c['op_otros'] - $trfVis > 0.004) {
        $pagos[] = ['nom' => 'Transferencia', 'det' => 'registrada en el Visual', 'imp' => litoral_ccp_r2((float)$c['op_otros'] - $trfVis)];
    }
    $st = $pdo->prepare("SELECT falta_aplicar FROM CtaCteP WHERE ccpro_Cod = ? AND RTRIM(cccvttal_Cod) = 'OP' AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?");
    $st->execute([(int)$c['pro_cod'], $c['pv'], $c['nro']]);
    $falta = $st->fetchColumn();
    $neto = litoral_ccp_r2($c['neto']);
    $aplicado = litoral_ccp_r2($neto + $retT);
    return [
        'id' => (int)$c['op_id'],
        'nro' => $c['op_nro'],
        'fecha' => litoral_cc_d($c['op_fecha']),
        'pro' => ['cod' => (string)(int)$c['pro_cod'], 'nom' => litoral_tab_str($c['pro_nom']), 'cuit' => $c['pro_cuit'], 'dir' => litoral_tab_str($c['pro_dir'])],
        'aplicado' => $aplicado,
        'imputado' => litoral_ccp_r2($impT),
        'aCuenta' => litoral_ccp_r2(max(0, $aplicado - $impT)),
        'faltaAplicar' => $falta !== false ? litoral_ccp_r2($falta) : 0.0,
        'retenciones' => $retT,
        'neto' => $neto,
        'nota' => litoral_tab_str($c['obser'] ?? ''),
        'imps' => $imps,
        'rets' => array_map(function ($r) { unset($r['tabla'], $r['ivc']); return $r; }, $rets),
        'pagos' => $pagos,
        'letras' => litoral_cc_letras($neto),
    ];
}

function litoral_ccp_ops(PDO $pdo, array $f)
{
    $desde = litoral_cc_fecha($f['desde'] ?? '', 'la fecha desde', false);
    $hasta = litoral_cc_fecha($f['hasta'] ?? '', 'la fecha hasta', false);
    $sql = 'SELECT TOP 500 o.op_id, o.op_fecha, RTRIM(o.op_nro) AS nro, o.pro_cod, o.neto, o.op_efectivo, o.op_cheques, o.op_cheques3, o.op_otros,
            ISNULL(o.dgr, 0) + ISNULL(o.munic, 0) + ISNULL(o.gcias, 0) AS ret, ISNULL(o.dgr, 0) AS dgr, ISNULL(o.munic, 0) AS munic, ISNULL(o.gcias, 0) AS gcias,
            RTRIM(ISNULL(p.pro_RazSoc, \'\')) AS pro
        FROM OPCab o LEFT JOIN proveedor p ON p.pro_Cod = o.pro_cod
        WHERE 1 = 1';
    $args = [];
    $pro = preg_replace('/\D+/', '', (string)($f['pro'] ?? ''));
    if ($pro !== '') {
        $sql .= ' AND o.pro_cod = ?';
        $args[] = (int)$pro;
    }
    $nro = preg_replace('/\D+/', '', (string)($f['nro'] ?? ''));
    if ($nro !== '') {
        $sql .= ' AND REPLACE(o.op_nro, \'-\', \'\') LIKE ?';
        $args[] = '%' . $nro . '%';
    }
    // Anular O.P.: con proveedor o número elegido lista todas, sin importar el período.
    if (empty($f['todas']) || ($pro === '' && $nro === '')) {
        $sql .= ' AND o.op_fecha >= ? AND o.op_fecha < DATEADD(day, 1, CAST(? AS date))';
        array_push($args, $desde, $hasta);
    }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (p.pro_RazSoc LIKE ? OR o.op_nro LIKE ? OR CAST(o.pro_cod AS varchar(20)) = ?)';
        array_push($args, '%' . $q . '%', '%' . $q . '%', $q);
    }
    $st = $pdo->prepare($sql . ' ORDER BY o.op_fecha DESC, o.op_id DESC');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['op_id'], 'fecha' => litoral_cc_d($r['op_fecha']), 'nro' => $r['nro'], 'pro' => (string)(int)$r['pro_cod'] . ' · ' . litoral_tab_str($r['pro']),
            'neto' => litoral_ccp_r2($r['neto']), 'ret' => litoral_ccp_r2($r['ret']), 'aplicado' => litoral_ccp_r2((float)$r['neto'] + (float)$r['ret']),
            'efe' => litoral_ccp_r2($r['op_efectivo']), 'chp' => litoral_ccp_r2($r['op_cheques']), 'ch3' => litoral_ccp_r2($r['op_cheques3']), 'trf' => litoral_ccp_r2($r['op_otros']),
            'dgr' => litoral_ccp_r2($r['dgr']), 'mun' => litoral_ccp_r2($r['munic']), 'gan' => litoral_ccp_r2($r['gcias'])];
    }
    return $out;
}

/** Anula la OP y todo lo que generó: facturas, aplicaciones, cheques, banco, caja (contraasiento del día) y retenciones. */
function litoral_ccp_op_anular(PDO $pdo, $id)
{
    litoral_ccp_ensure($pdo);
    $id = (int)$id;
    $usu = litoral_usuario();
    $pdo->beginTransaction();
    try {
        $c = litoral_ccp_op_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('Esa orden de pago ya no existe.');
        }
        $opNro = $c['op_nro'];
        $st = $pdo->prepare('SELECT chp_ID FROM ChequesP WHERE chpop_id = ?');
        $st->execute([$id]);
        $chpIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($chpIds) {
            litoral_bco_borrar_origen($pdo, 'CHP', $chpIds, 'Algún cheque propio de la orden de pago');
            $pdo->exec('DELETE FROM ChequesP WHERE chp_ID IN (' . implode(',', $chpIds) . ')');
        }
        litoral_bco_borrar_origen($pdo, 'OPT', [$id], 'Alguna transferencia de la orden de pago');
        $st = $pdo->prepare('SELECT COUNT(*) FROM cheques3 WHERE ch3op_id = ? AND ch3_Estado <> 4');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) {
            throw new DomainException('Algún cheque de terceros entregado con esta orden de pago cambió de estado: revisalo antes de anular.');
        }
        $pdo->prepare('UPDATE cheques3 SET ch3_Estado = 1, ch3_destino = \'\', ch3_FecDestino = NULL, ch3op_id = 0 WHERE ch3op_id = ? AND ch3_Estado = 4')->execute([$id]);

        $st = $pdo->prepare('SELECT id, id_pago, m_pago FROM detalle_op WHERE comp_id = ?');
        $st->execute([$id]);
        $upd = $pdo->prepare('UPDATE CtaCteP SET Pagos = CASE WHEN Pagos > ? THEN Pagos - ? ELSE 0 END, ISaldo = ISaldo + ?, Afectado = 0 WHERE ccp_ID = ?');
        foreach ($st->fetchAll() as $d) {
            $upd->execute([(float)$d['m_pago'], (float)$d['m_pago'], (float)$d['m_pago'], (int)$d['id_pago']]);
        }
        $pdo->prepare('DELETE FROM lit_ccp_aplic WHERE op_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM detalle_op WHERE comp_id = ?')->execute([$id]);
        $pdo->prepare("DELETE FROM CtaCteP WHERE ccpro_Cod = ? AND RTRIM(cccvttal_Cod) = 'OP' AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?")
            ->execute([(int)$c['pro_cod'], $c['pv'], $c['nro']]);

        $rets = litoral_ccp_op_rets($pdo, $c);
        foreach ($rets as $r) {
            if ($r['id'] > 0) {
                $pdo->prepare('DELETE FROM ' . $r['tabla'] . ' WHERE id = ?')->execute([$r['id']]);
            }
            if ($r['ivc'] > 0) {
                $pdo->prepare('DELETE FROM IvaComprasDet WHERE id = ?')->execute([$r['ivc']]);
            }
        }
        if ($rets && !array_filter($rets, function ($r) { return $r['ivc'] > 0; })) {
            $pdo->prepare("DELETE FROM IvaComprasDet WHERE RTRIM(Tipo) = 'OP' AND RTRIM(Operacion) = 'R' AND RTRIM(Nro) IN (?, ?) AND RTRIM(pro_cod) = ?")
                ->execute([$c['nro'], ltrim($c['nro'], '0'), (string)(int)$c['pro_cod']]);
        }
        $pdo->prepare('DELETE FROM lit_op_ret WHERE op_id = ?')->execute([$id]);

        $st = $pdo->prepare("SELECT TOP 1 * FROM caja WHERE RTRIM(tal_Cod) = 'OP' AND RTRIM(tal_PVta) = ? AND RTRIM(tal_Nro) = ? ORDER BY id");
        $st->execute([$c['pv'], $c['nro']]);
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
                ->execute([$hoy, LITORAL_FE_SUC, (int)$cj0['conc_cod'], 'OP', litoral_tab_str($cj0['tal_Letra']), $c['pv'], $c['nro'],
                    mb_substr('Anula orden de pago ' . $opNro . ' · ' . litoral_tab_str($c['pro_nom']), 0, 250), (int)$cj['num'], $cj['nom'] !== '' ? $cj['nom'] : null,
                    $neg('ingresos'), $neg('egresos'), $neg('efectivo'), $neg('cheques'), $neg('otros'), $neg('ncredito'), $neg('ctacte'), $neg('tarjeta'), $neg('total'),
                    $usu, (int)$cj['turno']]);
        }
        $pdo->prepare('DELETE FROM OPCab WHERE op_id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Orden de pago ' . $opNro . ' a ' . litoral_tab_str($c['pro_nom']) . ' anulada: las facturas vuelven a quedar a pagar'
        . ($cj0 ? ', la caja tiene el contraasiento' : '') . ($rets ? ' y se borraron sus retenciones' : '') . '.';
}

// ---------- Aplicar pagos a cuenta / NC ----------

function litoral_ccp_aplic_lista(PDO $pdo, $pro)
{
    $st = $pdo->prepare('SELECT TOP 30 a.id, a.importe, a.fecha, RTRIM(ISNULL(a.usuario, \'\')) AS usuario,
            RTRIM(s.cccvttal_Cod) AS st, RTRIM(s.cccvt_Letra) AS sl, RTRIM(s.cccvt_pvta) AS sp, RTRIM(s.cccvt_Nro) AS sn,
            RTRIM(d.cccvttal_Cod) AS dt, RTRIM(d.cccvt_Letra) AS dl, RTRIM(d.cccvt_pvta) AS dp, RTRIM(d.cccvt_Nro) AS dn
        FROM lit_ccp_aplic a JOIN CtaCteP s ON s.ccp_ID = a.src_ccp JOIN CtaCteP d ON d.ccp_ID = a.dst_ccp
        WHERE d.ccpro_Cod = ? ORDER BY a.id DESC');
    $st->execute([(int)$pro]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['id'], 'fecha' => litoral_cc_d($r['fecha']), 'src' => litoral_cc_cte($r['st'], $r['sl'], $r['sp'], $r['sn']),
            'dst' => litoral_cc_cte($r['dt'], $r['dl'], $r['dp'], $r['dn']), 'imp' => litoral_ccp_r2($r['importe']), 'usuario' => litoral_tab_str($r['usuario'])];
    }
    return $out;
}

/** v: src (ccp_ID con saldo a favor), imps [{id, imp}] facturas del mismo proveedor. */
function litoral_ccp_aplicar(PDO $pdo, array $v)
{
    litoral_ccp_ensure($pdo);
    $src = (int)($v['src'] ?? 0);
    $imps = [];
    foreach (array_slice((array)($v['imps'] ?? []), 0, LITORAL_CC_MAX) as $x) {
        $id = (int)($x['id'] ?? 0);
        $imp = litoral_ccp_r2(litoral_cc_num($x['imp'] ?? 0));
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
    $tot = litoral_ccp_r2(array_sum($imps));
    $usu = litoral_usuario();
    $pdo->beginTransaction();
    try {
        $sel = $pdo->prepare('SELECT ccp_ID, ccpro_Cod, RTRIM(cccvttal_Cod) AS tal, RTRIM(cccvt_Letra) AS letra, RTRIM(cccvt_pvta) AS pv, RTRIM(cccvt_Nro) AS nro,
                ISaldo, falta_aplicar FROM CtaCteP WITH (UPDLOCK, HOLDLOCK) WHERE ccp_ID = ?');
        $sel->execute([$src]);
        $s = $sel->fetch();
        $sel->closeCursor();
        if (!$s || (float)$s['falta_aplicar'] <= 0.005) {
            throw new DomainException('Ese comprobante ya no tiene saldo a favor para aplicar.');
        }
        $srcCte = litoral_cc_cte($s['tal'], $s['letra'], $s['pv'], $s['nro']);
        if ($tot > (float)$s['falta_aplicar'] + 0.005) {
            throw new DomainException('Querés aplicar $ ' . litoral_ccp_money($tot) . ' y ' . $srcCte . ' tiene $ ' . litoral_ccp_money($s['falta_aplicar']) . ' a favor.');
        }
        $opId = 0;
        if ($s['tal'] === 'OP') {
            $q = $pdo->prepare('SELECT TOP 1 op_id FROM OPCab WHERE pro_cod = ? AND RIGHT(RTRIM(op_nro), 8) = ? AND LEFT(RTRIM(op_nro), 4) = ?');
            $q->execute([(int)$s['ccpro_Cod'], $s['nro'], $s['pv']]);
            $opId = (int)$q->fetchColumn();
        }
        $upd = $pdo->prepare('UPDATE CtaCteP SET Pagos = Pagos + ?, ISaldo = ISaldo - ?, Afectado = ? WHERE ccp_ID = ?');
        $det = $pdo->prepare('INSERT INTO detalle_op (comp_id, id_pago, m_pago, tipo_comp, nro_comp) OUTPUT INSERTED.id VALUES (?, ?, ?, 2, ?)');
        $ins = $pdo->prepare('INSERT INTO lit_ccp_aplic (src_ccp, dst_ccp, importe, op_id, det_op, usuario) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($imps as $id => $imp) {
            $sel->execute([$id]);
            $d = $sel->fetch();
            $sel->closeCursor();
            if (!$d || (int)$d['ccpro_Cod'] !== (int)$s['ccpro_Cod']) {
                throw new DomainException('Una de las facturas no es de este proveedor.');
            }
            $cte = litoral_cc_cte($d['tal'], $d['letra'], $d['pv'], $d['nro']);
            if ((float)$d['ISaldo'] < $imp - 0.005) {
                throw new DomainException($cte . ' tiene saldo $ ' . litoral_ccp_money($d['ISaldo']) . ': no se le pueden aplicar $ ' . litoral_ccp_money($imp) . '.');
            }
            $upd->execute([$imp, $imp, $opId ?: $src, $id]);
            $detId = 0;
            if ($opId > 0) {
                $det->execute([$opId, $id, $imp, mb_substr($cte, 0, 20)]);
                $detId = (int)$det->fetchColumn();
                $det->closeCursor();
            }
            $ins->execute([$src, $id, $imp, $opId, $detId, $usu]);
        }
        $pdo->prepare('UPDATE CtaCteP SET falta_aplicar = falta_aplicar - ?, Pagos = Pagos + ? WHERE ccp_ID = ?')->execute([$tot, $tot, $src]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Se aplicaron $ ' . litoral_ccp_money($tot) . ' de ' . $srcCte . ' a ' . count($imps) . ' factura(s).';
}

function litoral_ccp_desaplicar(PDO $pdo, $id)
{
    litoral_ccp_ensure($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM lit_ccp_aplic WITH (UPDLOCK, HOLDLOCK) WHERE id = ?');
        $st->execute([(int)$id]);
        $a = $st->fetch();
        $st->closeCursor();
        if (!$a) {
            throw new DomainException('Esa aplicación ya no existe.');
        }
        $imp = (float)$a['importe'];
        $st = $pdo->prepare('SELECT Pagos FROM CtaCteP WITH (UPDLOCK, HOLDLOCK) WHERE ccp_ID = ?');
        $st->execute([(int)$a['dst_ccp']]);
        $pag = $st->fetchColumn();
        $st->closeCursor();
        if ($pag === false || (float)$pag < $imp - 0.005) {
            throw new DomainException('La factura ya no tiene ese pago aplicado.');
        }
        $pdo->prepare('UPDATE CtaCteP SET Pagos = Pagos - ?, ISaldo = ISaldo + ?, Afectado = 0 WHERE ccp_ID = ?')->execute([$imp, $imp, (int)$a['dst_ccp']]);
        $pdo->prepare('UPDATE CtaCteP SET falta_aplicar = falta_aplicar + ?, Pagos = CASE WHEN Pagos > ? THEN Pagos - ? ELSE 0 END WHERE ccp_ID = ?')
            ->execute([$imp, $imp, $imp, (int)$a['src_ccp']]);
        if ((int)$a['det_op'] > 0) {
            $pdo->prepare('DELETE FROM detalle_op WHERE id = ?')->execute([(int)$a['det_op']]);
        }
        $pdo->prepare('DELETE FROM lit_ccp_aplic WHERE id = ?')->execute([(int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Aplicación deshecha: $ ' . litoral_ccp_money($imp) . ' volvieron a quedar a favor.';
}

// ---------- Movimientos manuales (ABM ctas. ctes. proveedores) ----------

function litoral_ccp_tals_abm(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc, '')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv
        FROM Talonarios WHERE suc_cod = " . (int)LITORAL_FE_SUC . " AND RTRIM(tal_Cod) NOT IN ('OP', 'RDG', 'RMU', 'RGC', 'REC', 'CG', 'CIB', 'CR', 'CRO') ORDER BY tal_Cod") as $r) {
        $out[] = ['cod' => litoral_tab_str($r['cod']), 'des' => litoral_tab_str($r['des']), 'letra' => litoral_tab_str($r['letra']),
            'pv' => substr(str_pad(preg_replace('/\D+/', '', (string)$r['pv']), 4, '0', STR_PAD_LEFT), -4)];
    }
    return $out;
}

function litoral_ccp_abm_lista(PDO $pdo, $pro)
{
    $st = $pdo->prepare("SELECT c.ccp_ID, RTRIM(c.cccvttal_Cod) AS tal, RTRIM(c.cccvt_Letra) AS letra, RTRIM(c.cccvt_pvta) AS pv, RTRIM(c.cccvt_Nro) AS nro, c.Fecha, c.FVto,
            c.IDebe, c.IHaber, c.ISaldo, c.Pagos, c.falta_aplicar, RTRIM(ISNULL(m.detalle, '')) AS detalle
        FROM CtaCteP c JOIN lit_ccp_man m ON m.ccp_id = c.ccp_ID WHERE c.ccpro_Cod = ? ORDER BY c.Fecha DESC, c.ccp_ID DESC");
    $st->execute([(int)$pro]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $deb = (float)$r['IDebe'] > 0;
        $tocado = (float)$r['Pagos'] != 0.0 || ($deb ? abs((float)$r['ISaldo'] - (float)$r['IDebe']) > 0.005 : abs((float)$r['falta_aplicar'] - (float)$r['IHaber']) > 0.005);
        $out[] = ['id' => (int)$r['ccp_ID'], 'cte' => litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']), 'fecha' => litoral_cc_d($r['Fecha']),
            'vto' => litoral_cc_d($r['FVto']), 'tipo' => $deb ? 'Débito' : 'Crédito', 'imp' => litoral_ccp_r2($deb ? $r['IDebe'] : $r['IHaber']),
            'pend' => litoral_ccp_r2($deb ? $r['ISaldo'] : $r['falta_aplicar']), 'detalle' => litoral_tab_str($r['detalle']), 'borrable' => !$tocado];
    }
    return $out;
}

/** v: pro, tipo D|C, tal, pv, nro, fecha, vto, imp, detalle. El número es el del comprobante del proveedor. */
function litoral_ccp_abm_grabar(PDO $pdo, array $v)
{
    litoral_ccp_ensure($pdo);
    $pro = litoral_ccp_pro($pdo, $v['pro'] ?? '');
    if (!$pro) {
        throw new DomainException('Elegí el proveedor.');
    }
    $deb = ($v['tipo'] ?? '') !== 'C';
    $tal = null;
    foreach (litoral_ccp_tals_abm($pdo) as $t) {
        if ($t['cod'] === strtoupper(trim((string)($v['tal'] ?? '')))) {
            $tal = $t;
        }
    }
    if (!$tal) {
        throw new DomainException('Elegí el comprobante.');
    }
    $pvN = (int)preg_replace('/\D+/', '', (string)($v['pv'] ?? ''));
    if ($pvN <= 0 || $pvN > 9999) {
        throw new DomainException('Cargá el punto de venta del comprobante.');
    }
    $pv = str_pad((string)$pvN, 4, '0', STR_PAD_LEFT);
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
    $imp = litoral_ccp_r2(litoral_cc_num($v['imp'] ?? 0));
    if ($imp <= 0) {
        throw new DomainException('El importe tiene que ser mayor a cero.');
    }
    $det = mb_substr(trim((string)($v['detalle'] ?? '')), 0, 50);
    if ($det === '') {
        throw new DomainException('Cargá el detalle (por qué se hace el movimiento).');
    }
    $letra = substr($tal['letra'], 0, 1);
    $pdo->beginTransaction();
    try {
        litoral_cc_lock($pdo, 'litoral_ccpabm_' . $pro['cod']);
        $st = $pdo->prepare('SELECT COUNT(*) FROM CtaCteP WHERE ccpro_Cod = ? AND RTRIM(cccvttal_Cod) = ? AND RTRIM(cccvt_Letra) = ? AND RTRIM(cccvt_pvta) = ? AND RTRIM(cccvt_Nro) = ?');
        $st->execute([(int)$pro['cod'], $tal['cod'], $letra, $pv, $nro]);
        if ((int)$st->fetchColumn() > 0) {
            throw new DomainException('El proveedor ya tiene un ' . litoral_cc_cte($tal['cod'], $letra, $pv, $nro) . ' en cuenta corriente.');
        }
        $st = $pdo->prepare('INSERT INTO CtaCteP (ccemp_codigo, gast_Id, ccpro_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe, Pagos, ISaldo, IHaber,
                Afectado, id_gasto, falta_aplicar)
            OUTPUT INSERTED.ccp_ID VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 0, 0, ?)');
        $st->execute([LITORAL_PAR_EMP, (int)$pro['cod'], $tal['cod'], $letra, $pv, $nro, $fecha, $deb ? $vto : null, $deb ? '1' : '0',
            $deb ? $imp : 0, $deb ? $imp : 0, $deb ? 0 : $imp, $deb ? 0 : $imp]);
        $id = (int)$st->fetchColumn();
        $st->closeCursor();
        $pdo->prepare('INSERT INTO lit_ccp_man (ccp_id, detalle, usuario) VALUES (?, ?, ?)')->execute([$id, $det, litoral_usuario()]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ($deb ? 'Débito' : 'Crédito') . ' ' . litoral_cc_cte($tal['cod'], $letra, $pv, $nro) . ' de $ ' . litoral_ccp_money($imp) . ' grabado en la cuenta de ' . $pro['nom'] . '.';
}

function litoral_ccp_abm_eliminar(PDO $pdo, $id)
{
    litoral_ccp_ensure($pdo);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT c.ccp_ID, RTRIM(c.cccvttal_Cod) AS tal, RTRIM(c.cccvt_Letra) AS letra, RTRIM(c.cccvt_pvta) AS pv, RTRIM(c.cccvt_Nro) AS nro,
                c.IDebe, c.IHaber, c.ISaldo, c.Pagos, c.falta_aplicar, m.ccp_id AS man
            FROM CtaCteP c WITH (UPDLOCK, HOLDLOCK) LEFT JOIN lit_ccp_man m ON m.ccp_id = c.ccp_ID WHERE c.ccp_ID = ?");
        $st->execute([(int)$id]);
        $r = $st->fetch();
        $st->closeCursor();
        if (!$r || $r['man'] === null) {
            throw new DomainException('Ese movimiento no existe o no es manual.');
        }
        $deb = (float)$r['IDebe'] > 0;
        $tocado = (float)$r['Pagos'] != 0.0 || ($deb ? abs((float)$r['ISaldo'] - (float)$r['IDebe']) > 0.005 : abs((float)$r['falta_aplicar'] - (float)$r['IHaber']) > 0.005);
        $ref = $pdo->prepare('SELECT (SELECT COUNT(*) FROM detalle_op WHERE id_pago = ?) + (SELECT COUNT(*) FROM lit_ccp_aplic WHERE src_ccp = ? OR dst_ccp = ?)');
        $ref->execute([(int)$id, (int)$id, (int)$id]);
        if ($tocado || (int)$ref->fetchColumn() > 0) {
            throw new DomainException('Ese movimiento ya tiene pagos o aplicaciones: primero anulá la orden de pago o deshacé la aplicación.');
        }
        $pdo->prepare('DELETE FROM lit_ccp_man WHERE ccp_id = ?')->execute([(int)$id]);
        $pdo->prepare('DELETE FROM CtaCteP WHERE ccp_ID = ?')->execute([(int)$id]);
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

/** Lo que cancela cada OP en la cuenta = IHaber (neto) + retenciones de OPCab. */
function litoral_ccp_ret_join()
{
    return "OUTER APPLY (SELECT TOP 1 ISNULL(o.dgr, 0) + ISNULL(o.munic, 0) + ISNULL(o.gcias, 0) AS ret, CAST(o.obser AS varchar(200)) AS obser FROM OPCab o
        WHERE RTRIM(c.cccvttal_Cod) = 'OP' AND o.pro_cod = c.ccpro_Cod AND RIGHT(RTRIM(o.op_nro), 8) = RTRIM(c.cccvt_Nro) AND LEFT(RTRIM(o.op_nro), 4) = RTRIM(c.cccvt_pvta)) op";
}

function litoral_ccp_inf_mov(PDO $pdo, array $f)
{
    $pro = litoral_ccp_pro($pdo, $f['pro'] ?? '');
    if (!$pro) {
        throw new DomainException('Elegí el proveedor.');
    }
    $desde = litoral_cc_fecha($f['desde'] ?? '', 'la fecha desde', false);
    $hasta = litoral_cc_fecha($f['hasta'] ?? '', 'la fecha hasta', false);
    if ($desde > $hasta) {
        throw new DomainException('La fecha desde es posterior a la hasta.');
    }
    $st = $pdo->prepare('SELECT ISNULL(SUM(c.IDebe), 0) - ISNULL(SUM(c.IHaber), 0) - ISNULL(SUM(op.ret), 0) FROM CtaCteP c ' . litoral_ccp_ret_join() . ' WHERE c.ccpro_Cod = ? AND c.Fecha < ?');
    $st->execute([(int)$pro['cod'], $desde]);
    $ant = litoral_ccp_r2($st->fetchColumn());
    $st = $pdo->prepare('SELECT c.ccp_ID, c.Fecha, c.FVto, RTRIM(c.cccvttal_Cod) AS tal, RTRIM(c.cccvt_Letra) AS letra, RTRIM(c.cccvt_pvta) AS pv, RTRIM(c.cccvt_Nro) AS nro,
            c.IDebe, c.IHaber, ISNULL(op.ret, 0) AS ret, RTRIM(ISNULL(m.detalle, \'\')) AS detalle, RTRIM(ISNULL(t.tal_Desc, \'\')) AS tdes
        FROM CtaCteP c ' . litoral_ccp_ret_join() . '
        LEFT JOIN lit_ccp_man m ON m.ccp_id = c.ccp_ID
        OUTER APPLY (SELECT TOP 1 tal_Desc FROM Talonarios WHERE RTRIM(tal_Cod) = RTRIM(c.cccvttal_Cod) ORDER BY CASE WHEN suc_cod = ? THEN 0 ELSE 1 END) t
        WHERE c.ccpro_Cod = ? AND c.Fecha >= ? AND c.Fecha < DATEADD(day, 1, CAST(? AS date)) ORDER BY c.Fecha, c.ccp_ID');
    $st->execute([LITORAL_FE_SUC, (int)$pro['cod'], $desde, $hasta]);
    $rows = [];
    $s = $ant;
    $td = $th = 0.0;
    foreach ($st->fetchAll() as $r) {
        $d = litoral_ccp_r2($r['IDebe']);
        $h = litoral_ccp_r2((float)$r['IHaber'] + (float)$r['ret']);
        $s = litoral_ccp_r2($s + $d - $h);
        $td += $d;
        $th += $h;
        $det = litoral_tab_str($r['detalle']) !== '' ? litoral_tab_str($r['detalle']) : litoral_tab_str($r['tdes']);
        if ((float)$r['ret'] > 0.004) {
            $det .= ' (neto $ ' . litoral_ccp_money($r['IHaber']) . ' + retenciones $ ' . litoral_ccp_money($r['ret']) . ')';
        }
        $rows[] = ['fecha' => litoral_cc_d($r['Fecha']), 'vto' => $d > 0 ? litoral_cc_d($r['FVto']) : '', 'cte' => litoral_cc_cte($r['tal'], $r['letra'], $r['pv'], $r['nro']),
            'detalle' => $det, 'debe' => $d, 'haber' => $h, 'saldo' => $s];
    }
    return ['pro' => $pro, 'anterior' => $ant, 'rows' => $rows, 'debe' => litoral_ccp_r2($td), 'haber' => litoral_ccp_r2($th), 'final' => $s];
}

function litoral_ccp_inf_saldos(PDO $pdo, array $f)
{
    $pro = litoral_ccp_pro($pdo, $f['pro'] ?? '');
    if (!$pro) {
        throw new DomainException('Elegí el proveedor.');
    }
    $fecha = litoral_cc_fecha($f['fecha'] ?? date('Y-m-d'), 'la fecha', false);
    return ['pro' => $pro, 'fecha' => $fecha] + litoral_ccp_pendientes($pdo, $pro['cod'], $fecha);
}

function litoral_ccp_inf_pagos(PDO $pdo, array $f)
{
    $rows = litoral_ccp_ops($pdo, $f);
    $tot = ['aplicado' => 0.0, 'ret' => 0.0, 'neto' => 0.0, 'efe' => 0.0, 'chp' => 0.0, 'ch3' => 0.0, 'trf' => 0.0, 'dgr' => 0.0, 'mun' => 0.0, 'gan' => 0.0];
    foreach ($rows as $r) {
        foreach ($tot as $k => $v) {
            $tot[$k] = $v + $r[$k];
        }
    }
    return ['rows' => array_reverse($rows), 'tot' => array_map('litoral_ccp_r2', $tot)];
}

function litoral_ccp_inf_resumen(PDO $pdo, array $f)
{
    $fecha = litoral_cc_fecha($f['fecha'] ?? date('Y-m-d'), 'la fecha', false);
    $soloVenc = !empty($f['vencidos']);
    $st = $pdo->query("SELECT x.ccpro_Cod AS pro, SUM(x.ISaldo) AS deuda, SUM(x.falta_aplicar) AS favor,
            MAX(CASE WHEN x.IDebe > 0 THEN x.Fecha END) AS ult_compra, MAX(CASE WHEN RTRIM(x.cccvttal_Cod) = 'OP' THEN x.Fecha END) AS ult_pago
        FROM CtaCteP x GROUP BY x.ccpro_Cod HAVING ABS(SUM(x.ISaldo) - SUM(x.falta_aplicar)) > 0.005 OR SUM(x.ISaldo) > 0.005");
    $tot = [];
    foreach ($st->fetchAll() as $r) {
        $tot[(int)$r['pro']] = $r;
    }
    if (!$tot) {
        return ['rows' => [], 'fecha' => $fecha];
    }
    $in = implode(',', array_keys($tot));
    $pro = [];
    foreach ($pdo->query("SELECT pro_Cod, RTRIM(ISNULL(pro_RazSoc, '')) AS nom, RTRIM(ISNULL(pro_Tel, '')) AS tel FROM proveedor WHERE pro_Cod IN ($in)") as $r) {
        $pro[(int)$r['pro_Cod']] = $r;
    }
    $venc = $mora = [];
    foreach ($pdo->query("SELECT ccpro_Cod AS pro, Fecha, FVto, ISaldo FROM CtaCteP WHERE ISaldo > 0.005 AND ccpro_Cod IN ($in)") as $r) {
        $k = (int)$r['pro'];
        $vto = litoral_cc_d($r['FVto'] ?: $r['Fecha']);
        if ($vto < $fecha) {
            $venc[$k] = ($venc[$k] ?? 0) + (float)$r['ISaldo'];
            $mora[$k] = max($mora[$k] ?? 0, (int)round((strtotime($fecha) - strtotime($vto)) / 86400));
        }
    }
    $rows = [];
    foreach ($tot as $k => $r) {
        if ($soloVenc && empty($venc[$k])) {
            continue;
        }
        $p = $pro[$k] ?? ['nom' => '(proveedor inexistente)', 'tel' => ''];
        $rows[] = ['cod' => (string)$k, 'nom' => litoral_tab_str($p['nom']), 'tel' => litoral_tab_str($p['tel']),
            'deuda' => litoral_ccp_r2($r['deuda']), 'favor' => litoral_ccp_r2($r['favor']), 'saldo' => litoral_ccp_r2((float)$r['deuda'] - (float)$r['favor']),
            'vencido' => litoral_ccp_r2($venc[$k] ?? 0), 'mora' => (int)($mora[$k] ?? 0), 'ultCompra' => litoral_cc_d($r['ult_compra']), 'ultPago' => litoral_cc_d($r['ult_pago'])];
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

function litoral_ccp_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $body = $post ? litoral_body() : [];
    try {
        litoral_ccp_ensure($pdo);
        if (!litoral_plan_completo($pdo)) {
            throw new DomainException('El plan Básico no tiene cuenta corriente de proveedores (Configuración › Parámetros generales).');
        }
        if ($ajax === 'pro-buscar') {
            litoral_json(['ok' => true, 'items' => litoral_ccp_pro_buscar($pdo, trim((string)($_GET['q'] ?? '')))]);
        }
        if ($ajax === 'pro') {
            $pro = litoral_ccp_pro($pdo, $_GET['id'] ?? '');
            if (!$pro) {
                litoral_json(['ok' => false, 'error' => 'No existe ese proveedor.']);
            }
            $out = ['ok' => true, 'pro' => $pro] + litoral_ccp_pendientes($pdo, $pro['cod']);
            if ($itemId === 'ccp-aplicar') {
                $out['aplic'] = litoral_ccp_aplic_lista($pdo, $pro['cod']);
            }
            if ($itemId === 'ccp-abm') {
                $out['manuales'] = litoral_ccp_abm_lista($pdo, $pro['cod']);
            }
            litoral_json($out);
        }
        if (in_array($ajax, ['ver', 'op'], true)) {
            litoral_json(['ok' => true, 'row' => litoral_ccp_op_ver($pdo, (int)($_GET['id'] ?? 0))]);
        }
        if ($itemId === 'ccp-op') {
            if ($ajax === 'ret') {
                $pro = litoral_ccp_pro($pdo, $_GET['pro'] ?? '');
                if (!$pro) {
                    litoral_json(['ok' => false, 'error' => 'Elegí el proveedor.']);
                }
                $fecha = trim((string)($_GET['fecha'] ?? '')) !== '' ? litoral_cc_fecha($_GET['fecha'], 'la fecha', false) : date('Y-m-d');
                litoral_json(['ok' => true, 'ret' => litoral_ccp_ret_calc($pdo, $pro, litoral_cc_num($_GET['apl'] ?? 0), $fecha, litoral_ccp_tals($pdo)['fiscal'])]);
            }
            if ($ajax === 'cartera') {
                litoral_json(['ok' => true, 'rows' => litoral_ccp_cartera($pdo)]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true] + litoral_ccp_op_grabar($pdo, (array)($body['values'] ?? [])));
            }
        }
        if ($itemId === 'ccp-anular') {
            if ($ajax === 'lista') {
                litoral_json(['ok' => true, 'rows' => litoral_ccp_ops($pdo, $_GET)]);
            }
            if ($ajax === 'anular' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ccp_op_anular($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'ccp-aplicar') {
            if ($ajax === 'aplicar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ccp_aplicar($pdo, (array)($body['values'] ?? []))]);
            }
            if ($ajax === 'desaplicar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ccp_desaplicar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'ccp-abm') {
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ccp_abm_grabar($pdo, (array)($body['values'] ?? []))]);
            }
            if ($ajax === 'eliminar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ccp_abm_eliminar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'ccp-inf') {
            if ($ajax === 'mov') {
                litoral_json(['ok' => true] + litoral_ccp_inf_mov($pdo, $_GET));
            }
            if ($ajax === 'saldos') {
                litoral_json(['ok' => true] + litoral_ccp_inf_saldos($pdo, $_GET));
            }
        }
        if ($itemId === 'ccp-pagos' && $ajax === 'pagos') {
            litoral_json(['ok' => true] + litoral_ccp_inf_pagos($pdo, $_GET));
        }
        if ($itemId === 'ccp-resumen' && $ajax === 'resumen') {
            litoral_json(['ok' => true] + litoral_ccp_inf_resumen($pdo, $_GET));
        }
        litoral_json(['ok' => false, 'error' => 'Acción desconocida.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}
