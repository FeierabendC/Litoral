<?php

// IVA Ventas: IvaVentas (una fila por comprobante y alícuota, como el Visual) + IvaVentasDet (desglose IVA / exento / percepciones,
// de donde sale el Libro IVA Digital). Nombres normalizados en sql/16_iva_normalizar.sql; IvaVtas y DetIvaVentas quedan como sinónimos.

/** Tipos ARCA de nota de crédito: restan en el libro. */
const LITORAL_IVA_NC_AFIP = [3, 8, 13, 53, 112, 113, 114];

require_once __DIR__ . '/litoral_iva_arch.php';
require_once __DIR__ . '/litoral_iva_compras.php';

function litoral_iva_items()
{
    return array_merge(['iva-ventas-abm', 'iva-ventas-libro', 'iva-ventas-digital', 'iva-compras-digital'], litoral_ivac_items(), litoral_ivar_items());
}

function litoral_iva_n($v)
{
    return round((float)str_replace(',', '.', (string)$v), 2);
}

function litoral_iva_tasa_txt($t)
{
    $t = round((float)$t, 2);
    return rtrim(rtrim(number_format($t, 2, '.', ''), '0'), '.');
}

/** Solo una empresa Responsable Inscripta lleva Libro IVA Ventas (igual que el Visual: empsiv_Cod = 1). */
function litoral_iva_emp_ri(PDO $pdo)
{
    return function_exists('litoral_fe_emp_iva') && litoral_fe_emp_iva($pdo) === '1';
}

/**
 * Arma (o rearma) las filas de IVA de un comprobante grabado en VentasCab. Solo talonarios fiscales con tipo ARCA.
 * Se llama dentro de la transacción de la factura: si algo falla, no queda la factura sin IVA.
 * @return int filas de IvaVentas grabadas
 */
function litoral_iva_desde_pedido(PDO $pdo, $idPedido)
{
    $st = $pdo->prepare('SELECT c.*, ISNULL(t.tal_Fiscal, 0) AS fiscal, ISNULL(t.cod_tipo_afip, \'\') AS afip_tal
        FROM VentasCab c LEFT JOIN Talonarios t ON t.suc_cod = c.suc_cod AND RTRIM(t.tal_Cod) = RTRIM(c.tal_Cod)
        WHERE c.id = ?');
    $st->execute([(int)$idPedido]);
    $c = $st->fetch();
    $st->closeCursor();
    if (!$c) {
        return 0;
    }
    $afip = (int)preg_replace('/\D+/', '', (string)($c['cod_afip'] ?: $c['afip_tal']));
    if ((int)$c['fiscal'] !== 1 || $afip <= 0 || !litoral_iva_emp_ri($pdo)) {
        return 0;
    }
    $pdo->prepare('DELETE FROM IvaVentasDet WHERE id_pedido = ? OR iv_Id IN (SELECT iv_Id FROM IvaVentas WHERE ivcvt_Id = ?)')
        ->execute([(int)$idPedido, (int)$idPedido]);
    $pdo->prepare('DELETE FROM IvaVentas WHERE ivcvt_Id = ?')->execute([(int)$idPedido]);

    $sg = in_array($afip, LITORAL_IVA_NC_AFIP, true) ? -1 : 1;
    $n21 = litoral_iva_n($c['subtotal']);
    $n105 = litoral_iva_n($c['subtotal1']);
    $i21 = litoral_iva_n($c['iva']);
    $i105 = litoral_iva_n($c['iva1']);
    $ex = litoral_iva_n($c['exento']);
    $pDgr = litoral_iva_n($c['perc_dgr']);
    $pMun = litoral_iva_n($c['perc_mun']);
    $total = litoral_iva_n($c['total']);

    // La fila "principal" lleva exento y percepciones y cierra el total del comprobante.
    $filas = [];
    if ($n105 != 0.0 || $i105 != 0.0) {
        $filas[] = ['tasa' => 10.5, 'grav' => $n105, 'iva' => $i105, 'total' => round($n105 + $i105, 2)];
    }
    if ($n21 != 0.0 || $i21 != 0.0 || !$filas) {
        $filas[] = ['tasa' => ($n21 != 0.0 || $i21 != 0.0) ? 21.0 : 0.0, 'grav' => $n21, 'iva' => $i21, 'total' => 0.0, 'main' => true];
    } else {
        $filas[0]['main'] = true;
    }
    $otros = 0.0;
    foreach ($filas as $f) {
        if (empty($f['main'])) {
            $otros += $f['total'];
        }
    }

    $nro = str_pad(preg_replace('/\D+/', '', (string)$c['tal_Nro']), 8, '0', STR_PAD_LEFT);
    $pv = substr(str_pad(preg_replace('/\D+/', '', (string)$c['tal_PVta']), 4, '0', STR_PAD_LEFT), -4);
    $ins = $pdo->prepare('INSERT INTO IvaVentas (ivemp_codigo, ivcvt_Id, ivtal_cod, iv_Letra, iv_pvta, iv_Nro, iv_Fecha, iv_cliente, ivsiv_Cod, iv_tdo, iv_Cuit,
            Exento, Total, CNoInsc, ImpInt, Gravado, Iva1, Iva2, RetPerIva, RetPerDgr, TasaIva, Codigo, Suc, obser, perc_mun_pss,
            tal_cod_anu, nro_anu, cuit_anu, ret_otros, ret_gcias)
        OUTPUT INSERTED.iv_Id
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0)');
    $n = 0;
    foreach ($filas as $f) {
        $main = !empty($f['main']);
        $tot = $main ? round($total - $otros, 2) : $f['total'];
        $ins->execute([
            (string)($c['emp_cod'] ?: '0001'), (int)$idPedido, trim((string)$c['tal_Cod']), trim((string)$c['tal_Letra']), $pv, $nro,
            $c['fecha'], mb_substr(trim((string)$c['cli_razsoc']), 0, 30), substr(trim((string)$c['clisiv_cod']), 0, 1), (int)$c['clitdc_Cod'],
            substr(preg_replace('/\D+/', '', (string)$c['cli_cuit']), 0, 11),
            $main ? $sg * $ex : 0, $sg * $tot, $sg * $f['grav'], $sg * $f['iva'], $main ? $sg * $pDgr : 0, $f['tasa'],
            (int)$c['cli_cod'], str_pad((string)(int)$c['suc_cod'], 4, '0', STR_PAD_LEFT), $nro, $main ? $sg * $pMun : 0,
            substr(trim((string)$c['tal_cod_anu']), 0, 4), substr(trim((string)$c['nro_anu']), 0, 20), substr(preg_replace('/\D+/', '', (string)$c['cuit_anu']), 0, 11),
        ]);
        $ivId = (int)$ins->fetchColumn();
        $ins->closeCursor();
        litoral_iva_det_sync($pdo, $ivId);
        $n++;
    }
    return $n;
}

/** Rearma el desglose (IvaVentasDet) de una fila de IvaVentas: IVA de la alícuota, exento y cada percepción. */
function litoral_iva_det_sync(PDO $pdo, $ivId)
{
    $pdo->prepare('DELETE FROM IvaVentasDet WHERE iv_Id = ?')->execute([(int)$ivId]);
    $st = $pdo->prepare('SELECT * FROM IvaVentas WHERE iv_Id = ?');
    $st->execute([(int)$ivId]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return;
    }
    $tot = litoral_iva_n($r['Total']);
    $pv = substr(str_pad(trim((string)$r['iv_pvta']), 4, '0', STR_PAD_LEFT), -4);
    $nro = str_pad(trim((string)$r['iv_Nro']), 8, '0', STR_PAD_LEFT);
    $fecha = $r['iv_Fecha'];
    $comun = [
        (int)$ivId, (int)$r['ivcvt_Id'] > 0 ? (int)$r['ivcvt_Id'] : null, trim((string)$r['ivtal_cod']), trim((string)$r['iv_Letra']),
        $tot < 0 ? 'D' : 'V', $pv . '-' . $nro, (float)$r['TasaIva'], $fecha, $fecha ? date('Ym', strtotime((string)$fecha)) : null,
        (int)$r['Codigo'] ?: null, trim((string)$r['iv_cliente']), trim((string)$r['ivsiv_Cod']), (int)$r['iv_tdo'], trim((string)$r['iv_Cuit']),
    ];
    $ins = $pdo->prepare('INSERT INTO IvaVentasDet (iv_Id, id_pedido, Tipo, Letra, Operacion, Nro, TasaIva, Fecha, MesLista, cli_cod, Cliente, CIva, TDo, Cuit,
            Total, reg_cod, base_imponible, Tasa, Imp_iva, gravado, iv_pvta, iv_nro)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $grav = litoral_iva_n($r['Gravado']);
    $iva = litoral_iva_n($r['Iva1']) + litoral_iva_n($r['Iva2']);
    $lineas = [];
    if ($grav != 0.0 || $iva != 0.0) {
        $lineas[] = ['', $grav, litoral_iva_tasa_txt($r['TasaIva']), $iva, $grav];
    }
    if (litoral_iva_n($r['Exento']) != 0.0) {
        $lineas[] = ['', litoral_iva_n($r['Exento']), '0', 0, 0];
    }
    foreach (['RetPerDgr' => 'RIBB', 'perc_mun_pss' => 'RMN', 'RetPerIva' => 'RIVA', 'ImpInt' => 'IMPI'] as $col => $reg) {
        $v = litoral_iva_n($r[$col] ?? 0);
        if ($v != 0.0) {
            $lineas[] = [$reg, $grav, '0', $v, 0];
        }
    }
    foreach ($lineas as $i => $l) {
        $ins->execute(array_merge($comun, [$i === 0 ? $tot : 0, $l[0], $l[1], $l[2], $l[3], $l[4], $pv, $nro]));
    }
}

/** Comprobantes fiscales ya grabados que todavía no tienen IVA (para la carga inicial). */
function litoral_iva_pendientes(PDO $pdo)
{
    return array_map('intval', $pdo->query("SELECT c.id FROM VentasCab c
        JOIN Talonarios t ON t.suc_cod = c.suc_cod AND RTRIM(t.tal_Cod) = RTRIM(c.tal_Cod)
        WHERE t.tal_Fiscal = 1 AND ISNULL(TRY_CAST(c.cod_afip AS int), 0) > 0
          AND NOT EXISTS (SELECT 1 FROM IvaVentas v WHERE v.ivcvt_Id = c.id)
        ORDER BY c.id")->fetchAll(PDO::FETCH_COLUMN));
}

function litoral_iva_fecha($v, $campo)
{
    $v = trim((string)$v);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v)) {
        throw new DomainException('Falta ' . $campo . ' (o no es válida).');
    }
    return $v;
}

