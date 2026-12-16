<?php

// IVA Compras: ABM y Libro. Fuente única IvaComprasDet (= DetIvaCompras, lo que graba frm_compras), la misma del Libro IVA Digital.
// El ABM del Visual (frm_AbmIvaC) leía DetIvaCompras pero grababa en IvaCompras, que nadie más usa: acá se carga y corrige en IvaComprasDet.
// Las órdenes de pago graban sus retenciones (RMN / RIBB / RGCIA, regimenes.prg = 2) en la misma tabla: no son compras y quedan afuera.

const LITORAL_IVAC_TASAS = [21.0, 10.5, 27.0, 5.0, 2.5];

function litoral_ivac_items()
{
    return ['iva-compras-abm', 'iva-compras-libro'];
}

/** Filtro común: fuera las retenciones de órdenes de pago. */
function litoral_ivac_sin_ret($a = 'd')
{
    return "NOT ($a.Operacion = 'R' AND EXISTS (SELECT 1 FROM regimenes g WHERE RTRIM(g.codigo) = RTRIM($a.reg_cod) AND g.prg = 2))";
}

/** Período de imputación (MesLista AAAAMM; si falta, el mes de la fecha). */
function litoral_ivac_per_sql($a = 'd')
{
    return "(CASE WHEN ISNULL(RTRIM($a.MesLista), '') <> '' THEN RTRIM($a.MesLista) ELSE CONVERT(char(6), $a.Fecha, 112) END)";
}

function litoral_ivac_es_nc(PDO $pdo, $tal, $letra)
{
    return in_array(litoral_iva_compra_tipo($pdo, $tal, $letra), LITORAL_IVA_NC_AFIP, true);
}

/**
 * Agrupa renglones de IvaComprasDet por comprobante (CUIT + tipo + letra + PV-nro). Importes en positivo; 'signo' -1 para NC.
 * alic: tasa => neto / IVA. Las percepciones se clasifican con regimenes.descripcion (como el digital).
 * No gravados: si el concepto (NoGravado) dice "INTERNO" va a impuestos internos; si no, a no gravado.
 */
