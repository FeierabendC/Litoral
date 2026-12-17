<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_arca.php';
require_once __DIR__ . '/litoral_iva.php';
require_once __DIR__ . '/litoral_pago.php';
require_once __DIR__ . '/litoral_serie.php';
require_once __DIR__ . '/litoral_um2.php';

const LITORAL_FG_DOC_GENERICO = '27000000006';

/**
 * Grabar un tique que la fiscal ya imprimió (pendientes): sin control de stock, crédito ni fecha, porque el comprobante ya existe.
 * Solo lo activa litoral_fis_resolver en el servidor.
 */
function litoral_fg_forzar($on = null)
{
    static $f = false;
    if ($on !== null) {
        $f = (bool)$on;
    }
    return $f;
}

function litoral_fg_r2($n)
{
    return round((float)$n + 0.0, 2);
}

function litoral_fg_num($v)
{
    $s = str_replace(',', '.', trim((string)$v));
    return is_numeric($s) ? (float)$s : 0.0;
}

function litoral_fg_cliente(PDO $pdo, $cod)
{
    $st = $pdo->prepare('SELECT TOP 1 c.cli_RazSoc, c.cli_loc, c.prv_cod, c.cli_direc, c.cli_tel, c.clisiv_cod, c.clitdc_Cod, c.cli_cuit,
            ISNULL(c.credito_max, 0) AS credito_max, ISNULL(c.ven_cod, 0) AS ven_cod, s.ivareceptor, t.fact_elec AS doc_afip, RTRIM(ISNULL(t.tdc_Desc, \'\')) AS doc_nom
        FROM Clientes c
        LEFT JOIN SitIVA s ON CAST(s.siv_Cod AS varchar(5)) = LTRIM(RTRIM(CAST(c.clisiv_cod AS varchar(5))))
        LEFT JOIN TipoDocum t ON t.tdc_Cod = c.clitdc_Cod
        WHERE ' . litoral_cli_cod_expr() . ' = ?');
    $st->execute([(string)$cod]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

function litoral_fg_talonario(PDO $pdo, $cod)
{
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv, RTRIM(pvta_fe) AS pv_fe,
            CAST(cod_tipo_afip AS int) AS afip, RTRIM(tal_caja) AS caja, RTRIM(ISNULL(tal_Signo, '')) AS signo, ISNULL(tal_Fiscal, 0) AS fiscal
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?");
    $st->execute([LITORAL_FE_SUC, (string)$cod]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

/**
 * Compara el último autorizado en ARCA con lo grabado en la base para el talonario.
 * msg = null si se puede facturar; si no, por qué no (faltan comprobantes en la base o la base tiene números que ARCA no autorizó).
 */
function litoral_fg_control_nro(PDO $pdo, array $tal, $arca)
{
    $arca = (int)$arca;
    $st = $pdo->prepare('SELECT tal_ActualNro FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?');
    $st->execute([LITORAL_FE_SUC, $tal['cod']]);
    $local = (int)preg_replace('/\D+/', '', (string)$st->fetchColumn());
    $st->closeCursor();
    $fmt = static function ($n) use ($tal) {
        return $tal['cod'] . ' ' . str_pad((string)(int)$tal['pv_fe'], 5, '0', STR_PAD_LEFT) . '-' . str_pad((string)$n, 8, '0', STR_PAD_LEFT);
    };
    $out = ['arca' => $arca, 'local' => $local, 'prox' => $fmt($arca + 1), 'msg' => null];
    // Homologación: el CUIT de prueba lo comparten otros sistemas, ARCA siempre va adelantado. Se sigue desde su número.
    try {
        $homo = litoral_arca_cred($pdo)['modo'] === 'H';
    } catch (Throwable $e) {
        $homo = false;
    }

    $st = $pdo->prepare('SELECT COUNT(*) AS n, MIN(TRY_CAST(tal_Nro AS bigint)) AS d, MAX(TRY_CAST(tal_Nro AS bigint)) AS h,
            SUM(CASE WHEN TRY_CAST(tal_Nro AS bigint) = ? THEN 1 ELSE 0 END) AS prox
        FROM VentasCab WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND TRY_CAST(tal_Nro AS bigint) > ?');
    $st->execute([$arca + 1, LITORAL_FE_SUC, $tal['cod'], $arca]);
    $ad = $st->fetch();
    $st->closeCursor();
    // En homologación los números de más arriba pueden venir de otro certificado: solo frena si el próximo ya existe.
    if ((int)$ad['n'] > 0 && $homo && (int)$ad['prox'] === 0) {
        $out['aviso'] = 'Homologación: la base tiene ' . (int)$ad['n'] . ' comprobante(s) ' . $tal['cod'] . ' por encima del último de ARCA ('
            . ((int)$ad['n'] === 1 ? $fmt($ad['d']) : 'del ' . $fmt($ad['d']) . ' al ' . $fmt($ad['h']))
            . '), seguramente de otro certificado de prueba. Se sigue desde el número de ARCA.';
    } elseif ((int)$ad['n'] > 0) {
        $out['msg'] = 'La base ya tiene ' . (int)$ad['n'] . ' comprobante(s) ' . $tal['cod'] . ' con número mayor al último que autorizó ARCA ('
            . $fmt($arca) . '): ' . ((int)$ad['n'] === 1 ? $fmt($ad['d']) : 'del ' . $fmt($ad['d']) . ' al ' . $fmt($ad['h']))
            . '. Hay que revisarlos antes de seguir facturando: el próximo número chocaría con ellos.';
        return $out;
    }
    if ($arca > $local) {
        $st = $pdo->prepare('SELECT DISTINCT TRY_CAST(tal_Nro AS bigint) AS n FROM VentasCab
            WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND TRY_CAST(tal_Nro AS bigint) BETWEEN ? AND ?');
        $st->execute([LITORAL_FE_SUC, $tal['cod'], $local + 1, $arca]);
        $hay = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        $falta = [];
        for ($n = $local + 1; $n <= $arca; $n++) {
            if (!isset($hay[$n])) {
                $falta[] = $n;
            }
        }
        if ($falta && $homo) {
            $out['aviso'] = 'Homologación: ARCA va por el ' . $fmt($arca) . ' y la base por el ' . $fmt($local)
                . ' (en prueba la numeración la comparten otros sistemas). Se sigue desde el número de ARCA.';
        } elseif ($falta) {
            $lista = array_map($fmt, array_slice($falta, 0, 10));
            $out['falta'] = $falta;
            $out['msg'] = 'ARCA tiene autorizado hasta el ' . $fmt($arca) . ' pero en la base ' . (count($falta) === 1 ? 'falta el ' : 'faltan ' . count($falta) . ': ')
                . implode(', ', $lista) . (count($falta) > 10 ? '…' : '')
                . '. Cargalos con Facturación › Registrar comprobante (con su CAE) antes de emitir.';
        }
    }
    return $out;
}

// Identificación del receptor para ARCA. El genérico de consumidor final va como "sin identificar" (99 / 0).
// Receptor RI o monotributo (clase A, o C con esas condiciones): ARCA exige C.U.I.T.
function litoral_fg_doc(array $cli, $rec)
{
    $nro = preg_replace('/\D+/', '', (string)$cli['cli_cuit']);
    $tipo = (int)($cli['doc_afip'] ?? 0);
    if (in_array((int)$rec, LITORAL_FE_COND_A, true)) {
        $cond = (int)$rec === 1 ? 'Responsable Inscripto' : 'Monotributista';
        if ((int)$cli['clitdc_Cod'] !== 1) {
            $tdNom = trim((string)($cli['doc_nom'] ?? '')) ?: 'código ' . (int)$cli['clitdc_Cod'];
            throw new DomainException('Cliente ' . $cond . ': el tipo de documento cargado es ' . $tdNom
                . ' y ARCA exige C.U.I.T. Cambialo en Tablas Generales › Clientes.');
        }
        if ($nro === LITORAL_FG_DOC_GENERICO || !litoral_fe_cuit_ok($nro)) {
            throw new DomainException('Cliente ' . $cond . ': el CUIT ' . $nro . ' no es válido (11 dígitos y dígito verificador). Corregilo en Tablas Generales › Clientes.');
        }
        return [80, $nro];
    }
    if ($nro === '' || (int)$nro === 0 || $nro === LITORAL_FG_DOC_GENERICO || $tipo === 0 || $tipo === 99) {
        return [99, '0'];
    }
    if ($tipo === 80 && !litoral_fe_cuit_ok($nro)) {
        throw new DomainException('El CUIT ' . $nro . ' del cliente no es válido (11 dígitos y dígito verificador).');
    }
    return [$tipo, $nro];
}

/**
 * Recalcula la factura en el servidor con las mismas reglas que la pantalla (no se confía en los importes del navegador).
 */
function litoral_fg_calc(PDO $pdo, array $in)
{
    $conf = litoral_fe_conf($pdo);
    $cliCod = trim((string)($in['cli'] ?? ''));
    $fe = litoral_fe_cliente($pdo, $cliCod);
    $cli = litoral_fg_cliente($pdo, $cliCod);
    if (!$cli) {
        throw new DomainException('El código de cliente no existe.');
    }
    $talCod = trim((string)($in['tal'] ?? ''));
    $reg = is_array($in['reg'] ?? null) ? $in['reg'] : null;
    $rt = $reg ? (litoral_reg_tals($pdo)[$talCod] ?? null) : null;
    if ($reg && !$rt) {
        throw new DomainException('El talonario ' . $talCod . ' no se puede registrar.');
    }
    if (!$reg && !in_array($talCod, array_column($fe['tals'], 'cod'), true)) {
        throw new DomainException('Ese comprobante no corresponde a la condición IVA del cliente.');
    }
    $tal = litoral_fg_talonario($pdo, $talCod);
    $remito = $talCod === LITORAL_REM_TAL;
    $presupuesto = $talCod === LITORAL_PRE_TAL;
    $interno = $remito || $presupuesto || in_array($talCod, LITORAL_FE_INTERNOS, true) || ($rt && $rt['interno']);
    $credito = $rt && $rt['credito'];
    if (!$tal) {
        throw new DomainException('El talonario ' . $talCod . ' no existe en la sucursal ' . LITORAL_FE_SUC . '.');
    }
    $regDat = $reg ? litoral_reg_datos($pdo, $rt, $reg) : null;
    if (!$interno && !$reg && ((int)$tal['afip'] <= 0 || trim((string)$tal['pv_fe']) === '')) {
        throw new DomainException('El talonario ' . $talCod . ' no tiene código ARCA o punto de venta electrónico.');
    }
    $ven = litoral_fe_vendedor_grabar($pdo, $conf, $cli['ven_cod'] ?? 0);
    $lista = (int)($in['lista'] ?? 0);
    if (!isset(litoral_fe_listas($pdo)[(string)$lista])) {
        throw new DomainException('Falta la lista de precios.');
    }
    $fecha = (string)($in['fecha'] ?? '');
    $ts = strtotime($fecha);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || $ts === false) {
        throw new DomainException('La fecha no es válida.');
    }
    $dif = (int)round(($ts - strtotime(date('Y-m-d'))) / 86400);
    if ($reg && $dif > 0) {
        throw new DomainException('Un comprobante ya emitido no puede tener fecha posterior a hoy.');
    }
    if (litoral_fe_fiscal() && !$interno && !$reg) {
        if ($dif !== 0 && !litoral_fg_forzar()) {
            throw new DomainException('El tique fiscal sale con la fecha de la impresora: la fecha tiene que ser la de hoy.');
        }
    } elseif (!$interno && !$reg && ($dif < -5 || $dif > 5)) {
        throw new DomainException('ARCA solo acepta facturas de productos con fecha hasta 5 días antes o después de hoy.');
    }

    $g = litoral_fg_num($in['dto'] ?? 0);
    if ($g < 0 || $g >= 100) {
        throw new DomainException('El Dto. general va de 0 a 99,99 %.');
    }
    if (!$reg && $g > $conf['dmax']) {
        throw new DomainException($conf['dmax'] > 0 ? 'El Dto. general no puede ser mayor al ' . $conf['dmax'] . ' %.' : 'Tu usuario no tiene permitido el Dto. general.');
    }
    $dets = is_array($in['dets'] ?? null) ? $in['dets'] : [];
    $rem = ['ids' => [], 'lineas' => []];
    if (!empty($in['rems']) && is_array($in['rems'])) {
        if ($remito || $credito || $presupuesto) {
            throw new DomainException($presupuesto ? 'Un presupuesto no puede incluir remitos.' : ($remito ? 'Un remito no puede incluir otros remitos.' : 'Los remitos se facturan con una factura, no con un comprobante de crédito.'));
        }
        if ($g > 0) {
            throw new DomainException('Con remitos no se aplica Dto. general: los renglones van al precio del remito.');
        }
        $rem = litoral_rem_cargar($pdo, $in['rems'], $cliCod);
    }
    if (!$dets && !$rem['lineas']) {
        throw new DomainException('La factura no tiene renglones.');
    }
    if (count($dets) > 200) {
        throw new DomainException('Demasiados renglones.');
    }

    $lineas = [];
    $porT = [];
    $total = 0.0;
    $descGral = 0.0;
    $necesita = [];
    $serComp = [];
    $pres = [];
    $avisos = [];
    foreach ($dets as $i => $d) {
        $n = $i + 1;
        $preId = (int)($d['pre'] ?? 0);
        $art = litoral_fe_art($pdo, (string)($d['codigo'] ?? ''), $lista, $conf, (bool)$reg);
        $cant = litoral_fg_num($d['cant'] ?? 0);
        $bon = litoral_fg_num($d['bonif'] ?? 0);
        $base = litoral_fg_r2(litoral_fg_num($d['pu'] ?? 0));
        $um2 = (int)($d['um'] ?? 1) === 2;
        if ($um2 && empty($art['um2'])) {
            throw new DomainException('Renglón ' . $n . ' (' . $art['codigo'] . '): el artículo no tiene 2da unidad de medida (Artículos / Parámetros generales).');
        }
        $eq = $um2 ? (float)$art['um2']['eq'] : 1.0;
        $precioL = $um2 ? (float)$art['um2']['precio'] : (float)$art['precio'];
        $decU = $um2 ? (int)$conf['dec_um2'] : (int)$conf['dec_um1'];
        if ($cant <= 0) {
            throw new DomainException('Renglón ' . $n . ': la cantidad tiene que ser mayor a cero.');
        }
        if (abs(round($cant, $decU) - $cant) > 0.0000001) {
            throw new DomainException('Renglón ' . $n . ' (' . $art['codigo'] . '): la cantidad ' . ($um2 ? 'en 2da unidad ' : '') . 'admite ' . ($decU ? 'hasta ' . $decU . ' decimales' : 'solo enteros') . ' (Parámetros generales).');
        }
        $extra = litoral_fe_extra($conf, $d['extra'] ?? '', $art['kit'], $n);
        if ($bon < 0 || $bon >= 100) {
            throw new DomainException('Renglón ' . $n . ': la bonificación va de 0 a 99,99 %.');
        }
        if (!$reg && $bon > $conf['dumax']) {
            throw new DomainException('Renglón ' . $n . ': ' . ($conf['dumax'] > 0 ? 'la bonificación no puede ser mayor al ' . $conf['dumax'] . ' %.' : 'tu usuario no tiene permitida la bonificación por renglón.'));
        }
        if ($bon > 0 && $g > 0) {
            throw new DomainException('Solo se admite un tipo de descuento por factura.');
        }
        if ($base <= 0) {
            throw new DomainException('Renglón ' . $n . ': el precio tiene que ser mayor a cero.');
        }
        $preciosPre = null;
        if ($preId > 0) {
            if ($presupuesto || $remito) {
                throw new DomainException('Un presupuesto o un remito no puede traer renglones de otro presupuesto.');
            }
            $preciosPre = litoral_pre_precios($pdo, $preId, $cliCod, $art['codigo']);
            if ($preciosPre === null) {
                throw new DomainException('Renglón ' . $n . ': el presupuesto ya fue facturado, está anulado o no es de este cliente.');
            }
            if (!$preciosPre) {
                throw new DomainException('Renglón ' . $n . ' (' . $art['codigo'] . '): no está en ese presupuesto.');
            }
            $pres[$preId] = $preId;
        }
        if (!$reg && $conf['mod_precio'] && empty($art['comodin']) && $base < $precioL) {
            throw new DomainException('Renglón ' . $n . ' (' . $art['codigo'] . '): el precio no puede ser menor al de lista (' . number_format($precioL, 2, ',', '.') . ').');
        }
        $nomLin = $art['nombre'];
        if ($preciosPre && empty($art['comodin'])) {
            $igual = false;
            foreach ($preciosPre as $pp) {
                if (abs($base - $pp) < 0.02) {
                    $igual = true;
                    break;
                }
            }
            if (!$igual) {
                $viejos = array_map(static function ($pp) {
                    return number_format($pp, 2, ',', '.');
                }, $preciosPre);
                $avisos[] = $art['codigo'] . ': en el presupuesto $ ' . implode(' / ', $viejos)
                    . ' y se factura a $ ' . number_format($base, 2, ',', '.') . ' (precio de hoy).';
            }
        }
        if (!empty($art['comodin'])) {
            $nomLin = trim(preg_replace('/\s+/u', ' ', (string)($d['nombre'] ?? '')));
            if ($nomLin === '') {
                throw new DomainException('Renglón ' . $n . ': el comodín necesita una descripción.');
            }
            if (mb_strlen($nomLin) > 50) {
                throw new DomainException('Renglón ' . $n . ': la descripción del comodín no puede pasar los 50 caracteres.');
            }
        }
        $pu = $bon > 0 ? litoral_fg_r2($base * (1 - $bon / 100)) : $base;
        $puSinG = $pu;
        if ($g > 0) {
            $pu = litoral_fg_r2($pu * (1 - $g / 100));
        }
        $tot = litoral_fg_r2($pu * $cant);
        $total += $tot;
        if ($g > 0) {
            $descGral += litoral_fg_r2($puSinG * $cant) - $tot;
        }
        foreach ($art['partes'] as $p) {
            $k = (string)$p['t'];
            $porT[$k] = ($porT[$k] ?? 0) + $tot * $p['p'];
        }
        if (!$presupuesto && empty($art['comodin'])) {
            $necesita[$art['codigo']] = ($necesita[$art['codigo']] ?? ['cant' => 0, 'ctrl' => $art['stock'] !== null, 'nom' => $art['nombre'], 'comps' => $art['kit'] ? $art['comps'] : []]);
            $necesita[$art['codigo']]['cant'] += $cant * $eq;
        }
        $series = (!$presupuesto && empty($art['comodin'])) ? litoral_serie_check($pdo, $art['codigo'], $cant, $d['series'] ?? [], 'renglón ' . $n) : [];
        if (!$presupuesto) {
            litoral_serie_acumular($necesita, $art['codigo'], $series);
        }
        $compSer = (!$presupuesto && $art['kit']) ? litoral_serie_check_kit($pdo, $art['comps'], $cant, $d['compSer'] ?? [], 'kit ' . $art['codigo'] . ', renglón ' . $n) : [];
        if (!$presupuesto) {
            foreach ($compSer as $cc => $l) {
                litoral_serie_acumular($serComp, $cc, $l);
            }
        }
        $t = count($art['partes']) === 1 ? (float)$art['partes'][0]['t'] : 0.0;
        $lineas[] = [
            'codigo' => $art['codigo'],
            'nombre' => mb_substr($nomLin, 0, 50),
            'umed' => substr((string)($um2 ? $art['um2']['umed'] : $art['umed']), 0, 6),
            'cant' => $cant,
            'eq' => $eq,
            'pu' => $pu,
            'total' => $tot,
            'tasa' => $t,
            'p_descu' => $bon > 0 ? $bon : $g,
            'i_descu' => max(0, litoral_fg_r2($precioL * $cant - $tot)),
            'kit' => $art['kit'],
            'comps' => $art['kit'] ? $art['comps'] : [],
            'extra' => $extra,
            'mixta' => count($art['partes']) > 1,
            'partes' => $art['partes'],
            'lista' => $precioL,
            'series' => $series,
            'compSer' => $compSer,
        ];
    }
    foreach ($serComp as $cc => $x) {
        $rep = array_intersect($x['series'], $necesita[$cc]['series'] ?? []);
        if ($rep) {
            throw new DomainException('La serie ' . reset($rep) . ' de ' . $cc . ' está en un renglón suelto y en un kit.');
        }
    }
    if (!$presupuesto && !litoral_fg_forzar()) {
        litoral_serie_validar_venta($pdo, $necesita, $credito, LITORAL_FE_SUC);
        litoral_serie_validar_venta($pdo, $serComp, $credito, LITORAL_FE_SUC);
    }
    // Renglones de remitos: precio del remito y sin stock (el remito ya lo descontó).
    foreach ($rem['lineas'] as $l) {
        $total += $l['total'];
        foreach ($l['partes'] as $p) {
            $k = (string)$p['t'];
            $porT[$k] = ($porT[$k] ?? 0) + $l['total'] * $p['p'];
        }
        $lineas[] = [
            'codigo' => $l['codigo'],
            'nombre' => mb_substr($l['nombre'], 0, 50),
            'umed' => substr((string)$l['umed'], 0, 6),
            'cant' => $l['cant'],
            'eq' => $l['eq'] ?? 1.0,
            'pu' => $l['pu'],
            'total' => $l['total'],
            'tasa' => count($l['partes']) === 1 ? (float)$l['partes'][0]['t'] : 0.0,
            'p_descu' => 0,
            'i_descu' => 0,
            'kit' => $l['kit'],
            'comps' => $l['comps'],
            'mixta' => count($l['partes']) > 1,
            'partes' => $l['partes'],
            'lista' => 0.0,
        ];
    }
    $total = litoral_fg_r2($total);
    if ($total <= 0) {
        throw new DomainException('El total tiene que ser mayor a cero.');
    }

    if ($conf['cont_stock'] && !$credito && !$presupuesto && !litoral_fg_forzar()) {
        $faltan = [];
        foreach ($necesita as $cod => $x) {
            if (!$x['ctrl']) {
                continue;
            }
            $s = litoral_stock_get($pdo, $cod, LITORAL_FE_SUC);
            $hay = $s ? $s['actual'] : 0.0;
            if ($x['cant'] > $hay + 0.000001) {
                $faltan[] = $cod . ' ' . $x['nom'] . ' (hay ' . litoral_num_corto($hay) . ($x['comps'] ? ' armados' : '') . ', hacen falta ' . litoral_num_corto($x['cant']) . ')';
            }
        }
        if ($faltan) {
            throw new DomainException('No hay stock suficiente: ' . implode(' · ', $faltan));
        }
    }

    $sinIva = $tal['letra'] === 'C' || $interno;
    $percCfg = $interno ? null : litoral_perc_cfg($pdo, $cliCod, (int)$tal['fiscal'] === 1);
    $res = litoral_fg_resumen($lineas, $sinIva, $percCfg);
    $totalBase = $res['total'];
    $pago = litoral_pago_leer($pdo, $in['pago'] ?? null, $totalBase, [
        'sinCobro' => $remito || $presupuesto, 'sinRecargo' => (bool)$reg, 'soloEfeCta' => $credito, 'soloEfe' => $interno && !$remito && !$presupuesto && !$credito && !(PHP_SAPI === 'cli' && defined('LITORAL_PRUEBA_PED_MEDIOS')), 'forzar' => litoral_fg_forzar(),
    ]);
    // Recargo de tarjeta como el Visual (aplicar_coeficiente): sube los precios de los renglones y se recalculan IVA y percepciones.
    if ($pago['interes'] > 0) {
        $coef = ($res['totalItems'] + $pago['interes']) / $res['totalItems'];
        foreach ($lineas as &$l) {
            $l['pu'] = litoral_fg_r2($l['pu'] * $coef);
            $l['total'] = litoral_fg_r2($l['pu'] * $l['cant']);
            $l['i_descu'] = $l['lista'] > 0 ? max(0, litoral_fg_r2($l['lista'] * $l['cant'] - $l['total'])) : 0;
        }
        unset($l);
        $res = litoral_fg_resumen($lineas, $sinIva, $percCfg);
        litoral_pago_recargo($pago, $res['total'] - $totalBase);
    }
    ['iva' => $iva, 'neto' => $neto, 'exento' => $exento, 'perc' => $perc, 'percDgr' => $percDgr, 'percMun' => $percMun,
        'totalItems' => $totalItems, 'total' => $total] = $res;
    $efe = $pago['efectivo'];
    $cta = $pago['ctacte'];
    $dias = $pago['dias'];
    if ($cta > 0 && !$credito && !litoral_fg_forzar() && $fe['saldo'] + $cta > (float)$cli['credito_max'] + 0.005) {
        throw new DomainException('Se supera el crédito máximo del cliente (' . number_format((float)$cli['credito_max'], 2, ',', '.')
            . '; saldo actual ' . number_format($fe['saldo'], 2, ',', '.') . '). Se cambia en la ficha del cliente.');
    }

    if ($interno) {
        $doc = [99, '0'];
        $condIva = 0;
    } else {
        if (!$reg && $fe['ivaError'] !== '') {
            throw new DomainException($fe['ivaError']);
        }
        $condIva = (int)$fe['rec'];
        if ($reg && $tal['letra'] === 'A' && !in_array($condIva, LITORAL_FE_COND_A, true)) {
            throw new DomainException('Un comprobante A solo puede ser de un cliente Responsable Inscripto o monotributista (el cliente es ' . $fe['iva_nom'] . ').');
        }
        $doc = litoral_fg_doc($cli, $condIva);
        if ($doc[0] === 99) {
            $min = (float)($pdo->query('SELECT TOP 1 ISNULL(min_sin_iden_afip, 0) FROM retenciones')->fetchColumn() ?: 0);
            if ($min > 0 && $total >= $min) {
                throw new DomainException('El total supera ' . number_format($min, 2, ',', '.') . ': hay que identificar al cliente (CUIT o DNI).');
            }
        }
    }

    return [
        'conf' => $conf,
        'cliCod' => (int)$cliCod,
        'cli' => $cli,
        'tal' => $tal,
        'ven' => $ven,
        'lista' => $lista,
        'fecha' => $fecha,
        'g' => $g,
        'descGral' => litoral_fg_r2($descGral),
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
        'dias' => $dias,
        'tarjeta' => litoral_pago_tarjeta($pago),
        'cheques' => $pago['chequesT'],
        'transf' => $pago['transfT'],
        'otros' => $pago['otros'],
        'intTarjeta' => $pago['recargo'],
        'totalBase' => $totalBase,
        'pago' => $pago,
        'doc' => $doc,
        'condIva' => $condIva,
        'interno' => $interno,
        'remito' => $remito,
        'presupuesto' => $presupuesto,
        'pres' => array_values($pres),
        'avisos' => $avisos,
        'rems' => $rem['ids'],
        'nc' => null,
        'credito' => $credito,
        'reg' => $regDat,
    ];
}

/** Totales de los renglones: neto/IVA por alícuota, percepciones y total. */
function litoral_fg_resumen(array $lineas, $sinIva, $percCfg)
{
    $porT = [];
    $total = 0.0;
    foreach ($lineas as $l) {
        $total += $l['total'];
        foreach ($l['partes'] as $p) {
            $k = (string)$p['t'];
            $porT[$k] = ($porT[$k] ?? 0) + $l['total'] * $p['p'];
        }
    }
    $total = litoral_fg_r2($total);
    $n = litoral_fg_netos($porT, $total, $sinIva);
    $perc = $percCfg === null ? [] : litoral_perc_calc($percCfg, $n['netoPerc']);
    $dgr = $mun = 0.0;
    foreach ($perc as $p) {
        if ($p['tipo'] === 'dgr') {
            $dgr += $p['importe'];
        } else {
            $mun += $p['importe'];
        }
    }
    return $n + ['perc' => $perc, 'percDgr' => litoral_fg_r2($dgr), 'percMun' => litoral_fg_r2($mun), 'totalItems' => $total,
        'total' => litoral_fg_r2($total + $dgr + $mun)];
}

/**
 * Neto/IVA por alícuota (A/B; C e internos: todo neto) y neto gravado sin IVA para percepciones
 * (en C también se saca el IVA contenido, como el Visual).
 */
function litoral_fg_netos(array $porT, $total, $sinIva)
{
    $iva = [];
    $neto = 0.0;
    $exento = 0.0;
    $netoPerc = 0.0;
    if ($sinIva) {
        $neto = $total;
        foreach ($porT as $k => $f) {
            if ((float)$k > 0) {
                $netoPerc += $f / (1 + (float)$k / 100);
            }
        }
    } else {
        krsort($porT, SORT_NUMERIC);
        $acum = 0.0;
        $keys = array_keys($porT);
        foreach ($keys as $idx => $k) {
            $f = $idx === count($keys) - 1 ? litoral_fg_r2($total - $acum) : litoral_fg_r2($porT[$k]);
            $acum += $f;
            $t = (float)$k;
            if ($t <= 0) {
                $exento += $f;
                continue;
            }
            $b = litoral_fg_r2($f / (1 + $t / 100));
            $iva[] = ['tasa' => $t, 'base' => $b, 'importe' => litoral_fg_r2($f - $b)];
            $neto += $b;
        }
        $neto = litoral_fg_r2($neto);
        $exento = litoral_fg_r2($exento);
        $netoPerc = $neto;
    }
    return ['iva' => $iva, 'neto' => $neto, 'exento' => $exento, 'netoPerc' => litoral_fg_r2($netoPerc)];
}

function litoral_fg_log(array $row)
{
    @file_put_contents(litoral_data_dir() . DIRECTORY_SEPARATOR . 'litoral_fe_cae.log', json_encode($row + ['ts' => date('c'), 'usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/**
 * Graba la factura y pide el CAE dentro de la misma transacción: si ARCA rechaza, no queda nada grabado.
 * $fis (solo desde litoral_fis.php, nunca del navegador): tique que la impresora fiscal ya imprimió, con su número y punto de venta;
 * no va a ARCA y no controla stock (el comprobante ya existe).
 * @return array{id:int,nro:string,cae:string,vto:string,obs:string[]}
 */
function litoral_fg_grabar(PDO $pdo, array $in, ?array $fis = null)
{
    $f = !empty($in['nc']) ? litoral_nc_calc($pdo, $in) : litoral_fg_calc($pdo, $in);
    $nc = $f['nc'] ?? null;
    $tal = $f['tal'];
    $cli = $f['cli'];
    $usu = litoral_usuario();
    $interno = $f['interno'];
    $reg = $f['reg'] ?? null;
    if ($fis && ($interno || $reg)) {
        throw new LogicException('Un comprobante interno o registrado no sale por la impresora fiscal.');
    }
    if (!$fis && function_exists('litoral_cj_exigir_venta')) {
        litoral_cj_exigir_venta($pdo, $tal);
    }
    $cred = $nc || !empty($f['credito']);
    $tipoAfip = $interno ? 0 : (int)$tal['afip'];
    $pvFe = $interno ? 0 : ($fis ? (int)$fis['pv'] : (int)$tal['pv_fe']);
    if ($fis) {
        $tal['pv'] = str_pad((string)$pvFe, 4, '0', STR_PAD_LEFT);
    } elseif (!$interno && !$reg) {
        litoral_arca_ta($pdo);
    }

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 20000; SELECT @r");
        $lock->execute([$interno || $reg || $fis ? 'litoral_int_' . $tal['cod'] : 'litoral_fe_' . $pvFe . '_' . $tipoAfip]);
        $lr = (int)$lock->fetchColumn();
        $lock->closeCursor();
        if ($lr < 0) {
            throw new DomainException('Hay otro comprobante grabándose en este talonario. Probá de nuevo en unos segundos.');
        }
        if ($fis) {
            $nroInt = (int)$fis['nro'];
            if ($nroInt < 1 || $nroInt > 99999999) {
                throw new RuntimeException('La impresora devolvió un número de comprobante no válido.');
            }
            $ya = $pdo->prepare('SELECT TOP 1 id, total FROM VentasCab WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND RTRIM(tal_PVta) = ? AND RTRIM(tal_Nro) = ?');
            $ya->execute([LITORAL_FE_SUC, $tal['cod'], $tal['pv'], str_pad((string)$nroInt, 8, '0', STR_PAD_LEFT)]);
            $yaRow = $ya->fetch();
            $ya->closeCursor();
            if ($yaRow) {
                if (abs((float)$yaRow['total'] - $f['total']) > 0.01) {
                    throw new DomainException('La base ya tiene el ' . $tal['cod'] . ' ' . $tal['pv'] . '-' . str_pad((string)$nroInt, 8, '0', STR_PAD_LEFT)
                        . ' con otro importe. Revisalo en Ver facturas emitidas antes de seguir.');
                }
                $pdo->commit();
                return ['id' => (int)$yaRow['id'], 'nro' => $tal['letra'] . $tal['pv'] . '-' . str_pad((string)$nroInt, 8, '0', STR_PAD_LEFT), 'nroFe' => '',
                    'cae' => '', 'vto' => '', 'obs' => [], 'total' => $f['total'], 'interno' => false, 'fiscal' => true, 'existia' => true, 'rems' => 0];
            }
        } elseif ($reg) {
            litoral_reg_libre($pdo, $tal['cod'], $reg['nro']);
            $nroInt = $reg['nro'];
        } elseif ($interno) {
            $st = $pdo->prepare('SELECT tal_ActualNro FROM Talonarios WITH (UPDLOCK) WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?');
            $st->execute([LITORAL_FE_SUC, $tal['cod']]);
            $nroInt = (int)preg_replace('/\D+/', '', (string)$st->fetchColumn()) + 1;
            $st->closeCursor();
        } else {
            $nroInt = litoral_arca_ultimo($pdo, $pvFe, $tipoAfip) + 1;
            $ctl = litoral_fg_control_nro($pdo, $tal, $nroInt - 1);
            if ($ctl['msg'] !== null) {
                throw new DomainException('No se pidió el CAE. ' . $ctl['msg']);
            }
        }
        $nro = str_pad((string)$nroInt, 8, '0', STR_PAD_LEFT);
        $nroCte = $tal['letra'] . $tal['pv'] . '-' . $nro;

        $iva21 = $iva105 = $neto21 = $neto105 = 0.0;
        foreach ($f['iva'] as $a) {
            if (abs($a['tasa'] - 10.5) < 0.001) {
                $neto105 += $a['base'];
                $iva105 += $a['importe'];
            } else {
                $neto21 += $a['base'];
                $iva21 += $a['importe'];
            }
        }
        if ($tal['letra'] === 'C' || $interno) {
            $neto21 = $f['totalItems'];
        }

        $st = $pdo->prepare('INSERT INTO VentasCab (emp_cod, suc_cod, ven_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, cli_cod, cli_razsoc, cli_loc, prv_codigo,
                cli_direc, cli_tel, clisiv_cod, clitdc_Cod, cli_cuit, fecha, subtotal, subtotal1, exento, pdescuento, descuento,
                perc_dgr, perc_mun, iva, iva1, total, efectivo, cheques, otros, ncredito, tarjeta, ctacte, lista, CAE, CAE_Vto, cod_afip, cod_barra,
                facturado, usuario, dias_val, int_tarjeta, tal_cod_anu, nro_anu, cuit_anu)
            OUTPUT INSERTED.id
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'\', 0, ?, 0, ?, ?, ?, ?)');
        $st->execute([
            LITORAL_PAR_EMP, LITORAL_FE_SUC, $f['ven'], $tal['cod'], $tal['letra'], $tal['pv'], $nro, $f['cliCod'],
            mb_substr(litoral_tab_str($cli['cli_RazSoc']), 0, 50), (int)($cli['cli_loc'] ?? 0), substr(litoral_cli_id($cli['prv_cod'] ?? ''), 0, 3) ?: '0',
            mb_substr(litoral_tab_str($cli['cli_direc'] ?? ''), 0, 50), mb_substr(litoral_tab_str($cli['cli_tel'] ?? ''), 0, 30),
            substr(litoral_cli_id($cli['clisiv_cod']), 0, 1), (int)($cli['clitdc_Cod'] ?? 0), substr(preg_replace('/\D+/', '', (string)$cli['cli_cuit']), 0, 16),
            $f['fecha'], litoral_fg_r2($neto21), litoral_fg_r2($neto105), $f['exento'], $f['g'], $f['descGral'],
            $f['percDgr'], $f['percMun'], litoral_fg_r2($iva21), litoral_fg_r2($iva105), $f['total'], $f['efectivo'],
            $f['cheques'], $f['otros'], $f['transf'], $f['tarjeta'], $f['ctacte'], $f['lista'],
            $reg ? $reg['cae'] : '', $reg && $reg['vto'] !== '' ? $reg['vto'] : null,
            $interno ? '0' : str_pad((string)$tipoAfip, 3, '0', STR_PAD_LEFT), $usu, $f['intTarjeta'],
            $nc ? $nc['talAnu'] : '', $nc ? $nc['nroAnu'] : '', $nc ? $nc['cuitAnu'] : '',
        ]);
        $id = (int)$st->fetchColumn();
        $st->closeCursor();
        if ($id <= 0) {
            throw new RuntimeException('No se obtuvo el id de la factura.');
        }

        $det = $pdo->prepare('INSERT INTO VentasDet (id_ped, art_cod, art_des, cant, umed, punit, unitiva, total, tasa_iva, imp_iva, p_descu, i_descu, nogravado, desc_extra)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)');
        foreach ($f['lineas'] as $l) {
            $discrimina = $tal['letra'] !== 'C' && !$interno && $l['tasa'] > 0;
            $ivaU = $discrimina ? litoral_fg_r2($l['pu'] - $l['pu'] / (1 + $l['tasa'] / 100)) : 0;
            $ivaT = $discrimina ? litoral_fg_r2($l['total'] - $l['total'] / (1 + $l['tasa'] / 100)) : 0;
            $det->execute([$id, $l['codigo'], $l['nombre'], $l['cant'], $l['umed'], $l['pu'], $ivaU, $l['total'], $l['tasa'], $ivaT,
                $l['p_descu'], $l['i_descu'], $l['kit'] ? 'kitcab' : (string)($l['extra'] ?? '')]);
            litoral_um2_det_guardar($pdo, $id, $l['eq'] ?? 1.0);
            // Igual que el Visual: componentes a precio 0 con desc_extra 'kit' (no suman importes).
            foreach ($l['comps'] as $c) {
                $det->execute([$id, $c['codigo'], mb_substr($c['nombre'], 0, 50), $c['cant'] * $l['cant'], substr((string)$c['umed'], 0, 6), 0, 0, 0, 0, 0, 0, 0, 'kit']);
            }
        }
        if (!$interno) {
            litoral_iva_desde_pedido($pdo, $id);
        }

        $mov = $pdo->prepare('INSERT INTO mov_stock (suc_cod, art_cod, fecha, tal_Cod, tal_nro, nombre, pro_cod, ingresos, egresos, umed, usuario, id_ingreso, id_egreso, cli_cod, ven_cod)
            VALUES (?, ?, ?, ?, ?, ?, ISNULL((SELECT TOP 1 CodP FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?), 0), ?, ?, ?, ?, ?, ?, ?, ?)');
        $upd = $pdo->prepare('UPDATE stock_art SET stock_actual = stock_actual - ?, fecha_mod = GETDATE(), usuario = ? WHERE suc_cod = ? AND art_cod = ?');
        $updComp = $pdo->prepare('UPDATE stock_art SET stock_comp = stock_comp - ?, fecha_mod = GETDATE(), usuario = ? WHERE suc_cod = ? AND art_cod = ?');
        // NC: la mercadería vuelve (kits: vuelve el kit armado y el comprometido de los componentes).
        $sg = $cred ? -1 : 1;
        foreach ($f['necesita'] as $cod => $x) {
            $cod = (string)$cod;
            litoral_stock_row($pdo, $cod, LITORAL_FE_SUC);
            if (!$cred && !$fis && $f['conf']['cont_stock'] && $x['ctrl']) {
                $s = litoral_stock_get($pdo, $cod, LITORAL_FE_SUC, true);
                if (($s ? $s['actual'] : 0) < $x['cant'] - 0.000001) {
                    throw new DomainException('No hay stock suficiente de ' . $cod . ' ' . $x['nom'] . ' (se vendió mientras armabas la factura).');
                }
            }
            $upd->execute([$sg * $x['cant'], $usu, LITORAL_FE_SUC, $cod]);
            $mov->execute([LITORAL_FE_SUC, $cod, $f['fecha'], $tal['cod'], $nroCte, mb_substr(litoral_tab_str($cli['cli_RazSoc']), 0, 50), $cod,
                $cred ? $x['cant'] : 0, $cred ? 0 : $x['cant'], litoral_stm_umed($pdo, $cod), $usu, $cred ? $id : 0, $cred ? 0 : $id, $f['cliCod'], $f['ven']]);
            foreach ($x['comps'] as $c) {
                litoral_stock_row($pdo, $c['codigo'], LITORAL_FE_SUC);
                $updComp->execute([$sg * $c['cant'] * $x['cant'], $usu, LITORAL_FE_SUC, $c['codigo']]);
            }
            if (!empty($x['series'])) {
                $ref = ['origen' => 'VTA', 'id' => $id, 'cte' => $tal['cod'] . ' ' . $nroCte, 'quien' => litoral_tab_str($cli['cli_RazSoc'])];
                if ($cred) {
                    litoral_serie_ingresar($pdo, $cod, LITORAL_FE_SUC, $x['series'], $ref, litoral_fg_forzar());
                } else {
                    litoral_serie_egresar($pdo, $cod, LITORAL_FE_SUC, $x['series'], $ref, litoral_fg_forzar());
                }
            }
        }
        // Componentes de kits con serie: las unidades ya estaban comprometidas; acá sale (o vuelve) la serie puntual.
        foreach ($f['serComp'] ?? [] as $cc => $x) {
            $ref = ['origen' => 'VTA', 'id' => $id, 'cte' => $tal['cod'] . ' ' . $nroCte, 'quien' => litoral_tab_str($cli['cli_RazSoc'])];
            if ($cred) {
                litoral_serie_ingresar($pdo, (string)$cc, LITORAL_FE_SUC, $x['series'], $ref, litoral_fg_forzar());
            } else {
                litoral_serie_egresar($pdo, (string)$cc, LITORAL_FE_SUC, $x['series'], $ref, litoral_fg_forzar());
            }
        }

        $cjNum = 0;
        if ((int)$tal['caja'] === 2 || (int)$tal['caja'] === 1) {
            $cj = function_exists('litoral_caja_para_venta') ? litoral_caja_para_venta($pdo, $f['fecha']) : ['nom' => '', 'num' => 0, 'turno' => 0];
            $cjNom = $cj['nom'] !== '' ? $cj['nom'] : null;
            $cjNum = (int)$cj['num'];
            $cjTur = (int)$cj['turno'];
            // caja.otros = transferencias y caja.ncredito = medio Otros (VentasCab los tiene al revés, como el Visual).
            $sgc = (int)$tal['caja'] === 2 ? -1 : 1;
            $pdo->prepare('INSERT INTO caja (fecha, sucu, conc_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle, num_caja, nom_caja, ingresos, egresos, efectivo, cheques, otros, ncredito,
                    ctacte, tarjeta, total, id_pedido, usuario, hora, descto, turno)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, GETDATE(), ?, ?)')
                ->execute([$f['fecha'], LITORAL_FE_SUC, $sgc < 0 ? 98 : 2, $tal['cod'], $tal['letra'], $tal['pv'], $nro, mb_substr(litoral_tab_str($cli['cli_RazSoc']), 0, 250),
                    $cjNum, $cjNom, $sgc * $f['total'], $sgc * $f['efectivo'], $sgc * $f['cheques'], $sgc * $f['transf'], $sgc * $f['otros'],
                    $sgc * $f['ctacte'], $sgc * $f['tarjeta'], $sgc * $f['total'], $id, $usu, $sgc < 0 ? 0 : $f['g'], $cjTur]);
        }
        if (!empty($f['pago'])) {
            litoral_pago_grabar($pdo, $id, $f['pago'], ['fecha' => $f['fecha'], 'nroFc' => $nroCte, 'cli' => $f['cliCod'],
                'cliNom' => litoral_tab_str($cli['cli_RazSoc']), 'caja' => $cjNum]);
        }
        if ($nc && !empty($nc['revertir'])) {
            litoral_pago_revertir($pdo, $nc['id'], $nc['rv']);
        }

        if ($f['ctacte'] > 0) {
            $vto = $f['dias'] > 0 ? date('Y-m-d', strtotime($f['fecha'] . ' +' . $f['dias'] . ' days')) : null;
            // NC: haber a favor del cliente, pendiente de imputar (falta_aplicar), como el Visual.
            $pdo->prepare('INSERT INTO ctacte (ccemp_codigo, cccvt_Id, cccli_Cod, cccvttal_Cod, cccvt_Letra, cccvt_pvta, cccvt_Nro, Fecha, FVto, Cuota, IDebe,
                    Pagos, ISaldo, IHaber, Afectado, ult_pago, falta_aplicar, sucu, id_fact)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'0\', ?, 0, ?, ?, 0, 0, ?, ?, ?)')
                ->execute([LITORAL_PAR_EMP, $id, $f['cliCod'], $tal['cod'], $tal['letra'], $tal['pv'], $nro, $f['fecha'], $cred ? null : $vto,
                    $cred ? 0 : $f['ctacte'], $cred ? 0 : $f['ctacte'], $cred ? $f['ctacte'] : 0, $cred ? $f['ctacte'] : 0, LITORAL_FE_SUC, $id]);
        }
        if ($nc && $nc['completa']) {
            $pdo->prepare('UPDATE VentasCab SET anulado = 1 WHERE id = ?')->execute([$nc['id']]);
        }
        if (!empty($f['pres']) && empty($f['interno'])) {
            litoral_pre_ensure($pdo);
            $updPre = $pdo->prepare('UPDATE VentasCab SET facturado = 1 WHERE id = ? AND RTRIM(tal_Cod) = ? AND ISNULL(facturado, 0) = 0 AND ISNULL(anulado, 0) = 0');
            $relPre = $pdo->prepare('INSERT INTO lit_rel_pre_fac (id_pre, id_fac, usuario) VALUES (?, ?, ?)');
            foreach ($f['pres'] as $idPre) {
                $updPre->execute([(int)$idPre, LITORAL_PRE_TAL]);
                if ($updPre->rowCount() !== 1) {
                    throw new DomainException('El presupuesto id ' . $idPre . ' se facturó desde otro puesto mientras armabas esta factura.');
                }
                $relPre->execute([(int)$idPre, $id, $usu]);
            }
        }
        if (!empty($f['rems'])) {
            $updRem = $pdo->prepare('UPDATE VentasCab SET facturado = 1 WHERE id = ? AND ISNULL(facturado, 0) = 0 AND ISNULL(anulado, 0) = 0');
            $rel = $pdo->prepare('INSERT INTO lit_rel_rem_fac (id_rem, id_fac, usuario) VALUES (?, ?, ?)');
            foreach ($f['rems'] as $idRem) {
                $updRem->execute([$idRem]);
                if ($updRem->rowCount() !== 1) {
                    throw new DomainException('El remito id ' . $idRem . ' se facturó desde otro puesto mientras armabas esta factura.');
                }
                $rel->execute([$idRem, $id, $usu]);
            }
        }

        if ($reg) {
            // Si el registrado es posterior al último del talonario, el próximo que se emita sigue desde ahí.
            $pdo->prepare('UPDATE Talonarios SET tal_ActualNro = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND ISNULL(TRY_CAST(tal_ActualNro AS bigint), 0) < ?')
                ->execute([$nro, LITORAL_FE_SUC, $tal['cod'], $nroInt]);
            $pdo->commit();
            litoral_fg_log(['estado' => 'registrado', 'id' => $id, 'tal' => $tal['cod'], 'nro' => $nroInt, 'cae' => $reg['cae'], 'total' => $f['total'], 'cli' => $f['cliCod']]);
            return ['id' => $id, 'nro' => $nroCte, 'nroFe' => $interno ? '' : str_pad((string)$pvFe, 5, '0', STR_PAD_LEFT) . '-' . $nro, 'cae' => $reg['cae'], 'vto' => $reg['vto'],
                'obs' => [], 'total' => $f['total'], 'interno' => $interno, 'registro' => true, 'remito' => !empty($f['remito']), 'rems' => count($f['rems'] ?? [])];
        }
        if ($fis) {
            $pdo->prepare('UPDATE Talonarios SET tal_ActualNro = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?')->execute([$nro, LITORAL_FE_SUC, $tal['cod']]);
            $pdo->commit();
            litoral_fg_log(['estado' => 'fiscal', 'id' => $id, 'tal' => $tal['cod'], 'pv' => $pvFe, 'nro' => $nroInt, 'total' => $f['total'], 'cli' => $f['cliCod']]);
            return ['id' => $id, 'nro' => $nroCte, 'nroFe' => str_pad((string)$pvFe, 5, '0', STR_PAD_LEFT) . '-' . $nro, 'cae' => '', 'vto' => '', 'obs' => [],
                'total' => $f['total'], 'interno' => false, 'fiscal' => true, 'rems' => count($f['rems'] ?? [])];
        }
        if ($interno) {
            $pdo->prepare('UPDATE Talonarios SET tal_ActualNro = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?')->execute([$nro, LITORAL_FE_SUC, $tal['cod']]);
            $pdo->commit();
            litoral_fg_log(['estado' => !empty($f['presupuesto']) ? 'presupuesto' : 'interno', 'id' => $id, 'tal' => $tal['cod'], 'nro' => $nroInt, 'total' => $f['total'], 'cli' => $f['cliCod']]);
            return ['id' => $id, 'nro' => $nroCte, 'nroFe' => '', 'cae' => '', 'vto' => '', 'obs' => [], 'total' => $f['total'], 'interno' => true,
                'remito' => !empty($f['remito']), 'presupuesto' => !empty($f['presupuesto']), 'rems' => count($f['rems'] ?? [])];
        }

        $res = litoral_arca_solicitar($pdo, [
            'ptoVta' => $pvFe,
            'tipo' => $tipoAfip,
            'nro' => $nroInt,
            'fecha' => $f['fecha'],
            'concepto' => 1,
            'docTipo' => $f['doc'][0],
            'docNro' => $f['doc'][1],
            'condIvaRec' => $f['condIva'],
            'total' => $f['total'],
            'neto' => $f['neto'],
            'exento' => $f['exento'],
            'iva' => $f['iva'],
            'tributos' => $f['perc'],
            'asociados' => $nc ? [$nc['asoc']] : [],
        ]);
        if ($res['resultado'] !== 'A' || $res['cae'] === '') {
            $pdo->rollBack();
            $msg = array_merge($res['errores'], $res['obs']);
            litoral_fg_log(['estado' => 'rechazada', 'pv' => $pvFe, 'tipo' => $tipoAfip, 'nro' => $nroInt, 'total' => $f['total'], 'motivo' => $msg]);
            throw new DomainException('ARCA rechazó la factura, no se grabó nada. ' . ($msg ? implode(' / ', $msg) : 'Sin detalle.'));
        }

        $pdo->prepare('UPDATE VentasCab SET CAE = ?, CAE_Vto = ? WHERE id = ?')->execute([$res['cae'], $res['vto'] ?: null, $id]);
        $pdo->prepare('UPDATE Talonarios SET tal_ActualNro = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?')->execute([$nro, LITORAL_FE_SUC, $tal['cod']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (isset($res) && ($res['cae'] ?? '') !== '' && ($res['resultado'] ?? '') === 'A') {
            litoral_fg_log(['estado' => 'CAE_SIN_GRABAR', 'pv' => $pvFe, 'tipo' => $tipoAfip, 'nro' => $nroInt ?? 0, 'cae' => $res['cae'],
                'vto' => $res['vto'], 'total' => $f['total'], 'cli' => $f['cliCod'], 'error' => $e->getMessage()]);
            throw new RuntimeException('ARCA autorizó la factura ' . ($nroCte ?? '') . ' (CAE ' . $res['cae'] . ') pero falló la grabación en la base: '
                . $e->getMessage() . '. Quedó anotado en data/litoral_fe_cae.log; avisá antes de volver a facturar.');
        }
        throw $e;
    }
    litoral_fg_log(['estado' => 'ok', 'id' => $id, 'pv' => $pvFe, 'tipo' => $tipoAfip, 'nro' => $nroInt, 'cae' => $res['cae'], 'total' => $f['total'], 'cli' => $f['cliCod']]);
    return ['id' => $id, 'nro' => $nroCte, 'nroFe' => str_pad((string)$pvFe, 5, '0', STR_PAD_LEFT) . '-' . $nro, 'cae' => $res['cae'], 'vto' => $res['vto'], 'obs' => $res['obs'], 'total' => $f['total'],
        'rems' => count($f['rems'] ?? []), 'avisos' => $f['avisos'] ?? []];
}