function litoral_iva_fila(array $r)
{
    return [
        'id' => (int)$r['iv_Id'], 'pedido' => (int)$r['ivcvt_Id'], 'tal' => trim((string)$r['ivtal_cod']), 'letra' => trim((string)$r['iv_Letra']),
        'pv' => trim((string)$r['iv_pvta']), 'nro' => trim((string)$r['iv_Nro']),
        'fecha' => $r['iv_Fecha'] ? date('Y-m-d', strtotime((string)$r['iv_Fecha'])) : '',
        'cliCod' => (int)$r['Codigo'], 'cliente' => trim((string)$r['iv_cliente']), 'siv' => trim((string)$r['ivsiv_Cod']),
        'tdo' => (int)$r['iv_tdo'], 'cuit' => trim((string)$r['iv_Cuit']), 'tasa' => (float)$r['TasaIva'],
        'grav' => litoral_iva_n($r['Gravado']), 'iva' => litoral_iva_n($r['Iva1']) + litoral_iva_n($r['Iva2']), 'exento' => litoral_iva_n($r['Exento']),
        'impint' => litoral_iva_n($r['ImpInt']), 'piva' => litoral_iva_n($r['RetPerIva']), 'pdgr' => litoral_iva_n($r['RetPerDgr']),
        'pmun' => litoral_iva_n($r['perc_mun_pss']), 'total' => litoral_iva_n($r['Total']), 'obs' => trim((string)$r['obser']),
    ];
}

function litoral_iva_lista(PDO $pdo, array $f)
{
    $desde = litoral_iva_fecha($f['desde'] ?? '', 'la fecha desde');
    $hasta = litoral_iva_fecha($f['hasta'] ?? '', 'la fecha hasta');
    $sql = 'SELECT TOP 2000 * FROM IvaVentas WHERE iv_Fecha >= ? AND iv_Fecha < DATEADD(day, 1, CAST(? AS date))';
    $args = [$desde, $hasta];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (iv_cliente LIKE ? OR iv_Cuit LIKE ? OR iv_Nro LIKE ? OR ivtal_cod LIKE ?)';
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $st = $pdo->prepare($sql . ' ORDER BY iv_Fecha, iv_pvta, iv_Nro, iv_Id');
    $st->execute($args);
    return array_map('litoral_iva_fila', $st->fetchAll());
}

