<?php
require_once __DIR__ . '/litoral_cc.php';
require_once __DIR__ . '/litoral_pago.php';
require_once __DIR__ . '/litoral_ccp.php';

// Bancos (Visual: menú Bancos). Por ahora: cartera de cheques de terceros (frm_abmcheq3) y su informe.
// Cheques3: ch3_Id es interno (no se muestra). Estados del Visual: 1 Cartera, 2 Depositado, 3 Canjeado, 4 Entregado (OP), 5 Rechazado, 6 Sin datos.
// Origen: id_rec > 0 = recibo de cta cte, id_fact > 0 = factura, ch3op_id > 0 = entregado en una orden de pago, ch3_ctbId > 0 = depositado en una cuenta.
// Los de recibo/factura no se borran ni cambian importe/cliente desde acá (se anulan con su comprobante); los entregados o depositados son solo consulta.

const LITORAL_CH3_ESTADOS_MAN = [1, 3, 5, 6];

const LITORAL_CTB_MONEDAS = ['$' => 'Pesos', 'U$S' => 'Dólares'];

function litoral_ch3_items()
{
    return ['bco-ctas', 'bco-che3', 'bco-che3-inf'];
}

/** Cheque rechazado → débitos que generó: cc_id en ctacte (cliente) y ccp_id en CtaCteP (proveedor de la OP). Comprobante interno CHR X 0001. */
function litoral_ch3_rech_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    $pdo->exec("IF OBJECT_ID('lit_ch3_rech', 'U') IS NULL CREATE TABLE lit_ch3_rech (ch3_id bigint NOT NULL PRIMARY KEY, cc_id bigint NULL, ccp_id bigint NULL,
        importe float NOT NULL DEFAULT 0, gasto float NOT NULL DEFAULT 0, fecha datetime NOT NULL DEFAULT GETDATE(), usuario varchar(30) NULL)");
    $ok = true;
}

// ---------- Cuentas bancarias (Visual frm_AbmCtab, tabla CtaBan) ----------
// Usos (lit_trf_cli / lit_pagos): ver litoral_ctb_ensure y litoral_pago_cuentas en litoral_pago.php.

/** CBU: 22 dígitos con los dos dígitos verificadores (bloque banco/sucursal y bloque cuenta). */
function litoral_ctb_cbu_ok($cbu)
{
    if (!preg_match('/^\d{22}$/', $cbu)) {
        return false;
    }
    $dv = function ($s, array $p) {
        $t = 0;
        foreach ($p as $i => $w) {
            $t += (int)$s[$i] * $w;
        }
        return (10 - $t % 10) % 10;
    };
    return $dv(substr($cbu, 0, 7), [7, 1, 3, 9, 7, 1, 3]) === (int)$cbu[7]
        && $dv(substr($cbu, 8, 13), [3, 9, 7, 1, 3, 9, 7, 1, 3, 9, 7, 1, 3]) === (int)$cbu[21];
}

/** Dónde se usa la cuenta (si tiene algo no se borra). */
function litoral_ctb_usos(PDO $pdo, $id)
{
    $id = (int)$id;
    $u = [];
    $q = [
        'movimientos de banco' => "SELECT COUNT(*) FROM CtaCtebcos WHERE ccbctb_Id = $id",
        'cheques propios' => "SELECT COUNT(*) FROM ChequesP WHERE chpctb_Cod = $id",
        'cheques de terceros depositados' => "SELECT COUNT(*) FROM cheques3 WHERE ch3_ctbId = $id",
        'transferencias' => "SELECT COUNT(*) FROM transferencias WHERE cc = $id",
    ];
    if (litoral_tab_exists($pdo, 'depban_cab')) {
        $q['depósitos'] = "SELECT COUNT(*) FROM depban_cab WHERE ctb_Id = $id";
    }
    foreach ($q as $k => $sql) {
        $n = (int)$pdo->query($sql)->fetchColumn();
        if ($n > 0) {
            $u[] = $n . ' ' . $k;
        }
    }
    return $u;
}

