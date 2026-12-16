<?php
// Percepciones IIBB (PIBB) y municipal Posadas (RG16) al facturar. Misma regla que el Visual (frm_emiteFC.vb, cálculo de totales).

const LITORAL_PERC_LOC_POSADAS = 228;
const LITORAL_PERC_TRIB = ['dgr' => 2, 'mun' => 3];

/** Regímenes de percepción (prg = 1) para asignar a clientes. */
function litoral_regs_cat(PDO $pdo)
{
    $out = [];
    $sql = "SELECT RTRIM(codigo) AS cod, RTRIM(ISNULL(articulo,'')) AS art, RTRIM(ISNULL(descripcion,'')) AS des,
            ISNULL(porcentaje,0) AS pct, ISNULL(imp_minimo,0) AS min, ISNULL(met_calculo,0) AS met
        FROM regimenes WHERE ISNULL(prg,0) = 1 ORDER BY codigo, articulo";
    foreach ($pdo->query($sql)->fetchAll() as $r) {
        $out[] = ['cod' => $r['cod'], 'art' => $r['art'], 'des' => litoral_tab_str($r['des']),
            'pct' => (float)$r['pct'], 'min' => (float)$r['min'], 'met' => (int)$r['met']];
    }
    return $out;
}

/** Regímenes asignados al cliente (reg_cli_pro con cod_pro = 0). */
function litoral_cli_regs(PDO $pdo, $cod)
{
    $st = $pdo->prepare("SELECT RTRIM(x.codigo) AS cod, RTRIM(ISNULL(x.articulo,'')) AS art, RTRIM(ISNULL(r.descripcion,'')) AS des,
            r.porcentaje AS pct, r.imp_minimo AS min, ISNULL(r.met_calculo, 0) AS met
        FROM reg_cli_pro x
        LEFT JOIN regimenes r ON RTRIM(r.codigo) = RTRIM(x.codigo) AND RTRIM(ISNULL(r.articulo,'')) = RTRIM(ISNULL(x.articulo,''))
        WHERE x.cod_cli = ? AND ISNULL(x.cod_pro, 0) = 0 ORDER BY x.codigo, x.articulo");
    $st->execute([(int)$cod]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['cod' => $r['cod'], 'art' => $r['art'], 'des' => litoral_tab_str($r['des']),
            'pct' => $r['pct'] === null ? null : (float)$r['pct'], 'min' => $r['min'] === null ? null : (float)$r['min'], 'met' => (int)$r['met']];
    }
    return $out;
}

/** Reemplaza los regímenes del cliente. $regs = [{cod, art}]. Un solo artículo por código, como lee el Visual. */
function litoral_cli_regs_grabar(PDO $pdo, $cod, array $regs)
{
    $cat = [];
    foreach (litoral_regs_cat($pdo) as $r) {
        $cat[$r['cod'] . '|' . $r['art']] = $r;
    }
    $usados = [];
    $filas = [];
    foreach ($regs as $r) {
        $c = strtoupper(trim((string)($r['cod'] ?? '')));
        $a = trim((string)($r['art'] ?? ''));
        if ($c === '') {
            continue;
        }
        if (!isset($cat[$c . '|' . $a])) {
            throw new DomainException('El régimen ' . $c . ($a !== '' ? ' art. ' . $a : '') . ' no existe en Regímenes especiales.');
        }
        if (isset($usados[$c])) {
            throw new DomainException('El régimen ' . $c . ' está dos veces: dejá un solo artículo por régimen.');
        }
        $usados[$c] = true;
        $filas[] = [$c, $a];
    }
    $pdo->prepare('DELETE FROM reg_cli_pro WHERE cod_cli = ? AND ISNULL(cod_pro, 0) = 0')->execute([(int)$cod]);
    $ins = $pdo->prepare('INSERT INTO reg_cli_pro (cod_cli, cod_pro, codigo, articulo) VALUES (?, 0, ?, ?)');
    foreach ($filas as $f) {
        $ins->execute([(int)$cod, $f[0], $f[1] === '' ? null : $f[1]]);
    }
}

function litoral_perc_si($v)
{
    $s = strtoupper(trim((string)$v));
    return $s === 'S' || $s === '1';
}

function litoral_perc_vigente($fecha)
{
    $fecha = trim((string)$fecha);
    if ($fecha === '') {
        return false;
    }
    $ts = strtotime(substr($fecha, 0, 10));
    return $ts !== false && $ts > strtotime(date('Y-m-d'));
}

/**
 * Qué percepciones corresponden al cliente con este talonario (sin importes).
 * @return array{dgr:?array,mun:?array} cada una {cod, art, des, pct, min}
 * @throws DomainException si el cliente percibe pero no tiene el régimen asignado (el Visual no deja facturar).
 */
function litoral_perc_cfg(PDO $pdo, $cliCod, $fiscal)
{
    $out = ['dgr' => null, 'mun' => null];
    if (!$fiscal) {
        return $out;
    }
    $st = $pdo->prepare('SELECT TOP 1 clisiv_cod, cli_loc, dgr, exento_dgr, vto_ex_dgr, muni, exento_mun, vto_ex_mun FROM clientes WHERE ' . litoral_cli_cod_expr() . ' = ?');
    $st->execute([(string)$cliCod]);
    $c = $st->fetch();
    $st->closeCursor();
    if (!$c || !in_array(litoral_cli_id($c['clisiv_cod']), ['1', '6'], true)) {
        return $out;
    }
    $regs = [];
    foreach (litoral_cli_regs($pdo, $cliCod) as $r) {
        $regs[$r['cod']] = $r;
    }
    $busca = static function ($cod) use ($regs) {
        if (!isset($regs[$cod])) {
            throw new DomainException('El cliente percibe ' . ($cod === 'PIBB' ? 'IIBB (DGR)' : 'municipalidad') . ' pero no tiene asignado el régimen ' . $cod
                . ' (Tablas Generales › Clientes › Retenciones › Regímenes especiales).');
        }
        $r = $regs[$cod];
        if ($r['pct'] === null) {
            throw new DomainException('El régimen ' . $cod . ($r['art'] !== '' ? ' art. ' . $r['art'] : '') . ' del cliente no existe en Regímenes especiales.');
        }
        return $r;
    };
    if (litoral_perc_si($c['dgr']) && (int)$c['exento_dgr'] === 0) {
        $r = $busca('PIBB');
        if (!litoral_perc_vigente($c['vto_ex_dgr'])) {
            $out['dgr'] = $r;
        }
    }
    if (litoral_perc_si($c['muni']) && (int)$c['cli_loc'] === LITORAL_PERC_LOC_POSADAS && (int)$c['exento_mun'] === 0) {
        $r = $busca('RG16');
        if (!litoral_perc_vigente($c['vto_ex_mun'])) {
            $out['mun'] = $r;
        }
    }
    return $out;
}

/**
 * Importes sobre el neto gravado (sin IVA). Solo método de cálculo 1 y si el neto supera el mínimo.
 * @return array<int,array{tipo:string,id:int,desc:string,base:float,alic:float,importe:float}>
 */
function litoral_perc_calc(array $cfg, $netoPerc)
{
    $out = [];
    foreach (['dgr', 'mun'] as $k) {
        $r = $cfg[$k] ?? null;
        if (!$r || (int)($r['met'] ?? 1) !== 1 || $netoPerc <= (float)$r['min']) {
            continue;
        }
        $imp = round($netoPerc * (float)$r['pct'] / 100, 2);
        if ($imp <= 0) {
            continue;
        }
        $out[] = ['tipo' => $k, 'id' => LITORAL_PERC_TRIB[$k], 'desc' => $k === 'dgr' ? 'Percepción IIBB' : 'Percepción municipal',
            'base' => round($netoPerc, 2), 'alic' => (float)$r['pct'], 'importe' => $imp];
    }
    return $out;
}