function litoral_iva_listas(PDO $pdo)
{
    $tals = [];
    foreach ($pdo->query("SELECT RTRIM(tal_Cod) AS cod, RTRIM(tal_Desc) AS des, RTRIM(tal_Letra) AS letra, RTRIM(ISNULL(NULLIF(NULLIF(RTRIM(pvta_fe), ''), '0000'), tal_PVta)) AS pv
        FROM Talonarios WHERE suc_cod = " . (int)LITORAL_FE_SUC . " AND tal_Fiscal = 1 AND ISNULL(TRY_CAST(cod_tipo_afip AS int), 0) > 0 ORDER BY tal_Cod") as $r) {
        $tals[] = ['cod' => $r['cod'], 'des' => $r['des'], 'letra' => $r['letra'], 'pv' => $r['pv']];
    }
    $siv = [];
    foreach ($pdo->query('SELECT RTRIM(siv_Cod) AS cod, RTRIM(siv_Desc) AS des FROM SitIVA ORDER BY siv_Cod') as $r) {
        $siv[] = ['cod' => $r['cod'], 'des' => $r['des']];
    }
    $tdo = [];
    foreach ($pdo->query('SELECT tdc_Cod AS cod, RTRIM(tdc_Desc) AS des FROM TipoDocum ORDER BY tdc_Cod') as $r) {
        $tdo[] = ['cod' => (int)$r['cod'], 'des' => $r['des']];
    }
    $tasas = [21.0, 10.5, 27.0, 0.0];
    foreach ($pdo->query('SELECT tiv_Insc FROM TIva WHERE tiv_habili = 1') as $r) {
        if (!in_array((float)$r['tiv_Insc'], $tasas, true)) {
            $tasas[] = (float)$r['tiv_Insc'];
        }
    }
    return ['tals' => $tals, 'siv' => $siv, 'tdo' => $tdo, 'tasas' => $tasas];
}

/** Alta/modificación manual. Ajusta solo el libro: el comprobante (VentasCab) no se toca. */
function litoral_iva_grabar(PDO $pdo, array $v, $nuevo)
{
    $id = (int)($v['id'] ?? 0);
    $old = null;
    if (!$nuevo) {
        $st = $pdo->prepare('SELECT * FROM IvaVentas WHERE iv_Id = ?');
        $st->execute([$id]);
        $old = $st->fetch();
        if (!$old) {
            throw new DomainException('Esa fila de IVA ya no existe.');
        }
    }
    $tal = strtoupper(trim((string)($v['tal'] ?? '')));
    $st = $pdo->prepare('SELECT TOP 1 RTRIM(tal_Letra) FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND tal_Fiscal = 1');
    $st->execute([LITORAL_FE_SUC, $tal]);
    $letra = $st->fetchColumn();
    if ($letra === false) {
        throw new DomainException('Elegí un comprobante fiscal.');
    }
    $pv = preg_replace('/\D+/', '', (string)($v['pv'] ?? ''));
    $nro = preg_replace('/\D+/', '', (string)($v['nro'] ?? ''));
    if ($pv === '' || (int)$pv < 1 || strlen($pv) > 5) {
        throw new DomainException('El punto de venta va de 1 a 99999.');
    }
    if ($nro === '' || (int)$nro < 1 || strlen($nro) > 8) {
        throw new DomainException('El número va de 1 a 99999999.');
    }
    $fecha = litoral_iva_fecha($v['fecha'] ?? '', 'la fecha');
    $cliente = trim((string)($v['cliente'] ?? ''));
    if ($cliente === '') {
        throw new DomainException('Falta el cliente.');
    }
    $cuit = preg_replace('/\D+/', '', (string)($v['cuit'] ?? ''));
    if ((int)($v['tdo'] ?? 0) === 80 && (strlen($cuit) !== 11 || (function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($cuit)))) {
        throw new DomainException('El CUIT del cliente no es válido.');
    }
    $tasa = round((float)($v['tasa'] ?? 0), 2);
    if ($tasa < 0 || $tasa > 50) {
        throw new DomainException('Alícuota no válida.');
    }
    $m = [];
    foreach (['grav', 'iva', 'exento', 'impint', 'piva', 'pdgr', 'pmun'] as $k) {
        $m[$k] = litoral_iva_n($v[$k] ?? 0);
    }
    if ($tasa == 0.0 && $m['iva'] != 0.0) {
        throw new DomainException('Con alícuota 0 no puede haber IVA.');
    }
    $calc = round(abs($m['grav']) * $tasa / 100, 2);
    if (abs(abs($m['iva']) - $calc) > max(1.0, $calc * 0.01)) {
        throw new DomainException('El IVA ($ ' . number_format(abs($m['iva']), 2, ',', '.') . ') no corresponde al gravado: debería rondar $ ' . number_format($calc, 2, ',', '.') . '.');
    }
    $st = $pdo->prepare('SELECT TOP 1 CONVERT(varchar(10), iv_Fecha, 103) FROM IvaVentas WHERE RTRIM(ivtal_cod) = ? AND iv_pvta = ? AND iv_Nro = ? AND iv_Id <> ?');
    $st->execute([$tal, str_pad($pv, 4, '0', STR_PAD_LEFT), str_pad($nro, 8, '0', STR_PAD_LEFT), $id]);
    if (($ya = $st->fetchColumn()) !== false) {
        throw new DomainException('Ese comprobante ya está en el libro (' . $tal . ' ' . str_pad($pv, 4, '0', STR_PAD_LEFT) . '-' . str_pad($nro, 8, '0', STR_PAD_LEFT) . ' del ' . $ya . ').');
    }
    $sg = ($v['signo'] ?? '') === '-' ? -1 : 1;
    foreach ($m as $k => $x) {
        $m[$k] = $sg * abs($x);
    }
    $total = round(array_sum($m), 2);
    if ($total == 0.0) {
        throw new DomainException('Cargá al menos un importe.');
    }
    $vals = [
        'ivtal_cod' => $tal, 'iv_Letra' => (string)$letra, 'iv_pvta' => str_pad($pv, 4, '0', STR_PAD_LEFT), 'iv_Nro' => str_pad($nro, 8, '0', STR_PAD_LEFT),
        'iv_Fecha' => $fecha, 'iv_cliente' => mb_substr($cliente, 0, 30), 'ivsiv_Cod' => substr(trim((string)($v['siv'] ?? '')), 0, 1),
        'iv_tdo' => (int)($v['tdo'] ?? 0), 'iv_Cuit' => substr($cuit, 0, 11), 'Codigo' => (int)($v['cliCod'] ?? 0),
        'TasaIva' => $tasa, 'Gravado' => $m['grav'], 'Iva1' => $m['iva'], 'Iva2' => 0, 'Exento' => $m['exento'], 'ImpInt' => $m['impint'],
        'RetPerIva' => $m['piva'], 'RetPerDgr' => $m['pdgr'], 'perc_mun_pss' => $m['pmun'], 'Total' => $total,
        'obser' => mb_substr(trim((string)($v['obs'] ?? '')), 0, 200),
    ];
    $pdo->beginTransaction();
    try {
        if ($nuevo) {
            $cols = array_keys($vals);
            $sql = 'INSERT INTO IvaVentas (ivemp_codigo, ivcvt_Id, Suc, CNoInsc, tal_cod_anu, nro_anu, cuit_anu, ret_otros, ret_gcias, ' . implode(', ', $cols) . ')
                OUTPUT INSERTED.iv_Id VALUES (?, 0, ?, 0, \'\', \'\', \'\', 0, 0, ' . implode(', ', array_fill(0, count($cols), '?')) . ')';
            $st = $pdo->prepare($sql);
            $st->execute(array_merge([LITORAL_PAR_EMP, str_pad((string)LITORAL_FE_SUC, 4, '0', STR_PAD_LEFT)], array_values($vals)));
            $id = (int)$st->fetchColumn();
            $st->closeCursor();
        } else {
            $set = implode(', ', array_map(function ($c) { return $c . ' = ?'; }, array_keys($vals)));
            $pdo->prepare('UPDATE IvaVentas SET ' . $set . ' WHERE iv_Id = ?')->execute(array_merge(array_values($vals), [$id]));
        }
        litoral_iva_det_sync($pdo, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $id;
}

function litoral_iva_eliminar(PDO $pdo, $id)
{
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM IvaVentasDet WHERE iv_Id = ?')->execute([(int)$id]);
        $st = $pdo->prepare('DELETE FROM IvaVentas WHERE iv_Id = ?');
        $st->execute([(int)$id]);
        if ($st->rowCount() !== 1) {
            throw new DomainException('Esa fila de IVA ya no existe.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Talonarios de las retenciones que nos hacen los clientes en los recibos (Visual frm_pagosCCC): viven en IvaVentas pero no son ventas. */
const LITORAL_IVA_RET_TALS = ['CG', 'CIB', 'CR', 'CRO'];

function litoral_iva_sin_ret($alias)
{
    return 'RTRIM(' . $alias . ".ivtal_cod) NOT IN ('" . implode("', '", LITORAL_IVA_RET_TALS) . "')";
}

/** Libro del período: un renglón por comprobante (suma sus alícuotas) + cuadros resumen. */
function litoral_iva_libro(PDO $pdo, array $f)
{
    $per = trim((string)($f['periodo'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})$/', $per, $mm) || (int)$mm[2] < 1 || (int)$mm[2] > 12) {
        throw new DomainException('Elegí el período (mes y año).');
    }
    $desde = $per . '-01';
    $args = [$desde, $desde];
    $sql = 'SELECT v.*, RTRIM(ISNULL(s.siv_Desc, \'\')) AS siv_nom FROM IvaVentas v LEFT JOIN SitIVA s ON RTRIM(s.siv_Cod) = RTRIM(v.ivsiv_Cod)
        WHERE v.iv_Fecha >= ? AND v.iv_Fecha < DATEADD(month, 1, CAST(? AS date)) AND ' . litoral_iva_sin_ret('v');
    $pv = preg_replace('/\D+/', '', (string)($f['pv'] ?? ''));
    if ($pv !== '') {
        $sql .= ' AND TRY_CAST(v.iv_pvta AS int) = ?';
        $args[] = (int)$pv;
    }
    $st = $pdo->prepare($sql . ' ORDER BY v.iv_Fecha, v.iv_pvta, v.ivtal_cod, v.iv_Nro, v.iv_Id');
    $st->execute($args);
    $cbtes = [];
    $alic = [];
    $cond = [];
    $tipos = [];
    foreach ($st->fetchAll() as $r) {
        $x = litoral_iva_fila($r);
        $k = $x['fecha'] . '|' . $x['tal'] . '|' . $x['pv'] . '|' . $x['nro'];
        if (!isset($cbtes[$k])) {
            $cbtes[$k] = ['fecha' => $x['fecha'], 'cte' => $x['tal'] . ' ' . $x['letra'] . ' ' . $x['pv'] . '-' . $x['nro'], 'tal' => $x['tal'],
                'cliente' => $x['cliente'], 'cond' => trim((string)$r['siv_nom']), 'cuit' => $x['cuit'],
                'grav' => 0, 'iva21' => 0, 'iva105' => 0, 'ivaOtro' => 0, 'exento' => 0, 'pdgr' => 0, 'pmun' => 0, 'otros' => 0, 'total' => 0];
        }
        $c = &$cbtes[$k];
        $c['grav'] += $x['grav'];
        if (abs($x['tasa'] - 21) < 0.001) {
            $c['iva21'] += $x['iva'];
        } elseif (abs($x['tasa'] - 10.5) < 0.001) {
            $c['iva105'] += $x['iva'];
        } else {
            $c['ivaOtro'] += $x['iva'];
        }
        $c['exento'] += $x['exento'];
        $c['pdgr'] += $x['pdgr'];
        $c['pmun'] += $x['pmun'];
        $c['otros'] += $x['piva'] + $x['impint'];
        $c['total'] += $x['total'];
        unset($c);

        $tk = litoral_iva_tasa_txt($x['tasa']);
        if ($x['grav'] != 0.0 || $x['iva'] != 0.0) {
            $alic[$tk] = $alic[$tk] ?? ['tasa' => $x['tasa'], 'neto' => 0, 'iva' => 0];
            $alic[$tk]['neto'] += $x['grav'];
            $alic[$tk]['iva'] += $x['iva'];
        }
        $ck = trim((string)$r['siv_nom']) ?: 'Sin condición';
        $cond[$ck] = $cond[$ck] ?? ['cond' => $ck, 'neto' => 0, 'iva' => 0, 'total' => 0];
        $cond[$ck]['neto'] += $x['grav'] + $x['exento'];
        $cond[$ck]['iva'] += $x['iva'];
        $cond[$ck]['total'] += $x['total'];
    }
    foreach ($cbtes as $c) {
        $tipos[$c['tal']] = $tipos[$c['tal']] ?? ['tal' => $c['tal'], 'cant' => 0, 'total' => 0];
        $tipos[$c['tal']]['cant']++;
        $tipos[$c['tal']]['total'] += $c['total'];
    }
    krsort($alic, SORT_NUMERIC);
    ksort($tipos);
    $redondear = function (array $rows) {
        return array_values(array_map(function ($r) {
            foreach ($r as $k => $v) {
                if (is_float($v)) {
                    $r[$k] = round($v, 2);
                }
            }
            return $r;
        }, $rows));
    };
    return ['rows' => $redondear($cbtes), 'alic' => $redondear($alic), 'cond' => $redondear($cond), 'tipos' => $redondear($tipos)];
}

/** Código de alícuota ARCA (tabla de alícuotas del Libro IVA Digital / WSFE). */
function litoral_iva_dig_alic($tasa)
{
    $t = round((float)$tasa, 2);
    $map = ['0' => '0003', '10.5' => '0004', '21' => '0005', '27' => '0006', '5' => '0008', '2.5' => '0009'];
    return $map[litoral_iva_tasa_txt($t)] ?? '';
}

/** Importe de 15 posiciones, 2 decimales implícitos, sin signo (las NC van en positivo: el tipo ya dice que resta). */
function litoral_iva_dig_imp($v)
{
    return str_pad((string)(int)round(abs((float)$v) * 100), 15, '0', STR_PAD_LEFT);
}

function litoral_iva_dig_txt($s, $len)
{
    $s = strtr(trim((string)$s), [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
        'Ü' => 'U', 'Ñ' => 'N', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
        'ç' => 'c', 'Ç' => 'C', 'º' => 'o', 'ª' => 'a', '°' => 'o',
    ]);
    $s = preg_replace('/[^\x20-\x7E]/', '', $s);
    return str_pad(substr($s, 0, $len), $len, ' ');
}

/**
 * Libro IVA Digital Ventas (ARCA): VENTAS_CBTE (266 car.) + VENTAS_ALICUOTAS (62 car.), ASCII sin BOM, CRLF.
 * Sale de IvaVentas (incluye las cargas manuales del ABM). Tipo de comprobante = Talonarios.cod_tipo_afip y PV = el de factura electrónica,
 * documento = TipoDocum.fact_elec con el mismo criterio que litoral_fg_doc (genérico / sin documento → 99 y 0).
 */
function litoral_iva_digital(PDO $pdo, array $f)
{
    $per = trim((string)($f['periodo'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})$/', $per, $mm) || (int)$mm[2] < 1 || (int)$mm[2] > 12) {
        throw new DomainException('Elegí el período (mes y año).');
    }
    $desde = $per . '-01';
    $args = [$desde, $desde];
    $sql = 'SELECT v.*, t.cod_tipo_afip, t.tal_PVta AS t_pv, t.pvta_fe, ISNULL(d.fact_elec, 0) AS doc_afip
        FROM IvaVentas v
        OUTER APPLY (SELECT TOP 1 cod_tipo_afip, tal_PVta, pvta_fe FROM Talonarios WHERE RTRIM(tal_Cod) = RTRIM(v.ivtal_cod) ORDER BY CASE WHEN suc_cod = ? THEN 0 ELSE 1 END) t
        LEFT JOIN TipoDocum d ON d.tdc_Cod = v.iv_tdo
        WHERE v.iv_Fecha >= ? AND v.iv_Fecha < DATEADD(month, 1, CAST(? AS date)) AND ' . litoral_iva_sin_ret('v');
    array_unshift($args, LITORAL_FE_SUC);
    $pv = preg_replace('/\D+/', '', (string)($f['pv'] ?? ''));
    if ($pv !== '') {
        $sql .= ' AND TRY_CAST(v.iv_pvta AS int) = ?';
        $args[] = (int)$pv;
    }
    $st = $pdo->prepare($sql . ' ORDER BY v.iv_Fecha, v.iv_pvta, v.iv_Nro, v.iv_Id');
    $st->execute($args);

    $cb = [];
    foreach ($st->fetchAll() as $r) {
        $x = litoral_iva_fila($r);
        $tipo = (int)$r['cod_tipo_afip'];
        $pvAfip = (int)$x['pv'];
        if ((int)$r['pvta_fe'] > 0 && (int)$r['t_pv'] === $pvAfip) {
            $pvAfip = (int)$r['pvta_fe'];
        }
        $k = $tipo . '|' . $pvAfip . '|' . (int)$x['nro'];
        if (!isset($cb[$k])) {
            $nroDoc = preg_replace('/\D+/', '', $x['cuit']);
            $docT = (int)$r['doc_afip'];
            if ($nroDoc === '' || (int)$nroDoc === 0 || $nroDoc === LITORAL_FG_DOC_GENERICO || $docT === 0 || $docT === 99) {
                $docT = 99;
                $nroDoc = '0';
            }
            $cb[$k] = ['fecha' => $x['fecha'], 'tal' => $x['tal'], 'letra' => $x['letra'], 'tipo' => $tipo, 'pv' => $pvAfip, 'nro' => (int)$x['nro'],
                'docT' => $docT, 'doc' => $nroDoc, 'cliente' => $x['cliente'], 'total' => 0, 'exento' => 0, 'piva' => 0, 'pdgr' => 0, 'pmun' => 0,
                'impint' => 0, 'alic' => [], 'avisos' => []];
        }
        $c = &$cb[$k];
        foreach (['total', 'exento', 'piva', 'pdgr', 'pmun', 'impint'] as $campo) {
            $c[$campo] += abs($x[$campo]);
        }
        if (abs($x['grav']) > 0.004 || abs($x['iva']) > 0.004) {
            $cod = litoral_iva_dig_alic($x['tasa']);
            if ($cod === '') {
                $c['avisos'][] = 'Alícuota ' . litoral_iva_tasa_txt($x['tasa']) . '% sin código ARCA.';
                $cod = '0005';
            }
            $c['alic'][$cod] = $c['alic'][$cod] ?? ['cod' => $cod, 'tasa' => $x['tasa'], 'neto' => 0, 'iva' => 0];
            $c['alic'][$cod]['neto'] += abs($x['grav']);
            $c['alic'][$cod]['iva'] += abs($x['iva']);
        }
        unset($c);
    }

    $lineasC = [];
    $lineasA = [];
    $rows = [];
    $tot = ['total' => 0, 'neto' => 0, 'iva' => 0, 'exento' => 0, 'percep' => 0];
    $avisos = 0;
    foreach ($cb as $c) {
        $esC = $c['letra'] === 'C' || in_array($c['tipo'], [11, 12, 13, 111, 114, 15], true);
        if ($c['tipo'] <= 0) {
            $c['avisos'][] = 'El talonario ' . $c['tal'] . ' no tiene tipo de comprobante ARCA (Talonarios).';
        }
        if ($c['docT'] === 80 && function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($c['doc'])) {
            $c['avisos'][] = 'CUIT ' . $c['doc'] . ' inválido.';
        }
        if ($c['letra'] === 'A' && $c['docT'] !== 80) {
            $c['avisos'][] = 'Comprobante A sin CUIT del cliente.';
        }
        $alic = $esC ? [] : array_values($c['alic']);
        $codOp = ' ';
        if (!$esC && !$alic) {
            if ($c['exento'] > 0.004) {
                $codOp = 'E';
                $alic = [['cod' => '0003', 'tasa' => 0, 'neto' => 0, 'iva' => 0]];
            } else {
                $c['avisos'][] = 'Sin neto gravado ni exento.';
            }
        }
        $neto = 0;
        $iva = 0;
        foreach ($alic as $a) {
            $neto += $a['neto'];
            $iva += $a['iva'];
        }
        $percep = $c['piva'] + $c['pdgr'] + $c['pmun'];
        $suma = $neto + $iva + $c['exento'] + $percep + $c['impint'];
        if (!$esC && abs($suma - $c['total']) > 0.011) {
            $c['avisos'][] = 'El total (' . number_format($c['total'], 2, ',', '.') . ') no cierra con neto + IVA + exento + percepciones ('
                . number_format($suma, 2, ',', '.') . ').';
        }
        $fec = str_replace('-', '', $c['fecha']);
        $tipo3 = str_pad((string)$c['tipo'], 3, '0', STR_PAD_LEFT);
        $pv5 = str_pad((string)$c['pv'], 5, '0', STR_PAD_LEFT);
        $nro20 = str_pad((string)$c['nro'], 20, '0', STR_PAD_LEFT);
        $lineasC[] = $fec . $tipo3 . $pv5 . $nro20 . $nro20
            . str_pad((string)$c['docT'], 2, '0', STR_PAD_LEFT) . str_pad($c['doc'], 20, '0', STR_PAD_LEFT) . litoral_iva_dig_txt($c['cliente'], 30)
            . litoral_iva_dig_imp($c['total'])
            . litoral_iva_dig_imp(0)            // conceptos que no integran el neto gravado
            . litoral_iva_dig_imp(0)            // percepción a no categorizados
            . litoral_iva_dig_imp($c['exento'])
            . litoral_iva_dig_imp($c['piva'])   // percepciones / pagos a cuenta de impuestos nacionales
            . litoral_iva_dig_imp($c['pdgr'])
            . litoral_iva_dig_imp($c['pmun'])
            . litoral_iva_dig_imp($c['impint'])
            . 'PES' . '0001000000' . count($alic) . $codOp
            . litoral_iva_dig_imp(0)            // otros tributos
            . $fec;
        foreach ($alic as $a) {
            $lineasA[] = $tipo3 . $pv5 . $nro20 . litoral_iva_dig_imp($a['neto']) . $a['cod'] . litoral_iva_dig_imp($a['iva']);
        }
        $tot['total'] += $c['total'];
        $tot['neto'] += $neto;
        $tot['iva'] += $iva;
        $tot['exento'] += $c['exento'];
        $tot['percep'] += $percep;
        $avisos += count($c['avisos']);
        $rows[] = ['fecha' => $c['fecha'], 'cte' => $tipo3 . ' ' . $pv5 . '-' . str_pad((string)$c['nro'], 8, '0', STR_PAD_LEFT), 'tal' => $c['tal'],
            'doc' => $c['docT'] . ' ' . $c['doc'], 'cliente' => $c['cliente'], 'neto' => round($neto, 2), 'iva' => round($iva, 2),
            'exento' => round($c['exento'], 2), 'percep' => round($percep, 2), 'total' => round($c['total'], 2), 'alic' => count($alic),
            'codop' => trim($codOp), 'avisos' => $c['avisos']];
    }
    foreach ($lineasC as $l) {
        if (strlen($l) !== 266) {
            throw new RuntimeException('Renglón de comprobantes de ' . strlen($l) . ' caracteres (debe ser 266).');
        }
    }
    foreach ($lineasA as $l) {
        if (strlen($l) !== 62) {
            throw new RuntimeException('Renglón de alícuotas de ' . strlen($l) . ' caracteres (debe ser 62).');
        }
    }
    $perTxt = $mm[1] . $mm[2];
    return [
        'rows' => $rows, 'tot' => array_map(function ($v) { return round($v, 2); }, $tot), 'avisos' => $avisos,
        'cant' => ['cbte' => count($lineasC), 'alic' => count($lineasA)],
        'archivos' => [
            'cbte' => ['nombre' => 'LIBRO_IVA_DIGITAL_VENTAS_CBTE_' . $perTxt . ($pv !== '' ? '_PV' . str_pad($pv, 4, '0', STR_PAD_LEFT) : '') . '.txt',
                'txt' => $lineasC ? implode("\r\n", $lineasC) . "\r\n" : ''],
            'alic' => ['nombre' => 'LIBRO_IVA_DIGITAL_VENTAS_ALICUOTAS_' . $perTxt . ($pv !== '' ? '_PV' . str_pad($pv, 4, '0', STR_PAD_LEFT) : '') . '.txt',
                'txt' => $lineasA ? implode("\r\n", $lineasA) . "\r\n" : ''],
        ],
    ];
}

/** Tipo ARCA de un comprobante de compra: el del talonario si existe; si no, por clase (FC/NC/ND) y letra. */
function litoral_iva_compra_tipo(PDO $pdo, $tal, $letra)
{
    static $cache = [];
    $tal = strtoupper(trim((string)$tal));
    $letra = strtoupper(trim((string)$letra));
    $k = $tal . '|' . $letra;
    if (isset($cache[$k])) {
        return $cache[$k];
    }
    $st = $pdo->prepare('SELECT TOP 1 cod_tipo_afip FROM Talonarios WHERE RTRIM(tal_Cod) = ? AND TRY_CAST(cod_tipo_afip AS int) > 0');
    $st->execute([$tal]);
    $t = (int)$st->fetchColumn();
    if ($t <= 0) {
        $clase = strpos($tal, 'NC') === 0 ? 'NC' : (strpos($tal, 'ND') === 0 ? 'ND' : 'FC');
        $map = ['FC' => ['A' => 1, 'B' => 6, 'C' => 11, 'M' => 51], 'ND' => ['A' => 2, 'B' => 7, 'C' => 12, 'M' => 52], 'NC' => ['A' => 3, 'B' => 8, 'C' => 13, 'M' => 53]];
        $t = $map[$clase][$letra] ?? 0;
    }
    return $cache[$k] = $t;
}

/**
 * Libro IVA Digital Compras (ARCA): COMPRAS_CBTE (325 car.) + COMPRAS_ALICUOTAS (84 car.), ASCII sin BOM, CRLF.
 * Sale de IvaComprasDet (DetIvaCompras), que es lo que graba frm_compras del Visual y el ABM IVA Compras, agrupado con litoral_ivac_agrupar
 * (C/G = renglones con IVA, N = no gravado, R = percepciones; sin las retenciones de órdenes de pago). Período = MesLista (imputación).
 * Comprobantes B y C no discriminan IVA: van sin alícuotas y el neto como no gravado.
 */
function litoral_iva_compras_digital(PDO $pdo, array $f)
{
    $per = trim((string)($f['periodo'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})$/', $per, $mm) || (int)$mm[2] < 1 || (int)$mm[2] > 12) {
        throw new DomainException('Elegí el período (mes y año).');
    }
    $cb = litoral_ivac_agrupar($pdo, litoral_ivac_per_sql() . ' = ?', [$mm[1] . $mm[2]]);
    usort($cb, function ($a, $b) { return [$a['fecha'], $a['cuit'], $a['nro']] <=> [$b['fecha'], $b['cuit'], $b['nro']]; });

    $lineasC = [];
    $lineasA = [];
    $rows = [];
    $tot = ['total' => 0, 'neto' => 0, 'iva' => 0, 'exento' => 0, 'percep' => 0];
    $avisos = 0;
    foreach ($cb as $c) {
        $c = litoral_ivac_sin_credito($c);
        $porCod = [];
        foreach ($c['alic'] as $a) {
            $cod = litoral_iva_dig_alic($a['tasa']);
            if ($cod === '') {
                $c['avisos'][] = 'Alícuota ' . litoral_iva_tasa_txt($a['tasa']) . '% sin código ARCA.';
                $cod = '0005';
            }
            $porCod[$cod] = $porCod[$cod] ?? ['cod' => $cod, 'neto' => 0, 'iva' => 0];
            $porCod[$cod]['neto'] += $a['neto'];
            $porCod[$cod]['iva'] += $a['iva'];
        }
        $c['alic'] = $porCod;
        if ($c['tipo'] <= 0) {
            $c['avisos'][] = 'No se pudo deducir el tipo ARCA del comprobante ' . $c['tal'] . ' ' . $c['letra'] . '.';
        }
        if (function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($c['cuit'])) {
            $c['avisos'][] = 'CUIT del proveedor inválido (' . ($c['cuit'] ?: 'vacío') . ').';
        }
        if ($c['pv'] <= 0 || $c['nro'] <= 0) {
            $c['avisos'][] = 'Punto de venta o número vacío.';
        }
        $alic = array_values($c['alic']);
        $neto = 0;
        $iva = 0;
        foreach ($alic as $a) {
            $neto += $a['neto'];
            $iva += $a['iva'];
        }
        $codOp = ' ';
        if (!$alic) {
            $codOp = $c['exento'] > 0.004 && $c['nograv'] < 0.005 ? 'E' : ($c['nograv'] > 0.004 && $c['exento'] < 0.005 ? 'N' : ' ');
            if ($c['letra'] === 'A' || $c['letra'] === 'M') {
                $alic = [['cod' => '0003', 'neto' => 0, 'iva' => 0]];
            }
        }
        $percep = $c['piva'] + $c['pnac'] + $c['pdgr'] + $c['pmun'];
        $suma = $neto + $iva + $c['exento'] + $c['nograv'] + $percep + $c['impint'];
        if (abs($suma - $c['total']) > 0.011) {
            $c['avisos'][] = 'El total (' . number_format($c['total'], 2, ',', '.') . ') no cierra con la suma de sus partes (' . number_format($suma, 2, ',', '.') . ').';
        }
        $fec = str_replace('-', '', $c['fecha']);
        $tipo3 = str_pad((string)$c['tipo'], 3, '0', STR_PAD_LEFT);
        $pv5 = str_pad((string)$c['pv'], 5, '0', STR_PAD_LEFT);
        $nro20 = str_pad((string)$c['nro'], 20, '0', STR_PAD_LEFT);
        $doc = '80' . str_pad($c['cuit'], 20, '0', STR_PAD_LEFT);
        $lineasC[] = $fec . $tipo3 . $pv5 . $nro20
            . str_repeat(' ', 16)               // despacho de importación
            . $doc . litoral_iva_dig_txt($c['prov'], 30)
            . litoral_iva_dig_imp($c['total'])
            . litoral_iva_dig_imp($c['nograv'])
            . litoral_iva_dig_imp($c['exento'])
            . litoral_iva_dig_imp($c['piva'])
            . litoral_iva_dig_imp($c['pnac'])
            . litoral_iva_dig_imp($c['pdgr'])
            . litoral_iva_dig_imp($c['pmun'])
            . litoral_iva_dig_imp($c['impint'])
            . 'PES' . '0001000000' . count($alic) . $codOp
            . litoral_iva_dig_imp($iva)          // crédito fiscal computable
            . litoral_iva_dig_imp(0)             // otros tributos
            . str_repeat('0', 11) . str_repeat(' ', 30) . litoral_iva_dig_imp(0);   // corredor + IVA comisión
        foreach ($alic as $a) {
            $lineasA[] = $tipo3 . $pv5 . $nro20 . $doc . litoral_iva_dig_imp($a['neto']) . $a['cod'] . litoral_iva_dig_imp($a['iva']);
        }
        $tot['total'] += $c['total'];
        $tot['neto'] += $neto;
        $tot['iva'] += $iva;
        $tot['exento'] += $c['exento'] + $c['nograv'];
        $tot['percep'] += $percep;
        $avisos += count($c['avisos']);
        $rows[] = ['fecha' => $c['fecha'], 'cte' => $tipo3 . ' ' . $pv5 . '-' . str_pad((string)$c['nro'], 8, '0', STR_PAD_LEFT), 'tal' => trim($c['tal'] . ' ' . $c['letra']),
            'doc' => '80 ' . $c['cuit'], 'cliente' => $c['prov'], 'neto' => round($neto, 2), 'iva' => round($iva, 2),
            'exento' => round($c['exento'] + $c['nograv'], 2), 'percep' => round($percep, 2), 'total' => round($c['total'], 2), 'alic' => count($alic),
            'codop' => trim($codOp), 'avisos' => $c['avisos']];
    }
    foreach ($lineasC as $l) {
        if (strlen($l) !== 325) {
            throw new RuntimeException('Renglón de comprobantes de ' . strlen($l) . ' caracteres (debe ser 325).');
        }
    }
    foreach ($lineasA as $l) {
        if (strlen($l) !== 84) {
            throw new RuntimeException('Renglón de alícuotas de ' . strlen($l) . ' caracteres (debe ser 84).');
        }
    }
    $perTxt = $mm[1] . $mm[2];
    return [
        'rows' => $rows, 'tot' => array_map(function ($v) { return round($v, 2); }, $tot), 'avisos' => $avisos,
        'cant' => ['cbte' => count($lineasC), 'alic' => count($lineasA)],
        'archivos' => [
            'cbte' => ['nombre' => 'LIBRO_IVA_DIGITAL_COMPRAS_CBTE_' . $perTxt . '.txt', 'txt' => $lineasC ? implode("\r\n", $lineasC) . "\r\n" : ''],
            'alic' => ['nombre' => 'LIBRO_IVA_DIGITAL_COMPRAS_ALICUOTAS_' . $perTxt . '.txt', 'txt' => $lineasA ? implode("\r\n", $lineasA) . "\r\n" : ''],
        ],
    ];
}

function litoral_iva_dig_descargar(array $d, array $f)
{
    $arch = (string)($f['arch'] ?? 'zip');
    if ($arch === 'cbte' || $arch === 'alic') {
        $a = $d['archivos'][$arch];
        header('Content-Type: text/plain; charset=us-ascii');
        header('Content-Disposition: attachment; filename="' . $a['nombre'] . '"');
        header('Content-Length: ' . strlen($a['txt']));
        echo $a['txt'];
        exit;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'ivad');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo armar el ZIP.');
    }
    foreach ($d['archivos'] as $a) {
        $zip->addFromString($a['nombre'], $a['txt']);
    }
    $zip->close();
    $nombre = preg_replace('/_CBTE_/', '_', $d['archivos']['cbte']['nombre']);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . substr($nombre, 0, -4) . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function litoral_iva_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $body = $post ? litoral_body() : [];
    try {
        if ($itemId === 'iva-ventas-abm') {
            if ($ajax === 'lista') {
                litoral_json(['ok' => true, 'rows' => litoral_iva_lista($pdo, $_GET)]);
            }
            if ($ajax === 'grabar' && $post) {
                $nuevo = ($body['modo'] ?? '') === 'agregar';
                $id = litoral_iva_grabar($pdo, $body['values'] ?? [], $nuevo);
                litoral_json(['ok' => true, 'id' => $id, 'msg' => $nuevo ? 'Fila de IVA agregada.' : 'Fila de IVA modificada.']);
            }
            if ($ajax === 'eliminar' && $post) {
                litoral_iva_eliminar($pdo, (int)($body['id'] ?? 0));
                litoral_json(['ok' => true, 'msg' => 'Fila de IVA eliminada.']);
            }
        }
        if ($itemId === 'iva-ventas-libro') {
            if ($ajax === 'datos') {
                litoral_json(['ok' => true] + litoral_iva_libro($pdo, $_GET));
            }
            if ($ajax === 'hojas' && $post) {
                $h = (int)($body['ultima'] ?? 0);
                if ($h < 1 || $h > 999999) {
                    throw new DomainException('Indicá el número de la última hoja usada.');
                }
                litoral_overlay_put('iva_libro', 'ventas', ['ult_hoja' => $h, 'periodo' => (string)($body['periodo'] ?? ''), 'usuario' => litoral_usuario(), 'fecha' => date('c')]);
                litoral_json(['ok' => true, 'msg' => 'Última hoja usada: ' . $h . '. El próximo libro arranca en la ' . ($h + 1) . '.', 'prox' => $h + 1]);
            }
        }
        if ($itemId === 'iva-ventas-digital' || $itemId === 'iva-compras-digital') {
            if ($ajax === 'datos' || $ajax === 'txt') {
                $d = $itemId === 'iva-compras-digital' ? litoral_iva_compras_digital($pdo, $_GET) : litoral_iva_digital($pdo, $_GET);
                if ($ajax === 'txt') {
                    litoral_iva_dig_descargar($d, $_GET);
                }
                unset($d['archivos']['cbte']['txt'], $d['archivos']['alic']['txt']);
                litoral_json(['ok' => true] + $d);
            }
        }
        if (in_array($itemId, litoral_ivar_items(), true)) {
            litoral_ivar_ajax($pdo, $itemId, $ajax);
        }
        if (in_array($itemId, litoral_ivac_items(), true)) {
            litoral_ivac_ajax($pdo, $itemId, $ajax, $post, $body);
        }
        litoral_json(['ok' => false, 'error' => 'Acción desconocida.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}

function litoral_sim_iva($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    if (in_array($itemId, litoral_ivar_items(), true)) {
        litoral_sim_iva_arch($pdo, $itemId);
        return;
    }
    if ($itemId === 'iva-compras-abm') {
        litoral_sim_ivac_abm($pdo);
        return;
    }
    if ($itemId === 'iva-compras-libro') {
        litoral_sim_ivac_libro($pdo);
        return;
    }
    if (!litoral_iva_emp_ri($pdo)) {
        echo '<p class="abm-hint">La empresa no figura como Responsable Inscripto en Tablas › Empresa: no se genera IVA Ventas al facturar.</p>';
    }
    if ($itemId === 'iva-ventas-libro') {
        litoral_sim_iva_libro($pdo);
        return;
    }
    if ($itemId === 'iva-ventas-digital' || $itemId === 'iva-compras-digital') {
        litoral_sim_iva_digital($pdo, $itemId === 'iva-compras-digital');
        return;
    }
    litoral_sim_iva_abm($pdo);
}

function litoral_sim_iva_abm(PDO $pdo)
{
    $L = litoral_iva_listas($pdo);
    $ini = date('Y-m-01');
    $fin = date('Y-m-t');
    echo '<div class="cli-abm lit-iva">';
    echo '<p class="abm-hint">Cada factura, nota de crédito o débito fiscal genera sola sus filas de IVA (una por alícuota). '
        . 'Acá se corrigen o se cargan a mano comprobantes que no salieron del sistema; modificar una fila ajusta solo el libro, no el comprobante.</p>';
    echo '<section class="abm-ficha no-print">';
    litoral_cli_sec_open('Buscar');
    echo '<div class="w2"><label for="bDes">Desde</label><input id="bDes" type="date" value="' . $ini . '"></div>';
    echo '<div class="w2"><label for="bHas">Hasta</label><input id="bHas" type="date" value="' . $fin . '"></div>';
    echo '<div class="w5"><label for="bQ">Cliente, CUIT o número</label><input id="bQ" type="text" maxlength="40" autocomplete="off" placeholder="Vacío = todo el período"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnBuscar">Buscar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblIva"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th class="num">Alíc.</th>'
        . '<th class="num">Gravado</th><th class="num">IVA</th><th class="num">Exento</th><th class="num">Percep.</th><th class="num">Total</th><th>Origen</th></tr></thead><tbody></tbody>'
        . '<tfoot></tfoot></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="fichaIva">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Comprobante');
    $to = '<option value="">Elegí…</option>';
    foreach ($L['tals'] as $t) {
        $to .= '<option value="' . coscal_h($t['cod']) . '" data-letra="' . coscal_h($t['letra']) . '" data-pv="' . coscal_h($t['pv']) . '">' . coscal_h($t['cod'] . ' · ' . $t['des']) . '</option>';
    }
    echo '<div class="w12 cli-err" id="iErr" hidden></div>';
    echo '<div class="w3"><label for="iTal">Comprobante <span class="req">*</span></label><select id="iTal">' . $to . '</select></div>';
    echo '<div class="w1"><label for="iLet">Letra</label><input id="iLet" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w1"><label for="iPv">P. venta <span class="req">*</span></label><input id="iPv" type="text" inputmode="numeric" maxlength="5" data-pad="5" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="iNro">Número <span class="req">*</span></label><input id="iNro" type="text" inputmode="numeric" maxlength="8" data-pad="8" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="iFec">Fecha <span class="req">*</span></label><input id="iFec" type="date"></div>';
    echo '<div class="w3"><label for="iSig">Tipo de movimiento</label><select id="iSig"><option value="+">Suma (factura / débito)</option><option value="-">Resta (nota de crédito)</option></select></div>';
    echo '<div class="w2"><label for="iCli">Cliente</label><div class="live-search"><input id="iCli" type="text" maxlength="12" autocomplete="off" placeholder="Código o nombre">'
        . '<div id="suggestIvaCli" class="suggest" hidden></div></div></div>';
    echo '<div class="w4"><label for="iRaz">Razón social <span class="req">*</span></label><input id="iRaz" type="text" maxlength="30" autocomplete="off"></div>';
    $so = '<option value="">—</option>';
    foreach ($L['siv'] as $s) {
        $so .= '<option value="' . coscal_h($s['cod']) . '">' . coscal_h($s['des']) . '</option>';
    }
    echo '<div class="w2"><label for="iSiv">Condición IVA</label><select id="iSiv">' . $so . '</select></div>';
    $do = '<option value="0">—</option>';
    foreach ($L['tdo'] as $s) {
        $do .= '<option value="' . (int)$s['cod'] . '">' . coscal_h($s['des']) . '</option>';
    }
    echo '<div class="w2"><label for="iTdo">Tipo doc.</label><select id="iTdo">' . $do . '</select></div>';
    echo '<div class="w2"><label for="iCuit">CUIT / documento</label><input id="iCuit" type="text" inputmode="numeric" maxlength="11" autocomplete="off"></div>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Importes');
    $ta = '';
    foreach ($L['tasas'] as $t) {
        $ta .= '<option value="' . $t . '">' . coscal_h(str_replace('.', ',', litoral_iva_tasa_txt($t))) . ' %</option>';
    }
    echo '<div class="w2"><label for="iTasa">Alícuota</label><select id="iTasa">' . $ta . '</select></div>';
    foreach ([['iGrav', 'Neto gravado'], ['iIva', 'IVA'], ['iEx', 'Exento / no gravado'], ['iImpInt', 'Imp. internos'],
              ['iPiva', 'Percep. IVA'], ['iPdgr', 'Percep. IIBB'], ['iPmun', 'Percep. municipal']] as $c) {
        echo '<div class="w2"><label for="' . $c[0] . '">' . $c[1] . '</label><input id="' . $c[0] . '" type="text" inputmode="decimal" class="cli-dec fe-num iva-imp" autocomplete="off" placeholder="0,00"></div>';
    }
    echo '<div class="w2"><label for="iTot">Total</label><input id="iTot" type="text" class="fe-num" readonly tabindex="-1"></div>';
    echo '<div class="w12"><label for="iObs">Observación</label><input id="iObs" type="text" maxlength="200" autocomplete="off"></div>';
    echo '<p class="abm-hint w12" id="iOrigen"></p>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnEliminar" disabled>Eliminar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_IVA = ' . json_encode(['base' => 'dashboardLitoral.php?menu=iva&item=iva-ventas-abm&ajax='], JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var B = window.LIT_IVA.base, CLI = 'dashboardLitoral.php?menu=tablas&item=clientes&ajax=';
  var modo = '', sel = null, rows = [];
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 3500); }
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(s) {
    s = String(s || '').trim().replace(/[\s$]/g, '');
    if (s.indexOf(',') >= 0 || /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    var v = parseFloat(s); return isNaN(v) ? 0 : v;
  }
  function fmtIn(n) { return n ? money(Math.abs(n)) : ''; }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function getJ(u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function postJ(u, b) { return fetch(u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(b) }).then(function (r) { return r.json(); }); }
  var CAMPOS = ['iTal','iPv','iNro','iFec','iSig','iCli','iRaz','iSiv','iTdo','iCuit','iTasa','iGrav','iIva','iEx','iImpInt','iPiva','iPdgr','iPmun','iObs'];
  var IMPS = ['iGrav','iIva','iEx','iImpInt','iPiva','iPdgr','iPmun'];

  function setModo(m) {
    modo = m;
    var ed = m === 'agregar' || m === 'edicion';
    $('lblModo').textContent = 'Modo: ' + (m === 'agregar' ? 'Agregar' : m === 'edicion' ? 'Modificar' : 'Consulta');
    CAMPOS.forEach(function (id) { $(id).disabled = !ed; });
    $('btnAgregar').disabled = ed; $('btnGrabar').disabled = !ed; $('btnCancelar').disabled = !ed;
    $('btnModificar').disabled = ed || !sel; $('btnEliminar').disabled = ed || !sel;
    $('btnBuscar').disabled = ed;
  }
  function limpiar() {
    sel = null;
    CAMPOS.forEach(function (id) { var n = $(id); n.value = n.tagName === 'SELECT' ? n.options[0].value : ''; });
    $('iLet').value = ''; $('iTot').value = ''; $('iOrigen').textContent = ''; $('iErr').hidden = true;
    document.querySelectorAll('.is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
    $('iTasa').value = '21';
    setModo('');
    pintar();
  }
  function total() {
    var t = IMPS.reduce(function (a, id) { return a + num($(id).value); }, 0);
    $('iTot').value = t ? ($('iSig').value === '-' ? '− ' : '') + money(t) : '';
  }
  function cargar(r) {
    sel = r;
    $('iTal').value = r.tal; $('iLet').value = r.letra; $('iPv').value = String(r.pv || '').padStart(5, '0'); $('iNro').value = r.nro; $('iFec').value = r.fecha;
    $('iSig').value = r.total < 0 ? '-' : '+';
    $('iCli').value = r.cliCod || ''; $('iRaz').value = r.cliente; $('iSiv').value = r.siv; $('iTdo').value = String(r.tdo || 0); $('iCuit').value = r.cuit;
    $('iTasa').value = String(r.tasa);
    if ($('iTasa').value === '') { var o = document.createElement('option'); o.value = String(r.tasa); o.textContent = String(r.tasa).replace('.', ',') + ' %'; $('iTasa').appendChild(o); $('iTasa').value = String(r.tasa); }
    $('iGrav').value = fmtIn(r.grav); $('iIva').value = fmtIn(r.iva); $('iEx').value = fmtIn(r.exento); $('iImpInt').value = fmtIn(r.impint);
    $('iPiva').value = fmtIn(r.piva); $('iPdgr').value = fmtIn(r.pdgr); $('iPmun').value = fmtIn(r.pmun); $('iObs').value = r.obs;
    total();
    $('iOrigen').textContent = r.pedido ? 'Generada por el comprobante grabado en el sistema (id ' + r.pedido + '). Si la modificás, cambia el libro pero no el comprobante.' : 'Carga manual.';
    setModo('consulta');
    pintar();
  }
  function pintar() {
    var tb = $('tblIva').querySelector('tbody'), t = { grav: 0, iva: 0, ex: 0, per: 0, tot: 0 };
    tb.innerHTML = rows.length ? rows.map(function (r, i) {
      var per = r.pdgr + r.pmun + r.piva + r.impint;
      t.grav += r.grav; t.iva += r.iva; t.ex += r.exento; t.per += per; t.tot += r.total;
      return '<tr class="iva-row' + (sel && sel.id === r.id ? ' is-sel' : '') + '" tabindex="0" data-i="' + i + '"><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(r.tal + ' ' + r.letra + ' ' + r.pv + '-' + r.nro) + '</td>'
        + '<td>' + esc(r.cliente) + '</td><td class="num">' + esc(String(r.tasa).replace('.', ',')) + '%</td><td class="num">' + money(r.grav) + '</td><td class="num">' + money(r.iva)
        + '</td><td class="num">' + money(r.exento) + '</td><td class="num">' + money(per) + '</td><td class="num"><strong>' + money(r.total) + '</strong></td><td>' + (r.pedido ? 'Comprobante' : 'Manual') + '</td></tr>';
    }).join('') : '<tr><td colspan="10">No hay filas de IVA en ese período.</td></tr>';
    $('tblIva').querySelector('tfoot').innerHTML = rows.length ? '<tr><th colspan="4">' + rows.length + ' fila(s)</th><th class="num">' + money(t.grav) + '</th><th class="num">' + money(t.iva)
      + '</th><th class="num">' + money(t.ex) + '</th><th class="num">' + money(t.per) + '</th><th class="num">' + money(t.tot) + '</th><th></th></tr>' : '';
  }
  function buscar(idSel) {
    getJ(B + 'lista&desde=' + encodeURIComponent($('bDes').value) + '&hasta=' + encodeURIComponent($('bHas').value) + '&q=' + encodeURIComponent($('bQ').value.trim())).then(function (d) {
      if (!d.ok) { say(d.error); return; }
      rows = d.rows || [];
      var r = idSel ? rows.filter(function (x) { return x.id === idSel; })[0] : null;
      if (r) cargar(r); else pintar();
    }).catch(function () { say('No se pudo leer IVA Ventas.'); });
  }

  $('tblIva').addEventListener('click', function (e) {
    var tr = e.target.closest('.iva-row'); if (!tr || modo === 'agregar' || modo === 'edicion') return;
    cargar(rows[+tr.getAttribute('data-i')]);
  });
  $('tblIva').addEventListener('keydown', function (e) {
    var tr = e.target.closest('.iva-row'); if (!tr) return;
    if (e.key === 'Enter') { e.preventDefault(); tr.click(); }
    else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); var n = e.key === 'ArrowDown' ? tr.nextElementSibling : tr.previousElementSibling; if (n) n.focus(); }
  });
  $('btnBuscar').addEventListener('click', function () { buscar(); });
  ['bDes','bHas','bQ'].forEach(function (id) { $(id).addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); buscar(); } }); });
  $('iTal').addEventListener('change', function () {
    var o = $('iTal').selectedOptions[0];
    $('iLet').value = o ? (o.getAttribute('data-letra') || '') : '';
    if (o && !$('iPv').value && o.getAttribute('data-pv')) $('iPv').value = o.getAttribute('data-pv').padStart(5, '0');
    if (/^(NC|EN|HN)/.test($('iTal').value)) $('iSig').value = '-';
    total();
  });
  IMPS.forEach(function (id) { $(id).addEventListener('input', function () { $(id).value = $(id).value.replace(/[^\d,.]/g, ''); total(); }); });
  $('iGrav').addEventListener('change', function () {
    var t = parseFloat($('iTasa').value) || 0, g = num($('iGrav').value);
    if (g && !num($('iIva').value)) $('iIva').value = t ? money(g * t / 100) : '';
    total();
  });
  $('iTasa').addEventListener('change', function () { var t = parseFloat($('iTasa').value) || 0, g = num($('iGrav').value); $('iIva').value = g && t ? money(g * t / 100) : ''; total(); });
  $('iSig').addEventListener('change', total);

  var ct = null, box = $('suggestIvaCli');
  $('iCli').addEventListener('input', function () {
    clearTimeout(ct); box.hidden = true;
    var q = $('iCli').value.trim(); if (!q) return;
    ct = setTimeout(function () {
      getJ(CLI + 'buscar&q=' + encodeURIComponent(q)).then(function (d) {
        if (!d.ok || q !== $('iCli').value.trim()) return;
        box.innerHTML = (d.items || []).map(function (it) {
          return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '"><strong>' + esc(it.codigo + ' · ' + it.nombre) + '</strong><span>' + esc(it.cuit || '') + '</span></button>';
        }).join('');
        box.hidden = !(d.items || []).length;
      });
    }, 220);
  });
  function elegirCli(cod) {
    box.hidden = true;
    getJ(CLI + 'ficha&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error || 'Cliente no encontrado.'); return; }
      var c = d.cli || {};
      $('iCli').value = c.codigo || cod;
      $('iRaz').value = String(c.razon || '').trim().slice(0, 30);
      $('iSiv').value = String(c.iva || '').trim();
      $('iTdo').value = String(parseInt(c.tdoc || 0, 10) || 0);
      $('iCuit').value = String(c.ndoc || '').replace(/\D/g, '');
    });
  }
  box.addEventListener('click', function (e) { var b = e.target.closest('.suggest-item'); if (b) elegirCli(b.getAttribute('data-cod')); });
  $('iCli').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    var v = $('iCli').value.trim(), first = box.hidden ? null : box.querySelector('.suggest-item');
    if (first && !/^\d+$/.test(v)) elegirCli(first.getAttribute('data-cod')); else if (v) elegirCli(v);
  });
  document.addEventListener('click', function (e) { if (!e.target.closest('.live-search')) box.hidden = true; });

  $('btnAgregar').addEventListener('click', function () {
    limpiar(); setModo('agregar');
    $('iFec').value = new Date().toISOString().slice(0, 10);
    $('iTal').focus();
  });
  $('btnModificar').addEventListener('click', function () { if (!sel) return; setModo('edicion'); $('iGrav').focus(); });
  $('btnCancelar').addEventListener('click', limpiar);
  $('btnEliminar').addEventListener('click', function () {
    if (!sel) return;
    var txt = '¿Eliminar la fila de IVA ' + sel.tal + ' ' + sel.pv + '-' + sel.nro + ' (' + String(sel.tasa).replace('.', ',') + '%)?'
      + (sel.pedido ? '\n\nEs de un comprobante grabado en el sistema: el comprobante queda, pero deja de figurar en el libro.' : '');
    if (!window.confirm(txt)) return;
    postJ(B + 'eliminar', { id: sel.id }).then(function (d) {
      say(d.ok ? d.msg : d.error);
      if (d.ok) { limpiar(); buscar(); }
    });
  });
  function errores(msgs, bad) {
    document.querySelectorAll('.is-bad').forEach(function (el) { el.classList.remove('is-bad'); });
    var box = $('iErr');
    if (!msgs.length) { box.hidden = true; return false; }
    box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
    box.hidden = false;
    (bad || []).forEach(function (id) { $(id).classList.add('is-bad'); });
    if (bad && bad[0]) $(bad[0]).focus();
    return true;
  }
  function cuitOk(c) {
    if (!/^\d{11}$/.test(c)) return false;
    var s = 0;
    [5, 4, 3, 2, 7, 6, 5, 4, 3, 2].forEach(function (p, i) { s += Number(c[i]) * p; });
    var dv = 11 - s % 11;
    dv = dv === 11 ? 0 : dv === 10 ? 9 : dv;
    return dv === Number(c[10]);
  }
  $('btnGrabar').addEventListener('click', function () {
    var msgs = [], bad = [];
    function fail(id, m) { msgs.push(m); bad.push(id); }
    if (!$('iTal').value) fail('iTal', 'Elegí el comprobante.');
    if (!+$('iPv').value.replace(/\D/g, '')) fail('iPv', 'Cargá el punto de venta.');
    if (!+$('iNro').value.replace(/\D/g, '')) fail('iNro', 'Cargá el número.');
    if (!$('iFec').value) fail('iFec', 'Cargá la fecha.');
    if (!$('iRaz').value.trim()) fail('iRaz', 'Cargá la razón social.');
    var cu = $('iCuit').value.replace(/\D/g, '');
    if ($('iTdo').value === '80' && !cuitOk(cu)) fail('iCuit', 'El CUIT no es válido.');
    var tasa = parseFloat($('iTasa').value) || 0, grav = Math.abs(num($('iGrav').value)), iva = Math.abs(num($('iIva').value)), calc = Math.round(grav * tasa) / 100;
    if (!IMPS.some(function (id) { return num($(id).value) !== 0; })) fail('iGrav', 'Cargá al menos un importe.');
    else if (tasa === 0 && iva !== 0) fail('iIva', 'Con alícuota 0 no puede haber IVA.');
    else if (Math.abs(iva - calc) > Math.max(1, calc * 0.01)) fail('iIva', 'El IVA no corresponde al gravado: debería rondar $ ' + money(calc) + '.');
    if (errores(msgs, bad)) return;
    var v = {
      id: sel ? sel.id : 0, tal: $('iTal').value, pv: $('iPv').value, nro: $('iNro').value, fecha: $('iFec').value, signo: $('iSig').value,
      cliCod: $('iCli').value.replace(/\D/g, ''), cliente: $('iRaz').value, siv: $('iSiv').value, tdo: $('iTdo').value, cuit: $('iCuit').value,
      tasa: $('iTasa').value, obs: $('iObs').value,
      grav: num($('iGrav').value), iva: num($('iIva').value), exento: num($('iEx').value), impint: num($('iImpInt').value),
      piva: num($('iPiva').value), pdgr: num($('iPdgr').value), pmun: num($('iPmun').value)
    };
    $('btnGrabar').disabled = true;
    postJ(B + 'grabar', { modo: modo, values: v }).then(function (d) {
      if (!d.ok) { errores([d.error]); $('btnGrabar').disabled = false; return; }
      say(d.msg);
      var f = $('iFec').value;
      if (f && (f < $('bDes').value || f > $('bHas').value)) { $('bDes').value = f.slice(0, 8) + '01'; }
      limpiar();
      buscar();
    }).catch(function () { errores(['No hay conexión con el servidor. Revisá si quedó grabado antes de repetir.']); $('btnGrabar').disabled = false; });
  });

  setModo('');
  buscar();
})();
</script>
JS;
}