function litoral_ctb_lista(PDO $pdo)
{
    litoral_ctb_ensure($pdo);
    $out = [];
    foreach ($pdo->query('SELECT c.ctb_Id, RTRIM(c.ctbbco_Cod) AS bco, RTRIM(ISNULL(b.bco_descrip, \'\')) AS bnom, RTRIM(ISNULL(c.ctbbco_suc, \'\')) AS suc,
            RTRIM(ISNULL(c.ctb_cod, \'\')) AS cta, RTRIM(ISNULL(c.ctb_Desc, \'\')) AS des, RTRIM(ISNULL(c.ctb_Moneda, \'\')) AS mon, RTRIM(ISNULL(c.ctb_cbu, \'\')) AS cbu,
            c.ctb_SaldoI, c.ctb_Fecha, ISNULL(c.ctb_activo, 0) AS activo, c.lit_trf_cli, c.lit_pagos
        FROM CtaBan c LEFT JOIN Bancos b ON b.bco_codigo = c.ctbbco_Cod ORDER BY ISNULL(c.ctb_activo, 0) DESC, c.ctb_Desc, c.ctb_Id') as $r) {
        $id = (int)$r['ctb_Id'];
        $out[] = [
            'id' => $id,
            'bco' => litoral_tab_str($r['bco']),
            'bnom' => litoral_tab_str($r['bnom']),
            'suc' => litoral_tab_str($r['suc']),
            'cta' => litoral_tab_str($r['cta']),
            'des' => litoral_tab_str($r['des']),
            'mon' => litoral_tab_str($r['mon']) !== '' ? litoral_tab_str($r['mon']) : '$',
            'cbu' => litoral_tab_str($r['cbu']),
            'saldoI' => litoral_cc_r2($r['ctb_SaldoI']),
            'fecha' => litoral_cc_d($r['ctb_Fecha']),
            'activo' => (int)$r['activo'] === 1,
            'trf' => (int)$r['lit_trf_cli'] === 1,
            'pagos' => (int)$r['lit_pagos'] === 1,
            'saldo' => litoral_bco_saldo($pdo, $id),
        ];
    }
    return $out;
}

function litoral_ctb_grabar(PDO $pdo, array $v)
{
    litoral_ctb_ensure($pdo);
    $id = (int)($v['id'] ?? 0);
    $bancos = litoral_pago_bancos($pdo);
    $bco = litoral_tab_str($v['banco'] ?? '');
    $suc = mb_substr(litoral_tab_str($v['suc'] ?? ''), 0, 30);
    $cta = mb_substr(preg_replace('/\s+/', '', (string)($v['cuenta'] ?? '')), 0, 15);
    $des = mb_substr(litoral_tab_str($v['desc'] ?? ''), 0, 25);
    $mon = (string)($v['moneda'] ?? '$');
    $cbu = preg_replace('/\D+/', '', (string)($v['cbu'] ?? ''));
    $saldo = litoral_cc_r2(litoral_cc_num($v['saldoI'] ?? 0));
    $fec = litoral_cc_fecha($v['fecha'] ?? '', 'la fecha del saldo inicial');
    $act = !empty($v['activo']) ? 1 : 0;
    $trf = !empty($v['trf']) ? 1 : 0;
    $pag = !empty($v['pagos']) ? 1 : 0;
    if (!isset($bancos[$bco])) {
        throw new DomainException('Elegí el banco (tiene que estar habilitado).');
    }
    if ($cta === '') {
        throw new DomainException('Falta el número de cuenta.');
    }
    if ($des === '') {
        throw new DomainException('Falta la descripción (cómo la van a ver en las pantallas, ej.: Nación cta cte).');
    }
    if (!isset(LITORAL_CTB_MONEDAS[$mon])) {
        throw new DomainException('Elegí la moneda.');
    }
    if ($cbu !== '' && !litoral_ctb_cbu_ok($cbu)) {
        throw new DomainException('El CBU no es válido (son 22 dígitos y los verificadores no cierran).');
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM CtaBan WHERE RTRIM(ctbbco_Cod) = ? AND RTRIM(ctb_cod) = ? AND ctb_Id <> ?');
    $st->execute([$bco, $cta, $id]);
    if ((int)$st->fetchColumn() > 0) {
        throw new DomainException('Esa cuenta (' . $bancos[$bco] . ' nº ' . $cta . ') ya está cargada.');
    }
    if ($id > 0) {
        $st = $pdo->prepare('UPDATE CtaBan SET ctbbco_Cod = ?, ctbbco_suc = ?, ctb_cod = ?, ctb_Desc = ?, ctb_Moneda = ?, ctb_cbu = ?, ctb_SaldoI = ?, ctb_Fecha = ?,
                ctb_activo = ?, lit_trf_cli = ?, lit_pagos = ? WHERE ctb_Id = ?');
        $st->execute([$bco, $suc, $cta, $des, $mon, $cbu, $saldo, $fec, $act, $trf, $pag, $id]);
        if (!$st->rowCount()) {
            throw new DomainException('La cuenta ya no existe.');
        }
        return 'Cuenta ' . $des . ' modificada.';
    }
    $pdo->prepare('INSERT INTO CtaBan (ctbbco_Cod, ctbbco_suc, ctb_cod, ctb_Desc, ctb_Moneda, ctb_cbu, ctb_SaldoI, ctb_Fecha, ctb_activo, SaldoAnterior, lit_trf_cli, lit_pagos)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')->execute([$bco, $suc, $cta, $des, $mon, $cbu, $saldo, $fec, $act, $trf, $pag]);
    return 'Cuenta ' . $des . ' cargada.';
}

function litoral_ctb_borrar(PDO $pdo, $id)
{
    $u = litoral_ctb_usos($pdo, $id);
    if ($u) {
        throw new DomainException('No se puede borrar: tiene ' . implode(', ', $u) . '. Destildá "Activa" para que no se use más.');
    }
    $st = $pdo->prepare('DELETE FROM CtaBan WHERE ctb_Id = ?');
    $st->execute([(int)$id]);
    if (!$st->rowCount()) {
        throw new DomainException('La cuenta ya no existe.');
    }
    return 'Cuenta borrada.';
}

function litoral_ch3_sel()
{
    return "SELECT ch.ch3_Id, RTRIM(ISNULL(ch.ch3bco_Codigo, '')) AS bco, RTRIM(ISNULL(b.bco_descrip, '')) AS bnom, RTRIM(ISNULL(ch.ch3_Suc, '')) AS suc,
            RTRIM(ISNULL(ch.ch3_Cta, '')) AS cta, RTRIM(ISNULL(ch.ch3_Nro, '')) AS nro, ch.ch3_FIng, ch.ch3_Vto, ch.ch3_Imp, ch.ch3cli_Cod,
            RTRIM(ISNULL(c.cli_razsoc, '')) AS cli, ch.ch3_Estado, RTRIM(ISNULL(ch.ch3_destino, '')) AS destino, ch.ch3_FecDestino,
            RTRIM(ISNULL(ch.titular, '')) AS titular, RTRIM(ISNULL(ch.cuittitular, '')) AS cuit, ISNULL(ch.id_rec, 0) AS id_rec, ISNULL(ch.id_fact, 0) AS id_fact,
            ISNULL(ch.ch3op_id, 0) AS op_id, ISNULL(ch.ch3_ctbId, 0) AS ctb_id, RTRIM(ISNULL(o.op_nro, '')) AS op_nro, ISNULL(o.pro_cod, 0) AS op_pro,
            rr.ch3_id AS rr_id, rr.importe AS rr_imp, rr.gasto AS rr_gasto, rr.cc_id AS rr_cc, rr.ccp_id AS rr_ccp,
            RTRIM(cc.cccvttal_Cod) AS rc_tal, RTRIM(cc.cccvt_Letra) AS rc_let, RTRIM(cc.cccvt_pvta) AS rc_pv, RTRIM(cc.cccvt_Nro) AS rc_nro,
            RTRIM(cp.cccvttal_Cod) AS rp_tal, RTRIM(cp.cccvt_Letra) AS rp_let, RTRIM(cp.cccvt_pvta) AS rp_pv, RTRIM(cp.cccvt_Nro) AS rp_nro
        FROM cheques3 ch
        LEFT JOIN Bancos b ON b.bco_codigo = ch.ch3bco_Codigo
        LEFT JOIN clientes c ON CAST(c.cli_cod AS bigint) = ch.ch3cli_Cod
        LEFT JOIN OPCab o ON o.op_id = ch.ch3op_id
        LEFT JOIN lit_ch3_rech rr ON rr.ch3_id = ch.ch3_Id
        LEFT JOIN ctacte cc ON cc.cc_ID = rr.cc_id
        LEFT JOIN CtaCteP cp ON cp.ccp_ID = rr.ccp_id";
}

function litoral_ch3_row(array $r)
{
    $est = (int)$r['ch3_Estado'];
    $op = (int)$r['op_id'];
    $orig = (int)$r['id_rec'] > 0 ? 'Recibo' : ((int)$r['id_fact'] > 0 ? 'Factura' : 'Manual');
    $bloq = '';
    $soloEstado = $op > 0 && in_array($est, [4, 5], true);
    if (($op > 0 || $est === 4) && !$soloEstado) {
        $bloq = 'Entregado en la orden de pago ' . ($r['op_nro'] !== '' ? litoral_tab_str($r['op_nro']) : '') . ': vuelve a la cartera anulando la O.P.';
    } elseif ($est === 2 && (int)$r['ctb_id'] > 0) {
        $bloq = 'Depositado en el banco: no se modifica desde acá.';
    }
    $rech = null;
    if ($r['rr_id'] !== null) {
        $rech = ['imp' => litoral_cc_r2($r['rr_imp']), 'gasto' => litoral_cc_r2($r['rr_gasto']),
            'cc' => $r['rc_tal'] !== null ? litoral_cc_cte($r['rc_tal'], $r['rc_let'], $r['rc_pv'], $r['rc_nro']) : '',
            'ccp' => $r['rp_tal'] !== null ? litoral_cc_cte($r['rp_tal'], $r['rp_let'], $r['rp_pv'], $r['rp_nro']) : ''];
    }
    return [
        'id' => (int)$r['ch3_Id'],
        'bco' => litoral_tab_str($r['bco']),
        'bnom' => litoral_tab_str($r['bnom']),
        'suc' => litoral_tab_str($r['suc']),
        'cta' => litoral_tab_str($r['cta']),
        'nro' => litoral_tab_str($r['nro']),
        'ing' => litoral_cc_d($r['ch3_FIng']),
        'vto' => litoral_cc_d($r['ch3_Vto']),
        'imp' => litoral_cc_r2($r['ch3_Imp']),
        'cli' => (string)(int)$r['ch3cli_Cod'],
        'cliNom' => litoral_tab_str($r['cli']),
        'estado' => $est,
        'estadoNom' => LITORAL_CH3_ESTADOS[$est] ?? ('Estado ' . $est),
        'detalle' => litoral_tab_str($r['destino']),
        'fecDestino' => litoral_cc_d($r['ch3_FecDestino']),
        'titular' => litoral_tab_str($r['titular']),
        'cuit' => preg_replace('/\D+/', '', (string)$r['cuit']),
        'origen' => $orig,
        'fijo' => $orig !== 'Manual',
        'bloqueo' => $bloq,
        'soloEstado' => $soloEstado,
        'opNro' => litoral_tab_str($r['op_nro']),
        'opPro' => (int)$r['op_pro'],
        'rech' => $rech,
        'borrable' => $orig === 'Manual' && $bloq === '' && !$soloEstado && $rech === null,
    ];
}

/** Al pasar a Rechazado: débito al cliente (importe + gasto) y, si salió en una OP, deuda con ese proveedor. Dentro de la transacción del cheque. */
function litoral_ch3_rech_generar(PDO $pdo, array $ch, $gasto)
{
    litoral_ccp_ensure($pdo);
    litoral_cc_lock($pdo, 'litoral_ch3_rech');
    $hoy = date('Y-m-d');
    $bco = mb_substr($ch['bnom'] !== '' ? $ch['bnom'] : $ch['bco'], 0, 20);
    $impCli = litoral_cc_r2($ch['imp'] + $gasto);
    $det = mb_substr('Ch. rechazado ' . $bco . ' nº ' . $ch['nro'] . ($gasto > 0 ? ' + gastos' : ''), 0, 50);
    $nro = str_pad((string)((int)$pdo->query("SELECT ISNULL(MAX(TRY_CAST(cccvt_Nro AS bigint)), 0) + 1 FROM ctacte WHERE RTRIM(cccvttal_Cod) = 'CHR'")->fetchColumn()), 8, '0', STR_PAD_LEFT);
    $st = $pdo->prepare('INSERT INTO ctacte (ccemp_codigo, cccvt_Id, cccli_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe,
            Pagos, ISaldo, IHaber, Afectado, ult_pago, falta_aplicar, detalle, sucu, id_fact)
        OUTPUT INSERTED.cc_ID VALUES (?, 0, ?, \'CHR\', \'X\', \'0001\', ?, ?, ?, \'1\', ?, 0, ?, 0, 0, 0, 0, ?, ?, 0)');
    $st->execute([LITORAL_PAR_EMP, (int)$ch['cli'], $nro, $hoy, $hoy, $impCli, $impCli, $det, LITORAL_FE_SUC]);
    $ccId = (int)$st->fetchColumn();
    $st->closeCursor();
    $msg = ' Débito CHR X0001-' . $nro . ' de $ ' . litoral_cc_money($impCli) . ' a ' . ($ch['cliNom'] !== '' ? $ch['cliNom'] : 'el cliente ' . $ch['cli']) . '.';

    $ccpId = null;
    if ($ch['opPro'] > 0) {
        $pro = litoral_ccp_pro($pdo, $ch['opPro']);
        $nroP = str_pad((string)((int)$pdo->query("SELECT ISNULL(MAX(TRY_CAST(cccvt_Nro AS bigint)), 0) + 1 FROM CtaCteP WHERE RTRIM(cccvttal_Cod) = 'CHR'")->fetchColumn()), 8, '0', STR_PAD_LEFT);
        $st = $pdo->prepare('INSERT INTO CtaCteP (ccemp_codigo, gast_Id, ccpro_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe, Pagos, ISaldo, IHaber,
                Afectado, id_gasto, falta_aplicar)
            OUTPUT INSERTED.ccp_ID VALUES (?, 0, ?, \'CHR\', \'X\', \'0001\', ?, ?, ?, \'1\', ?, 0, ?, 0, 0, 0, 0)');
        $st->execute([LITORAL_PAR_EMP, (int)$ch['opPro'], $nroP, $hoy, $hoy, $ch['imp'], $ch['imp']]);
        $ccpId = (int)$st->fetchColumn();
        $st->closeCursor();
        $pdo->prepare('INSERT INTO lit_ccp_man (ccp_id, detalle, usuario) VALUES (?, ?, ?)')
            ->execute([$ccpId, mb_substr('Ch. 3ro rechazado nº ' . $ch['nro'] . ' (O.P. ' . $ch['opNro'] . ')', 0, 50), litoral_usuario()]);
        $msg .= ' Vuelve la deuda con ' . ($pro ? $pro['nom'] : 'el proveedor') . ': CHR X0001-' . $nroP . ' de $ ' . litoral_cc_money($ch['imp']) . '.';
    }
    $pdo->prepare('INSERT INTO lit_ch3_rech (ch3_id, cc_id, ccp_id, importe, gasto, usuario) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$ch['id'], $ccId, $ccpId, $impCli, $gasto, litoral_usuario()]);
    return $msg;
}

/** Al sacarlo de Rechazado (corrección): borra los débitos si nadie los tocó. */
function litoral_ch3_rech_deshacer(PDO $pdo, $ch3Id)
{
    $st = $pdo->prepare('SELECT cc_id, ccp_id FROM lit_ch3_rech WITH (UPDLOCK, HOLDLOCK) WHERE ch3_id = ?');
    $st->execute([(int)$ch3Id]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return '';
    }
    if ($r['cc_id']) {
        $st = $pdo->prepare('SELECT IDebe, ISaldo, Pagos FROM ctacte WITH (UPDLOCK) WHERE cc_ID = ?');
        $st->execute([(int)$r['cc_id']]);
        $c = $st->fetch();
        $st->closeCursor();
        $ref = $pdo->prepare('SELECT (SELECT COUNT(*) FROM detalle_rec WHERE id_pago = ?) + (SELECT COUNT(*) FROM lit_cc_aplic WHERE src_cc = ? OR dst_cc = ?)');
        $ref->execute([(int)$r['cc_id'], (int)$r['cc_id'], (int)$r['cc_id']]);
        if ($c && ((float)$c['Pagos'] != 0.0 || abs((float)$c['ISaldo'] - (float)$c['IDebe']) > 0.005 || (int)$ref->fetchColumn() > 0)) {
            throw new DomainException('El débito al cliente por el rechazo ya tiene pagos: primero anulá el recibo o deshacé la aplicación.');
        }
    }
    if ($r['ccp_id']) {
        $st = $pdo->prepare('SELECT IDebe, ISaldo, Pagos FROM CtaCteP WITH (UPDLOCK) WHERE ccp_ID = ?');
        $st->execute([(int)$r['ccp_id']]);
        $c = $st->fetch();
        $st->closeCursor();
        $ref = $pdo->prepare('SELECT (SELECT COUNT(*) FROM detalle_op WHERE id_pago = ?) + (SELECT COUNT(*) FROM lit_ccp_aplic WHERE src_ccp = ? OR dst_ccp = ?)');
        $ref->execute([(int)$r['ccp_id'], (int)$r['ccp_id'], (int)$r['ccp_id']]);
        if ($c && ((float)$c['Pagos'] != 0.0 || abs((float)$c['ISaldo'] - (float)$c['IDebe']) > 0.005 || (int)$ref->fetchColumn() > 0)) {
            throw new DomainException('La deuda con el proveedor por el rechazo ya se pagó: primero anulá la orden de pago o deshacé la aplicación.');
        }
        $pdo->prepare('DELETE FROM lit_ccp_man WHERE ccp_id = ?')->execute([(int)$r['ccp_id']]);
        $pdo->prepare('DELETE FROM CtaCteP WHERE ccp_ID = ?')->execute([(int)$r['ccp_id']]);
    }
    if ($r['cc_id']) {
        $pdo->prepare('DELETE FROM ctacte WHERE cc_ID = ?')->execute([(int)$r['cc_id']]);
    }
    $pdo->prepare('DELETE FROM lit_ch3_rech WHERE ch3_id = ?')->execute([(int)$ch3Id]);
    return ' Se borraron los débitos del rechazo.';
}

/** Cartera: por defecto los que están en cartera; q busca en número, banco, cliente, titular, cuenta. */
function litoral_ch3_lista(PDO $pdo, array $f)
{
    litoral_ch3_rech_ensure($pdo);
    $w = [];
    $a = [];
    $est = trim((string)($f['estado'] ?? '1'));
    if ($est !== '' && $est !== 'todos') {
        $w[] = 'ch.ch3_Estado = ?';
        $a[] = (int)$est;
    }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $w[] = '(ch.ch3_Nro LIKE ? OR ch.ch3_Cta LIKE ? OR b.bco_descrip LIKE ? OR c.cli_razsoc LIKE ? OR ch.titular LIKE ? OR CAST(ch.ch3cli_Cod AS varchar(20)) = ?)';
        $like = '%' . $q . '%';
        array_push($a, $like, $like, $like, $like, $like, $q);
    }
    $sql = str_replace('SELECT ch.ch3_Id', 'SELECT TOP 300 ch.ch3_Id', litoral_ch3_sel()) . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY ch.ch3_Vto, ch.ch3_Id';
    $st = $pdo->prepare($sql);
    $st->execute($a);
    return array_map('litoral_ch3_row', $st->fetchAll());
}

function litoral_ch3_get(PDO $pdo, $id, $lock = false)
{
    litoral_ch3_rech_ensure($pdo);
    $sql = litoral_ch3_sel();
    if ($lock) {
        $sql = str_replace('FROM cheques3 ch', 'FROM cheques3 ch WITH (UPDLOCK, HOLDLOCK)', $sql);
    }
    $st = $pdo->prepare($sql . ' WHERE ch.ch3_Id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ? litoral_ch3_row($r) : null;
}

function litoral_ch3_grabar(PDO $pdo, array $v)
{
    $id = (int)($v['id'] ?? 0);
    $bancos = litoral_pago_bancos($pdo);
    $bco = litoral_tab_str($v['banco'] ?? '');
    $suc = mb_substr(litoral_tab_str($v['suc'] ?? ''), 0, 20);
    $cta = mb_substr(litoral_tab_str($v['cuenta'] ?? ''), 0, 20);
    $nro = mb_substr(preg_replace('/\s+/', '', (string)($v['nro'] ?? '')), 0, 20);
    $ing = litoral_cc_fecha($v['ingreso'] ?? '', 'la fecha de ingreso');
    $vto = litoral_cc_fecha($v['vto'] ?? '', 'el vencimiento', false);
    $imp = litoral_cc_r2(litoral_cc_num($v['importe'] ?? 0));
    $tit = mb_substr(litoral_tab_str($v['titular'] ?? ''), 0, 50);
    $cuit = preg_replace('/\D+/', '', (string)($v['cuit'] ?? ''));
    $est = (int)($v['estado'] ?? 1);
    $det = mb_substr(litoral_tab_str($v['detalle'] ?? ''), 0, 50);
    $gasto = litoral_cc_r2(litoral_cc_num($v['gasto'] ?? 0));
    if ($gasto < 0) {
        throw new DomainException('El gasto bancario no puede ser negativo.');
    }
    if ($id > 0) {
        $prev = litoral_ch3_get($pdo, $id);
        if ($prev && $prev['soloEstado']) {
            $bco = $prev['bco'];
            $suc = $prev['suc'];
            $cta = $prev['cta'];
            $nro = $prev['nro'];
            $ing = $prev['ing'];
            $vto = $prev['vto'];
            $tit = $prev['titular'];
            $cuit = $prev['cuit'];
            $det = $prev['detalle'];
            $bancos[$bco] = $bancos[$bco] ?? $prev['bnom'];
        }
    }
    $cli = litoral_cc_cli($pdo, $v['cli'] ?? '');

    if (!isset($bancos[$bco])) {
        throw new DomainException('Elegí el banco (tiene que estar habilitado).');
    }
    if ($cta === '') {
        throw new DomainException('Falta el número de cuenta del cheque.');
    }
    if (preg_match('/^\d{1,8}$/', $nro)) {
        $nro = str_pad($nro, 8, '0', STR_PAD_LEFT);
    }
    if ($tit === '') {
        throw new DomainException('Falta el titular.');
    }
    if ($cuit !== '' && !litoral_fe_cuit_ok($cuit)) {
        throw new DomainException('El CUIT del titular no es válido.');
    }

    $pdo->beginTransaction();
    try {
        $ant = $id > 0 ? litoral_ch3_get($pdo, $id, true) : null;
        if ($id > 0 && !$ant) {
            throw new DomainException('El cheque ya no existe.');
        }
        if ($ant && $ant['bloqueo'] !== '') {
            throw new DomainException($ant['bloqueo']);
        }
        if (!preg_match('/^\d{8}$/', $nro) && !($ant && $ant['nro'] === $nro)) {
            throw new DomainException('El número del cheque son 8 dígitos.');
        }
        if ($ant && ($ant['fijo'] || $ant['soloEstado'] || ($ant['rech'] && $est === 5))) {
            if ($ant['rech'] && !$ant['fijo'] && $est === 5 && (abs($imp - $ant['imp']) > 0.005 || ($cli && $cli['cod'] !== $ant['cli']))) {
                throw new DomainException('Al rechazarlo ya se debitó al cliente: para cambiar el importe o el cliente, primero sacalo de Rechazado.');
            }
            $imp = $ant['imp'];
            $cli = litoral_cc_cli($pdo, $ant['cli']) ?: ['cod' => $ant['cli'], 'nom' => $ant['cliNom']];
        }
        if (!$cli) {
            throw new DomainException('Elegí el cliente que entregó el cheque.');
        }
        if ($imp <= 0) {
            throw new DomainException('El importe tiene que ser mayor a cero.');
        }
        if ($ant && $ant['soloEstado'] && !in_array($est, [4, 5], true)) {
            throw new DomainException('Salió en la orden de pago ' . $ant['opNro'] . ': solo puede pasar a Rechazado (el proveedor lo devolvió) o volver a Entregado. A la cartera vuelve anulando la O.P.');
        }
        $estOk = $ant ? array_unique(array_merge(LITORAL_CH3_ESTADOS_MAN, [$ant['estado']], $ant['soloEstado'] ? [4] : [])) : LITORAL_CH3_ESTADOS_MAN;
        if (!in_array($est, $estOk, true)) {
            throw new DomainException('Ese estado no se pone a mano: Depositado lo pone el depósito de cheques y Entregado la orden de pago.');
        }
        if ($est === 1) {
            $dup = $pdo->prepare('SELECT COUNT(*) FROM cheques3 WHERE RTRIM(ch3bco_Codigo) = ? AND RTRIM(ch3_Cta) = ? AND RTRIM(ch3_Nro) = ? AND ch3_Estado = 1 AND ch3_Id <> ?');
            $dup->execute([$bco, $cta, $nro, $id]);
            if ((int)$dup->fetchColumn() > 0) {
                throw new DomainException('Ese cheque (' . $bancos[$bco] . ' cta. ' . $cta . ' nº ' . $nro . ') ya está en la cartera.');
            }
        }
        $fecDest = $est === 1 ? null : (($ant && $ant['estado'] === $est && $ant['fecDestino'] !== '') ? $ant['fecDestino'] : date('Y-m-d'));
        if ($ant) {
            $pdo->prepare('UPDATE cheques3 SET ch3bco_Codigo = ?, ch3_Suc = ?, ch3_Cta = ?, ch3_Nro = ?, ch3_FIng = ?, ch3_Vto = ?, ch3_Imp = ?, ch3cli_Cod = ?,
                    ch3_Estado = ?, ch3_destino = ?, ch3_FecDestino = ?, titular = ?, cuittitular = ? WHERE ch3_Id = ?')
                ->execute([$bco, $suc, $cta, $nro, $ing, $vto, $imp, (int)$cli['cod'], $est, $det, $fecDest, $tit, $cuit !== '' ? $cuit : null, $id]);
            $msg = 'Cheque nº ' . $nro . ' modificado.';
            if ($est === 5 && $ant['estado'] !== 5) {
                $msg = 'Cheque nº ' . $nro . ' rechazado.' . litoral_ch3_rech_generar($pdo, array_merge($ant, ['imp' => $imp, 'cli' => (string)$cli['cod'], 'cliNom' => $cli['nom'],
                    'nro' => $nro, 'bco' => $bco, 'bnom' => $bancos[$bco]]), $gasto);
            } elseif ($est !== 5 && $ant['estado'] === 5) {
                $msg .= litoral_ch3_rech_deshacer($pdo, $id);
            }
        } else {
            $pdo->prepare('INSERT INTO cheques3 (ch3emp_Codigo, ch3bco_Codigo, ch3_Suc, ch3_Cta, ch3_Nro, ch3_FIng, ch3_Vto, ch3_Imp, ch3cli_Cod, ch3cvt_Id,
                    ch3_Estado, ch3_destino, ch3_FecDestino, ch3_ctbId, ch3op_id, caja_nro, titular, cuittitular, id_fact, id_rec)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, 0, 0, ?, ?, 0, 0)')
                ->execute([LITORAL_PAR_EMP, $bco, $suc, $cta, $nro, $ing, $vto, $imp, (int)$cli['cod'], $est, $det, $fecDest, $tit, $cuit !== '' ? $cuit : null]);
            $msg = 'Cheque nº ' . $nro . ' de $ ' . litoral_cc_money($imp) . ' cargado ' . ($est === 1 ? 'en la cartera.' : 'como ' . mb_strtolower(LITORAL_CH3_ESTADOS[$est]) . '.');
        }
        $pdo->commit();
        return $msg;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function litoral_ch3_borrar(PDO $pdo, $id)
{
    $pdo->beginTransaction();
    try {
        $r = litoral_ch3_get($pdo, $id, true);
        if (!$r) {
            throw new DomainException('El cheque ya no existe.');
        }
        if ($r['bloqueo'] !== '') {
            throw new DomainException($r['bloqueo']);
        }
        if ($r['fijo']) {
            throw new DomainException('Entró con un' . ($r['origen'] === 'Recibo' ? ' recibo' : 'a factura') . ': se borra anulando ese comprobante.');
        }
        if ($r['rech'] || $r['soloEstado']) {
            throw new DomainException('Tiene movimientos de cuenta corriente: primero sacalo de Rechazado.');
        }
        $pdo->prepare('DELETE FROM cheques3 WHERE ch3_Id = ?')->execute([(int)$id]);
        $pdo->commit();
        return 'Cheque nº ' . $r['nro'] . ' borrado.';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Informe (Visual rpt_Ch3xVto / rpt_Ch3xCli): estado, vencimiento desde/hasta y cliente, todo opcional. */
function litoral_ch3_inf(PDO $pdo, array $f)
{
    litoral_ch3_rech_ensure($pdo);
    $w = [];
    $a = [];
    $est = trim((string)($f['estado'] ?? ''));
    if ($est !== '' && $est !== 'todos') {
        $w[] = 'ch.ch3_Estado = ?';
        $a[] = (int)$est;
    }
    $des = trim((string)($f['desde'] ?? ''));
    $has = trim((string)($f['hasta'] ?? ''));
    if ($des !== '') {
        $w[] = 'ch.ch3_Vto >= ?';
        $a[] = litoral_cc_fecha($des, 'la fecha desde', false);
    }
    if ($has !== '') {
        $w[] = 'ch.ch3_Vto < DATEADD(day, 1, ?)';
        $a[] = litoral_cc_fecha($has, 'la fecha hasta', false);
    }
    if ($des !== '' && $has !== '' && $des > $has) {
        throw new DomainException('La fecha desde es posterior a la fecha hasta.');
    }
    $cli = preg_replace('/\D+/', '', (string)($f['cli'] ?? ''));
    if ($cli !== '') {
        $w[] = 'ch.ch3cli_Cod = ?';
        $a[] = (int)$cli;
    }
    $st = $pdo->prepare(litoral_ch3_sel() . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY ch.ch3_Estado, ch.ch3_Vto, ch.ch3_Id');
    $st->execute($a);
    $rows = array_map('litoral_ch3_row', $st->fetchAll());
    return ['rows' => $rows, 'total' => litoral_cc_r2(array_sum(array_column($rows, 'imp')))];
}

function litoral_ch3_ajax($itemId)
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
        if ($ajax === 'cli-buscar') {
            litoral_json(['ok' => true, 'items' => litoral_cc_cli_buscar($pdo, trim((string)($_GET['q'] ?? '')))]);
        }
        if ($ajax === 'cli') {
            $cli = litoral_cc_cli($pdo, $_GET['id'] ?? '');
            litoral_json($cli ? ['ok' => true, 'cli' => ['cod' => $cli['cod'], 'nom' => $cli['nom'], 'cuit' => $cli['cuit']]] : ['ok' => false, 'error' => 'No existe ese cliente.']);
        }
        if ($itemId === 'bco-ctas') {
            if ($ajax === 'lista') {
                litoral_json(['ok' => true, 'rows' => litoral_ctb_lista($pdo)]);
            }
            if ($ajax === 'usos') {
                litoral_json(['ok' => true, 'usos' => litoral_ctb_usos($pdo, (int)($_GET['id'] ?? 0))]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ctb_grabar($pdo, (array)($body['values'] ?? []))]);
            }
            if ($ajax === 'borrar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ctb_borrar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'bco-che3') {
            if ($ajax === 'lista') {
                litoral_json(['ok' => true, 'rows' => litoral_ch3_lista($pdo, $_GET)]);
            }
            if ($ajax === 'ver') {
                $r = litoral_ch3_get($pdo, (int)($_GET['id'] ?? 0));
                litoral_json($r ? ['ok' => true, 'row' => $r] : ['ok' => false, 'error' => 'El cheque ya no existe.']);
            }
            if ($ajax === 'dup') {
                $st = $pdo->prepare('SELECT COUNT(*) FROM cheques3 WHERE RTRIM(ch3bco_Codigo) = ? AND RTRIM(ch3_Cta) = ? AND RTRIM(ch3_Nro) = ? AND ch3_Estado = 1 AND ch3_Id <> ?');
                $st->execute([litoral_tab_str($_GET['bco'] ?? ''), litoral_tab_str($_GET['cta'] ?? ''), litoral_tab_str($_GET['nro'] ?? ''), (int)($_GET['id'] ?? 0)]);
                litoral_json(['ok' => true, 'dup' => (int)$st->fetchColumn() > 0]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ch3_grabar($pdo, (array)($body['values'] ?? []))]);
            }
            if ($ajax === 'borrar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_ch3_borrar($pdo, (int)($body['id'] ?? 0))]);
            }
        }
        if ($itemId === 'bco-che3-inf' && $ajax === 'inf') {
            litoral_json(['ok' => true] + litoral_ch3_inf($pdo, $_GET));
        }
        litoral_json(['ok' => false, 'error' => 'Acción desconocida.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}