function litoral_ivac_agrupar(PDO $pdo, $where, array $args)
{
    $st = $pdo->prepare('SELECT d.*, UPPER(ISNULL(r.descripcion, \'\')) AS reg_des, RTRIM(ISNULL(s.siv_Desc, \'\')) AS siv_des
        FROM IvaComprasDet d
        OUTER APPLY (SELECT TOP 1 descripcion FROM regimenes WHERE RTRIM(codigo) = RTRIM(d.reg_cod)) r
        LEFT JOIN SitIVA s ON RTRIM(s.siv_Cod) = RTRIM(d.CIva)
        WHERE ' . litoral_ivac_sin_ret() . ' AND ' . $where . '
        ORDER BY d.Fecha, d.Cuit, d.Tipo, d.Nro, d.id');
    $st->execute($args);
    $ngCat = function_exists('litoral_nograv_lista') ? litoral_nograv_lista($pdo, true) : [];
    $cb = [];
    foreach ($st->fetchAll() as $r) {
        $partes = explode('-', trim((string)$r['Nro']));
        $pv = (int)preg_replace('/\D+/', '', $partes[0] ?? '');
        $nro = (int)preg_replace('/\D+/', '', $partes[1] ?? '');
        $cuit = preg_replace('/\D+/', '', (string)$r['Cuit']);
        $tal = strtoupper(trim((string)$r['Tipo']));
        $letra = strtoupper(trim((string)$r['Letra']));
        $k = $cuit . '|' . $tal . '|' . $letra . '|' . $pv . '|' . $nro;
        if (!isset($cb[$k])) {
            $cb[$k] = ['id' => (int)$r['id'], 'ids' => [], 'fecha' => date('Y-m-d', strtotime((string)$r['Fecha'])), 'mes' => trim((string)$r['MesLista']),
                'tal' => $tal, 'letra' => $letra, 'tipo' => litoral_iva_compra_tipo($pdo, $tal, $letra), 'pv' => $pv, 'nro' => $nro, 'cuit' => $cuit,
                'prov' => trim((string)$r['Provee']), 'proCod' => trim((string)$r['pro_cod']), 'siv' => trim((string)$r['CIva']), 'sivDes' => (string)$r['siv_des'],
                'op' => 'C', 'cai' => '', 'detalle' => false, 'nograv' => 0, 'exento' => 0, 'piva' => 0, 'pnac' => 0, 'pdgr' => 0, 'pmun' => 0, 'impint' => 0,
                'total' => 0, 'alic' => [], 'avisos' => []];
            $cb[$k]['signo'] = in_array($cb[$k]['tipo'], LITORAL_IVA_NC_AFIP, true) ? -1 : 1;
        }
        $c = &$cb[$k];
        $c['ids'][] = (int)$r['id'];
        if ($c['cai'] === '' && trim((string)$r['cai']) !== '') {
            $c['cai'] = trim((string)$r['cai']);
        }
        if (trim((string)$r['art_cod']) !== '' || (int)$r['cod_gasto'] > 0) {
            $c['detalle'] = true;
        }
        $op = strtoupper(trim((string)$r['Operacion']));
        $tot = abs((float)$r['Total']);
        $c['total'] += $tot;
        if ($op === 'R') {
            $reg = strtoupper(trim((string)$r['reg_cod']));
            $des = (string)$r['reg_des'];
            if (strpos($des, 'IVA') !== false || $reg === 'PIVA') {
                $c['piva'] += $tot;
            } elseif (strpos($des, 'MUN') !== false || $reg === 'RG16') {
                $c['pmun'] += $tot;
            } elseif (strpos($des, 'IIBB') !== false || strpos($des, 'BRUTOS') !== false || $reg === 'PIBB') {
                $c['pdgr'] += $tot;
            } else {
                $c['pnac'] += $tot;
            }
        } elseif ($op === 'N') {
            $ng = $ngCat[(int)$r['no_gravadoCod']] ?? null;
            if ($ng && $ng['interno']) {
                $c['impint'] += $tot;
            } else {
                $c['nograv'] += $tot;
            }
        } else {
            if ($op === 'G') {
                $c['op'] = 'G';
            }
            $base = abs((float)$r['base_imponible']) ?: abs((float)$r['gravado']);
            $iva = abs((float)$r['Imp_iva']);
            $tasa = trim((string)$r['Tasa']) !== '' ? (float)str_replace(',', '.', (string)$r['Tasa']) : (float)$r['TasaIva'];
            if ($tasa <= 0 && $iva < 0.005) {
                $c['exento'] += $base;
            } else {
                $tk = litoral_iva_tasa_txt($tasa);
                $c['alic'][$tk] = $c['alic'][$tk] ?? ['tasa' => round($tasa, 2), 'neto' => 0, 'iva' => 0];
                $c['alic'][$tk]['neto'] += $base;
                $c['alic'][$tk]['iva'] += $iva;
            }
        }
        unset($c);
    }
    return $cb;
}

/** B y C no discriminan IVA: para el libro y el digital todo va como no gravado (sin crédito fiscal). */
function litoral_ivac_sin_credito(array $c)
{
    if (in_array($c['letra'], ['B', 'C'], true)) {
        foreach ($c['alic'] as $a) {
            $c['nograv'] += $a['neto'] + $a['iva'];
        }
        $c['nograv'] += $c['exento'];
        $c['exento'] = 0;
        $c['alic'] = [];
    }
    return $c;
}

function litoral_ivac_r2(array $c)
{
    foreach (['nograv', 'exento', 'piva', 'pnac', 'pdgr', 'pmun', 'impint', 'total'] as $k) {
        $c[$k] = round($c[$k], 2);
    }
    foreach ($c['alic'] as $tk => $a) {
        $c['alic'][$tk]['neto'] = round($a['neto'], 2);
        $c['alic'][$tk]['iva'] = round($a['iva'], 2);
    }
    return $c;
}

// ---------- ABM ----------

function litoral_ivac_lista(PDO $pdo, array $f)
{
    $desde = litoral_iva_fecha($f['desde'] ?? '', 'la fecha desde');
    $hasta = litoral_iva_fecha($f['hasta'] ?? '', 'la fecha hasta');
    $where = 'd.Fecha >= ? AND d.Fecha < DATEADD(day, 1, CAST(? AS date))';
    $args = [$desde, $hasta];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $where .= ' AND (d.Provee LIKE ? OR d.Cuit LIKE ? OR d.Nro LIKE ? OR d.Tipo LIKE ?)';
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $out = [];
    foreach (litoral_ivac_agrupar($pdo, $where, $args) as $c) {
        $c = litoral_ivac_r2($c);
        $c['alic'] = array_values($c['alic']);
        unset($c['ids']);
        $out[] = $c;
    }
    return $out;
}

function litoral_ivac_listas(PDO $pdo)
{
    $tals = [];
    foreach ($pdo->query("SELECT RTRIM(tal_Cod) AS cod, RTRIM(tal_Desc) AS des, RTRIM(tal_Letra) AS letra FROM Talonarios
        WHERE suc_cod = " . (int)LITORAL_FE_SUC . " AND TRY_CAST(cod_tipo_afip AS int) IN (1, 2, 3, 6, 7, 8, 11, 12, 13) ORDER BY tal_Cod") as $r) {
        $tals[$r['cod']] = ['cod' => $r['cod'], 'des' => $r['des'], 'letra' => $r['letra']];
    }
    $prov = [];
    foreach ($pdo->query("SELECT pro_Cod AS cod, RTRIM(pro_RazSoc) AS nom, RTRIM(ISNULL(pro_CUIT, '')) AS cuit, RTRIM(ISNULL(prosiv_Cod, '')) AS siv FROM proveedor ORDER BY pro_RazSoc") as $r) {
        $prov[] = ['cod' => (string)(int)$r['cod'], 'nom' => $r['nom'], 'cuit' => preg_replace('/\D+/', '', $r['cuit']), 'siv' => $r['siv']];
    }
    $siv = [];
    foreach ($pdo->query('SELECT RTRIM(siv_Cod) AS cod, RTRIM(siv_Desc) AS des FROM SitIVA ORDER BY siv_Cod') as $r) {
        $siv[] = ['cod' => $r['cod'], 'des' => $r['des']];
    }
    return ['tals' => array_values($tals), 'prov' => $prov, 'siv' => $siv];
}

/** Renglones de un comprobante a partir de su id (cualquiera de sus renglones). */
function litoral_ivac_grupo(PDO $pdo, $id)
{
    $st = $pdo->prepare('SELECT Tipo, Letra, Nro, Cuit FROM IvaComprasDet WHERE id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $cb = litoral_ivac_agrupar($pdo, "RTRIM(d.Tipo) = ? AND RTRIM(d.Letra) = ? AND RTRIM(d.Nro) = ? AND REPLACE(ISNULL(d.Cuit, ''), '-', '') = ?",
        [trim((string)$r['Tipo']), trim((string)$r['Letra']), trim((string)$r['Nro']), preg_replace('/\D+/', '', (string)$r['Cuit'])]);
    return $cb ? reset($cb) : null;
}

function litoral_ivac_existe(PDO $pdo, $tal, $letra, $nroTxt, $cuit, array $menos = [])
{
    $sql = "SELECT COUNT(*) FROM IvaComprasDet d WHERE RTRIM(d.Tipo) = ? AND RTRIM(d.Letra) = ? AND RTRIM(d.Nro) = ? AND REPLACE(ISNULL(d.Cuit, ''), '-', '') = ? AND " . litoral_ivac_sin_ret();
    $args = [$tal, $letra, $nroTxt, $cuit];
    if ($menos) {
        $sql .= ' AND d.id NOT IN (' . implode(',', array_map('intval', $menos)) . ')';
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return (int)$st->fetchColumn() > 0;
}

function litoral_ivac_grabar(PDO $pdo, array $v, $nuevo)
{
    $old = null;
    if (!$nuevo) {
        $old = litoral_ivac_grupo($pdo, (int)($v['id'] ?? 0));
        if (!$old) {
            throw new DomainException('Ese comprobante ya no existe.');
        }
    }
    $tal = strtoupper(trim((string)($v['tal'] ?? '')));
    $st = $pdo->prepare('SELECT TOP 1 RTRIM(tal_Letra) FROM Talonarios WHERE RTRIM(tal_Cod) = ? AND TRY_CAST(cod_tipo_afip AS int) IN (1, 2, 3, 6, 7, 8, 11, 12, 13)');
    $st->execute([$tal]);
    $letra = $st->fetchColumn();
    if ($letra === false) {
        throw new DomainException('Elegí el tipo de comprobante.');
    }
    $letra = strtoupper(trim((string)$letra));
    $pv = preg_replace('/\D+/', '', (string)($v['pv'] ?? ''));
    $nro = preg_replace('/\D+/', '', (string)($v['nro'] ?? ''));
    if ($pv === '' || (int)$pv < 1 || strlen($pv) > 5) {
        throw new DomainException('El punto de venta va de 1 a 99999.');
    }
    if ($nro === '' || (int)$nro < 1 || strlen($nro) > 8) {
        throw new DomainException('El número va de 1 a 99999999.');
    }
    $nroTxt = str_pad(ltrim($pv, '0') ?: '0', 4, '0', STR_PAD_LEFT) . '-' . str_pad($nro, 8, '0', STR_PAD_LEFT);
    $fecha = litoral_iva_fecha($v['fecha'] ?? '', 'la fecha');
    $mes = preg_replace('/\D+/', '', (string)($v['mes'] ?? ''));
    if (!preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $mes)) {
        throw new DomainException('Elegí el período de imputación.');
    }
    $prov = trim((string)($v['prov'] ?? ''));
    if ($prov === '') {
        throw new DomainException('Falta el proveedor.');
    }
    $cuit = preg_replace('/\D+/', '', (string)($v['cuit'] ?? ''));
    if (strlen($cuit) !== 11 || (function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($cuit))) {
        throw new DomainException('El CUIT del proveedor no es válido.');
    }
    $siv = substr(trim((string)($v['siv'] ?? '')), 0, 1);
    $op = ($v['op'] ?? 'C') === 'G' ? 'G' : 'C';

    $alic = [];
    foreach ((array)($v['alic'] ?? []) as $a) {
        $t = round((float)($a['tasa'] ?? 0), 2);
        $n = abs(litoral_iva_n($a['neto'] ?? 0));
        $i = abs(litoral_iva_n($a['iva'] ?? 0));
        if ($n == 0.0 && $i == 0.0) {
            continue;
        }
        if ($t <= 0 || $t > 50) {
            throw new DomainException('Alícuota no válida.');
        }
        if ($n == 0.0) {
            throw new DomainException('Hay IVA al ' . litoral_iva_tasa_txt($t) . '% sin neto gravado.');
        }
        $calc = round($n * $t / 100, 2);
        if (abs($i - $calc) > max(1.0, $calc * 0.01)) {
            throw new DomainException('El IVA al ' . litoral_iva_tasa_txt($t) . '% no corresponde al neto: debería rondar $ ' . number_format($calc, 2, ',', '.') . '.');
        }
        $tk = litoral_iva_tasa_txt($t);
        $alic[$tk] = ['tasa' => $t, 'neto' => $n + ($alic[$tk]['neto'] ?? 0), 'iva' => $i + ($alic[$tk]['iva'] ?? 0)];
    }
    $m = [];
    foreach (['exento', 'nograv', 'piva', 'pdgr', 'pmun', 'pnac'] as $k) {
        $m[$k] = abs(litoral_iva_n($v[$k] ?? 0));
    }
    $total = round(array_sum($m) + array_sum(array_map(function ($a) { return $a['neto'] + $a['iva']; }, $alic)), 2);
    if ($total == 0.0) {
        throw new DomainException('Cargá al menos un importe.');
    }
    $menos = $old ? $old['ids'] : [];
    if (litoral_ivac_existe($pdo, $tal, $letra, $nroTxt, $cuit, $menos)) {
        throw new DomainException('Ese comprobante del proveedor ya está cargado (' . $tal . ' ' . $nroTxt . ').');
    }

    $mismoImporte = false;
    if ($old) {
        $o = litoral_ivac_r2($old);
        $mismoImporte = abs($o['total'] - $total) < 0.005;
        foreach (['exento', 'nograv', 'piva', 'pdgr', 'pmun', 'pnac'] as $k) {
            $mismoImporte = $mismoImporte && abs($o[$k] - $m[$k]) < 0.005;
        }
        $ka = array_keys($alic);
        $ko = array_keys($o['alic']);
        sort($ka);
        sort($ko);
        $mismoImporte = $mismoImporte && $ka === $ko;
        foreach ($alic as $tk => $a) {
            $mismoImporte = $mismoImporte && isset($o['alic'][$tk]) && abs($o['alic'][$tk]['neto'] - $a['neto']) < 0.005 && abs($o['alic'][$tk]['iva'] - $a['iva']) < 0.005;
        }
        $mismoImporte = $mismoImporte && $old['signo'] === (litoral_ivac_es_nc($pdo, $tal, $letra) ? -1 : 1);
    }
    $sg = litoral_ivac_es_nc($pdo, $tal, $letra) ? -1 : 1;
    $proCod = substr(preg_replace('/\D+/', '', (string)($v['proCod'] ?? '')), 0, 6);
    $cab = ['Tipo' => $tal, 'Letra' => $letra, 'Nro' => $nroTxt, 'Fecha' => $fecha, 'MesLista' => $mes, 'pro_cod' => $proCod, 'Provee' => mb_substr($prov, 0, 60),
        'CIva' => $siv, 'Cuit' => $cuit];

    $pdo->beginTransaction();
    try {
        if ($old && $mismoImporte) {
            $set = implode(', ', array_map(function ($c) { return $c . ' = ?'; }, array_keys($cab)));
            $in = implode(',', array_map('intval', $old['ids']));
            $pdo->prepare("UPDATE IvaComprasDet SET $set WHERE id IN ($in)")->execute(array_values($cab));
            $pdo->prepare("UPDATE IvaComprasDet SET Operacion = ? WHERE id IN ($in) AND Operacion IN ('C', 'G')")->execute([$op]);
            $id = (int)$old['id'];
        } else {
            if ($old) {
                $pdo->exec('DELETE FROM IvaComprasDet WHERE id IN (' . implode(',', array_map('intval', $old['ids'])) . ')');
            }
            $ins = $pdo->prepare('INSERT INTO IvaComprasDet (Tipo, Letra, Operacion, Nro, TasaIva, Fecha, MesLista, pro_cod, Provee, CIva, TDo, Cuit, Total, no_gravadoCod,
                    base_imponible, Tasa, Imp_iva, gravado, art_cod, cod_gasto, regArt_cod, reg_cod, cai)
                OUTPUT INSERTED.id VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 80, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?)');
            $cai = $old ? mb_substr($old['cai'], 0, 14) : '';
            $id = 0;
            $put = function ($oper, $tasa, $tot, $ngc, $base, $iva, $grav, $reg) use ($ins, $cab, $sg, $cai, &$id) {
                $ins->execute([$cab['Tipo'], $cab['Letra'], $oper, $cab['Nro'], $tasa, $cab['Fecha'], $cab['MesLista'], $cab['pro_cod'], $cab['Provee'], $cab['CIva'], $cab['Cuit'],
                    $sg * $tot, $ngc, $sg * $base, litoral_iva_tasa_txt($tasa), $sg * $iva, $sg * $grav, $reg, $cai]);
                $nid = (int)$ins->fetchColumn();
                $ins->closeCursor();
                $id = $id ?: $nid;
            };
            foreach ($alic as $a) {
                $put($op, $a['tasa'], round($a['neto'] + $a['iva'], 2), null, $a['neto'], $a['iva'], $a['neto'], null);
            }
            if ($m['exento'] > 0) {
                $put($op, 0, $m['exento'], null, $m['exento'], 0, 0, null);
            }
            if ($m['nograv'] > 0) {
                $put('N', 0, $m['nograv'], 1, 0, 0, 0, null);
            }
            foreach (['piva' => 'PIVA', 'pdgr' => 'PIBB', 'pmun' => 'RG16', 'pnac' => 'PNAC'] as $k => $reg) {
                if ($m[$k] > 0) {
                    $put('R', 0, $m[$k], null, 0, 0, 0, $reg);
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $id;
}

function litoral_ivac_eliminar(PDO $pdo, $id)
{
    $g = litoral_ivac_grupo($pdo, (int)$id);
    if (!$g) {
        throw new DomainException('Ese comprobante ya no existe.');
    }
    $pdo->exec('DELETE FROM IvaComprasDet WHERE id IN (' . implode(',', array_map('intval', $g['ids'])) . ')');
}

// ---------- Libro ----------

function litoral_ivac_libro(PDO $pdo, array $f)
{
    $per = trim((string)($f['periodo'] ?? ''));
    if (!preg_match('/^(\d{4})-(\d{2})$/', $per, $mm) || (int)$mm[2] < 1 || (int)$mm[2] > 12) {
        throw new DomainException('Elegí el período (mes y año).');
    }
    $cbtes = [];
    $alic = [];
    $cond = [];
    $tipos = [];
    $cb = litoral_ivac_agrupar($pdo, litoral_ivac_per_sql() . ' = ?', [$mm[1] . $mm[2]]);
    usort($cb, function ($a, $b) { return [$a['fecha'], $a['prov'], $a['nro']] <=> [$b['fecha'], $b['prov'], $b['nro']]; });
    foreach ($cb as $c) {
        $c = litoral_ivac_sin_credito($c);
        $s = $c['signo'];
        $x = ['fecha' => $c['fecha'], 'cte' => $c['tal'] . ' ' . str_pad((string)$c['pv'], 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)$c['nro'], 8, '0', STR_PAD_LEFT),
            'tal' => $c['tal'], 'prov' => $c['prov'], 'cond' => $c['sivDes'], 'cuit' => $c['cuit'], 'grav' => 0, 'iva21' => 0, 'iva105' => 0, 'ivaOtro' => 0,
            'nograv' => $s * ($c['nograv'] + $c['exento']), 'piva' => $s * $c['piva'], 'pdgr' => $s * $c['pdgr'], 'pmun' => $s * $c['pmun'], 'otros' => $s * ($c['pnac'] + $c['impint']),
            'total' => $s * $c['total']];
        foreach ($c['alic'] as $tk => $a) {
            $x['grav'] += $s * $a['neto'];
            if (abs($a['tasa'] - 21) < 0.001) {
                $x['iva21'] += $s * $a['iva'];
            } elseif (abs($a['tasa'] - 10.5) < 0.001) {
                $x['iva105'] += $s * $a['iva'];
            } else {
                $x['ivaOtro'] += $s * $a['iva'];
            }
            $alic[$tk] = $alic[$tk] ?? ['tasa' => $a['tasa'], 'neto' => 0, 'iva' => 0];
            $alic[$tk]['neto'] += $s * $a['neto'];
            $alic[$tk]['iva'] += $s * $a['iva'];
        }
        $cbtes[] = $x;
        $ck = $c['sivDes'] ?: 'Sin condición';
        $cond[$ck] = $cond[$ck] ?? ['cond' => $ck, 'neto' => 0, 'iva' => 0, 'total' => 0];
        $cond[$ck]['neto'] += $x['grav'] + $x['nograv'];
        $cond[$ck]['iva'] += $x['iva21'] + $x['iva105'] + $x['ivaOtro'];
        $cond[$ck]['total'] += $x['total'];
        $tipos[$c['tal']] = $tipos[$c['tal']] ?? ['tal' => $c['tal'], 'cant' => 0, 'total' => 0];
        $tipos[$c['tal']]['cant']++;
        $tipos[$c['tal']]['total'] += $x['total'];
    }
    krsort($alic, SORT_NUMERIC);
    ksort($tipos);
    $r2 = function (array $rows) {
        return array_values(array_map(function ($r) {
            foreach ($r as $k => $v) {
                if (is_float($v)) {
                    $r[$k] = round($v, 2);
                }
            }
            return $r;
        }, $rows));
    };
    return ['rows' => $r2($cbtes), 'alic' => $r2($alic), 'cond' => $r2($cond), 'tipos' => $r2($tipos)];
}

function litoral_ivac_ajax(PDO $pdo, $itemId, $ajax, $post, array $body)
{
    if ($itemId === 'iva-compras-abm') {
        if ($ajax === 'lista') {
            litoral_json(['ok' => true, 'rows' => litoral_ivac_lista($pdo, $_GET)]);
        }
        if ($ajax === 'grabar' && $post) {
            $nuevo = ($body['modo'] ?? '') === 'agregar';
            $id = litoral_ivac_grabar($pdo, $body['values'] ?? [], $nuevo);
            litoral_json(['ok' => true, 'id' => $id, 'msg' => $nuevo ? 'Comprobante agregado al IVA Compras.' : 'Comprobante modificado.']);
        }
        if ($ajax === 'eliminar' && $post) {
            litoral_ivac_eliminar($pdo, (int)($body['id'] ?? 0));
            litoral_json(['ok' => true, 'msg' => 'Comprobante quitado del IVA Compras.']);
        }
    }
    if ($itemId === 'iva-compras-libro') {
        if ($ajax === 'datos') {
            litoral_json(['ok' => true] + litoral_ivac_libro($pdo, $_GET));
        }
        if ($ajax === 'hojas' && $post) {
            $h = (int)($body['ultima'] ?? 0);
            if ($h < 1 || $h > 999999) {
                throw new DomainException('Indicá el número de la última hoja usada.');
            }
            litoral_overlay_put('iva_libro', 'compras', ['ult_hoja' => $h, 'periodo' => (string)($body['periodo'] ?? ''), 'usuario' => litoral_usuario(), 'fecha' => date('c')]);
            litoral_json(['ok' => true, 'msg' => 'Última hoja usada: ' . $h . '. El próximo libro arranca en la ' . ($h + 1) . '.', 'prox' => $h + 1]);
        }
    }
}

// ---------- Pantallas ----------

function litoral_sim_ivac_abm(PDO $pdo)
{
    $L = litoral_ivac_listas($pdo);
    echo '<div class="cli-abm lit-iva">';
    echo '<p class="abm-hint">Cada compra grabada desde Compras genera sola su IVA. Acá se cargan a mano comprobantes de proveedores que no pasaron por Compras '
        . '(servicios, gastos) y se corrigen los existentes. Es lo mismo que leen el Libro IVA Compras y el Libro IVA Digital. Las retenciones de órdenes de pago no aparecen: no son compras.</p>';
    echo '<section class="abm-ficha no-print">';
    litoral_cli_sec_open('Buscar');
    echo '<div class="w2"><label for="bDes">Desde</label><input id="bDes" type="date" value="' . date('Y-m-01') . '"></div>';
    echo '<div class="w2"><label for="bHas">Hasta</label><input id="bHas" type="date" value="' . date('Y-m-t') . '"></div>';
    echo '<div class="w5"><label for="bQ">Proveedor, CUIT o número</label><input id="bQ" type="text" maxlength="40" autocomplete="off" placeholder="Vacío = todo el período"></div>';
    echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnBuscar">Buscar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblIva"><thead><tr><th>Fecha</th><th>Período</th><th>Comprobante</th><th>Proveedor</th>'
        . '<th class="num">Neto grav.</th><th class="num">IVA</th><th class="num">Exento / no grav.</th><th class="num">Percep.</th><th class="num">Total</th><th>Origen</th></tr></thead><tbody></tbody>'
        . '<tfoot></tfoot></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="fichaIva">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Comprobante');
    $to = '<option value="">Elegí…</option>';
    foreach ($L['tals'] as $t) {
        $to .= '<option value="' . coscal_h($t['cod']) . '" data-letra="' . coscal_h($t['letra']) . '">' . coscal_h($t['cod'] . ' · ' . $t['des']) . '</option>';
    }
    echo '<div class="w12 cli-err" id="iErr" hidden></div>';
    echo '<div class="w3"><label for="iTal">Tipo <span class="req">*</span></label><select id="iTal">' . $to . '</select></div>';
    echo '<div class="w1"><label for="iLet">Letra</label><input id="iLet" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w1"><label for="iPv">P. venta <span class="req">*</span></label><input id="iPv" type="text" inputmode="numeric" maxlength="5" data-pad="5" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="iNro">Número <span class="req">*</span></label><input id="iNro" type="text" inputmode="numeric" maxlength="8" data-pad="8" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="iFec">Fecha <span class="req">*</span></label><input id="iFec" type="date"></div>';
    echo '<div class="w2"><label for="iMes">Período imputación <span class="req">*</span></label><input id="iMes" type="month"></div>';
    echo '<div class="w1"><label for="iOp">Operación</label><select id="iOp"><option value="C">Compra</option><option value="G">Gasto</option></select></div>';
    $po = '<option value="">Elegí o cargá a mano…</option>';
    foreach ($L['prov'] as $p) {
        $po .= '<option value="' . coscal_h($p['cod']) . '" data-nom="' . coscal_h($p['nom']) . '" data-cuit="' . coscal_h($p['cuit']) . '" data-siv="' . coscal_h($p['siv']) . '">'
            . coscal_h($p['cod'] . ' · ' . $p['nom']) . '</option>';
    }
    echo '<div class="w3"><label for="iPro">Proveedor</label><select id="iPro">' . $po . '</select></div>';
    echo '<div class="w4"><label for="iRaz">Razón social <span class="req">*</span></label><input id="iRaz" type="text" maxlength="60" autocomplete="off"></div>';
    $so = '<option value="">—</option>';
    foreach ($L['siv'] as $s) {
        $so .= '<option value="' . coscal_h($s['cod']) . '">' . coscal_h($s['des']) . '</option>';
    }
    echo '<div class="w2"><label for="iSiv">Condición IVA</label><select id="iSiv">' . $so . '</select></div>';
    echo '<div class="w3"><label for="iCuit">CUIT <span class="req">*</span></label><input id="iCuit" type="text" inputmode="numeric" maxlength="11" autocomplete="off"></div>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Neto gravado e IVA por alícuota');
    foreach (LITORAL_IVAC_TASAS as $i => $t) {
        $tt = str_replace('.', ',', litoral_iva_tasa_txt($t));
        echo '<div class="w2"><label for="aN' . $i . '">Neto ' . $tt . ' %</label><input id="aN' . $i . '" data-tasa="' . $t . '" type="text" inputmode="decimal" class="cli-dec fe-num iva-imp iva-neto" autocomplete="off" placeholder="0,00"></div>';
        echo '<div class="w2"><label for="aI' . $i . '">IVA ' . $tt . ' %</label><input id="aI' . $i . '" type="text" inputmode="decimal" class="cli-dec fe-num iva-imp" autocomplete="off" placeholder="0,00"></div>';    }
    litoral_cli_sec_close();
    litoral_cli_sec_open('Otros importes');
    foreach ([['iEx', 'Exento'], ['iNg', 'No gravado'], ['iPiva', 'Percep. IVA'], ['iPdgr', 'Percep. IIBB'], ['iPmun', 'Percep. municipal'], ['iPnac', 'Otras percep. nac.']] as $c) {
        echo '<div class="w2"><label for="' . $c[0] . '">' . $c[1] . '</label><input id="' . $c[0] . '" type="text" inputmode="decimal" class="cli-dec fe-num iva-imp" autocomplete="off" placeholder="0,00"></div>';
    }
    echo '<div class="w2"><label for="iTot">Total</label><input id="iTot" type="text" class="fe-num" readonly tabindex="-1"></div>';
    echo '<p class="abm-hint w12" id="iOrigen"></p>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnEliminar" disabled>Eliminar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_IVAC = ' . json_encode(['base' => 'dashboardLitoral.php?menu=iva&item=iva-compras-abm&ajax=', 'tasas' => LITORAL_IVAC_TASAS], JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var B = window.LIT_IVAC.base, TASAS = window.LIT_IVAC.tasas;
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
  function mesEs(m) { m = String(m || ''); return m.length === 6 ? m.slice(4) + '/' + m.slice(0, 4) : m; }
  function pad(s, n) { s = String(s || ''); while (s.length < n) s = '0' + s; return s; }
  function getJ(u) { return fetch(u, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function postJ(u, b) { return fetch(u, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(b) }).then(function (r) { return r.json(); }); }
  var ALIC = TASAS.map(function (t, i) { return { tasa: t, n: 'aN' + i, i: 'aI' + i }; });
  var OTROS = ['iEx','iNg','iPiva','iPdgr','iPmun','iPnac'];
  var IMPS = ALIC.reduce(function (a, x) { return a.concat([x.n, x.i]); }, []).concat(OTROS);
  var CAMPOS = ['iTal','iPv','iNro','iFec','iMes','iOp','iPro','iRaz','iSiv','iCuit'].concat(IMPS);
  function esNC() { return /^NC/.test($('iTal').value); }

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
    setModo('');
    pintar();
  }
  function total() {
    var t = IMPS.reduce(function (a, id) { return a + num($(id).value); }, 0);
    $('iTot').value = t ? (esNC() ? '− ' : '') + money(t) : '';
  }
  function percep(r) { return r.piva + r.pdgr + r.pmun + r.pnac; }
  function netoIva(r) { return (r.alic || []).reduce(function (a, x) { a.n += x.neto; a.i += x.iva; return a; }, { n: 0, i: 0 }); }
  function cargar(r) {
    sel = r;
    $('iTal').value = r.tal; $('iLet').value = r.letra; $('iPv').value = pad(r.pv, 5); $('iNro').value = pad(r.nro, 8); $('iFec').value = r.fecha;
    $('iMes').value = r.mes && r.mes.length === 6 ? r.mes.slice(0, 4) + '-' + r.mes.slice(4) : r.fecha.slice(0, 7);
    $('iOp').value = r.op === 'G' ? 'G' : 'C';
    $('iPro').value = r.proCod && $('iPro').querySelector('option[value="' + r.proCod + '"]') ? r.proCod : '';
    $('iRaz').value = r.prov; $('iSiv').value = r.siv; $('iCuit').value = r.cuit;
    IMPS.forEach(function (id) { $(id).value = ''; });
    var sobra = [];
    (r.alic || []).forEach(function (a) {
      var x = ALIC.filter(function (y) { return Math.abs(y.tasa - a.tasa) < 0.001; })[0];
      if (x) { $(x.n).value = fmtIn(a.neto); $(x.i).value = fmtIn(a.iva); } else sobra.push(String(a.tasa).replace('.', ',') + ' %');
    });
    $('iEx').value = fmtIn(r.exento); $('iNg').value = fmtIn(r.nograv); $('iPiva').value = fmtIn(r.piva); $('iPdgr').value = fmtIn(r.pdgr);
    $('iPmun').value = fmtIn(r.pmun); $('iPnac').value = fmtIn(r.pnac);
    total();
    $('iOrigen').textContent = (r.detalle ? 'Viene de Compras (detalle por artículo). Si cambiás solo datos del comprobante se conserva el detalle; si cambiás importes, '
      + 'se reemplaza por un renglón por alícuota. La compra y el stock no se tocan.' : 'Carga manual o resumida.')
      + (sobra.length ? ' Atención: tiene alícuotas que esta pantalla no muestra (' + sobra.join(', ') + '); no lo modifiques acá.' : '');
    setModo('consulta');
    pintar();
  }
  function pintar() {
    var tb = $('tblIva').querySelector('tbody'), t = { n: 0, i: 0, ex: 0, per: 0, tot: 0 };
    tb.innerHTML = rows.length ? rows.map(function (r, i) {
      var s = r.signo, ni = netoIva(r), per = percep(r);
      t.n += s * ni.n; t.i += s * ni.i; t.ex += s * (r.exento + r.nograv); t.per += s * per; t.tot += s * r.total;
      function m(v) { return (s < 0 && v ? '−' : '') + money(v); }
      return '<tr class="iva-row' + (sel && sel.id === r.id ? ' is-sel' : '') + '" tabindex="0" data-i="' + i + '"><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(mesEs(r.mes)) + '</td>'
        + '<td>' + esc(r.tal + ' ' + pad(r.pv, 4) + '-' + pad(r.nro, 8)) + '</td><td>' + esc(r.prov) + '</td><td class="num">' + m(ni.n) + '</td><td class="num">' + m(ni.i)
        + '</td><td class="num">' + m(r.exento + r.nograv) + '</td><td class="num">' + m(per) + '</td><td class="num"><strong>' + m(r.total) + '</strong></td>'
        + '<td>' + (r.detalle ? 'Compras' : 'Manual') + '</td></tr>';
    }).join('') : '<tr><td colspan="10">No hay comprobantes de compra en ese período.</td></tr>';
    $('tblIva').querySelector('tfoot').innerHTML = rows.length ? '<tr><th colspan="4">' + rows.length + ' comprobante(s)</th><th class="num">' + money(t.n) + '</th><th class="num">' + money(t.i)
      + '</th><th class="num">' + money(t.ex) + '</th><th class="num">' + money(t.per) + '</th><th class="num">' + money(t.tot) + '</th><th></th></tr>' : '';
  }
  function buscar(idSel) {
    getJ(B + 'lista&desde=' + encodeURIComponent($('bDes').value) + '&hasta=' + encodeURIComponent($('bHas').value) + '&q=' + encodeURIComponent($('bQ').value.trim())).then(function (d) {
      if (!d.ok) { say(d.error); return; }
      rows = d.rows || [];
      var r = idSel ? rows.filter(function (x) { return x.id === idSel; })[0] : null;
      if (r) cargar(r); else pintar();
    }).catch(function () { say('No se pudo leer IVA Compras.'); });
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
    total();
  });
  $('iPro').addEventListener('change', function () {
    var o = $('iPro').selectedOptions[0];
    if (!o || !o.value) return;
    $('iRaz').value = o.getAttribute('data-nom') || ''; $('iCuit').value = o.getAttribute('data-cuit') || ''; $('iSiv').value = o.getAttribute('data-siv') || '';
  });
  $('iFec').addEventListener('change', function () { if (modo === 'agregar' && $('iFec').value) $('iMes').value = $('iFec').value.slice(0, 7); });
  $('iPv').addEventListener('blur', function () { if ($('iPv').value) $('iPv').value = pad($('iPv').value.replace(/\D/g, ''), 5); });
  $('iNro').addEventListener('blur', function () { if ($('iNro').value) $('iNro').value = pad($('iNro').value.replace(/\D/g, ''), 8); });
  IMPS.forEach(function (id) { $(id).addEventListener('input', function () { $(id).value = $(id).value.replace(/[^\d,.]/g, ''); total(); }); });
  ALIC.forEach(function (x) {
    $(x.n).addEventListener('change', function () { var g = num($(x.n).value); $(x.i).value = g ? money(g * x.tasa / 100) : ''; total(); });
  });

  $('btnAgregar').addEventListener('click', function () {
    limpiar(); setModo('agregar');
    var hoy = new Date().toISOString().slice(0, 10);
    $('iFec').value = hoy; $('iMes').value = hoy.slice(0, 7);
    $('iTal').focus();
  });
  $('btnModificar').addEventListener('click', function () { if (!sel) return; setModo('edicion'); $('iFec').focus(); });
  $('btnCancelar').addEventListener('click', limpiar);
  $('btnEliminar').addEventListener('click', function () {
    if (!sel) return;
    var txt = '¿Quitar del IVA Compras ' + sel.tal + ' ' + pad(sel.pv, 4) + '-' + pad(sel.nro, 8) + ' de ' + sel.prov + '?'
      + (sel.detalle ? '\n\nViene de Compras: la compra, el stock y la cuenta del proveedor quedan; solo deja de figurar en el libro.' : '');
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
    if (!$('iTal').value) fail('iTal', 'Elegí el tipo de comprobante.');
    if (!+$('iPv').value.replace(/\D/g, '')) fail('iPv', 'Cargá el punto de venta.');
    if (!+$('iNro').value.replace(/\D/g, '')) fail('iNro', 'Cargá el número.');
    if (!$('iFec').value) fail('iFec', 'Cargá la fecha.');
    if (!$('iMes').value) fail('iMes', 'Elegí el período de imputación.');
    if (!$('iRaz').value.trim()) fail('iRaz', 'Cargá la razón social.');
    if (!cuitOk($('iCuit').value.replace(/\D/g, ''))) fail('iCuit', 'El CUIT del proveedor no es válido.');
    ALIC.forEach(function (x) {
      var n = Math.abs(num($(x.n).value)), i = Math.abs(num($(x.i).value)), c = Math.round(n * x.tasa) / 100;
      if (i && !n) fail(x.n, 'Hay IVA al ' + String(x.tasa).replace('.', ',') + ' % sin neto.');
      else if (n && Math.abs(i - c) > Math.max(1, c * 0.01)) fail(x.i, 'El IVA al ' + String(x.tasa).replace('.', ',') + ' % debería rondar $ ' + money(c) + '.');
    });
    if (!IMPS.some(function (id) { return num($(id).value) !== 0; })) fail(ALIC[0].n, 'Cargá al menos un importe.');
    if (errores(msgs, bad)) return;
    var v = {
      id: sel ? sel.id : 0, tal: $('iTal').value, pv: $('iPv').value, nro: $('iNro').value, fecha: $('iFec').value, mes: $('iMes').value.replace('-', ''),
      op: $('iOp').value, proCod: $('iPro').value, prov: $('iRaz').value, siv: $('iSiv').value, cuit: $('iCuit').value,
      alic: ALIC.map(function (x) { return { tasa: x.tasa, neto: num($(x.n).value), iva: num($(x.i).value) }; }),
      exento: num($('iEx').value), nograv: num($('iNg').value), piva: num($('iPiva').value), pdgr: num($('iPdgr').value), pmun: num($('iPmun').value), pnac: num($('iPnac').value)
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

function litoral_sim_ivac_libro(PDO $pdo)
{
    $bag = litoral_overlay_bag('iva_libro');
    $prox = (int)($bag['compras']['ult_hoja'] ?? 0) + 1;
    $per = date('Y-m', strtotime('first day of last month'));
    if ((int)$pdo->query("SELECT COUNT(*) FROM IvaComprasDet d WHERE " . litoral_ivac_per_sql() . " = '" . date('Ym') . "'")->fetchColumn() > 0) {
        $per = date('Y-m');
    }
    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">Libro del período de imputación: un renglón por comprobante de proveedor con neto gravado, IVA por alícuota (crédito fiscal), '
        . 'exento / no gravado y percepciones. Facturas B y C van enteras como no gravado (no dan crédito fiscal). Las notas de crédito restan.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w2"><label for="fPer">Período</label><input id="fPer" type="month" value="' . $per . '"></div>';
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
    echo litoral_rpt_head($pdo, 'Libro IVA Compras', 'IVA Compras', '<p id="rptPer"></p><p id="rptEmitido"></p>');
    echo '<style id="ivaPage"></style>';
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div>';
    echo '</article></div>';
    echo '<script>window.LIT_IVACL = ' . json_encode(['base' => 'dashboardLitoral.php?menu=iva&item=iva-compras-libro&ajax=', 'usuario' => litoral_usuario()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_IVACL, B = C.base;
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
    var R = d.rows || [], T = { grav: 0, iva21: 0, iva105: 0, ivaOtro: 0, nograv: 0, piva: 0, pdgr: 0, pmun: 0, otros: 0, total: 0 };
    var otro = R.some(function (r) { return r.ivaOtro; }), ot = R.some(function (r) { return r.otros; });
    var h = '<table class="coscal-rpt-table iva-libro"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Proveedor</th><th>Cond.</th><th>CUIT</th>'
      + '<th class="num">Neto gravado</th><th class="num">IVA 21%</th><th class="num">IVA 10,5%</th>' + (otro ? '<th class="num">IVA otras</th>' : '')
      + '<th class="num">Exento / no grav.</th><th class="num">Perc. IVA</th><th class="num">Perc. IIBB</th><th class="num">Perc. Mun.</th>' + (ot ? '<th class="num">Otros</th>' : '') + '<th class="num">Total</th></tr></thead><tbody>';
    var cols = 12 + (otro ? 1 : 0) + (ot ? 1 : 0);
    if (!R.length) return h + '<tr><td colspan="' + cols + '">No hay comprobantes en el período.</td></tr></tbody></table>';
    R.forEach(function (r) {
      Object.keys(T).forEach(function (k) { T[k] += r[k] || 0; });
      var neg = r.total < 0 ? 'rpt-neg' : '';
      h += '<tr><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td class="rpt-nom">' + esc(r.prov) + '</td><td>' + esc(r.cond) + '</td><td>' + esc(r.cuit) + '</td>'
        + num(neg, m0(r.grav)) + num(neg, m0(r.iva21)) + num(neg, m0(r.iva105)) + (otro ? num(neg, m0(r.ivaOtro)) : '')
        + num(neg, m0(r.nograv)) + num(neg, m0(r.piva)) + num(neg, m0(r.pdgr)) + num(neg, m0(r.pmun)) + (ot ? num(neg, m0(r.otros)) : '') + num(neg, money(r.total)) + '</tr>';
    });
    h += '<tr class="rpt-sum"><td colspan="5">Total del período · ' + R.length + ' comprobante(s)</td>' + num('', money(T.grav)) + num('', money(T.iva21)) + num('', money(T.iva105))
      + (otro ? num('', money(T.ivaOtro)) : '') + num('', money(T.nograv)) + num('', money(T.piva)) + num('', money(T.pdgr)) + num('', money(T.pmun))
      + (ot ? num('', money(T.otros)) : '') + num('', money(T.total)) + '</tr>';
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
      + cuadro('Crédito fiscal por alícuota', '<th>Alícuota</th><th class="num">Neto gravado</th><th class="num">IVA</th>', a || '<tr><td colspan="3">Sin IVA.</td></tr>',
          '<tr class="rpt-sum"><td>Total</td>' + num('', money(ta)) + num('', money(ti)) + '</tr>')
      + cuadro('Por condición del proveedor', '<th>Condición</th><th class="num">Neto + no grav.</th><th class="num">IVA</th><th class="num">Total</th>', c || '<tr><td colspan="4">—</td></tr>',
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
    fetch(B + 'datos&periodo=' + encodeURIComponent(el('fPer').value), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (d) {
        if (!d.ok) { err(d.error || 'Error.'); return; }
        el('rptCuerpo').innerHTML = libro(d) + (el('fResumen').checked ? resumen(d) : '');
        el('rptPer').textContent = 'Período ' + perTxt();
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
    var v = window.prompt('Número de la última hoja que usó el libro de compras (el próximo arranca en la siguiente):', '');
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