function litoral_sim_iva_libro(PDO $pdo)
{
    $bag = litoral_overlay_bag('iva_libro');
    $prox = (int)($bag['ventas']['ult_hoja'] ?? 0) + 1;
    $pvs = [];
    foreach ($pdo->query("SELECT DISTINCT RTRIM(iv_pvta) AS pv FROM IvaVentas WHERE ISNULL(RTRIM(iv_pvta), '') <> '' ORDER BY 1") as $r) {
        $pvs[] = $r['pv'];
    }
    $per = date('Y-m', strtotime('first day of last month'));
    if ((int)$pdo->query("SELECT COUNT(*) FROM IvaVentas WHERE iv_Fecha >= '" . date('Y-m-01') . "'")->fetchColumn() > 0) {
        $per = date('Y-m');
    }
    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">Libro del mes: un renglón por comprobante con su neto, IVA por alícuota, exento y percepciones. '
        . 'Abajo, los cuadros resumen por alícuota, condición del cliente y tipo de comprobante.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w2"><label for="fPer">Período</label><input id="fPer" type="month" value="' . $per . '"></div>';
    $po = '<option value="">Todos</option>';
    foreach ($pvs as $p) {
        $po .= '<option value="' . coscal_h($p) . '">' . coscal_h($p) . '</option>';
    }
    echo '<div class="w2"><label for="fPv">Punto de venta</label><select id="fPv">' . $po . '</select></div>';
    echo '<div class="w2"><label for="fHoja">Primera hoja Nº</label><input id="fHoja" type="text" inputmode="numeric" maxlength="6" class="fe-num" value="' . $prox . '"></div>';
    echo '<div class="w3 chk-end"><label class="check"><input type="checkbox" id="fResumen" checked> Incluir cuadros resumen</label></div>';
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnVer">Ver libro</button>';
    echo '<button type="button" class="btn secondary" id="btnPrint">Imprimir</button>';
    echo '<button type="button" class="btn ghost" id="btnHojas">Registrar hojas usadas</button>';
    echo '</div></section>';
    echo '<article class="coscal-rpt lit-rpt lit-iva-rpt" id="rptDoc" hidden>';
    echo litoral_rpt_head($pdo, 'Libro IVA Ventas', 'IVA Ventas', '<p id="rptPer"></p><p id="rptEmitido"></p>');
    echo '<style id="ivaPage"></style>';
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div>';
    echo '</article></div>';
    echo '<script>window.LIT_IVAL = ' . json_encode(['base' => 'dashboardLitoral.php?menu=iva&item=iva-ventas-libro&ajax=', 'usuario' => litoral_usuario()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_IVAL, B = C.base;
  function el(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function m0(n) { return n ? money(n) : ''; }
  function num(cls, v) { return '<td class="num' + (cls ? ' ' + cls : '') + '">' + v + '</td>'; }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  var MESES = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
  function perTxt() { var p = el('fPer').value.split('-'); return p.length === 2 ? MESES[+p[1] - 1] + ' de ' + p[0] : ''; }
  function err(t) { var b = el('infErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }

  function libro(d) {
    var R = d.rows || [], T = { grav: 0, iva21: 0, iva105: 0, ivaOtro: 0, exento: 0, pdgr: 0, pmun: 0, otros: 0, total: 0 };
    var otro = R.some(function (r) { return r.ivaOtro; }), ot = R.some(function (r) { return r.otros; });
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Cliente</th><th>Cond.</th><th>CUIT</th>'
      + '<th class="num">Neto gravado</th><th class="num">IVA 21%</th><th class="num">IVA 10,5%</th>' + (otro ? '<th class="num">IVA otras</th>' : '')
      + '<th class="num">Exento</th><th class="num">Perc. IIBB</th><th class="num">Perc. Mun.</th>' + (ot ? '<th class="num">Otros</th>' : '') + '<th class="num">Total</th></tr></thead><tbody>';
    var cols = 11 + (otro ? 1 : 0) + (ot ? 1 : 0);
    if (!R.length) return h + '<tr><td colspan="' + cols + '">No hay comprobantes en el período.</td></tr></tbody></table>';
    R.forEach(function (r) {
      Object.keys(T).forEach(function (k) { T[k] += r[k] || 0; });
      var neg = r.total < 0 ? 'rpt-neg' : '';
      h += '<tr><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td class="rpt-nom">' + esc(r.cliente) + '</td><td>' + esc(r.cond) + '</td><td>' + esc(r.cuit) + '</td>'
        + num(neg, m0(r.grav)) + num(neg, m0(r.iva21)) + num(neg, m0(r.iva105)) + (otro ? num(neg, m0(r.ivaOtro)) : '')
        + num(neg, m0(r.exento)) + num(neg, m0(r.pdgr)) + num(neg, m0(r.pmun)) + (ot ? num(neg, m0(r.otros)) : '') + num(neg, money(r.total)) + '</tr>';
    });
    h += '<tr class="rpt-sum"><td colspan="5">Total del período · ' + R.length + ' comprobante(s)</td>' + num('', money(T.grav)) + num('', money(T.iva21)) + num('', money(T.iva105))
      + (otro ? num('', money(T.ivaOtro)) : '') + num('', money(T.exento)) + num('', money(T.pdgr)) + num('', money(T.pmun)) + (ot ? num('', money(T.otros)) : '') + num('', money(T.total)) + '</tr>';
    return h + '</tbody></table>';
  }
  function cuadro(tit, head, filas, pie) {
    return '<div class="iva-cuadro"><h4>' + esc(tit) + '</h4><table class="coscal-rpt-table"><thead><tr>' + head + '</tr></thead><tbody>' + filas + pie + '</tbody></table></div>';
  }
  function resumen(d) {
    var ta = 0, ti = 0, ca = 0, ci = 0, ct = 0, tn = 0, tt = 0;
    var a = (d.alic || []).map(function (r) { ta += r.neto; ti += r.iva; return '<tr><td>' + esc(String(r.tasa).replace('.', ',')) + ' %</td>' + num('', money(r.neto)) + num('', money(r.iva)) + '</tr>'; }).join('');
    var c = (d.cond || []).map(function (r) { ca += r.neto; ci += r.iva; ct += r.total; return '<tr><td>' + esc(r.cond) + '</td>' + num('', money(r.neto)) + num('', money(r.iva)) + num('', money(r.total)) + '</tr>'; }).join('');
    var t = (d.tipos || []).map(function (r) { tn += r.cant; tt += r.total; return '<tr><td>' + esc(r.tal) + '</td>' + num('', r.cant) + num('', money(r.total)) + '</tr>'; }).join('');
    return '<div class="iva-cuadros">'
      + cuadro('Por alícuota', '<th>Alícuota</th><th class="num">Neto gravado</th><th class="num">IVA</th>', a || '<tr><td colspan="3">Sin IVA.</td></tr>',
          '<tr class="rpt-sum"><td>Total</td>' + num('', money(ta)) + num('', money(ti)) + '</tr>')
      + cuadro('Por condición del cliente', '<th>Condición</th><th class="num">Neto + exento</th><th class="num">IVA</th><th class="num">Total</th>', c || '<tr><td colspan="4">—</td></tr>',
          '<tr class="rpt-sum"><td>Total</td>' + num('', money(ca)) + num('', money(ci)) + num('', money(ct)) + '</tr>')
      + cuadro('Por tipo de comprobante', '<th>Tipo</th><th class="num">Cant.</th><th class="num">Total</th>', t || '<tr><td colspan="3">—</td></tr>',
          '<tr class="rpt-sum"><td>Total</td>' + num('', tn) + num('', money(tt)) + '</tr>')
      + '</div>';
  }
  var ocupado = false;
  function generar(alListo) {
    if (ocupado) return;
    el('infErr').hidden = true;
    if (!el('fPer').value) { err('Elegí el período.'); return; }
    var hoja = parseInt(el('fHoja').value, 10) || 1;
    ocupado = true; el('btnVer').disabled = el('btnPrint').disabled = true; el('btnVer').textContent = 'Armando…';
    fetch(B + 'datos&periodo=' + encodeURIComponent(el('fPer').value) + '&pv=' + encodeURIComponent(el('fPv').value), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (d) {
        if (!d.ok) { err(d.error || 'Error.'); return; }
        el('rptCuerpo').innerHTML = libro(d) + (el('fResumen').checked ? resumen(d) : '');
        el('rptPer').textContent = 'Período ' + perTxt() + (el('fPv').value ? ' · Punto de venta ' + el('fPv').value : ' · Todos los puntos de venta');
        el('rptFiltro').innerHTML = '<span>Primera hoja Nº ' + hoja + '</span>';
        var now = new Date();
        el('rptEmitido').textContent = 'Emitido ' + now.toLocaleDateString('es-AR') + ' ' + now.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' }) + (C.usuario ? ' · ' + C.usuario : '');
        el('ivaPage').textContent = '@page{size:A4 landscape;counter-reset:page ' + (hoja - 1) + ';@bottom-right{content:"Hoja " counter(page);font:9px Arial,sans-serif;color:#555}}';
        el('rptDoc').hidden = false;
        if (alListo) alListo(); else el('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
      }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; el('btnVer').disabled = el('btnPrint').disabled = false; el('btnVer').textContent = 'Ver libro'; });
  }
  el('btnVer').addEventListener('click', function () { generar(); });
  el('btnPrint').addEventListener('click', function () { generar(function () { setTimeout(function () { window.print(); }, 150); }); });
  el('btnHojas').addEventListener('click', function () {
    var v = window.prompt('Número de la última hoja que usó este libro (el próximo arranca en la siguiente):', '');
    if (v === null) return;
    fetch(B + 'hojas', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ultima: parseInt(v, 10) || 0, periodo: el('fPer').value }) })
      .then(function (r) { return r.json(); }).then(function (d) {
        if (!d.ok) { err(d.error); return; }
        el('fHoja').value = d.prox; window.alert(d.msg);
      });
  });
  document.querySelectorAll('#infFiltro input, #infFiltro select').forEach(function (n) {
    n.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); generar(); } });
  });
})();
</script>
JS;
}

function litoral_sim_iva_digital(PDO $pdo, $compras = false)
{
    $item = $compras ? 'iva-compras-digital' : 'iva-ventas-digital';
    $per = date('Y-m', strtotime('first day of last month'));
    $hay = $compras ? "SELECT COUNT(*) FROM IvaComprasDet WHERE Fecha >= '" . date('Y-m-01') . "'" : "SELECT COUNT(*) FROM IvaVentas WHERE iv_Fecha >= '" . date('Y-m-01') . "'";
    if ((int)$pdo->query($hay)->fetchColumn() > 0) {
        $per = date('Y-m');
    }
    echo '<div class="cli-abm lit-inf lit-iva">';
    if ($compras) {
        echo '<p class="abm-hint">Arma los dos TXT del Libro IVA Digital de compras para importar en ARCA (comprobantes 325 car. y alícuotas 84 car., '
            . 'ASCII sin BOM). Sale del IVA de las compras de proveedores (lo que graba Compras). Facturas B y C van sin alícuotas, como no gravado. Revisá los avisos antes de descargar.</p>';
    } else {
        echo '<p class="abm-hint">Arma los dos TXT del Libro IVA Digital de ventas para importar en ARCA (comprobantes 266 car. y alícuotas 62 car., '
            . 'ASCII sin BOM). Sale de IVA Ventas, así que incluye lo cargado a mano en el ABM. Revisá los avisos antes de descargar.</p>';
    }
    echo '<section class="abm-ficha" id="digFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w2"><label for="dPer">Período</label><input id="dPer" type="month" value="' . $per . '"></div>';
    if ($compras) {
        echo '<input type="hidden" id="dPv" value="">';
    } else {
        $po = '<option value="">Todos</option>';
        foreach ($pdo->query("SELECT DISTINCT RTRIM(iv_pvta) AS pv FROM IvaVentas WHERE ISNULL(RTRIM(iv_pvta), '') <> '' ORDER BY 1") as $r) {
            $po .= '<option value="' . coscal_h($r['pv']) . '">' . coscal_h($r['pv']) . '</option>';
        }
        echo '<div class="w2"><label for="dPv">Punto de venta</label><select id="dPv">' . $po . '</select></div>';
    }
    litoral_cli_sec_close();
    echo '<div id="digErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnDigVer">Ver comprobantes</button>';
    echo '<button type="button" class="btn secondary" id="btnDigZip" disabled>Descargar ZIP (los 2 TXT)</button>';
    echo '<button type="button" class="btn ghost" id="btnDigCbte" disabled>Solo comprobantes</button>';
    echo '<button type="button" class="btn ghost" id="btnDigAlic" disabled>Solo alícuotas</button>';
    echo '</div></section>';
    echo '<section class="abm-ficha" id="digRes" hidden>';
    litoral_cli_sec_open('Vista previa');
    echo '<p class="abm-hint w12" id="digResumen"></p>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det iva-dig"><thead><tr><th>Fecha</th><th>Tipo · PV-Nro</th><th>Tal.</th><th>Doc.</th><th>' . ($compras ? 'Proveedor' : 'Cliente') . '</th>'
        . '<th class="num">Neto</th><th class="num">IVA</th><th class="num">' . ($compras ? 'Exento / no grav.' : 'Exento') . '</th><th class="num">Percep.</th><th class="num">Total</th><th class="num">Alíc.</th><th>Avisos</th></tr></thead>'
        . '<tbody id="digBody"></tbody><tfoot id="digFoot"></tfoot></table></div></div>';
    litoral_cli_sec_close();
    echo '</section></div>';
    echo '<script>window.LIT_IVAD = ' . json_encode(['base' => 'dashboardLitoral.php?menu=iva&item=' . $item . '&ajax='], JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var B = window.LIT_IVAD.base;
  function el(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function qs() { return 'periodo=' + encodeURIComponent(el('dPer').value) + '&pv=' + encodeURIComponent(el('dPv').value); }
  function err(t) { var b = el('digErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }
  function botones(on) { ['btnDigZip', 'btnDigCbte', 'btnDigAlic'].forEach(function (id) { el(id).disabled = !on; }); }
  var ocupado = false;
  function ver() {
    if (ocupado) return;
    el('digErr').hidden = true; botones(false);
    if (!el('dPer').value) { err('Elegí el período.'); return; }
    ocupado = true; el('btnDigVer').disabled = true; el('btnDigVer').textContent = 'Armando…';
    fetch(B + 'datos&' + qs(), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { err(d.error || 'Error.'); el('digRes').hidden = true; return; }
      var R = d.rows || [];
      el('digBody').innerHTML = R.length ? R.map(function (r) {
        var av = (r.avisos || []).map(function (a) { return '<div class="iva-dig-av">' + esc(a) + '</div>'; }).join('');
        return '<tr' + (av ? ' class="iva-dig-mal"' : '') + '><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td>' + esc(r.tal) + '</td><td>' + esc(r.doc) + '</td><td>' + esc(r.cliente) + '</td>'
          + '<td class="num">' + money(r.neto) + '</td><td class="num">' + money(r.iva) + '</td><td class="num">' + money(r.exento) + '</td><td class="num">' + money(r.percep) + '</td>'
          + '<td class="num"><strong>' + money(r.total) + '</strong></td><td class="num">' + r.alic + (r.codop ? ' ' + esc(r.codop) : '') + '</td><td>' + (av || '<span class="iva-dig-ok">OK</span>') + '</td></tr>';
      }).join('') : '<tr><td colspan="12">No hay comprobantes en el período.</td></tr>';
      var T = d.tot || {};
      el('digFoot').innerHTML = R.length ? '<tr><td colspan="5">' + R.length + ' comprobante(s)</td><td class="num">' + money(T.neto) + '</td><td class="num">' + money(T.iva) + '</td><td class="num">' + money(T.exento)
        + '</td><td class="num">' + money(T.percep) + '</td><td class="num">' + money(T.total) + '</td><td></td><td></td></tr>' : '';
      el('digResumen').innerHTML = 'Comprobantes: <strong>' + d.cant.cbte + '</strong> renglones (' + esc(d.archivos.cbte.nombre) + ') · Alícuotas: <strong>' + d.cant.alic
        + '</strong> renglones (' + esc(d.archivos.alic.nombre) + ')' + (d.avisos ? ' · <span class="iva-dig-av">' + d.avisos + ' aviso(s): corregilos en ABM IVA Ventas antes de presentar.</span>' : ' · Sin avisos.');
      el('digRes').hidden = false;
      botones(R.length > 0);
    }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; el('btnDigVer').disabled = false; el('btnDigVer').textContent = 'Ver comprobantes'; });
  }
  function bajar(arch) { window.location.href = B + 'txt&arch=' + arch + '&' + qs(); }
  el('btnDigVer').addEventListener('click', ver);
  el('btnDigZip').addEventListener('click', function () { bajar('zip'); });
  el('btnDigCbte').addEventListener('click', function () { bajar('cbte'); });
  el('btnDigAlic').addEventListener('click', function () { bajar('alic'); });
  ['dPer', 'dPv'].forEach(function (id) {
    el(id).addEventListener('change', function () { botones(false); el('digRes').hidden = true; });
    el(id).addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); ver(); } });
  });
})();
</script>
JS;
}
