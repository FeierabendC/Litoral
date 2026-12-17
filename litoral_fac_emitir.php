<?php
require_once __DIR__ . '/litoral_db.php';

const LITORAL_FE_SUC = 1;
// Comprobantes internos (F1, como en el Visual): no van a ARCA, sí mueven stock, caja y cuenta corriente.
const LITORAL_FE_INTERNOS = ['PED'];
// Presupuesto (PRE): interno, letra X. No va a ARCA, no descuenta stock y no mueve caja.
const LITORAL_PRE_TAL = 'PRE';
// Tipos ARCA de factura electrónica (FCA/FCB/FCC).
const LITORAL_FE_TIPOS = [1, 6, 11];

/**
 * Pantalla Emitir factura fiscal: serie de talonarios de la impresora del puesto ('H' Hasar, 'E' Epson; '-' = el puesto no eligió impresora).
 * false = factura electrónica. Lo fija el servidor, nunca el navegador.
 */
function litoral_fe_fiscal($serie = null)
{
    static $fis = false;
    if ($serie !== null) {
        $fis = $serie === false ? false : ((string)$serie !== '' ? (string)$serie : '-');
    }
    return $fis;
}

function litoral_fe_conf(PDO $pdo)
{
    return litoral_par_get($pdo, litoral_usuario());
}

function litoral_fe_emp_iva(PDO $pdo)
{
    $r = $pdo->query('SELECT TOP 1 empsiv_Cod FROM Empresa ORDER BY emp_codigo')->fetch();
    return litoral_cli_id($r['empsiv_Cod'] ?? '');
}

// Condición IVA del receptor (ARCA, FEParamGetCondicionIvaReceptor) admitida por cada clase de comprobante.
const LITORAL_FE_COND_A = [1, 6, 13, 16];
const LITORAL_FE_COND_B = [4, 5, 7, 8, 9, 10, 15];

/** Código ARCA (SitIVA.ivareceptor) de la condición IVA del cliente; 0 si no existe. */
function litoral_fe_cond_receptor(PDO $pdo, $sivCod)
{
    $st = $pdo->prepare('SELECT TOP 1 ivareceptor FROM SitIVA WHERE CAST(siv_Cod AS varchar(5)) = ?');
    $st->execute([trim((string)$sivCod)]);
    return (int)($st->fetchColumn() ?: 0);
}

/**
 * Letra según RG 1415 y RG 5003/5616: emisor RI → A a RI/monotributo, B al resto; monotributo o exento → C a todos.
 */
function litoral_fe_letra($empIva, $rec, $cliIvaNom)
{
    if (!in_array($rec, LITORAL_FE_COND_A, true) && !in_array($rec, LITORAL_FE_COND_B, true)) {
        throw new DomainException('La condición IVA del cliente (' . $cliIvaNom . ') no tiene una condición ARCA vigente'
            . ($rec > 0 ? ' (código ' . $rec . ')' : '') . '. Corregila en la ficha del cliente; solo se puede emitir comprobante interno.');
    }
    if ($empIva === '1') {
        return in_array($rec, LITORAL_FE_COND_A, true) ? 'A' : 'B';
    }
    if ($empIva === '6' || $empIva === '5') {
        return 'C';
    }
    throw new DomainException('La condición IVA de la empresa no permite emitir facturas (Datos empresa); solo comprobante interno.');
}

/** Dígito verificador de CUIT/CUIL (módulo 11). */
function litoral_fe_cuit_ok($cuit)
{
    $c = preg_replace('/\D+/', '', (string)$cuit);
    if (strlen($c) !== 11) {
        return false;
    }
    $s = 0;
    foreach ([5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as $i => $p) {
        $s += (int)$c[$i] * $p;
    }
    $dv = 11 - $s % 11;
    $dv = $dv === 11 ? 0 : ($dv === 10 ? 9 : $dv);
    return $dv === (int)$c[10];
}

function litoral_fe_tasas(PDO $pdo)
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach ($pdo->query('SELECT tiv_Cod, tiv_Insc FROM TIva')->fetchAll() as $r) {
            $map[(int)$r['tiv_Cod']] = (float)$r['tiv_Insc'];
        }
    }
    return $map;
}

function litoral_fe_lista_col($lista)
{
    $n = (int)$lista;
    if ($n < 1 || $n > LITORAL_LISTAS_MAX) {
        throw new DomainException('Elegí una lista de precios válida.');
    }
    return 'Lis' . $n;
}

function litoral_fe_listas(PDO $pdo)
{
    static $out = null;
    if ($out !== null) {
        return $out;
    }
    litoral_listas_ensure($pdo);
    $red = litoral_listas_opts()['red'];
    $out = [];
    foreach ($pdo->query('SELECT l.lista, RTRIM(ISNULL(l.nombre,\'\')) AS nom, p.lista_dec, RTRIM(ISNULL(p.lista_redondeo,\'\')) AS red
        FROM listas l LEFT JOIN paramListas p ON p.lista_nro = l.lista
        WHERE ISNULL(l.habilitado, 1) = 1 ORDER BY l.lista')->fetchAll() as $r) {
        $cod = strtoupper(litoral_tab_str($r['red'])) ?: 'NO';
        $paso = ['UNI' => 1, 'DEC' => 10, 'CEN' => 100, 'MIL' => 1000][$cod] ?? 0;
        $dec = $r['lista_dec'] === null ? 2 : max(0, min(2, (int)$r['lista_dec']));
        $out[(string)(int)$r['lista']] = [
            'id' => (string)(int)$r['lista'],
            'nom' => litoral_tab_str($r['nom']),
            'dec' => $paso > 0 ? 0 : $dec,
            'paso' => $paso,
            'regla' => $paso > 0 ? 'redondeo a ' . strtolower($red[$cod] ?? $cod) : ($dec === 0 ? 'sin decimales' : $dec . ' decimales, sin redondeo'),
        ];
    }
    return $out;
}

function litoral_fe_redondear(PDO $pdo, $precio, $lista)
{
    $cfg = litoral_fe_listas($pdo)[(string)(int)$lista] ?? null;
    $p = round((float)$precio, 2);
    if (!$cfg) {
        return $p;
    }
    if ($cfg['paso'] > 0) {
        return round($p / $cfg['paso']) * $cfg['paso'];
    }
    return round($p, $cfg['dec']);
}

/** Vendedor del usuario logueado (UsuCab.ven_cod); null si no tiene. */
function litoral_fe_vendedor_usu(PDO $pdo)
{
    $st = $pdo->prepare('SELECT TOP 1 u.ven_cod, RTRIM(ISNULL(v.ven_Desc,\'\')) AS nom
        FROM UsuCab u JOIN vendedor v ON v.ven_Cod = u.ven_cod
        WHERE RTRIM(u.usu_nombre) = ? AND u.ven_cod > 0');
    $st->execute([litoral_usuario()]);
    $r = $st->fetch();
    return $r ? ['id' => litoral_cli_id($r['ven_cod']), 'nom' => litoral_tab_str($r['nom'])] : null;
}

/**
 * Vendedor que se graba: el del usuario. Si en Parámetros generales no se trabaja con vendedores
 * y el usuario no tiene, va el del cliente (o 0).
 */
function litoral_fe_vendedor_grabar(PDO $pdo, array $conf, $venCli)
{
    $venUsu = litoral_fe_vendedor_usu($pdo);
    if ($venUsu) {
        return (int)$venUsu['id'];
    }
    if ($conf['vendedor']) {
        throw new DomainException('El usuario ' . litoral_usuario() . ' no tiene vendedor asignado (Tablas Generales › Usuarios).');
    }
    return max(0, (int)$venCli);
}

/** Descripción extra del renglón (F2, `VentasDet.desc_extra`); los kits usan ese campo para 'kitcab'. */
function litoral_fe_extra(array $conf, $txt, $kit, $n)
{
    $txt = trim(preg_replace('/\s+/u', ' ', (string)$txt));
    if ($txt === '') {
        return '';
    }
    if (!$conf['desc_extra']) {
        throw new DomainException('La descripción extra (F2) no está habilitada en Parámetros generales.');
    }
    if ($kit) {
        throw new DomainException('Renglón ' . $n . ': los kits no llevan descripción extra.');
    }
    if (mb_strlen($txt) > 150) {
        throw new DomainException('Renglón ' . $n . ': la descripción extra no puede pasar los 150 caracteres.');
    }
    if (in_array(strtolower($txt), ['kit', 'kitcab'], true)) {
        throw new DomainException('Renglón ' . $n . ': esa descripción extra está reservada.');
    }
    return $txt;
}

function litoral_fe_art_base(PDO $pdo, $cod, $col)
{
    litoral_art_comodin_ensure($pdo);
    $st = $pdo->prepare('SELECT TOP 1 LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) AS codigo, RTRIM(ISNULL(Descripcion,\'\')) AS nombre,
            TaIva, ' . $col . ' AS lis, Kit, Activo, ContStock, ISNULL(Comodin, \'N\') AS Comodin,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = LTRIM(RTRIM(CAST(Codigo AS varchar(40))))) THEN 1 ELSE 0 END AS en_kit
        FROM Articulos WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
    $st->execute([trim((string)$cod)]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

function litoral_fe_stock(PDO $pdo, $cod, $ctrlArt, array $conf)
{
    if (!$conf['cont_stock'] || !$ctrlArt) {
        return null;
    }
    $s = litoral_stock_get($pdo, $cod, LITORAL_FE_SUC);
    return (float)($s ? $s['actual'] : 0);
}

function litoral_fe_art(PDO $pdo, $cod, $lista, array $conf, $sinPrecio = false)
{
    $col = litoral_fe_lista_col($lista);
    $tasas = litoral_fe_tasas($pdo);
    $r = litoral_fe_art_base($pdo, $cod, $col);
    if (!$r && trim((string)$cod) !== '') {
        $st = $pdo->prepare('SELECT TOP 2 LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) FROM Articulos WHERE LTRIM(RTRIM(CodigoB)) = ?');
        $st->execute([trim((string)$cod)]);
        $porBarra = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($porBarra) > 1) {
            throw new DomainException('El código de barras ' . trim((string)$cod) . ' está en más de un artículo. Buscalo por descripción o corregilo en Artículos.');
        }
        $r = $porBarra ? litoral_fe_art_base($pdo, $porBarra[0], $col) : null;
    }
    if (!$r) {
        throw new DomainException('El artículo ' . $cod . ' no existe.');
    }
    $codigo = litoral_tab_str($r['codigo']);
    if (strtoupper(litoral_tab_str($r['Activo'] ?? 'S')) === 'N') {
        throw new DomainException('El artículo ' . $codigo . ' no está activo.');
    }
    $comodin = strtoupper(litoral_tab_str($r['Comodin'] ?? 'N')) === 'S';
    $esKit = !$comodin && ((int)$r['en_kit'] === 1 || strtoupper(litoral_tab_str($r['Kit'] ?? '')) === 'S');
    $row = [
        'codigo' => $codigo,
        'nombre' => litoral_tab_str($r['nombre']),
        'umed' => litoral_stm_umed($pdo, $codigo),
        'kit' => $esKit,
        'comodin' => $comodin,
        'stock' => null,
        'comps' => [],
        'partes' => [],
        'precio' => 0.0,
        'serie' => !$esKit && !$comodin && litoral_serie_usa($pdo, $codigo),
        'um2' => null,
    ];
    if (!$esKit) {
        $neto = (float)($r['lis'] ?? 0);
        if ($neto <= 0 && !$sinPrecio && !$comodin) {
            throw new DomainException('El artículo ' . $codigo . ' no tiene precio en la lista ' . (int)$lista . '.');
        }
        $t = $tasas[(int)($r['TaIva'] ?? 0)] ?? 0.0;
        $row['precio'] = litoral_fe_redondear($pdo, $neto * (1 + $t / 100), $lista);
        $u2 = $row['serie'] ? null : litoral_um2_venta($pdo, $codigo, $conf);
        if ($u2) {
            // El redondeo de la lista (a decenas, centenas…) solo si mueve el precio hasta 10 %: un clavo de $ 20 no puede quedar en $ 0.
            $crudo = round($neto * $u2['equiv'] * (1 + $u2['aj'] / 100) * (1 + $t / 100), 2);
            $red = litoral_fe_redondear($pdo, $crudo, $lista);
            $row['um2'] = ['umed' => $u2['umed'], 'eq' => $u2['equiv'],
                'precio' => $neto > 0 ? ($red > 0 && abs($red - $crudo) <= $crudo * 0.1 ? $red : max(0.01, $crudo)) : 0.0];
        }
        $row['partes'] = [['t' => $t, 'p' => 1]];
        $row['stock'] = $comodin ? null : litoral_fe_stock($pdo, $codigo, strtoupper(litoral_tab_str($r['ContStock'] ?? 'S')) !== 'N', $conf);
        return $row;
    }

    $st = $pdo->prepare('SELECT kit_activo, ISNULL(kit_descuento, 0) AS dto FROM kit_cab WHERE LTRIM(RTRIM(kit_cod)) = ?');
    $st->execute([$codigo]);
    $cab = $st->fetch();
    $st->closeCursor();
    if (!$cab) {
        throw new DomainException('El kit ' . $codigo . ' no tiene composición cargada.');
    }
    if (isset($cab['kit_activo']) && (int)$cab['kit_activo'] === 0) {
        throw new DomainException('El kit ' . $codigo . ' está inactivo.');
    }
    $st = $pdo->prepare('SELECT LTRIM(RTRIM(art_cod)) AS cod, cant FROM kit_det WHERE LTRIM(RTRIM(kit_cod)) = ? ORDER BY art_cod');
    $st->execute([$codigo]);
    $dets = $st->fetchAll();
    if (!$dets) {
        throw new DomainException('El kit ' . $codigo . ' no tiene componentes.');
    }
    $porTasa = [];
    $bruto = 0.0;
    foreach ($dets as $d) {
        $c = litoral_fe_art_base($pdo, $d['cod'], $col);
        if (!$c) {
            throw new DomainException('El componente ' . $d['cod'] . ' del kit no existe.');
        }
        $neto = (float)($c['lis'] ?? 0);
        if ($neto <= 0 && !$sinPrecio) {
            throw new DomainException('El componente ' . litoral_tab_str($c['codigo']) . ' del kit no tiene precio en la lista ' . (int)$lista . '.');
        }
        $t = $tasas[(int)($c['TaIva'] ?? 0)] ?? 0.0;
        $cant = (float)$d['cant'];
        $imp = $neto * (1 + $t / 100) * $cant;
        $bruto += $imp;
        $k = (string)$t;
        $porTasa[$k] = ($porTasa[$k] ?? 0) + $imp;
        $row['comps'][] = [
            'codigo' => litoral_tab_str($c['codigo']),
            'nombre' => litoral_tab_str($c['nombre']),
            'cant' => $cant,
            'umed' => litoral_stm_umed($pdo, litoral_tab_str($c['codigo'])),
            'serie' => litoral_serie_usa($pdo, litoral_tab_str($c['codigo'])),
        ];
    }
    // Como el Visual: se venden kits armados (stock propio del kit); los componentes ya salieron de stock_actual al armarlos.
    $row['stock'] = litoral_fe_stock($pdo, $codigo, strtoupper(litoral_tab_str($r['ContStock'] ?? 'S')) !== 'N', $conf);
    $dto = (float)$cab['dto'];
    $enPesos = function_exists('litoral_overlay_bag') && ((litoral_overlay_bag('kit_meta')[$codigo]['dto_tipo'] ?? '%') === '$');
    $row['kitDto'] = $dto;
    $row['kitDtoTipo'] = $enPesos ? '$' : '%';
    $neto = $enPesos ? $bruto - $dto : $bruto * (1 - $dto / 100);
    if ($neto <= 0 && !$sinPrecio) {
        throw new DomainException('El kit ' . $codigo . ' queda sin precio: el descuento (' . ($enPesos ? '$' . number_format($dto, 2, ',', '.') : $dto . ' %')
            . ') es mayor o igual a sus componentes en la lista ' . (int)$lista . '.');
    }
    $row['precio'] = litoral_fe_redondear($pdo, max(0, $neto), $lista);
    foreach ($porTasa as $t => $imp) {
        $row['partes'][] = ['t' => (float)$t, 'p' => $bruto > 0 ? $imp / $bruto : 0];
    }
    return $row;
}

function litoral_fe_buscar(PDO $pdo, $q, $lista)
{
    $col = litoral_fe_lista_col($lista);
    $sql = 'SELECT TOP 40 LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre,
            a.TaIva, a.' . $col . ' AS lis, a.Kit,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))) THEN 1 ELSE 0 END AS en_kit
        FROM Articulos a WHERE ISNULL(a.Activo, \'S\') <> \'N\'';
    $args = [];
    if ($q !== '') {
        $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(a.CodigoB, \'\') LIKE ?)';
        $like = '%' . $q . '%';
        $args = [$like, $like, $like];
    }
    $sql .= ' ORDER BY a.Descripcion';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $tasas = litoral_fe_tasas($pdo);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $kit = (int)$r['en_kit'] === 1 || strtoupper(litoral_tab_str($r['Kit'] ?? '')) === 'S';
        $neto = (float)($r['lis'] ?? 0);
        $t = $tasas[(int)($r['TaIva'] ?? 0)] ?? 0.0;
        $items[] = [
            'codigo' => litoral_tab_str($r['codigo']),
            'nombre' => litoral_tab_str($r['nombre']),
            'extra' => $kit ? 'Kit' : ($neto > 0 ? '$ ' . number_format(litoral_fe_redondear($pdo, $neto * (1 + $t / 100), $lista), 2, ',', '.') : 'Sin precio en esta lista'),
        ];
    }
    return $items;
}

function litoral_fe_cliente(PDO $pdo, $cod)
{
    $cli = litoral_cli_ficha_row($pdo, $cod);
    if (!$cli) {
        throw new DomainException('El código de cliente no existe.');
    }
    if ($cli['inactivo']) {
        throw new DomainException('El cliente está dado de baja.');
    }
    $cliIva = (string)$cli['iva'];
    $rec = litoral_fe_cond_receptor($pdo, $cliIva);
    $ivaError = '';
    $letra = '';
    try {
        $letra = litoral_fe_letra(litoral_fe_emp_iva($pdo), $rec, $cli['iva_nom'] ?: $cliIva);
    } catch (DomainException $e) {
        $ivaError = $e->getMessage();
    }
    $tals = [];
    $fis = litoral_fe_fiscal();
    if ($letra !== '' && $fis === '-') {
        $ivaError = 'Tu usuario no tiene impresora fiscal asignada (Configuración › Impresoras fiscales).';
    } elseif ($letra !== '') {
        // Fiscal: solo las facturas de la serie de la impresora del puesto (HFA/HFB/HFC o EFA/EFB/EFC).
        $where = $fis ? "RTRIM(tal_Cod) IN ('" . $fis . "FA', '" . $fis . "FB', '" . $fis . "FC')"
            : 'CAST(cod_tipo_afip AS int) IN (' . implode(',', LITORAL_FE_TIPOS) . ')';
        $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc,'')) AS des, RTRIM(tal_Letra) AS letra,
                RTRIM(ISNULL(pvta_fe,'')) AS pv, CAST(cod_tipo_afip AS int) AS afip
            FROM Talonarios WHERE suc_cod = ? AND $where ORDER BY tal_Cod");
        $st->execute([LITORAL_FE_SUC]);
        foreach ($st->fetchAll() as $t) {
            if (litoral_tab_str($t['letra']) !== $letra) {
                continue;
            }
            $tals[] = ['cod' => litoral_tab_str($t['cod']), 'des' => litoral_tab_str($t['des']), 'letra' => $letra, 'pv' => litoral_tab_str($t['pv'])];
        }
        if (!$tals) {
            $ivaError = 'Corresponde factura ' . $letra . ' y no hay talonario ' . ($fis ? $fis . 'F' . $letra . ' de la impresora fiscal' : 'electrónico ' . $letra)
                . ' en la sucursal ' . LITORAL_FE_SUC . ' (Tablas Generales › Talonarios).';
        }
    }
    $sugerido = $tals ? $tals[0]['cod'] : (LITORAL_FE_INTERNOS[0] ?? '');
    $in = implode(',', array_fill(0, count(LITORAL_FE_INTERNOS), '?'));
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc,'')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) IN ($in) ORDER BY tal_Cod");
    $st->execute(array_merge([LITORAL_FE_SUC], LITORAL_FE_INTERNOS));
    foreach ($st->fetchAll() as $t) {
        $tals[] = ['cod' => litoral_tab_str($t['cod']), 'des' => litoral_tab_str($t['des']) . ' (interno)', 'letra' => litoral_tab_str($t['letra']),
            'pv' => litoral_tab_str($t['pv']), 'interno' => true];
    }
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc,'')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?");
    $st->execute([LITORAL_FE_SUC, LITORAL_REM_TAL]);
    if ($t = $st->fetch()) {
        $tals[] = ['cod' => litoral_tab_str($t['cod']), 'des' => litoral_tab_str($t['des']), 'letra' => litoral_tab_str($t['letra']),
            'pv' => litoral_tab_str($t['pv']), 'interno' => true, 'remito' => true];
    }
    $st->closeCursor();
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc,'')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?");
    $st->execute([LITORAL_FE_SUC, LITORAL_PRE_TAL]);
    if ($t = $st->fetch()) {
        $tals[] = ['cod' => litoral_tab_str($t['cod']), 'des' => litoral_tab_str($t['des']), 'letra' => litoral_tab_str($t['letra']),
            'pv' => litoral_tab_str($t['pv']), 'interno' => true, 'presupuesto' => true];
    }
    $st->closeCursor();
    $perc = ['dgr' => null, 'mun' => null];
    $percError = '';
    try {
        $perc = litoral_perc_cfg($pdo, $cli['codigo'], true);
    } catch (DomainException $e) {
        $percError = $e->getMessage();
    }
    $saldo = 0.0;
    try {
        $s = $pdo->prepare('SELECT TOP 1 total FROM sdo_ctacte WHERE cccli_Cod = ?');
        $s->execute([(int)$cli['codigo']]);
        $saldo = (float)($s->fetchColumn() ?: 0);
    } catch (Throwable $e) {
    }
    return [
        'codigo' => $cli['codigo'],
        'razon' => $cli['razon'],
        'iva' => $cliIva,
        'iva_nom' => $cli['iva_nom'],
        'cuit' => $cli['ndoc'],
        'lista' => $cli['lista'],
        'vendedor' => $cli['vendedor'],
        'saldo' => round($saldo, 2),
        'tals' => $tals,
        'sugerido' => $sugerido,
        'rec' => $rec,
        'ivaError' => $ivaError,
        'perc' => $perc,
        'percError' => $percError,
        'remPend' => litoral_rem_count($pdo, $cli['codigo']),
    ];
}

function litoral_pre_ensure(PDO $pdo)
{
    if (!litoral_tab_exists($pdo, 'lit_rel_pre_fac')) {
        $pdo->exec("CREATE TABLE lit_rel_pre_fac (id_pre int NOT NULL, id_fac int NOT NULL, usuario varchar(30) NULL)");
    }
}

/** Precios unitarios guardados en un presupuesto todavía sin facturar, de este cliente. null si ya no se puede levantar. */
function litoral_pre_precios(PDO $pdo, $id, $cliCod, $artCod)
{
    $cab = $pdo->prepare("SELECT TOP 1 id FROM VentasCab WHERE id = ? AND suc_cod = ? AND cli_cod = ? AND RTRIM(tal_Cod) = ?
        AND ISNULL(anulado, 0) = 0 AND ISNULL(facturado, 0) = 0");
    $cab->execute([(int)$id, LITORAL_FE_SUC, (int)$cliCod, LITORAL_PRE_TAL]);
    $ok = $cab->fetchColumn();
    $cab->closeCursor();
    if (!$ok) {
        return null;
    }
    $st = $pdo->prepare("SELECT punit FROM VentasDet WHERE id_ped = ? AND LTRIM(RTRIM(CAST(art_cod AS varchar(40)))) = ?
        AND ISNULL(RTRIM(desc_extra), '') <> 'kit'");
    $st->execute([(int)$id, litoral_tab_str($artCod)]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) {
        $out[] = round((float)$p, 2);
    }
    $st->closeCursor();
    return $out;
}

/** Renglones del presupuesto con el precio de lista de hoy, para avisar si cambió. */
function litoral_pre_lineas(PDO $pdo, array $o, $lista)
{
    $conf = litoral_fe_conf($pdo);
    $out = [];
    foreach (litoral_nc_lineas($pdo, $o, ['cant' => []]) as $l) {
        $art = null;
        $aviso = '';
        try {
            $art = litoral_fe_art($pdo, $l['codigo'], $lista, $conf);
        } catch (Throwable $e) {
            $aviso = $l['codigo'] . ' ' . $l['nombre'] . ': ' . $e->getMessage();
        }
        $eq = (float)($l['eq'] ?? 1);
        $um = 1;
        $listaPu = null;
        if ($art && empty($art['comodin'])) {
            if ($eq > 1.0001 && !empty($art['um2']) && abs($eq - (float)$art['um2']['eq']) < 0.0001) {
                $um = 2;
                $listaPu = round((float)$art['um2']['precio'], 2);
            } else {
                $listaPu = round((float)$art['precio'], 2);
            }
            if ($aviso === '' && $listaPu > 0 && abs($listaPu - (float)$l['pu']) > 0.009) {
                $aviso = $l['codigo'] . ' ' . $l['nombre'] . ': en el presupuesto $ ' . number_format((float)$l['pu'], 2, ',', '.')
                    . ' y hoy la lista está en $ ' . number_format($listaPu, 2, ',', '.') . '. Se carga el precio de hoy.';
            }
        }
        $out[] = [
            'codigo' => $l['codigo'],
            'nombre' => ($art && empty($art['comodin'])) ? $art['nombre'] : $l['nombre'],
            'umed' => $um === 2 ? $art['um2']['umed'] : $l['umed'],
            'cant' => $l['cant'],
            'pu' => $l['pu'],
            'total' => $l['total'],
            'lista' => $listaPu,
            'aviso' => $aviso,
            'comodin' => $art ? !empty($art['comodin']) : false,
            'kit' => !empty($l['kit']),
            'comps' => $art['comps'] ?? ($l['comps'] ?? []),
            'partes' => $art['partes'] ?? ($l['partes'] ?? []),
            'stock' => $art['stock'] ?? null,
            'serie' => $art['serie'] ?? false,
            'um' => $um,
            'eq' => $eq,
            'um2' => $art['um2'] ?? null,
            'extra' => $l['extra'] ?? '',
        ];
    }
    return $out;
}

/** Presupuestos sin facturar. Con cliente, solo los de ese cliente (con renglones); si no, todos. Los más nuevos primero. */
function litoral_pre_lista(PDO $pdo, $cliCod, $lista = '')
{
    $sql = "SELECT TOP 300 id, CONVERT(varchar(10), fecha, 23) AS fecha, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv,
            RTRIM(tal_Nro) AS nro, cli_cod, RTRIM(ISNULL(cli_razsoc, '')) AS razon, ISNULL(total, 0) AS total
        FROM VentasCab WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND ISNULL(anulado, 0) = 0 AND ISNULL(facturado, 0) = 0";
    $p = [LITORAL_FE_SUC, LITORAL_PRE_TAL];
    $cliCod = trim((string)$cliCod);
    if ($cliCod !== '') {
        $sql .= ' AND cli_cod = ?';
        $p[] = (int)$cliCod;
    }
    $sql .= ' ORDER BY fecha DESC, id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $item = [
            'id' => (int)$r['id'],
            'fecha' => (string)$r['fecha'],
            'nro' => litoral_tab_str($r['letra']) . ' ' . litoral_tab_str($r['pv']) . '-' . litoral_tab_str($r['nro']),
            'cli' => (int)$r['cli_cod'],
            'razon' => litoral_tab_str($r['razon']),
            'total' => round((float)$r['total'], 2),
        ];
        if ($cliCod !== '') {
            $item['lineas'] = litoral_pre_lineas($pdo, $r, $lista);
        }
        $out[] = $item;
    }
    return $out;
}

function litoral_fe_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $fis = (string)($_GET['item'] ?? '') === 'fac-fiscal';
    try {
        litoral_fe_fiscal($fis ? litoral_fis_serie_actual($pdo) : false);
        $conf = litoral_fe_conf($pdo);
        if ($fis && (strpos($ajax, 'fis-') === 0 || $ajax === 'grabar')) {
            litoral_fis_ajax($pdo, $ajax);
        }
        if ($fis && $ajax === 'nro-arca') {
            litoral_json(['ok' => true, 'ctl' => null]);
        }
        if ($ajax === 'cli') {
            litoral_json(['ok' => true, 'cli' => litoral_fe_cliente($pdo, (string)($_GET['id'] ?? ''))]);
        }
        if ($ajax === 'buscar') {
            litoral_json(['ok' => true, 'items' => litoral_fe_buscar($pdo, trim((string)($_GET['q'] ?? '')), $_GET['lista'] ?? '')]);
        }
        if ($ajax === 'art') {
            litoral_json(['ok' => true, 'row' => litoral_fe_art($pdo, (string)($_GET['id'] ?? ''), $_GET['lista'] ?? '', $conf, !empty($_GET['libre']))]);
        }
        if ($ajax === 'series-disp') {
            litoral_json(['ok' => true, 'items' => litoral_serie_stock($pdo, (string)($_GET['id'] ?? ''), LITORAL_FE_SUC)]);
        }
        if ($ajax === 'nro-arca') {
            $tal = litoral_fg_talonario($pdo, (string)($_GET['tal'] ?? ''));
            if (!$tal || (int)$tal['afip'] <= 0 || trim((string)$tal['pv_fe']) === '') {
                litoral_json(['ok' => true, 'ctl' => null]);
            }
            try {
                litoral_arca_ta($pdo);
                $ctl = litoral_fg_control_nro($pdo, $tal, litoral_arca_ultimo($pdo, (int)$tal['pv_fe'], (int)$tal['afip']));
            } catch (Throwable $e) {
                $ctl = ['msg' => null, 'error' => 'No se pudo consultar a ARCA el último número: ' . $e->getMessage()];
            }
            litoral_json(['ok' => true, 'ctl' => $ctl]);
        }
        if ($ajax === 'reg-arca') {
            litoral_json(['ok' => true, 'arca' => litoral_reg_consultar($pdo, (string)($_GET['tal'] ?? ''), (string)($_GET['nro'] ?? ''))]);
        }
        if ($ajax === 'precios') {
            $codes = json_decode((string)($_GET['codes'] ?? '[]'), true);
            $out = [];
            foreach (is_array($codes) ? array_unique($codes) : [] as $c) {
                $out[(string)$c] = litoral_fe_art($pdo, (string)$c, $_GET['lista'] ?? '', $conf);
            }
            litoral_json(['ok' => true, 'items' => $out]);
        }
        if ($ajax === 'rem-lista') {
            litoral_json(['ok' => true, 'items' => litoral_rem_pendientes($pdo, (string)($_GET['cli'] ?? ''))]);
        }
        if ($ajax === 'pre-lista') {
            litoral_json(['ok' => true, 'items' => litoral_pre_lista($pdo, (string)($_GET['cli'] ?? ''), (string)($_GET['lista'] ?? ''))]);
        }
        if ($ajax === 'nc-lista') {
            litoral_json(['ok' => true, 'items' => litoral_nc_origenes($pdo, (string)($_GET['cli'] ?? ''))]);
        }
        if ($ajax === 'nc-det') {
            litoral_json(['ok' => true, 'orig' => litoral_nc_detalle($pdo, (int)($_GET['id'] ?? 0), (string)($_GET['cli'] ?? ''))]);
        }
        if (strpos($ajax, 'mp-') === 0 && (string)($_GET['item'] ?? '') !== 'fac-registrar') {
            litoral_mp_cobro_ajax($pdo, $ajax, 'FAC');
        }
        if ($ajax === 'pago-prev' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $f = litoral_fg_calc($pdo, litoral_body());
            litoral_json(['ok' => true, 'prev' => ['totalBase' => $f['totalBase'], 'total' => $f['total'], 'recargo' => $f['intTarjeta']]]);
        }
        if ($ajax === 'nc-prev' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            litoral_json(['ok' => true, 'prev' => litoral_nc_preview($pdo, litoral_body())]);
        }
        if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $fac = litoral_fg_grabar($pdo, litoral_body());
            if (($fac['cae'] ?? '') !== '' && !empty($fac['id'])) {
                try {
                    $fac['ticket'] = litoral_fp_ticket_pos($pdo, (int)$fac['id']);
                } catch (Throwable $e) {
                    litoral_fg_log(['estado' => 'ticket-pos', 'id' => $fac['id'], 'error' => $e->getMessage()]);
                    $fac['ticketError'] = 'La factura quedó grabada con CAE, pero no se pudo armar el ticket: reimprimilo desde Ver facturas emitidas.';
                }
            }
            litoral_json(['ok' => true, 'fac' => $fac]);
        }
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e, $ajax === 'grabar' ? ($fis ? '' : 'No se grabó: ') : 'Error leyendo la base: ')]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_fac_emitir($reg = false, $fis = false)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    $reg = $reg && !$fis;
    if ($fis) {
        litoral_fis_ensure($pdo);
        litoral_fe_fiscal(litoral_fis_serie_actual($pdo));
    }
    $conf = litoral_fe_conf($pdo);
    $listas = litoral_fe_listas($pdo);
    $ven = litoral_fe_vendedor_usu($pdo);

    echo '<div class="cli-abm">';
    if ($reg) {
        echo '<p class="abm-hint">Carga un comprobante ya emitido por fuera del sistema con su número. No pide CAE: mueve stock, caja y cuenta corriente igual que Emitir.</p>';
    }
    if ($fis) {
        echo '<p class="abm-hint">Tique en la impresora fiscal del puesto: el número lo da la impresora y no va a ARCA. Se graba en la base recién cuando la impresora confirma el tique.</p>';
        echo '<div class="fe-fis" id="feFis">';
        echo '<div class="fe-fis-cab"><span>Puesto <strong id="fisPuesto">…</strong></span><span>Impresora <strong id="fisImp">…</strong></span>'
            . '<span class="fe-fis-est" id="fisEstado">Consultando impresora…</span></div>';
        echo '<p class="fe-fis-entr" id="fisEntr" hidden>MODO ENTRENAMIENTO · los tiques no tienen validez fiscal</p>';
        echo '<p class="fe-fis-z" id="fisZ" hidden><span id="fisZTxt"></span> <a href="dashboardLitoral.php?menu=facturacion&amp;item=fis-cierre-z">Ir a Cierre fiscal Z</a></p>';
        echo '<div class="fe-fis-pend" id="fisPend" hidden></div>';
        echo '<div class="fe-fis-acc" id="fisAcc">'
            . '<button type="button" class="btn ghost" id="btnFisEstado">Detectar impresora</button>'
            . '<button type="button" class="btn" id="btnFisResolver" hidden>Resolver pendientes</button>'
            . '<button type="button" class="btn ghost" id="btnFisCancelar">Cancelar comprobante abierto</button>'
            . '</div></div>';
    }
    echo '<p class="fe-int" id="feInt" hidden><strong>Comprobante interno (PED)</strong> · no se informa a ARCA ni lleva CAE. Descuenta stock y se cobra solo en efectivo. F1 vuelve a la factura.</p>';
    echo '<p class="fe-int fe-nc" id="feNc" hidden></p>';
    echo '<p class="fe-int fe-rem-aviso" id="feRem" hidden></p>';
    echo '<p class="fe-reg-arca" id="feNroArca" hidden></p>';
    if (!$reg && !$fis) {
        echo '<div class="fe-modal" id="fePreModal" hidden><div class="fe-modal-box" role="dialog" aria-labelledby="fePreTit">';
        echo '<h3 id="fePreTit">Presupuestos</h3>';
        echo '<div class="cat-scroll"><table class="cat-det" id="tblPre"><thead><tr><th>Fecha</th><th>Número</th><th>Cliente</th><th>Total</th><th></th></tr></thead><tbody></tbody></table></div>';
        echo '<div class="form-actions"><button type="button" class="btn" id="btnPreAgregar" hidden>Agregar</button><button type="button" class="btn ghost" id="btnPreCerrar">Cerrar (Esc)</button></div>';
        echo '</div></div>';
    }
    echo '<div class="fe-modal" id="feRemModal" hidden><div class="fe-modal-box" role="dialog" aria-labelledby="feRemTit">';
    echo '<h3 id="feRemTit">Remitos sin facturar · marcá los que entran en esta factura</h3>';
    echo '<div class="cat-scroll"><table class="cat-det" id="tblRemOrig"><thead><tr><th></th><th>Fecha</th><th>Remito</th><th>Artículos</th><th>Total</th></tr></thead><tbody></tbody></table></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnRemAgregar">Agregar a la factura</button><button type="button" class="btn ghost" id="btnRemCerrar">Cerrar (Esc)</button></div>';
    echo '</div></div>';
    echo '<div class="fe-modal" id="feNcModal" hidden><div class="fe-modal-box" role="dialog" aria-labelledby="feNcTit">';
    echo '<h3 id="feNcTit">Nota de crédito · elegí el comprobante a acreditar</h3>';
    echo '<div class="cat-scroll"><table class="cat-det" id="tblNcOrig"><thead><tr><th>Fecha</th><th>Comprobante</th><th>Total</th><th>Ya acreditado</th><th>Disponible</th><th>Se emite</th><th></th></tr></thead><tbody></tbody></table></div>';
    echo '<div class="form-actions"><button type="button" class="btn ghost" id="btnNcCerrar">Cerrar (Esc)</button></div>';
    echo '</div></div>';
    if ($conf['desc_extra']) {
        echo '<div class="fe-modal" id="feExtraModal" hidden><div class="fe-modal-box fe-extra-box" role="dialog" aria-labelledby="feExtraTit">';
        echo '<h3 id="feExtraTit">Descripción extra del renglón</h3>';
        echo '<textarea id="fExtraTxt" maxlength="150" rows="3" placeholder="Ej. número de serie, color, detalle del trabajo"></textarea>';
        echo '<p class="abm-hint">Hasta 150 caracteres. Sale debajo de la descripción en la factura. Vacío = sin descripción extra.</p>';
        echo '<div class="form-actions"><button type="button" class="btn" id="btnExtraOk">Aceptar</button><button type="button" class="btn ghost" id="btnExtraCerrar">Cancelar (Esc)</button></div>';
        echo '</div></div>';
    }
    echo '<div class="fe-modal fe-cob" id="feCobModal" hidden><div class="fe-modal-box fe-cob-box" role="dialog" aria-labelledby="feCobTit">';
    echo '<div class="fe-cob-head"><div><h3 id="feCobTit">Cobro</h3><span id="cobCli"></span></div>'
        . '<div class="fe-cob-total"><span>Total a cobrar</span><strong id="cobTotal">$ 0,00</strong><small id="cobRec"></small></div></div>';
    echo '<div class="fe-cob-tiles" id="cobTiles">';
    foreach (['efe' => 'Efectivo', 'tar' => 'Tarjeta', 'tra' => 'Transferencia', 'che' => 'Cheque', 'cta' => 'Cuenta corriente', 'otr' => 'Otros'] as $k => $t) {
        if ($k === 'tar' || $k === 'che') {
            echo '<button type="button" class="fe-cob-tile fe-cob-btn" data-t="' . $k . '"><span>' . $t . '</span><strong data-imp="' . $k . '">0,00</strong>'
                . '<em>+ Agregar ' . ($k === 'tar' ? 'cupón' : 'cheque') . '</em></button>';
            continue;
        }
        echo '<div class="fe-cob-tile" data-t="' . $k . '"><label for="cob_' . $k . '">' . $t . '</label>'
            . '<div class="fe-cob-in"><span>$</span><input id="cob_' . $k . '" type="text" inputmode="decimal" autocomplete="off" placeholder="0,00">'
            . '<button type="button" class="fe-cob-resto-btn" data-r="' . $k . '" title="Poner lo que falta" tabindex="-1">Resto</button></div>'
            . ($k === 'cta' ? '<div class="fe-cob-dias"><label for="cob_dias">Vence a</label><input id="cob_dias" type="text" inputmode="numeric" maxlength="3" autocomplete="off" placeholder="0"><span>días</span></div>' : '')
            . '</div>';
    }
    echo '</div>';
    $mp = $reg ? null : litoral_mp_cobro_cfg($pdo);
    if ($mp) {
        echo '<div class="fe-cob-mp" id="cobMp" hidden>'
            . '<div class="fe-cob-mp-head"><strong>Transferencia por Mercado Pago</strong><span class="mp-badge' . ($mp['modo'] === 'P' ? ' is-p' : '') . '">'
            . ($mp['modo'] === 'P' ? 'Producción' : 'Prueba') . '</span><span id="mpImp"></span></div>'
            . '<div class="fe-cob-mp-acc" id="mpAcc"><button type="button" class="btn secondary" id="mpBtnQr">Generar QR</button>'
            . '<span class="mp-o">o si ya transfirió:</span><input id="mpNro" type="text" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="Nº de operación">'
            . '<button type="button" class="btn ghost" id="mpBtnVal">Validar</button></div>'
            . '<div class="fe-cob-mp-qr" id="mpQr" hidden><img id="mpQrImg" alt="QR de Mercado Pago"><div><strong id="mpQrEst">Esperando el pago…</strong>'
            . '<small id="mpQrDet"></small><button type="button" class="btn ghost" id="mpBtnCan">Cancelar QR</button></div></div>'
            . '<div class="fe-cob-mp-ok" id="mpOk" hidden><span id="mpOkTxt"></span><button type="button" class="btn ghost" id="mpBtnOtra">Cambiar</button></div>'
            . '<p class="fe-cob-mp-err" id="mpErr" hidden></p>'
            . '<label class="fe-cob-mp-otro"><input type="checkbox" id="mpOtro"> Fue a otra cuenta de banco (se graba solo el importe, sin Mercado Pago)</label>'
            . '</div>';
    }
    echo '<div class="fe-cob-form" id="cobForm" hidden><h4 id="cobFormTit"></h4><div class="cli-grid" id="cobCampos"></div>'
        . '<p class="cli-err" id="cobErr" hidden></p>'
        . '<div class="form-actions"><button type="button" class="btn secondary" id="btnCobAdd">Agregar (Enter)</button><button type="button" class="btn ghost" id="btnCobFormX">Cancelar</button></div></div>';
    echo '<div id="cobLista"></div>';
    echo '<div class="fe-cob-resto" id="cobFaltaBox"><span id="cobFaltaLbl">Falta cobrar</span><strong id="cobFalta">$ 0,00</strong></div>';
    echo '<p class="fe-cob-msg" id="cobMsg" hidden></p>';
    echo '<p class="abm-hint" id="cobNota"></p>';
    echo '<div class="form-actions fe-cob-acc"><button type="button" class="btn" id="btnCobOk">' . ($reg ? 'Registrar' : 'Aceptar y grabar') . ' (F8)</button>'
        . '<button type="button" class="btn ghost" id="btnCobVolver">Volver (Esc)</button></div>';
    echo '</div></div>';
    echo '<datalist id="feBancos">';
    foreach (litoral_pago_bancos($pdo) as $cod => $nom) {
        echo '<option value="' . coscal_h($cod . ' · ' . $nom) . '"></option>';
    }
    echo '</datalist>';
    echo '<section class="abm-ficha" id="fichaFe">';

    litoral_cli_sec_open('Comprobante');
    echo '<div class="w12 fe-cli-row">';
    echo '<div><label for="fFec">Fecha</label><input id="fFec" type="date"></div>';
    echo '<div><label for="fCli">Cliente</label><div class="live-search">';
    echo '<input id="fCli" type="text" autocomplete="off" maxlength="12" placeholder="Código o nombre">';
    echo '<div id="suggestCli" class="suggest" hidden></div></div></div>';
    echo '<div><label for="fRaz">Razón social</label><input id="fRaz" type="text" readonly></div>';
    echo '<div><label for="fIva">Condición IVA</label><input id="fIva" type="text" readonly></div>';
    echo '<div><label for="fSdo">Saldo cta. cte.</label><input id="fSdo" type="text" readonly class="fe-num"></div>';
    echo '</div>';
    echo '<div class="w3"><label for="fVen">Vendedor</label><input id="fVen" type="text" readonly tabindex="-1"'
        . ($ven ? ' value="' . coscal_h($ven['id'] . ' · ' . $ven['nom']) . '"'
            : ($conf['vendedor'] ? ' class="is-bad" value="' . coscal_h(litoral_usuario()) . ' sin vendedor asignado"'
                : ' value="El del cliente (no se trabaja con vendedores)"'))
        . '></div>';
    echo '<div class="w3"><label for="fLis">Lista de precios</label><select id="fLis">';
    foreach ($listas as $l) {
        echo '<option value="' . coscal_h($l['id']) . '">' . coscal_h($l['id'] . ' · ' . $l['nom']) . '</option>';
    }
    echo '</select></div>';
    if ($reg) {
        echo '<div class="w3"><label for="fTal">Comprobante</label><select id="fTal"></select></div>';
    } else {
        echo '<div class="w4"><span class="fe-tal-lbl">Comprobante</span><select id="fTal" hidden tabindex="-1"></select>'
            . '<div id="fTalVer" class="fe-tal-ver is-vacio" aria-live="polite"><span class="fe-tal-letra">–</span><span class="fe-tal-nom">Elegí el cliente</span></div></div>';
    }
    echo '<div class="w1"><label for="fPv">P. venta</label><input id="fPv" type="text" readonly tabindex="-1"></div>';
    $dtoHtml = '<div class="w1"><label for="fDto">Dto. %</label><input id="fDto" type="text" inputmode="decimal" class="cli-dec fe-num" autocomplete="off"></div>';
    if ($reg) {
        echo '<div class="w2"><label for="fNro">Número</label><input id="fNro" type="text" inputmode="numeric" maxlength="8" data-pad="8" class="fe-num" autocomplete="off" placeholder="00000000"></div>';
        echo '<div class="w3"><label for="fCae">CAE</label><input id="fCae" type="text" inputmode="numeric" maxlength="14" autocomplete="off" placeholder="14 dígitos (si es electrónico)"></div>';
        echo '<div class="w2"><label for="fCaeVto">Vto. CAE</label><input id="fCaeVto" type="date"></div>';
        echo '<div class="w3 chk-end"><button type="button" class="btn secondary" id="btnRegArca">Consultar en ARCA</button></div>';
        echo $dtoHtml;
        echo '<div class="w12 fe-reg-arca" id="feRegArca" hidden></div>';
    } else {
        echo $dtoHtml;
    }
    litoral_cli_sec_close();

    litoral_cli_sec_open('Detalle');
    echo '<div class="w12 fe-lista" id="feLista"></div>';
    echo '<div class="w12 fe-art-row">';
    echo '<div><label for="fArt">Artículo</label><div class="live-search">';
    echo '<input id="fArt" type="text" autocomplete="off" maxlength="40" placeholder="Código, barras o descripción">';
    echo '<div id="suggestArt" class="suggest" hidden></div></div></div>';
    echo '<div><label for="fArtNom">Descripción</label><input id="fArtNom" type="text" readonly></div>';
    echo '<div><label for="fUme">U.M.</label><input id="fUme" type="text" readonly><select id="fUmSel" hidden title="Unidad en que se vende. En Cantidad, la tecla U la cambia."></select></div>';
    echo '<div><label for="fStk">Stock</label><input id="fStk" type="text" readonly class="fe-num"></div>';
    echo '</div>';
    echo '<div class="w12 fe-extra-ver" id="feExtraVer" hidden></div>';
    echo '<div class="w2"><label for="fCan">Cantidad</label><input id="fCan" type="text" inputmode="' . ($conf['dec_um1'] ? 'decimal' : 'numeric') . '" class="cli-dec fe-num" autocomplete="off"'
        . ' title="' . ($conf['dec_um1'] ? 'Hasta ' . $conf['dec_um1'] . ' decimales' : 'Solo enteros') . ' (Parámetros generales)"></div>';
    echo '<div class="w2"><label for="fBon">Bonificación %</label><input id="fBon" type="text" inputmode="decimal" class="cli-dec fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="fPu">Precio unit.</label><input id="fPu" type="text" inputmode="decimal" class="cli-dec fe-num" autocomplete="off"></div>';
    echo '<div class="w2"><label for="fTotL">Total</label><input id="fTotL" type="text" readonly class="fe-num"></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnAddDet" disabled>Sumar</button></div>';
    if ($conf['desc_extra']) {
        echo '<div class="w2 chk-end"><button type="button" class="btn ghost" id="btnExtra" disabled title="Descripción extra del renglón">F2 - Desc. extra</button></div>';
    }
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det fe-det" id="tblFe"><thead><tr>';
    echo '<th>Código</th><th>Descripción</th><th>Cant.</th><th>U.M.</th><th>P. lista</th><th>Bonif. %</th><th>P. unit.</th><th>Descuento</th><th>Total</th><th></th>';
    echo '</tr></thead><tbody></tbody><tfoot><tr><td colspan="2"><strong>Ítems <span id="fItems">0</span></strong></td><td id="fUni">0</td><td colspan="4"></td><td id="fDesc">0,00</td><td id="fTotG">0,00</td><td></td></tr></tfoot></table></div></div>';
    if ($reg) {
        echo '<p class="abm-hint w12">Copiá cantidades y precios del comprobante: la lista solo propone el precio, sin topes de descuento. Solo uno de los dos descuentos por comprobante. Editar (o doble click) sube el renglón para corregirlo.</p>';
    } elseif ($conf['carga']) {
        echo '<p class="abm-hint w12"><strong>Carga rápida</strong>: Enter en el código suma el artículo con cantidad 1 (Editar para cambiarlo).</p>';
    }
    litoral_cli_sec_close();

    litoral_cli_sec_open('Totales');
    echo '<div class="w12"><div class="fe-tot" id="feTot"></div></div>';
    echo '<div class="w12" id="feMedios"></div>';
    echo '<div class="w12 fe-cobro-res" id="feCobroRes" hidden></div>';
    echo '<p class="abm-hint w12" id="feCobHint">' . ($reg ? 'F8 abre el cobro (efectivo, tarjeta, transferencia, cheque, cuenta corriente u otros) y registra.'
        : 'F8 abre el cobro: efectivo, tarjeta, transferencia, cheque, cuenta corriente u otros, o una mezcla.') . '</p>';
    litoral_cli_sec_close();

    echo '<div id="feOk" class="fe-ok" hidden></div>';
    if (!$reg && !$fis) {
        echo '<label class="check fe-pre-chk" for="fPre"><input type="checkbox" id="fPre" disabled> Es presupuesto</label>';
    }
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>' . ($reg ? 'F8 - Registrar' : 'F8 - Grabar') . '</button>';
    echo '<button type="button" class="btn secondary" id="btnRem"' . ($reg ? ' hidden' : '') . '>F9 - Remito</button>';
    echo '<button type="button" class="btn secondary" id="btnNc"' . ($reg ? ' hidden' : '') . '>F10 - Nota de Crédito</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar">Cancelar</button>';
    if (!$reg && !$fis) {
        echo '<button type="button" class="btn secondary fe-pre-btn" id="btnPres">Presupuestos</button>';
    }
    echo '</div></section></div>';

    $cfg = ['modPrecio' => $conf['mod_precio'], 'contStock' => $conf['cont_stock'], 'dmax' => $conf['dmax'], 'dumax' => $conf['dumax'], 'listas' => $listas,
        'ven' => $ven ? $ven['id'] : '', 'usuario' => litoral_usuario(), 'reg' => (bool)$reg, 'fis' => (bool)$fis,
        'vendedor' => $conf['vendedor'], 'carga' => $conf['carga'] && !$reg, 'descExtra' => $conf['desc_extra'], 'decCant' => $conf['dec_um1'], 'decCant2' => $conf['dec_um2'],
        'pedImp' => $conf['ped_imp'] === 1, 'cmdAncho' => $conf['cmd_ancho'], 'pago' => litoral_pago_cfg($pdo), 'mp' => $mp,
        'base' => 'dashboardLitoral.php?menu=facturacion&item=' . ($reg ? 'fac-registrar' : ($fis ? 'fac-fiscal' : 'fac-emitir')) . '&ajax='];
    if ($reg) {
        $cfg = array_merge($cfg, ['modPrecio' => false, 'dmax' => 99.99, 'dumax' => 99.99, 'regTals' => array_values(litoral_reg_tals($pdo))]);
    }
    echo '<script>window.LIT_FE = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE) . ';</script>';
    echo '<script src="litoral_cmd.js?v=1"></script>';
    echo '<script src="litoral_serie.js?v=3"></script>';
    echo <<<'JS'
<script>
(function () {
  var CFG = window.LIT_FE || {};
  var BASE = CFG.base;
  var CLI = 'dashboardLitoral.php?menu=tablas&item=clientes&ajax=buscar&q=';
  var toast = document.getElementById('toast');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast';
    toast.className = 'toast';
    document.body.appendChild(toast);
  }
  var timer;
  function say(t) {
    toast.textContent = t;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 3000);
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function setVal(id, v) { var n = el(id); if (n) n.value = v == null ? '' : String(v); }
  function num(v) { var n = Number(String(v == null ? '' : v).replace(',', '.')); return isNaN(n) ? 0 : n; }
  function r2(n) { return Math.round((n + Number.EPSILON) * 100) / 100; }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function corto(n) { return String(Math.round(n * 100) / 100).replace('.', ','); }
  function tasaTxt(t) { return String(t).replace('.', ','); }
  function hoy() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function getJ(url) { return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }

  var dets = [];
  var pending = null;
  var editando = false;
  var pidiendoSeries = false;
  var cli = null;
  var listaAnt = '';
  // Nota de crédito en curso: { orig: comprobante de origen, prev: cálculo del servidor }.
  var nc = null;

  function dtoGral() { return num(val('fDto')); }
  function letra() {
    var o = el('fTal').selectedOptions[0];
    return o ? o.getAttribute('data-letra') : '';
  }
  function interno() {
    var o = el('fTal').selectedOptions[0];
    return !!o && o.getAttribute('data-int') === '1';
  }
  function remito() {
    var o = el('fTal').selectedOptions[0];
    return !!o && o.getAttribute('data-rem') === '1';
  }
  function presupuesto() {
    var c = el('fPre');
    return !!c && c.checked;
  }
  function opPre() {
    return el('fTal').querySelector('option[data-pre="1"]');
  }
  function credito() {
    var o = el('fTal').selectedOptions[0];
    return !!o && o.getAttribute('data-cred') === '1';
  }

  // Registrar: el talonario se elige (todos los de venta); el cliente solo propone el que le corresponde.
  var talElegido = false, regArca = null;
  function opcionesReg(sel) {
    el('fTal').innerHTML = (CFG.regTals || []).map(function (t) {
      return '<option value="' + esc(t.cod) + '" data-letra="' + esc(t.letra) + '" data-pv="' + esc(t.pv) + '"' + (t.interno ? ' data-int="1"' : '')
        + (t.remito ? ' data-rem="1"' : '') + (t.credito ? ' data-cred="1"' : '') + (t.cod === sel ? ' selected' : '') + '>' + esc(t.cod) + ' · ' + esc(t.des) + '</option>';
    }).join('');
  }
  function nroReg() {
    var n = val('fNro').replace(/\D/g, '');
    return n ? n.padStart(8, '0') : '';
  }
  function pintarArca() {
    var box = el('feRegArca');
    if (!box) return;
    if (!regArca || regArca.tal !== val('fTal') || regArca.nro !== nroReg()) { box.hidden = true; return; }
    var a = regArca.a, notas = [];
    if (dets.length && Math.abs(a.total - totalFac) > 0.005) notas.push('el total cargado ($ ' + money(totalFac) + ') no coincide');
    if (a.fecha && a.fecha !== val('fFec')) notas.push('la fecha cargada no coincide');
    var doc = String(a.docNro || '').replace(/\D/g, '');
    if (cli && doc && doc !== '0' && doc !== String(cli.cuit || '').replace(/\D/g, '')) notas.push('el documento del receptor (' + doc + ') no es el del cliente');
    box.className = 'w12 fe-reg-arca' + (notas.length ? ' is-bad' : ' is-ok');
    box.innerHTML = '<strong>ARCA</strong> · ' + esc(regArca.tal + ' ' + val('fPv').padStart(5, '0') + '-' + regArca.nro) + ' del ' + esc(a.fecha.split('-').reverse().join('/')) + ' · total <strong>$ ' + money(a.total) + '</strong>'
      + ' · CAE ' + esc(a.cae || '—') + (a.vto ? ' vence ' + esc(a.vto.split('-').reverse().join('/')) : '')
      + (notas.length ? '<br>Atención: ' + esc(notas.join('; ')) + '.' : (dets.length ? ' · coincide con lo cargado.' : ''));
    box.hidden = false;
  }
  function consultarArca() {
    if (!editando || !CFG.reg) return;
    if (interno()) { say('Los comprobantes internos no están en ARCA.'); return; }
    var nro = nroReg();
    if (!nro) { say('Cargá el número del comprobante.'); el('fNro').focus(); return; }
    var b = el('btnRegArca');
    b.disabled = true; b.textContent = 'Consultando…';
    getJ(BASE + 'reg-arca&tal=' + encodeURIComponent(val('fTal')) + '&nro=' + nro).then(function (d) {
      if (!d.ok) { regArca = null; pintarArca(); say(d.error); window.alert(d.error); return; }
      regArca = { tal: val('fTal'), nro: nro, a: d.arca };
      setVal('fNro', nro);
      if (d.arca.cae) setVal('fCae', d.arca.cae);
      if (d.arca.vto) setVal('fCaeVto', d.arca.vto);
      if (d.arca.fecha) setVal('fFec', d.arca.fecha);
      pintarArca();
      say('Datos de ARCA cargados: revisá que coincidan con lo cargado.');
    }).catch(function () { say('No se pudo consultar ARCA.'); })
      .finally(function () { b.disabled = !editando; b.textContent = 'Consultar en ARCA'; });
  }
  function hayRems() { return dets.some(function (r) { return r.rem; }); }

  function calcRow(r) {
    if (r.rem) return { pu: r.pu, total: r.total, desc: 0 };
    var g = dtoGral();
    var pu = r.bonif > 0 ? r2(r.base * (1 - r.bonif / 100)) : r.base;
    if (g > 0) pu = r2(pu * (1 - g / 100));
    var total = r2(pu * r.cant);
    return { pu: pu, total: total, desc: r2(r.lista * r.cant - total) };
  }

  function usado(cod, sinIdx) {
    var u = 0;
    dets.forEach(function (r, i) {
      if (i === sinIdx || r.rem) return;
      if (r.codigo === cod) u += r.cant * (r.eq || 1);
    });
    return u;
  }

  function faltaStock(art, cant) {
    if (!CFG.contStock || art.stock === null || credito()) return '';
    if (usado(art.codigo) + cant <= art.stock) return '';
    return art.kit
      ? 'No hay kits armados suficientes de ' + art.codigo + ': hay ' + corto(art.stock) + '. Armalos en Artículos › Kits.'
      : 'No hay stock suficiente de ' + art.codigo + ': hay ' + corto(art.stock) + (art.um === 2 ? ' ' + art.umed1 + ' y ' + corto(cant / art.eq) + ' ' + art.umed + ' son ' + corto(Math.round(cant * 10000) / 10000) + ' ' + art.umed1 : '') + '.';
  }

  // Mismo cálculo que litoral_fg_calc: neto gravado sin IVA y percepciones si superan el mínimo del régimen.
  function percs(porT, total) {
    if (!cli || !cli.perc || interno() || !dets.length) return [];
    var keys = Object.keys(porT).sort(function (a, b) { return Number(b) - Number(a); });
    var np = 0;
    if (letra() === 'C') {
      keys.forEach(function (k) { var t = Number(k); if (t > 0) np += porT[k] / (1 + t / 100); });
    } else {
      var acum = 0;
      keys.forEach(function (k, i) {
        var f = i === keys.length - 1 ? r2(total - acum) : r2(porT[k]);
        acum += f;
        var t = Number(k);
        if (t > 0) np += r2(f / (1 + t / 100));
      });
    }
    np = r2(np);
    var out = [];
    [['dgr', 'Percepción IIBB'], ['mun', 'Percepción municipal']].forEach(function (x) {
      var r = cli.perc[x[0]];
      if (!r || Number(r.met) !== 1 || np <= Number(r.min)) return;
      var imp = r2(np * Number(r.pct) / 100);
      if (imp > 0) out.push({ nom: x[1], pct: Number(r.pct), imp: imp });
    });
    return out;
  }

  function ncTotal(r) { return Math.abs(r.cant - r.cantOrig) < 0.000001 ? r.total : r2(r.pu * r.cant); }

  var ncSeq = 0, ncTimer = null;
  function ncPreview() {
    nc.prev = null;
    clearTimeout(ncTimer);
    if (!dets.length) { renderTotNc(); return; }
    var seq = ++ncSeq;
    ncTimer = setTimeout(function () {
      fetch(BASE + 'nc-prev', {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(ncBody())
      }).then(function (r) { return r.json(); }).then(function (d) {
        if (!nc || seq !== ncSeq) return;
        if (!d.ok) { nc.error = d.error || 'No se pudo calcular.'; renderTotNc(); return; }
        nc.error = '';
        nc.prev = d.prev;
        renderTotNc();
      }).catch(function () { if (nc && seq === ncSeq) { nc.error = 'No se pudo calcular la nota de crédito.'; renderTotNc(); } });
    }, 250);
    renderTotNc();
  }

  function renderTotNc() {
    var items = r2(dets.reduce(function (s, r) { return s + ncTotal(r); }, 0));
    var p = nc.prev;
    var h = '<div><span>Ítems</span><strong>' + money(items) + '</strong></div>';
    if (nc.error) {
      h += '<p class="fe-tot-note is-bad">' + esc(nc.error) + '</p>';
    } else if (!p) {
      h += '<p class="fe-tot-note">' + (dets.length ? 'Calculando…' : 'Sin renglones: Cancelar para salir de la nota de crédito.') + '</p>';
    } else {
      if (p.percDgr > 0) h += '<div class="fe-perc"><span>Percepción IIBB</span><strong>' + money(p.percDgr) + '</strong></div>';
      if (p.percMun > 0) h += '<div class="fe-perc"><span>Percepción municipal</span><strong>' + money(p.percMun) + '</strong></div>';
      h += '<div class="fe-tot-big"><span>Total nota de crédito' + (p.completa ? ' (total)' : ' (parcial)') + '</span><strong>$ ' + money(p.total) + '</strong></div>';
    }
    el('feTot').innerHTML = h;
    totalFac = p ? p.total : 0;
    var dev = p ? [['Efectivo', p.efectivo], ['A cuenta corriente (queda a favor)', p.ctacte], ['Tarjeta (anula los cupones)', p.tarjeta], ['Cheques (salen de la cartera)', p.cheques], ['Transferencias (se borra el movimiento de banco)', p.transf], ['Otros', p.otros]]
      .filter(function (x) { return x[1] > 0.004; }) : [];
    el('feMedios').innerHTML = dev.length ? '<div class="cat-scroll"><table class="cat-det"><thead><tr><th>Se devuelve por</th><th class="num">Importe</th></tr></thead><tbody>'
      + dev.map(function (x) { return '<tr><td>' + esc(x[0]) + '</td><td class="num">' + money(x[1]) + '</td></tr>'; }).join('') + '</tbody></table></div>' : '';
    var notas = p && p.notas ? p.notas : [];
    el('feCobroRes').innerHTML = notas.map(function (t) { return '<span>' + esc(t) + '</span>'; }).join('<br>');
    el('feCobroRes').hidden = !notas.length;
  }

  function renderTot() {
    if (nc) { ncPreview(); return; }
    var porT = {};
    var total = 0;
    dets.forEach(function (r) {
      var c = calcRow(r);
      total += c.total;
      r.partes.forEach(function (p) {
        var k = String(p.t);
        porT[k] = (porT[k] || 0) + c.total * p.p;
      });
    });
    total = r2(total);
    var box = el('feTot');
    var h = '';
    var difPre = dets.filter(function (r) { return r.pre && r.prePu != null && Math.abs(r.base - r.prePu) > 0.009; });
    if (presupuesto()) {
      h += '<p class="fe-tot-note">Presupuesto: no descuenta stock, no mueve caja y no va a ARCA. F8 lo graba.</p>';
    } else if (remito()) {
      h += '<p class="fe-tot-note">Remito: descuenta stock, no se cobra ni va a ARCA. Se factura después desde el aviso del cliente.</p>';
    } else if (interno()) {
      h += '<p class="fe-tot-note">Comprobante interno: no se informa a ARCA ni discrimina IVA.</p>';
    } else if (letra() === 'C') {
      h += '<p class="fe-tot-note">Factura C: el IVA no se discrimina.</p>';
    } else {
      var ng = 0;
      Object.keys(porT).map(Number).sort(function (a, b) { return b - a; }).forEach(function (t) {
        var f = porT[String(t)];
        if (t <= 0) { ng += f; return; }
        var neto = r2(f / (1 + t / 100));
        h += '<div><span>Neto ' + tasaTxt(t) + '%</span><strong>' + money(neto) + '</strong></div>';
        h += '<div><span>IVA ' + tasaTxt(t) + '%</span><strong>' + money(r2(f - neto)) + '</strong></div>';
      });
      if (ng > 0) h += '<div><span>No gravado / exento</span><strong>' + money(r2(ng)) + '</strong></div>';
      if (!h) h = '<div><span>Neto</span><strong>0,00</strong></div><div><span>IVA</span><strong>0,00</strong></div>';
    }
    if (difPre.length && !presupuesto()) {
      h += '<p class="fe-tot-note">Cambio de precios, no impide facturar. Se carga el precio de hoy: '
        + difPre.map(function (r) { return esc(r.codigo) + ' presupuesto ' + money(r.prePu) + ' · hoy ' + money(r.base); }).join(' · ') + '.</p>';
    }
    var errCli = cli && !interno() ? (CFG.reg ? cli.percError : cli.ivaError || cli.percError) : '';
    if (errCli) {
      h += '<p class="fe-tot-note is-bad">' + esc(errCli) + '</p>';
    } else {
      percs(porT, total).forEach(function (p) {
        h += '<div class="fe-perc"><span>' + esc(p.nom) + ' ' + tasaTxt(p.pct) + '%</span><strong>' + money(p.imp) + '</strong></div>';
        total = r2(total + p.imp);
      });
    }
    if (CFG.reg && credito()) h = '<p class="fe-tot-note">Comprobante de crédito: la mercadería vuelve al stock y lo de cuenta corriente queda a favor del cliente.</p>' + h;
    h += '<div class="fe-tot-big"><span>Total</span><strong>$ ' + money(total) + '</strong></div>';
    box.innerHTML = h;
    totalFac = total;
    el('feMedios').innerHTML = '';
    el('feCobroRes').hidden = true;
    if (!el('feCobModal').hidden) pintarCobro();
    if (CFG.reg) pintarArca();
  }

  var totalFac = 0;
  // Cobro: efectivo, transferencia, cuenta corriente y otros se escriben directo; tarjetas (cupones, sin recargo) y cheques van en "medios".
  // Lo que se manda como efectivo es total − los demás medios; si el efectivo escrito sobra, la diferencia es vuelto.
  var PAGO = CFG.pago || { planes: [], bancos: [], cuentas: [] };
  var medios = [], recargo = null, recSeq = 0, recTimer = null, cobTipo = '';
  // efeAuto: el efectivo lo puso el sistema (total o resto) y los otros medios lo reemplazan. Si lo escribió la persona, es plata ya cobrada:
  // tarjeta + cheques + transferencia + cta. cte. + otros no pueden superar total − ese efectivo.
  var efeAuto = true;
  var MED_NOM = { efe: 'Efectivo', tar: 'Tarjeta', che: 'Cheque', tra: 'Transferencia', cta: 'Cuenta corriente', otr: 'Otros' };
  var COB_IN = ['efe', 'tra', 'cta', 'otr'];
  function planDe(id) { return PAGO.planes.filter(function (p) { return p.id === Number(id); })[0] || null; }
  function bancoNom(c) { var b = PAGO.bancos.filter(function (x) { return x[0] === c; })[0]; return b ? b[1] : ''; }
  function sumMedios(tipo) { return r2(medios.reduce(function (s, m) { return s + (!tipo || m.tipo === tipo ? m.importe : 0); }, 0)); }
  function cobIn(t) { return r2(num(val('cob_' + t))); }
  function soloEfeCta() { return CFG.reg && credito(); }
  function soloEfe() { return interno() && !remito() && !credito(); }
  function interesEst() {
    if (CFG.reg) return 0;
    return r2(medios.reduce(function (s, m) { var p = m.tipo === 'tar' ? planDe(m.plan) : null; return s + (p ? r2(m.importe * p.interes / 100) : 0); }, 0));
  }
  function noEfectivo() { return r2(sumMedios() + cobIn('tra') + cobIn('cta') + cobIn('otr')); }
  // falta > 0: no alcanza · falta < 0 y vuelto: el efectivo sobra · exceso: los otros medios superan el total
  function efeFijo() { return efeAuto ? 0 : cobIn('efe'); }
  // Lo máximo que pueden sumar los medios que no son efectivo.
  function limiteOtros() { return Math.max(0, r2(totalFac - efeFijo())); }
  function estadoCobro() {
    var otros = noEfectivo(), efe = cobIn('efe');
    var falta = r2(totalFac - otros - efe);
    var lim = limiteOtros();
    var exceso = r2(otros - lim);
    return { otros: otros, efe: efe, falta: Math.max(0, falta), vuelto: falta < 0 && exceso <= 0.004 ? r2(-falta) : 0, exceso: exceso > 0.004 ? exceso : 0, limite: lim };
  }
  function fechaTxt(f) { return f ? f.split('-').reverse().join('/') : ''; }
  function medioDet(m) {
    if (m.tipo === 'tar') { var p = planDe(m.plan); return (p ? p.nom : 'Plan ' + m.plan) + (m.cupon ? ' · cupón ' + m.cupon : '') + (m.lote ? ' · lote ' + m.lote : '') + (m.auto ? ' · aut. ' + m.auto : ''); }
    if (m.tipo === 'che') return bancoNom(m.banco) + ' · cta. ' + m.cuenta + ' · nº ' + m.nro + ' · vence ' + fechaTxt(m.vto) + ' · ' + m.titular;
    return '';
  }
  function pagoBody() {
    var cta = cobIn('cta'), tra = cobIn('tra');
    return {
      efectivo: Math.max(0, r2(totalFac - noEfectivo())), ctacte: cta, dias: cta > 0 ? val('cob_dias') : 0, otros: cobIn('otr'),
      cupones: medios.filter(function (m) { return m.tipo === 'tar'; }).map(function (m) { return { plan: m.plan, monto: m.importe, cupon: m.cupon, lote: m.lote, auto: m.auto }; }),
      cheques: medios.filter(function (m) { return m.tipo === 'che'; }).map(function (m) {
        return { banco: m.banco, suc: m.suc, cuenta: m.cuenta, nro: m.nro, vto: m.vto, importe: m.importe, titular: m.titular, cuit: m.cuit };
      }),
      transf: tra > 0 ? [{ importe: tra, mp: mpUsa() && mpPago ? mpPago.id : '' }] : []
    };
  }

  // ---------- Mercado Pago dentro de Transferencia: QR con el importe o número de operación (los dos se validan contra Mercado Pago)
  var mpPago = null, mpOrd = null, mpTimer = null, mpBusy = false;
  function mpUsa() { return !!CFG.mp && !!el('cobMp') && !soloEfe() && !soloEfeCta() && cobIn('tra') > 0 && !el('mpOtro').checked; }
  function mpFalta() { return mpUsa() && !mpPago; }
  function mpJ(acc, q, body) {
    var o = body ? { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : { credentials: 'same-origin' };
    return fetch(BASE + acc + (q || ''), o).then(function (r) { return r.json(); })
      .then(function (d) { if (!d.ok) throw new Error(d.error || 'Error con Mercado Pago.'); return d.r; });
  }
  function mpErr(t) { if (!el('mpErr')) return; el('mpErr').textContent = t || ''; el('mpErr').hidden = !t; }
  function mpDet(p) { return [p.medio, p.pagador].filter(function (x) { return x; }).join(' · ') || p.det || ''; }
  function mpFinQr() { clearInterval(mpTimer); mpTimer = null; mpOrd = null; }
  function mpCancelar() {
    if (!mpOrd) return;
    var ref = mpOrd.ref;
    mpFinQr();
    mpJ('mp-cancelar', '', { ref: ref }).then(function (r) {
      if (r.estado === 'APROBADO' && r.pago && !mpPago) {
        mpPago = { id: String(r.pago.id), det: mpDet(r.pago), importe: r.importe };
        say('Ese QR ya estaba pagado: operación ' + r.pago.id + '.');
        pintarCobro();
      }
    }).catch(function () {});
  }
  function mpQr() {
    var tra = cobIn('tra');
    if (tra <= 0 || mpOrd) return;
    mpErr('');
    el('mpBtnQr').disabled = true;
    mpJ('mp-qr', '', { importe: tra, desc: 'Venta' + (cli ? ' ' + cli.razon : '') }).then(function (r) {
      mpOrd = { ref: r.ref, importe: r.importe, img: r.qr, fin: Date.now() + r.restan * 1000, txt: 'Esperando el pago…', det: '' };
      mpTimer = setInterval(mpConsultar, 3000);
      pintarCobro();
    }).catch(function (e) { mpErr(e.message); }).finally(function () { el('mpBtnQr').disabled = false; pintarCobro(); });
  }
  function mpConsultar() {
    if (!mpOrd || mpBusy) return;
    var ref = mpOrd.ref;
    mpBusy = true;
    mpJ('mp-estado', '&ref=' + encodeURIComponent(ref)).then(function (r) {
      if (!mpOrd || mpOrd.ref !== ref) return;
      if (r.estado === 'APROBADO' && r.pago) {
        mpFinQr();
        mpPago = { id: String(r.pago.id), det: mpDet(r.pago), importe: r.importe };
        say('Mercado Pago: pago aprobado.');
      } else if (r.estado === 'VENCIDO' || r.estado === 'CANCELADO') {
        mpFinQr();
        mpErr(r.estado === 'VENCIDO' ? 'El QR venció sin pago. Generá otro, o si el cliente pagó igual, cargá el número de operación.' : 'El QR se canceló.');
      } else {
        mpOrd.txt = r.estado === 'RECHAZADO' ? 'Pago rechazado: el cliente puede volver a intentar.' : r.estado === 'EN_PROCESO' ? 'Pago en proceso…' : 'Esperando el pago…';
        mpOrd.det = r.aviso || (r.ultimo ? r.ultimo.estado + (r.ultimo.medio ? ' · ' + r.ultimo.medio : '') : '');
      }
      pintarCobro();
    }).catch(function () {
      if (!mpOrd || mpOrd.ref !== ref) return;
      mpOrd.det = 'Sin respuesta de Mercado Pago, se sigue intentando. Si el cliente ya pagó, cargá el número de operación.';
      pintarCobro();
    }).finally(function () { mpBusy = false; });
  }
  function mpValidar() {
    var nro = el('mpNro').value.replace(/\D/g, ''), tra = cobIn('tra');
    if (!nro) { mpErr('Escribí el número de operación que figura en el comprobante de Mercado Pago.'); el('mpNro').focus(); return; }
    mpErr('');
    el('mpBtnVal').disabled = true;
    mpJ('mp-validar', '&nro=' + nro + '&importe=' + tra.toFixed(2)).then(function (r) {
      if (!r.encontrado) { mpErr(r.msg); return; }
      if (!r.valido) {
        mpErr('No se puede usar: ' + r.checks.filter(function (c) { return !c.ok; }).map(function (c) { return c.txt; }).join(' · ') + '.');
        return;
      }
      mpCancelar();
      mpPago = { id: String(r.pago.id), det: mpDet(r.pago), importe: tra };
      say('Operación ' + r.pago.id + ' validada.');
    }).catch(function (e) { mpErr(e.message); }).finally(function () { el('mpBtnVal').disabled = false; pintarCobro(); });
  }
  function mpLimpiar() {
    mpCancelar();
    mpPago = null;
    if (!el('cobMp')) return;
    el('mpOtro').checked = false;
    el('mpNro').value = '';
    mpErr('');
  }
  function pintarMp() {
    var box = el('cobMp');
    if (!box) return;
    var tra = cobIn('tra');
    var on = !!CFG.mp && !soloEfe() && !soloEfeCta() && tra > 0;
    box.hidden = !on;
    if (mpPago && Math.abs(mpPago.importe - tra) > 0.004) { mpPago = null; mpErr('Cambió el importe de la transferencia: volvé a cobrar o validar.'); }
    if (mpOrd && (!on || Math.abs(mpOrd.importe - tra) > 0.004)) mpCancelar();
    if (!on) return;
    var otro = el('mpOtro').checked;
    el('mpImp').textContent = '$ ' + money(tra);
    el('mpAcc').hidden = otro || !!mpPago;
    el('mpBtnQr').hidden = !!mpOrd;
    el('mpQr').hidden = otro || !mpOrd;
    el('mpOk').hidden = otro || !mpPago;
    if (mpOrd) {
      var s = Math.max(0, Math.round((mpOrd.fin - Date.now()) / 1000));
      el('mpQrImg').src = mpOrd.img;
      el('mpQrEst').textContent = mpOrd.txt;
      el('mpQrDet').textContent = 'El cliente escanea el QR impreso de la caja ' + CFG.mp.caja + ' o este de la pantalla. '
        + (mpOrd.det ? mpOrd.det + ' · ' : '') + 'Vence en ' + Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') + '.';
    }
    if (mpPago) el('mpOkTxt').textContent = '✓ Cobrado con Mercado Pago · operación ' + mpPago.id + (mpPago.det ? ' · ' + mpPago.det : '');
    el('mpOtro').closest('label').hidden = !!mpPago || !!mpOrd;
  }
  if (el('cobMp')) {
    el('mpBtnQr').addEventListener('click', mpQr);
    el('mpBtnVal').addEventListener('click', mpValidar);
    el('mpBtnCan').addEventListener('click', function () { mpCancelar(); pintarCobro(); });
    el('mpBtnOtra').addEventListener('click', function () { mpPago = null; el('mpNro').value = ''; pintarCobro(); el('mpNro').focus(); });
    el('mpOtro').addEventListener('change', function () { if (this.checked) { mpCancelar(); mpPago = null; } mpErr(''); pintarCobro(); });
    el('mpNro').addEventListener('input', function () { var v = this.value.replace(/\D/g, ''); if (this.value !== v) this.value = v; });
    el('mpNro').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); ev.stopPropagation(); mpValidar(); } });
    window.addEventListener('beforeunload', function () {
      if (mpOrd) navigator.sendBeacon && navigator.sendBeacon(BASE + 'mp-cancelar', new Blob([JSON.stringify({ ref: mpOrd.ref })], { type: 'application/json' }));
    });
  }
  function cuerpoFac() {
    var rems = [];
    dets.forEach(function (r) { if (r.rem && rems.indexOf(r.rem) < 0) rems.push(r.rem); });
    return {
      fecha: val('fFec'), cli: cli ? cli.codigo : '', lista: val('fLis'), tal: val('fTal'), dto: val('fDto'),
      dets: dets.filter(function (r) { return !r.rem; }).map(function (r) { return { codigo: r.codigo, nombre: r.nombre, cant: r.cant, um: r.um || 1, bonif: r.bonif, pu: r.base, extra: r.extra || '', series: r.series || [], compSer: r.compSer || {}, pre: r.pre || 0 }; }),
      rems: rems,
      pago: remito() ? { efectivo: 0, ctacte: 0 } : pagoBody(),
      reg: CFG.reg ? { nro: nroReg(), cae: val('fCae'), caeVto: val('fCaeVto') } : null
    };
  }
  function claveRec() { return JSON.stringify(cuerpoFac()); }
  function recargoListo() { return interesEst() > 0 && recargo && recargo.key === claveRec() ? recargo : null; }
  function pedirRecargo() {
    clearTimeout(recTimer);
    var seq = ++recSeq;
    recTimer = setTimeout(function () {
      var key = claveRec();
      fetch(BASE + 'pago-prev', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: key })
        .then(function (r) { return r.json(); }).then(function (d) {
          if (seq !== recSeq) return;
          recargo = d.ok ? { key: key, recargo: d.prev.recargo, total: d.prev.total } : { key: key, error: d.error || 'No se pudo calcular el recargo.' };
          pintarCobro();
        }).catch(function () { if (seq === recSeq) { recargo = { key: key, error: 'No se pudo calcular el recargo.' }; pintarCobro(); } });
    }, 350);
  }

  // ---------- modal de cobro (F8)
  function pintarCobro() {
    var st = estadoCobro(), est = interesEst(), rc = recargoListo();
    el('cobCli').textContent = cli ? cli.razon + (cli.saldo ? ' · saldo cta. cte. $ ' + money(cli.saldo) : '') : '';
    el('cobTotal').textContent = '$ ' + money(rc && !rc.error ? rc.total : r2(totalFac + est));
    el('cobRec').textContent = est > 0 ? (rc && !rc.error ? 'Incluye recargo de tarjeta $ ' + money(rc.recargo) + ' (sube los precios de los renglones)' : 'Calculando recargo de tarjeta…')
      : 'Comprobante ' + val('fTal');
    if (est > 0 && !rc && !st.exceso) pedirRecargo();
    var soloEC = soloEfeCta(), soloE = soloEfe();
    document.querySelectorAll('#cobTiles .fe-cob-tile').forEach(function (b) {
      var t = b.getAttribute('data-t');
      var imp = COB_IN.indexOf(t) >= 0 ? cobIn(t) : sumMedios(t);
      if (t === 'tar' && rc && !rc.error) imp = r2(imp + rc.recargo);
      var s = b.querySelector('strong');
      if (s) s.textContent = money(imp);
      b.classList.toggle('is-on', imp > 0.004);
      b.classList.toggle('is-sel', t === cobTipo);
      b.hidden = soloE ? t !== 'efe' : soloEC && t !== 'efe' && t !== 'cta';
    });
    el('cobLista').innerHTML = medios.length ? '<table class="cat-det fe-cob-lista"><tbody>'
      + medios.map(function (m, i) {
        return '<tr><td><strong>' + esc(MED_NOM[m.tipo]) + '</strong><small>' + esc(medioDet(m)) + '</small></td><td class="num">$ ' + money(m.importe) + '</td>'
          + '<td><button type="button" class="btn ghost btnCobQuitar" data-i="' + i + '" title="Quitar">✕</button></td></tr>';
      }).join('') + '</tbody></table>' : '';
    var box = el('cobFaltaBox');
    var listo = !st.exceso && st.falta <= 0.004;
    box.classList.toggle('is-falta', !listo);
    box.classList.toggle('is-vuelto', listo && st.vuelto > 0);
    el('cobFaltaLbl').textContent = st.exceso ? 'Los medios superan el total en' : !listo ? 'Falta cobrar' : st.vuelto > 0 ? 'Vuelto' : 'Cobro completo';
    el('cobFalta').textContent = '$ ' + money(st.exceso || (!listo ? st.falta : st.vuelto)) + (listo && !st.vuelto ? ' ✓' : '');
    pintarMp();
    var msg = st.exceso ? (efeFijo() > 0.004 ? 'Con $ ' + money(efeFijo()) + ' de efectivo, tarjeta, cheques, transferencia, cuenta corriente y otros no pueden superar $ ' + money(st.limite) + ': corregí alguno.'
        : 'Tarjeta, cheques, transferencia, cuenta corriente y otros no pueden superar el total: corregí alguno.')
      : rc && rc.error ? rc.error
      : listo && mpFalta() ? (mpOrd ? 'Esperando que el cliente pague el QR de Mercado Pago.' : 'Transferencia: cobrala con el QR de Mercado Pago o validá el número de operación.') : '';
    el('cobMsg').textContent = msg;
    el('cobMsg').hidden = !msg;
    el('btnCobOk').disabled = !listo || !!msg || grabando || (est > 0 && !rc);
  }
  function cobNota() {
    var esInt = interno(), t = [];
    var rems = cuerpoFac().rems;
    if (rems.length) t.push('Incluye ' + rems.length + ' remito(s): no vuelven a descontar stock y quedan facturados.');
    if (CFG.reg) {
      var arcaOk = regArca && regArca.tal === val('fTal') && regArca.nro === nroReg();
      t.push('Registro de ' + val('fTal') + ' ' + val('fPv').padStart(5, '0') + '-' + nroReg() + ': no se pide CAE a ARCA'
        + (esInt ? '.' : val('fCae') ? ' (CAE ' + val('fCae') + ').' : ' (sin CAE).'));
      if (arcaOk && Math.abs(regArca.a.total - totalFac) > 0.005) t.push('ATENCIÓN: ARCA tiene ese comprobante por $ ' + money(regArca.a.total) + '.');
      else if (!esInt && !arcaOk) t.push('No se consultó en ARCA.');
    } else {
      t.push(esInt ? 'Comprobante interno: no se informa a ARCA y se cobra solo en efectivo.' : CFG.fis ? 'Se imprime en ' + fisNombre() + '.' : 'Se pide el CAE a ARCA.');
    }
    el('cobNota').textContent = t.join(' ');
  }
  function abrirCobro() {
    cobTipo = '';
    el('cobForm').hidden = true;
    if (soloEfe()) {
      medios = [];
      ['tra', 'cta', 'otr'].forEach(function (t) { setVal('cob_' + t, ''); });
    }
    // Si solo hay efectivo, arranca con el total seleccionado: se escribe encima lo que entrega el cliente.
    if (!medios.length && ['tra', 'cta', 'otr'].every(function (t) { return !cobIn(t); })) { setVal('cob_efe', totalFac.toFixed(2)); efeAuto = true; }
    cobNota();
    pintarCobro();
    el('feCobModal').hidden = false;
    el('cob_efe').focus();
    el('cob_efe').select();
  }
  function cerrarCobro() {
    clearTimeout(recTimer);
    mpCancelar();
    el('feCobModal').hidden = true;
    el('cobForm').hidden = true;
    cobTipo = '';
  }
  function limpiarCobro() {
    medios = []; recargo = null;
    mpLimpiar();
    COB_IN.concat(['dias']).forEach(function (t) { setVal('cob_' + t, ''); });
    efeAuto = true;
  }
  function ponerResto(t) {
    var st = estadoCobro();
    var actual = cobIn(t);
    var v = t === 'efe' ? r2(totalFac - st.otros) : r2(actual + st.falta);
    if (t !== 'efe' && st.vuelto > 0) v = r2(actual + Math.max(0, totalFac - st.otros));
    setVal('cob_' + t, v > 0 ? v.toFixed(2) : '');
    if (t === 'efe') efeAuto = true;
    pintarCobro();
    el('cob_' + t).focus();
  }

  function campo(w, id, lbl, input) { return '<div class="' + w + '"><label for="' + id + '">' + lbl + '</label>' + input + '</div>'; }
  function inp(id, attrs, v) { return '<input id="' + id + '" type="text" autocomplete="off" ' + (attrs || '') + (v != null && v !== '' ? ' value="' + esc(v) + '"' : '') + '>'; }
  function elegirMedio(tipo) {
    if (grabando) return;
    if (tipo === 'tar' && !PAGO.planes.length) { say('No hay planes de tarjeta: cargalos en Tablas Generales › Tarjetas.'); return; }
    var st = estadoCobro();
    // Lo que falta sin contar el efectivo escrito: el cupón o cheque suele reemplazar parte del efectivo.
    var falta = Math.max(0, r2(limiteOtros() - st.otros));
    var imp = falta > 0 ? falta.toFixed(2) : '';
    var cuit = String(cli.cuit || '').replace(/\D/g, '');
    var h = '';
    if (tipo === 'tar') {
      h = campo('w6', 'mPlan', 'Tarjeta y plan', '<select id="mPlan">' + PAGO.planes.map(function (p) { return '<option value="' + p.id + '">' + esc(p.nom) + '</option>'; }).join('') + '</select>')
        + campo('w3', 'mImp', CFG.reg ? 'Importe' : 'Importe (sin recargo)', inp('mImp', 'inputmode="decimal" class="fe-num"', imp))
        + campo('w3', 'mCup', 'Cupón', inp('mCup', 'inputmode="numeric" maxlength="20" placeholder="Opcional"'))
        + campo('w3', 'mLote', 'Lote', inp('mLote', 'inputmode="numeric" maxlength="20" placeholder="Opcional"'))
        + campo('w3', 'mAut', 'Autorización', inp('mAut', 'maxlength="20" placeholder="Opcional"'))
        + '<p class="abm-hint w12" id="mRecTxt"></p>';
    } else {
      h = campo('w6', 'mBco', 'Banco', inp('mBco', 'list="feBancos" maxlength="40" placeholder="Código o nombre"'))
        + campo('w3', 'mSuc', 'Sucursal', inp('mSuc', 'maxlength="20" placeholder="Opcional"'))
        + campo('w3', 'mCta', 'Cuenta', inp('mCta', 'maxlength="20"'))
        + campo('w3', 'mNro', 'Número', inp('mNro', 'inputmode="numeric" maxlength="8" data-pad="8" placeholder="8 dígitos"'))
        + campo('w3', 'mVto', 'Vencimiento', '<input id="mVto" type="date" value="' + esc(val('fFec') || hoy()) + '">')
        + campo('w3', 'mImp', 'Importe', inp('mImp', 'inputmode="decimal" class="fe-num"', imp))
        + campo('w3', 'mCuit', 'CUIT titular', inp('mCuit', 'inputmode="numeric" maxlength="11" placeholder="Opcional"', cuit.length === 11 ? cuit : ''))
        + campo('w12', 'mTit', 'Titular', inp('mTit', 'maxlength="50"', cli.razon));
    }
    cobTipo = tipo;
    el('cobFormTit').textContent = tipo === 'tar' ? 'Agregar cupón de tarjeta' : 'Agregar cheque';
    el('cobCampos').innerHTML = h;
    el('cobErr').hidden = true;
    el('cobForm').hidden = false;
    if (tipo === 'tar') { el('mPlan').addEventListener('change', recTxt); el('mImp').addEventListener('input', recTxt); recTxt(); }
    pintarCobro();
    var f = el('cobCampos').querySelector('select, input');
    if (f) { f.focus(); if (f.select) f.select(); }
  }
  function recTxt() {
    var p = planDe(val('mPlan')), m = r2(num(val('mImp')));
    el('mRecTxt').textContent = CFG.reg ? 'Registrar: sin recargo (los precios ya vienen del comprobante).' : p && p.interes > 0
      ? 'Recargo del plan ' + String(p.interes).replace('.', ',') + ' %: $ ' + money(r2(m * p.interes / 100)) + ' (sube los precios de los renglones).' : 'Sin recargo.';
  }
  function bancoDe(id) {
    var v = val(id), cod = v.split(' ')[0];
    if (bancoNom(cod)) return cod;
    var low = v.toLowerCase();
    var m = PAGO.bancos.filter(function (b) { return low && b[1].toLowerCase() === low; })[0];
    return m ? m[0] : '';
  }
  function cuitOk(c) {
    if (!/^\d{11}$/.test(c)) return false;
    var s = 0;
    [5, 4, 3, 2, 7, 6, 5, 4, 3, 2].forEach(function (p, i) { s += Number(c[i]) * p; });
    var dv = 11 - s % 11;
    dv = dv === 11 ? 0 : dv === 10 ? 9 : dv;
    return dv === Number(c[10]);
  }
  function cobErr(t, id) { el('cobErr').textContent = t; el('cobErr').hidden = false; if (id && el(id)) el(id).focus(); }
  function agregarMedio() {
    var imp = r2(num(val('mImp'))), m = { tipo: cobTipo, importe: imp };
    if (imp <= 0) { cobErr('El importe tiene que ser mayor a cero.', 'mImp'); return; }
    var queda = r2(limiteOtros() - estadoCobro().otros);
    if (imp > queda + 0.004) {
      cobErr(efeFijo() > 0.004 ? 'Con $ ' + money(efeFijo()) + ' de efectivo, los demás medios no pueden superar $ ' + money(limiteOtros()) + ': acá podés cargar hasta $ ' + money(Math.max(0, queda)) + '.'
        : 'El importe supera lo que falta cobrar: podés cargar hasta $ ' + money(Math.max(0, queda)) + '.', 'mImp');
      return;
    }
    if (cobTipo === 'tar') {
      m.plan = Number(val('mPlan')); m.cupon = val('mCup').replace(/\D/g, ''); m.lote = val('mLote').replace(/\D/g, ''); m.auto = val('mAut');
    } else {
      m.banco = bancoDe('mBco'); m.suc = val('mSuc'); m.cuenta = val('mCta'); m.nro = val('mNro').replace(/\s+/g, ''); m.vto = val('mVto');
      m.titular = val('mTit'); m.cuit = val('mCuit').replace(/\D/g, '');
      if (!m.banco) { cobErr('Elegí el banco de la lista.', 'mBco'); return; }
      if (!m.cuenta) { cobErr('Falta la cuenta del cheque.', 'mCta'); return; }
      if (!/^\d{1,8}$/.test(m.nro) || !+m.nro) { cobErr('El número del cheque son 8 dígitos.', 'mNro'); return; }
      m.nro = m.nro.padStart(8, '0');
      if (!m.vto) { cobErr('Falta el vencimiento.', 'mVto'); return; }
      if (!m.titular) { cobErr('Falta el titular.', 'mTit'); return; }
      if (m.cuit && !cuitOk(m.cuit)) { cobErr('El CUIT del titular no es válido.', 'mCuit'); return; }
      if (medios.some(function (x) { return x.tipo === 'che' && x.banco === m.banco && x.cuenta === m.cuenta && x.nro === m.nro; })) { cobErr('Ese cheque ya está cargado.', 'mNro'); return; }
    }
    medios.push(m);
    // El efectivo que estaba escrito se achica en lo que cubre el cupón o cheque.
    var efe = cobIn('efe');
    if (efe > 0 && efeAuto) { var nuevo = Math.max(0, r2(efe - imp)); setVal('cob_efe', nuevo > 0 ? nuevo.toFixed(2) : ''); }
    cobTipo = '';
    el('cobForm').hidden = true;
    pintarCobro();
    el('cob_efe').focus();
  }
  document.querySelectorAll('#cobTiles .fe-cob-btn').forEach(function (b) {
    b.addEventListener('click', function () { elegirMedio(b.getAttribute('data-t')); });
  });
  document.querySelectorAll('#cobTiles .fe-cob-resto-btn').forEach(function (b) {
    b.addEventListener('click', function () { ponerResto(b.getAttribute('data-r')); });
  });
  COB_IN.forEach(function (t, i) {
    var n = el('cob_' + t);
    n.addEventListener('input', function () { soloDec.call(n); if (t === 'efe') efeAuto = false; pintarCobro(); });
    n.addEventListener('focus', function () { n.select(); });
    n.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      if (!el('btnCobOk').disabled) { aceptarCobro(); return; }
      if (t === 'tra' && mpFalta() && !mpOrd) { el('mpBtnQr').focus(); return; }
      var sig = COB_IN.slice(i + 1).concat(COB_IN.slice(0, i + 1)).map(function (x) { return el('cob_' + x); })
        .filter(function (x) { return !x.closest('.fe-cob-tile').hidden; })[0];
      if (sig) sig.focus();
    });
  });
  el('cob_dias').addEventListener('input', function () { var v = this.value.replace(/\D/g, ''); if (this.value !== v) this.value = v; });
  el('btnCobAdd').addEventListener('click', agregarMedio);
  el('btnCobFormX').addEventListener('click', function () { cobTipo = ''; el('cobForm').hidden = true; pintarCobro(); el('cob_efe').focus(); });
  // Enter pasa al campo siguiente; agrega el cheque / cupón en el último (en el cheque, al terminar el Importe: CUIT y titular ya vienen cargados).
  el('cobCampos').addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    ev.preventDefault();
    var campos = Array.prototype.slice.call(el('cobCampos').querySelectorAll('select, input')).filter(function (x) { return !x.disabled && x.type !== 'hidden'; });
    var i = campos.indexOf(ev.target);
    if (i < 0 || i === campos.length - 1 || (cobTipo === 'che' && ev.target.id === 'mImp')) { agregarMedio(); return; }
    var sig = campos[i + 1];
    sig.focus();
    if (sig.select) sig.select();
  });
  el('cobLista').addEventListener('click', function (e) {
    var b = e.target.closest('.btnCobQuitar');
    if (!b || grabando) return;
    medios.splice(Number(b.getAttribute('data-i')), 1);
    pintarCobro();
  });
  el('btnCobOk').addEventListener('click', function () { aceptarCobro(); });
  el('btnCobVolver').addEventListener('click', cerrarCobro);

  function ncNombre(r) {
    return esc(r.nombre) + (r.kit ? ' <span class="fe-tag">Kit</span>' : '') + ' <span class="fe-tag">hasta ' + corto(r.disp) + '</span>' + serieRen(r, editando)
      + serieComps(r).map(function (k) { return '<div class="ser-txt-ren">' + esc(k.codigo + ' ' + k.nombre) + '</div>' + serieCompRen(r, k, editando); }).join('');
  }
  function renderDetsNc() {
    var tb = document.querySelector('#tblFe tbody');
    var uni = 0, tot = 0;
    tb.innerHTML = dets.map(function (r, i) {
      uni += r.cant; tot += ncTotal(r);
      return '<tr data-i="' + i + '"' + (r.kit ? ' class="fe-kit"' : '') + '><td>' + esc(r.codigo) + '</td><td>' + ncNombre(r) + '</td>'
        + '<td><input type="text" inputmode="decimal" class="fe-num fe-nc-cant" value="' + esc(corto(r.cant)) + '" aria-label="Cantidad a acreditar"></td>'
        + '<td>' + esc(r.umed) + '</td><td></td><td></td><td>' + money(r.pu) + '</td><td></td><td class="fe-nc-tot"><strong>' + money(ncTotal(r)) + '</strong></td>'
        + '<td>' + (editando ? '<span class="fe-acc"><button type="button" class="btn ghost btnQuitar">Quitar</button></span>' : '') + '</td></tr>';
    }).join('');
    el('fItems').textContent = dets.length;
    el('fUni').textContent = corto(uni);
    el('fDesc').textContent = '';
    el('fTotG').textContent = money(tot);
    renderTot();
  }

  function renderDets() {
    if (nc) { renderDetsNc(); return; }
    var tb = document.querySelector('#tblFe tbody');
    var uni = 0, desc = 0, tot = 0;
    var remVisto = {}, preVisto = {};
    tb.innerHTML = dets.map(function (r, i) {
      var c = calcRow(r);
      uni += r.cant; desc += Math.max(c.desc, 0); tot += c.total;
      if (r.rem) {
        var prim = !remVisto[r.rem];
        remVisto[r.rem] = true;
        var hr = '<tr data-i="' + i + '" class="fe-rem-row' + (r.kit ? ' fe-kit' : '') + '"><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre)
          + (r.kit ? ' <span class="fe-tag">Kit</span>' : '') + ' <span class="fe-tag fe-tag-rem">Remito ' + esc(r.remNro) + '</span></td><td>' + corto(r.cant)
          + '</td><td>' + esc(r.umed) + '</td><td>' + money(r.pu) + '</td><td></td><td>' + money(r.pu) + '</td><td></td><td><strong>' + money(r.total) + '</strong></td><td>'
          + (editando && prim ? '<span class="fe-acc"><button type="button" class="btn ghost btnQuitarRem" data-rem="' + r.rem + '">Quitar remito</button></span>' : '') + '</td></tr>';
        (r.comps || []).forEach(function (k) {
          hr += '<tr class="fe-comp" data-i="' + i + '"><td>' + esc(k.codigo) + '</td><td>' + esc(k.nombre) + '</td><td>' + corto(k.cant * r.cant) + '</td><td></td><td colspan="6"></td></tr>';
        });
        return hr;
      }
      var h = '<tr data-i="' + i + '"' + (r.kit ? ' class="fe-kit"' : '') + '><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre)
        + (r.kit ? ' <span class="fe-tag">Kit' + (r.kitDto ? (r.kitDtoTipo === '$' ? ' −$' + money(r.kitDto) : ' −' + tasaTxt(r.kitDto) + '%') : '') + '</span>' : '')
        + (r.pre ? ' <span class="fe-tag fe-tag-pre">Presupuesto ' + esc(r.preNro) + '</span>' : '')
        + (r.pre && r.prePu != null && Math.abs(r.base - r.prePu) > 0.009 ? ' <span class="fe-tag fe-tag-pre-aviso">presupuesto ' + money(r.prePu) + '</span>' : '')
        + (!r.pre && r.base > r.lista ? ' <span class="fe-tag">precio modificado</span>' : '')
        + (r.extra ? '<div class="fe-extra">' + esc(r.extra) + '</div>' : '')
        + serieRen(r, editando)
        + '</td><td>' + corto(r.cant) + '</td><td>' + esc(r.umed) + '</td><td>' + money(r.lista) + '</td><td>'
        + (r.bonif ? corto(r.bonif) : '') + '</td><td>' + money(c.pu) + '</td><td>' + (c.desc > 0 ? money(c.desc) : '') + '</td><td><strong>'
        + money(c.total) + '</strong></td><td>' + (editando ? '<span class="fe-acc">'
          + (r.pre && !preVisto[r.pre] ? '<button type="button" class="btn ghost btnQuitarPre" data-pre="' + r.pre + '">Quitar presupuesto</button>' : '')
          + '<button type="button" class="btn ghost btnEditar">Editar</button><button type="button" class="btn ghost btnQuitar">Quitar</button></span>' : '') + '</td></tr>';
      if (r.pre) preVisto[r.pre] = true;
      (r.comps || []).forEach(function (k) {
        h += '<tr class="fe-comp" data-i="' + i + '"><td>' + esc(k.codigo) + '</td><td>' + esc(k.nombre) + (k.serie ? serieCompRen(r, k, editando) : '') + '</td><td>' + corto(k.cant * r.cant)
          + '</td><td></td><td colspan="6"></td></tr>';
      });
      return h;
    }).join('');
    el('fItems').textContent = dets.length;
    el('fUni').textContent = corto(uni);
    el('fDesc').textContent = money(desc);
    el('fTotG').textContent = money(tot);
    renderTot();
  }

  function setEdit(on) {
    editando = on;
    ['fFec', 'fCli', 'fLis', 'fTal', 'fDto', 'fArt', 'fCan', 'fBon', 'fPu', 'btnGrabar', 'btnNc', 'btnRem', 'fNro', 'fCae', 'fCaeVto', 'btnRegArca', 'btnExtra']
      .forEach(function (id) { var n = el(id); if (n) n.disabled = !on; });
    if (on && CFG.reg && interno()) ['fCae', 'fCaeVto', 'btnRegArca'].forEach(function (id) { el(id).disabled = true; });
    syncPre();
    if (CFG.fis) el('fFec').disabled = true;
    if (!CFG.dmax) { el('fDto').disabled = true; el('fDto').placeholder = 'Sin permiso'; }
    if (!CFG.dumax) { el('fBon').disabled = true; el('fBon').placeholder = 'Sin permiso'; }
    el('btnAddDet').disabled = !on;
    if (nc) bloquearNc();
    renderDets();
  }

  // En la NC solo se tocan cantidades y renglones: cliente, comprobante, precios y forma de devolución salen del origen.
  function bloquearNc() {
    ['fCli', 'fLis', 'fTal', 'fDto', 'fArt', 'fCan', 'fBon', 'fPu', 'btnAddDet', 'btnNc', 'btnRem', 'btnExtra']
      .forEach(function (id) { var n = el(id); if (n) n.disabled = true; });
    el('feRem').hidden = true;
  }

  function limpiarArt() {
    pending = null;
    ['fArt', 'fArtNom', 'fUme', 'fStk', 'fCan', 'fBon', 'fPu', 'fTotL'].forEach(function (id) { setVal(id, ''); });
    pintarNom();
    pintarUm();
    pintarExtra();
  }

  function pintarNom() {
    var n = el('fArtNom');
    if (!n) return;
    var on = !!(pending && pending.comodin && editando);
    n.readOnly = !on;
    n.maxLength = on ? 50 : 200;
    n.title = on ? 'Descripción de este renglón (hasta 50 caracteres)' : '';
  }

  // 2da unidad de medida: el stock y el precio de lista vienen en la unidad 1; en la 2 se convierten con la equivalencia.
  function stockTxt(p) {
    if (p.stock === null) return 'no controla';
    if (p.kit) return corto(p.stock) + (p.stock === 1 ? ' armado' : ' armados');
    if (p.um === 2) return corto(Math.floor(p.stock / p.eq * 100) / 100) + ' ' + p.umed;
    return corto(p.stock);
  }
  function pintarUm() {
    var s = el('fUmSel'), p = pending;
    var dos = !!(p && p.um2);
    s.hidden = !dos;
    el('fUme').hidden = dos;
    if (!dos) { s.innerHTML = ''; return; }
    s.innerHTML = '<option value="1">' + esc(p.umed1) + '</option><option value="2">' + esc(p.um2.umed) + '</option>';
    s.value = String(p.um || 1);
    s.disabled = !editando;
  }
  function setUm(n, conPrecio) {
    var p = pending;
    if (!p || !p.um2) return;
    p.um = n === 2 ? 2 : 1;
    p.eq = p.um === 2 ? p.um2.eq : 1;
    p.umed = p.um === 2 ? p.um2.umed : p.umed1;
    p.precio = p.um === 2 ? p.um2.precio : p.precio1;
    setVal('fUme', p.umed);
    el('fUmSel').value = String(p.um);
    setVal('fStk', stockTxt(p));
    if (conPrecio) setVal('fPu', p.precio > 0 ? p.precio.toFixed(2) : '');
    totLinea();
  }
  function decUm() { return pending && pending.um === 2 ? CFG.decCant2 : CFG.decCant; }
  el('fUmSel').addEventListener('change', function () { setUm(Number(this.value), true); el('fCan').focus(); el('fCan').select(); });
  el('fUmSel').addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); el('fCan').focus(); el('fCan').select(); }
  });

  // Descripción extra (F2): queda en el renglón que se está cargando (pending.extra).
  function pintarExtra() {
    var box = el('feExtraVer');
    var t = pending && pending.extra ? pending.extra : '';
    box.hidden = !t;
    box.innerHTML = t ? '<strong>Descripción extra:</strong> ' + esc(t) : '';
  }
  function abrirExtra() {
    if (!CFG.descExtra) { say('F2 no está habilitado (Parámetros generales › Empresa).'); return; }
    if (!editando || nc) return;
    if (!pending) { say('Cargá primero el artículo; F2 agrega la descripción extra de ese renglón.'); el('fArt').focus(); return; }
    if (pending.kit) { say('Los kits no llevan descripción extra.'); return; }
    el('fExtraTxt').value = pending.extra || '';
    el('feExtraModal').hidden = false;
    el('fExtraTxt').focus();
  }
  function cerrarExtra(ok) {
    var m = el('feExtraModal');
    if (!m || m.hidden) return;
    if (ok && pending) pending.extra = String(el('fExtraTxt').value || '').replace(/\s+/g, ' ').trim().slice(0, 150);
    m.hidden = true;
    pintarExtra();
    el('fCan').focus();
  }
  if (CFG.descExtra) {
    el('btnExtra').addEventListener('click', abrirExtra);
    el('btnExtraOk').addEventListener('click', function () { cerrarExtra(true); });
    el('btnExtraCerrar').addEventListener('click', function () { cerrarExtra(false); });
    el('fExtraTxt').addEventListener('keydown', function (ev) { if (ev.key === 'Enter' && !ev.shiftKey) { ev.preventDefault(); cerrarExtra(true); } });
  }

  function decOk(n) {
    var p = String(n).split('.');
    return !p[1] || p[1].length <= decUm();
  }

  function limpiar() {
    dets = []; cli = null; nc = null;
    limpiarCobro();
    el('feMedios').innerHTML = '';
    el('feCobroRes').hidden = true;
    cerrarCobro();
    el('feNc').hidden = true;
    el('feRem').hidden = true;
    if (el('fPre')) el('fPre').checked = false;
    if (el('fePreModal')) el('fePreModal').hidden = true;
    el('feNroArca').hidden = true;
    nroBloq = '';
    nroCtl = {};
    el('fichaFe').classList.remove('fe-modo-nc');
    cerrarModal();
    el('feRemModal').hidden = true;
    limpiarArt();
    ['fFec', 'fCli', 'fRaz', 'fIva', 'fSdo', 'fPv', 'fDto', 'fNro', 'fCae', 'fCaeVto'].forEach(function (id) { setVal(id, ''); });
    el('fSdo').classList.remove('is-bad');
    el('fTal').innerHTML = '';
    talElegido = false;
    regArca = null;
    if (CFG.reg) { opcionesReg(''); setVal('fPv', ''); el('fTal').selectedIndex = -1; pintarArca(); }
    pintarTalVer();
  }

  function pintarLista() {
    var l = (CFG.listas || {})[val('fLis')];
    el('feLista').innerHTML = l
      ? 'Precios de la <strong>lista ' + esc(l.id) + ' · ' + esc(l.nom) + '</strong> (' + esc(l.regla) + '). '
        + (CFG.reg ? 'Solo propone el precio de cada artículo; cambiarla no toca los renglones cargados.' : 'Se cambia en "Lista de precios"; al cambiarla se recalculan todos los renglones.')
      : 'No hay lista de precios elegida.';
  }

  var TAL_NOM = { FC: ['Factura', 'fac'], NC: ['Nota de crédito', 'nc'], PE: ['Comprobante interno', 'int'], DV: ['Devolución interna', 'nc'], RE: ['Remito', 'rem'],
    PR: ['Presupuesto', 'pre'], TF: ['Tique factura', 'fac'], TN: ['Tique nota de crédito', 'nc'] };
  function pintarTalVer() {
    var o = el('fTal').selectedOptions[0];
    var box = el('fTalVer');
    if (!box) return;
    box.className = 'fe-tal-ver';
    if (!o) {
      box.classList.add('is-vacio');
      box.innerHTML = '<span class="fe-tal-letra">–</span><span class="fe-tal-nom">' + (cli ? esc(cli.ivaError || 'Sin comprobante') : 'Elegí el cliente') + '</span>';
      return;
    }
    var t = TAL_NOM[o.value.slice(0, 2)] || [o.textContent, 'fac'];
    var l = o.getAttribute('data-letra') || '';
    box.classList.add('is-' + t[1]);
    box.innerHTML = '<span class="fe-tal-letra">' + esc(l || '–') + '</span><span class="fe-tal-nom">' + esc(t[0]) + (l && l !== 'X' ? ' ' + esc(l) : '')
      + '<small>' + esc(o.value) + (CFG.fis && o.getAttribute('data-int') !== '1' ? ' · impresora fiscal'
        : t[1] === 'fac' || o.value.slice(0, 2) === 'NC' ? ' · ARCA' : ' · no va a ARCA') + '</small></span>';
  }

  // Antes de facturar: el último autorizado en ARCA tiene que coincidir con lo grabado en la base.
  var nroCtl = {}, nroBloq = '';
  function pintarNro(c) {
    var box = el('feNroArca');
    nroBloq = c && c.msg ? c.msg : '';
    if (!c) { box.hidden = true; return; }
    box.className = 'fe-reg-arca' + (c.msg || c.error ? ' is-bad' : ' is-ok');
    box.innerHTML = c.msg
      ? '<strong>No se puede facturar con este talonario.</strong> ' + esc(c.msg)
      : (c.error ? esc(c.error) + ' Se vuelve a controlar al grabar.'
        : (c.aviso ? esc(c.aviso) + ' Próximo comprobante <strong>' + esc(c.prox) + '</strong>.'
          : 'ARCA y la base coinciden · próximo comprobante <strong>' + esc(c.prox) + '</strong>.'));
    box.hidden = false;
  }
  function controlNro(forzar) {
    var o = el('fTal').selectedOptions[0];
    if (CFG.reg || CFG.fis || !o || remito() || (interno() && !nc)) { nroBloq = ''; el('feNroArca').hidden = true; return; }
    var tal = o.value, c = nroCtl[tal];
    if (!forzar && c && Date.now() - c.t < 60000) { pintarNro(c.ctl); return; }
    var box = el('feNroArca');
    box.className = 'fe-reg-arca';
    box.textContent = 'Consultando a ARCA el último ' + tal + ' autorizado…';
    box.hidden = false;
    getJ(BASE + 'nro-arca&tal=' + encodeURIComponent(tal)).then(function (d) {
      if (val('fTal') !== tal) return;
      if (!d.ok) { pintarNro({ error: d.error || 'No se pudo controlar la numeración.' }); return; }
      if (d.ctl && !d.ctl.error) nroCtl[tal] = { t: Date.now(), ctl: d.ctl };
      pintarNro(d.ctl);
    });
  }

  function pintarTal() {
    var o = el('fTal').selectedOptions[0];
    pintarTalVer();
    controlNro(false);
    setVal('fPv', o && o.getAttribute('data-pv') ? o.getAttribute('data-pv').padStart(5, '0') : '');
    el('feInt').hidden = !interno() || remito() || presupuesto() || !!nc;
    el('fichaFe').classList.toggle('fe-modo-int', interno() && !nc);
    if (CFG.reg) {
      el('feInt').hidden = true;
      if (editando) ['fCae', 'fCaeVto', 'btnRegArca'].forEach(function (id) { el(id).disabled = !o || interno(); });
      if (interno()) { setVal('fCae', ''); setVal('fCaeVto', ''); }
    }
    avisoRem();
    renderDets();
  }

  // Aviso de remitos sin facturar del cliente (no en remito ni en NC).
  function avisoRem() {
    var box = el('feRem');
    var usados = {};
    dets.forEach(function (r) { if (r.rem) usados[r.rem] = 1; });
    var nUsados = Object.keys(usados).length;
    var quedan = cli ? cli.remPend - nUsados : 0;
    if (!cli || nc || remito() || presupuesto() || (credito() && !nUsados) || (quedan <= 0 && !nUsados)) { box.hidden = true; return; }
    box.innerHTML = (nUsados ? '<strong>' + nUsados + ' remito(s) en esta factura</strong>: no vuelven a descontar stock; al grabar quedan facturados. ' : '')
      + (quedan > 0 ? '<strong>' + esc(cli.razon) + '</strong> tiene <strong>' + quedan + ' remito(s) sin facturar</strong>. '
        + '<button type="button" class="btn secondary btnVerRem">Elegir remitos</button>' : '');
    box.hidden = false;
  }
  var talFiscal = '';
  var talAntes = '';
  function syncPre() {
    var c = el('fPre');
    if (!c) return;
    var puede = editando && !!cli && !nc && !!opPre();
    if (!puede && c.checked) c.checked = false;
    c.disabled = !puede;
    c.title = puede ? 'Al marcarlo, F8 graba un presupuesto (PRE). Remito y nota de crédito quedan afuera.' : 'Se habilita cuando hay un cliente y el talonario PRE.';
    var on = c.checked;
    if (el('btnRem')) el('btnRem').disabled = !editando || on || !!nc;
    if (el('btnNc')) el('btnNc').disabled = !editando || on || !!nc;
    var hint = el('feCobHint');
    if (hint && !CFG.reg) {
      hint.textContent = on
        ? 'Es presupuesto: F8 graba el presupuesto. No abre el cobro, no descuenta stock y no va a ARCA.'
        : 'F8 abre el cobro: efectivo, tarjeta, transferencia, cheque, cuenta corriente u otros, o una mezcla.';
    }
  }
  function marcarPresupuesto(on) {
    var pre = opPre();
    if (on) {
      if (dets.some(function (r) { return r.pre; })) { say('Hay presupuestos cargados para facturar. Quitarlos antes de armar uno nuevo.'); return false; }
      if (!pre) { say('No hay talonario PRE en esta sucursal (Tablas Generales › Talonarios).'); return false; }
      if (nc) { say('Estás en una nota de crédito: Cancelar para volver a facturar.'); return false; }
      if (hayRems()) { say('Esta factura trae remitos: quitalos antes de hacer un presupuesto.'); return false; }
      var actual = val('fTal');
      if (actual && actual !== pre.value && !remito()) talAntes = actual;
      else if (remito() && talFiscal) talAntes = talFiscal;
      el('fTal').value = pre.value;
      say('Presupuesto: al grabar no descuenta stock, no mueve caja y no va a ARCA.');
    } else if (pre && val('fTal') === pre.value) {
      var ops = Array.prototype.slice.call(el('fTal').options);
      var volver = ops.filter(function (o) { return o.value === talAntes && o.getAttribute('data-pre') !== '1'; })[0]
        || ops.filter(function (o) { return o.getAttribute('data-int') !== '1'; })[0];
      if (volver) el('fTal').value = volver.value;
      say('Volviste a ' + (interno() ? 'comprobante interno.' : CFG.fis ? 'tique fiscal.' : 'factura electrónica.'));
    }
    pintarTal();
    syncPre();
    return true;
  }
  function alternarRemito() {
    var ops = Array.prototype.slice.call(el('fTal').options);
    var rem = ops.filter(function (o) { return o.getAttribute('data-rem') === '1'; })[0];
    if (presupuesto()) { say('Estás armando un presupuesto: destildá Es presupuesto para volver a facturar.'); return; }
    if (nc) { say('Estás en una nota de crédito: Cancelar para volver a facturar.'); return; }
    if (!cli) { say('Elegí primero el cliente.'); el('fCli').focus(); return; }
    if (!rem) { say('No hay talonario REM en esta sucursal (Tablas Generales › Talonarios).'); return; }
    if (remito()) {
      var fis = ops.filter(function (o) { return o.value === talFiscal && o.getAttribute('data-rem') !== '1'; })[0]
        || ops.filter(function (o) { return o.getAttribute('data-int') !== '1'; })[0]
        || ops.filter(function (o) { return o.getAttribute('data-rem') !== '1'; })[0];
      if (!fis) return;
      el('fTal').value = fis.value;
      say('Volviste a ' + (fis.getAttribute('data-int') === '1' ? 'comprobante interno.' : CFG.fis ? 'tique fiscal.' : 'factura electrónica.'));
    } else {
      if (hayRems()) { say('Esta factura trae remitos: quitalos antes de pasar a remito.'); return; }
      talFiscal = val('fTal');
      el('fTal').value = rem.value;
      say('Remito: descuenta stock, sin cobro ni ARCA.');
    }
    pintarTal();
  }
  function alternarInterno() {
    var ops = Array.prototype.slice.call(el('fTal').options);
    var int = ops.filter(function (o) { return o.getAttribute('data-int') === '1' && o.getAttribute('data-rem') !== '1' && o.getAttribute('data-pre') !== '1'; })[0];
    if (presupuesto()) { say('Estás armando un presupuesto: destildá Es presupuesto para volver a facturar.'); return; }
    if (nc) { say('Estás en una nota de crédito: Cancelar para volver a facturar.'); return; }
    if (!cli) { say('Elegí primero el cliente.'); el('fCli').focus(); return; }
    if (!int) { say('No hay talonario interno (PED) en esta sucursal.'); return; }
    if (interno() && !remito()) {
      var fis = ops.filter(function (o) { return o.value === talFiscal && o.getAttribute('data-int') !== '1'; })[0]
        || ops.filter(function (o) { return o.getAttribute('data-int') !== '1'; })[0];
      if (!fis) { say(cli.ivaError || 'No hay comprobante electrónico para este cliente.'); return; }
      el('fTal').value = fis.value;
      say(CFG.fis ? 'Volviste a tique fiscal.' : 'Volviste a factura electrónica.');
    } else {
      if (!remito()) talFiscal = val('fTal');
      el('fTal').value = int.value;
      say('Comprobante interno ' + int.value + ': no va a ARCA.');
    }
    pintarTal();
  }

  function cargarCli(cod) {
    el('suggestCli').hidden = true;
    if (!cod) return;
    getJ(BASE + 'cli&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error || 'No está ese cliente.'); return; }
      cli = d.cli;
      setVal('fCli', cli.codigo);
      setVal('fRaz', cli.razon);
      setVal('fIva', cli.iva_nom);
      setVal('fSdo', money(cli.saldo));
      el('fSdo').classList.toggle('is-bad', cli.saldo > 0);
      if (CFG.reg) {
        if (!talElegido) { el('fTal').value = cli.sugerido; if (el('fTal').selectedIndex < 0) el('fTal').selectedIndex = 0; }
      } else {
        el('fTal').innerHTML = cli.tals.map(function (t) {
          return '<option value="' + esc(t.cod) + '" data-letra="' + esc(t.letra) + '" data-pv="' + esc(t.pv) + '"' + (t.interno ? ' data-int="1"' : '') + (t.remito ? ' data-rem="1"' : '')
            + (t.presupuesto ? ' data-pre="1"' : '') + (t.cod === cli.sugerido ? ' selected' : '') + '>' + esc(t.cod) + ' · ' + esc(t.des) + '</option>';
        }).join('');
        if (presupuesto()) {
          var preOp = opPre();
          if (preOp) el('fTal').value = preOp.value;
          else el('fPre').checked = false;
        }
      }
      pintarTal();
      syncPre();
      if (cli.lista && cli.lista !== '0' && el('fLis').querySelector('option[value="' + cli.lista + '"]') && cli.lista !== val('fLis')) {
        el('fLis').value = cli.lista;
        cambiarLista();
      }
      if (cli.ivaError && !CFG.reg) say(cli.ivaError);
      el(CFG.reg && !val('fNro') ? 'fNro' : 'fArt').focus();
    }).catch(function () { say('No se pudo leer el cliente.'); });
  }

  function cambiarLista() {
    var nueva = val('fLis');
    pintarLista();
    limpiarArt();
    if (CFG.reg || !dets.some(function (r) { return !r.rem; })) { listaAnt = nueva; return; }
    var codes = dets.filter(function (r) { return !r.rem; }).map(function (r) { return r.codigo; });
    getJ(BASE + 'precios&lista=' + encodeURIComponent(nueva) + '&codes=' + encodeURIComponent(JSON.stringify(codes))).then(function (d) {
      if (!d.ok) { el('fLis').value = listaAnt; pintarLista(); say(d.error + ' Se dejó la lista anterior.'); return; }
      dets.forEach(function (r) {
        if (r.rem || r.comodin) return;
        var a = d.items[r.codigo];
        r.um2 = a.um2 || null; r.precio1 = a.precio;
        if (r.um === 2 && !r.um2) { r.um = 1; r.eq = 1; r.umed = r.umed1; }
        var p = r.um === 2 ? r.um2.precio : a.precio;
        r.lista = p; r.base = p; r.partes = a.partes; r.kitDto = a.kitDto || 0; r.kitDtoTipo = a.kitDtoTipo || '%';
      });
      listaAnt = nueva;
      renderDets();
      say('Precios recalculados con la lista ' + nueva + '.');
    }).catch(function () { el('fLis').value = listaAnt; pintarLista(); say('No se pudo recalcular.'); });
  }

  function totLinea() {
    if (!pending) { setVal('fTotL', ''); return; }
    var r = { base: num(val('fPu')), bonif: num(val('fBon')), cant: num(val('fCan')) || 0, lista: pending.precio };
    setVal('fTotL', money(calcRow(r).total));
  }

  function loadArt(cod) {
    el('suggestArt').hidden = true;
    if (!cod) return;
    getJ(BASE + 'art&lista=' + encodeURIComponent(val('fLis')) + (CFG.reg ? '&libre=1' : '') + '&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error || 'No está ese artículo.'); limpiarArt(); return; }
      pending = d.row;
      pending.um = 1; pending.eq = 1; pending.umed1 = d.row.umed; pending.precio1 = d.row.precio;
      setVal('fArt', d.row.codigo);
      setVal('fArtNom', d.row.nombre + (d.row.kit ? ' (kit)' : ''));
      setVal('fUme', d.row.umed);
      setVal('fStk', stockTxt(pending));
      pintarNom();
      pintarUm();
      if (d.row.um2) say('Se vende en ' + d.row.umed + ' o en ' + d.row.um2.umed + ': tecla U en Cantidad para cambiar.');
      setVal('fCan', '1');
      setVal('fBon', '');
      setVal('fPu', d.row.precio > 0 ? d.row.precio.toFixed(2) : '');
      totLinea();
      pintarExtra();
      if (d.row.comodin) {
        say('Comodín: cambiá la descripción y el precio. No mueve stock.');
        el('fArtNom').focus(); el('fArtNom').select();
      } else {
        el('fCan').focus(); el('fCan').select();
      }
      if (CFG.carga && d.row.precio > 0 && !d.row.comodin) addDet();
    }).catch(function () { say('No se pudo buscar el artículo.'); });
  }

  function addDet() {
    if (!editando) return;
    var cod = val('fArt');
    if (!pending || pending.codigo !== cod) {
      if (cod) { loadArt(cod); say('Confirmá el artículo y la cantidad.'); } else say('Buscá un artículo.');
      return;
    }
    var can = num(val('fCan')), bon = num(val('fBon')), pu = r2(num(val('fPu')));
    ['fCan', 'fBon', 'fPu'].forEach(function (id) { el(id).classList.remove('is-bad'); });
    if (can <= 0) { el('fCan').classList.add('is-bad'); say('La cantidad no puede ser menor o igual a cero.'); return; }
    if (!decOk(val('fCan').replace(',', '.'))) { el('fCan').classList.add('is-bad'); say('La cantidad' + (pending.um === 2 ? ' en ' + pending.umed : '') + ' admite ' + (decUm() ? 'hasta ' + decUm() + ' decimales' : 'solo enteros') + ' (Parámetros generales).'); return; }
    if (bon < 0 || bon >= 100) { el('fBon').classList.add('is-bad'); say('La bonificación va de 0 a 99,99 %.'); return; }
    if (bon > CFG.dumax) { el('fBon').classList.add('is-bad'); say(CFG.dumax > 0 ? 'La bonificación por renglón no puede ser mayor al ' + CFG.dumax + ' %.' : 'Tu usuario no tiene permitida la bonificación por renglón.'); return; }
    if (bon > 0 && dtoGral() > 0) { el('fBon').classList.add('is-bad'); say('Solo se admite un tipo de descuento: ya hay Dto. general.'); return; }
    if (pu <= 0) { el('fPu').classList.add('is-bad'); say('El precio tiene que ser mayor a cero.'); return; }
    if (CFG.modPrecio && !pending.comodin && pu < pending.precio) { el('fPu').classList.add('is-bad'); say('El precio no puede ser menor al de lista (' + money(pending.precio) + ').'); return; }
    var nom = pending.nombre;
    if (pending.comodin) {
      nom = val('fArtNom').replace(/\s+/g, ' ').trim();
      if (!nom) { el('fArtNom').focus(); say('Escribí la descripción del comodín.'); return; }
      if (nom.length > 50) { el('fArtNom').focus(); say('La descripción del comodín no puede pasar los 50 caracteres.'); return; }
    }
    var falta = pending.comodin ? '' : faltaStock(pending, can * (pending.eq || 1));
    if (falta) { el('fCan').classList.add('is-bad'); say(falta); return; }
    var pos = pending.pos == null ? dets.length : Math.min(pending.pos, dets.length);
    var linea = {
      codigo: pending.codigo, nombre: nom, umed: pending.umed, kit: pending.kit, comodin: !!pending.comodin, kitDto: pending.kitDto || 0, kitDtoTipo: pending.kitDtoTipo || '%',
      um: pending.um || 1, eq: pending.eq || 1, um2: pending.um2 || null, umed1: pending.umed1 || pending.umed, precio1: pending.precio1 != null ? pending.precio1 : pending.precio,
      stock: pending.stock, comps: pending.comps, partes: pending.partes,
      cant: can, lista: pending.precio, base: pu, bonif: bon, extra: pending.extra || '', serie: !!pending.serie, series: [], compSer: {}
    };
    // Las series se piden al grabar (primero se arma la venta, después se traen los equipos del depósito y se escanean).
    if (linea.kit) {
      var sc = serieComps(linea);
      if (sc.some(function (k) { var q = k.cant * can; return Math.abs(q - Math.round(q)) > 0.000001; })) {
        el('fCan').classList.add('is-bad'); say('El kit lleva componentes con número de serie: la cantidad tiene que ser entera.'); return;
      }
      var antesK = pending.compSer || {};
      sc.forEach(function (k) { if (antesK[k.codigo]) linea.compSer[k.codigo] = antesK[k.codigo].slice(0, Math.round(k.cant * can)); });
    } else if (linea.serie) {
      if (Math.round(can) !== can) { el('fCan').classList.add('is-bad'); say(linea.codigo + ' usa número de serie: la cantidad tiene que ser entera.'); return; }
      linea.series = (pending.series || []).slice(0, can);
    }
    dets.splice(pos, 0, linea);
    limpiarArt();
    renderDets();
    el('fArt').focus();
  }

  // Números de serie: en la venta se eligen entre las que hay en stock (menos las de otros renglones); en un crédito registrado se cargan.
  // Series ya usadas de un artículo en otros renglones (sueltos o como componente de un kit).
  function seriesUsadas(cod, excepto) {
    var u = [];
    dets.forEach(function (r) {
      if (r === excepto) return;
      if (r.codigo === cod && r.series) u = u.concat(r.series);
      if (r.compSer && r.compSer[cod]) u = u.concat(r.compSer[cod]);
    });
    return u;
  }
  function pedirSeriesDe(cod, nombre, cant, actuales, excepto) {
    if (credito()) {
      return LitSerie.pedir({ titulo: 'Series que vuelven', cod: cod, nombre: nombre, cant: cant, modo: 'cargar', actuales: actuales });
    }
    return getJ(BASE + 'series-disp&id=' + encodeURIComponent(cod)).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudieron leer las series.'); return null; }
      var usadas = seriesUsadas(cod, excepto);
      return LitSerie.pedir({ titulo: 'Series que salen', cod: cod, nombre: nombre, cant: cant, modo: 'elegir', actuales: actuales,
        disponibles: d.items.filter(function (s) { return usadas.indexOf(s) < 0; }) });
    });
  }
  function pedirSeries(r, actuales) { return pedirSeriesDe(r.codigo, r.nombre, r.cant, actuales, r); }
  // Kit: componentes con serie ({codigo, nombre, cant por kit}). En NC vienen armados del servidor (compSerie, con las que pueden volver).
  function serieComps(r) {
    if (r.compSerie) return r.compSerie;
    return (r.comps || []).filter(function (k) { return k.serie; });
  }
  function pedirSeriesKit(r, antes, solo) {
    var sc = serieComps(r).filter(function (k) { return !solo || k.codigo === solo; }), i = 0;
    r.compSer = r.compSer || {};
    return new Promise(function (res) {
      (function sig() {
        if (i >= sc.length) { res(true); return; }
        var k = sc[i];
        pedirSeriesDe(k.codigo, k.nombre + ' · kit ' + r.codigo, Math.round(k.cant * r.cant), (antes || {})[k.codigo] || [], r).then(function (l) {
          if (!l) { res(false); return; }
          r.compSer[k.codigo] = l;
          i++;
          sig();
        });
      })();
    });
  }
  function serieCompRen(r, k, btn) {
    if (r.rem) return '';
    var l = (r.compSer || {})[k.codigo] || [], need = Math.round(k.cant * r.cant), falta = l.length !== need;
    return (l.length ? '<div class="ser-txt-ren">S/N: ' + esc(l.join(', ')) + '</div>' : '')
      + (btn ? '<button type="button" class="ser-btn btnSeriesComp' + (falta ? ' is-falta' : '') + '" data-cod="' + esc(k.codigo) + '">'
        + (falta ? 'Elegir series ' + esc(k.codigo) + ' (' + l.length + ' de ' + need + ')' : 'Cambiar series ' + esc(k.codigo)) + '</button>' : '');
  }
  function serieRen(r, btn) {
    if (!r.serie) return '';
    var n = (r.series || []).length, falta = n !== Math.round(r.cant);
    return (n ? '<div class="ser-txt-ren">S/N: ' + esc(r.series.join(', ')) + '</div>' : '')
      + (btn ? '<button type="button" class="ser-btn btnSeries' + (falta ? ' is-falta' : '') + '">' + (falta ? 'Elegir series (' + n + ' de ' + corto(r.cant) + ')' : 'Cambiar series') + '</button>' : '');
  }
  function faltanSeries() {
    var r = dets.filter(function (x) { return x.serie && !x.rem && (x.series || []).length !== Math.round(x.cant); })[0];
    if (r) return r.codigo + ' usa número de serie: elegí ' + corto(r.cant) + ' serie(s) en su renglón.';
    var msg = '';
    dets.some(function (x) {
      if (!x.kit || x.rem) return false;
      return serieComps(x).some(function (k) {
        var need = Math.round(k.cant * x.cant);
        if (((x.compSer || {})[k.codigo] || []).length === need) return false;
        msg = 'El kit ' + x.codigo + ' lleva ' + k.codigo + ' con número de serie: elegí ' + need + ' serie(s) en el renglón del kit.';
        return true;
      });
    });
    return msg;
  }
  // Al grabar: pide en orden las series que falten (renglones sueltos y componentes de kits). false = cancelaron.
  function completarSeries() {
    var tareas = [];
    dets.forEach(function (r) {
      if (r.rem) return;
      if (r.serie && (r.series || []).length !== Math.round(r.cant)) tareas.push({ r: r });
      if (r.kit) serieComps(r).forEach(function (k) {
        if (((r.compSer || {})[k.codigo] || []).length !== Math.round(k.cant * r.cant)) tareas.push({ r: r, k: k.codigo });
      });
    });
    var i = 0;
    return new Promise(function (res) {
      (function sig() {
        if (i >= tareas.length) { renderDets(); res(true); return; }
        var t = tareas[i++];
        var p = t.k ? pedirSeriesKit(t.r, t.r.compSer, t.k) : pedirSeries(t.r, t.r.series || []).then(function (l) {
          if (l) t.r.series = l;
          return !!l;
        });
        p.then(function (ok) {
          if (!ok) { renderDets(); res(false); return; }
          sig();
        });
      })();
    });
  }

  function suggest(inpId, boxId, url, onPick, mapItem) {
    var inp = el(inpId), box = el(boxId), t = null, pintadoPara = null;
    function pintar(items, q) {
      if (q !== inp.value.trim()) return;
      pintadoPara = q;
      if (!items.length) { box.hidden = true; box.innerHTML = ''; return; }
      box.innerHTML = items.map(function (it) {
        var m = mapItem(it);
        return '<button type="button" class="suggest-item" data-cod="' + esc(m.cod) + '"><strong>'
          + esc(m.cod) + ' · ' + esc(m.nom) + '</strong><span>' + esc(m.extra || '') + '</span></button>';
      }).join('');
      box.hidden = false;
    }
    function buscar(v) {
      getJ(url(v)).then(function (d) { if (d.ok) pintar(d.items || [], v); }).catch(function () {});
    }
    inp.addEventListener('input', function () {
      clearTimeout(t);
      if (inpId === 'fArt') pending = null;
      pintadoPara = null;
      box.hidden = true;
      var v = inp.value.trim();
      if (!v) { box.innerHTML = ''; return; }
      t = setTimeout(function () { buscar(v); }, 220);
    });
    inp.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      clearTimeout(t);
      var v = inp.value.trim();
      if (!v) { buscar(''); return; }
      if (inpId === 'fArt' && pending && pending.codigo === v) {
        var dest = pending.comodin ? el('fArtNom') : el('fCan');
        dest.focus();
        if (dest.select) dest.select();
        return;
      }
      var first = box.hidden || pintadoPara !== v ? null : box.querySelector('.suggest-item');
      onPick(first && !/^\d+$/.test(v) ? first.getAttribute('data-cod') : v);
    });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.suggest-item');
      if (b) onPick(b.getAttribute('data-cod'));
    });
  }
  suggest('fCli', 'suggestCli', function (v) { return CLI + encodeURIComponent(v); }, cargarCli,
    function (it) { return { cod: it.codigo, nom: it.nombre, extra: it.cuit }; });
  suggest('fArt', 'suggestArt', function (v) { return BASE + 'buscar&lista=' + encodeURIComponent(val('fLis')) + '&q=' + encodeURIComponent(v); }, loadArt,
    function (it) { return { cod: it.codigo, nom: it.nombre, extra: it.extra }; });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.live-search')) { el('suggestCli').hidden = true; el('suggestArt').hidden = true; }
  });

  function soloDec() {
    var v = String(this.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
    var p = v.split('.');
    if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
    if (this.value !== v) this.value = v;
  }
  ['fCan', 'fBon', 'fPu', 'fDto'].forEach(function (id) { el(id).addEventListener('input', soloDec); });
  el('fCan').addEventListener('input', function () {
    var p = this.value.split('.');
    if (p.length < 2) return;
    var v = decUm() ? p[0] + '.' + p[1].slice(0, decUm()) : p[0];
    if (v !== this.value) this.value = v;
  });
  el('cobCampos').addEventListener('input', function (e) {
    var id = e.target.id;
    if (id === 'mImp') soloDec.call(e.target);
    else if (id === 'mDias' || id === 'mCuit' || id === 'mCup' || id === 'mLote') { var v = e.target.value.replace(/\D/g, ''); if (e.target.value !== v) e.target.value = v; }
    else if (id === 'mTit' && el('mCuit') && cli && el('mCuit').value === String(cli.cuit || '').replace(/\D/g, '')
      && e.target.value.trim().toUpperCase() !== String(cli.razon || '').trim().toUpperCase()) el('mCuit').value = '';
  });

  var grabando = false;

  function cerrarModal() { el('feNcModal').hidden = true; }

  var remLista = [];
  function abrirRem() {
    if (!editando || grabando || nc || !cli) return;
    if (remito()) { say('Estás emitiendo un remito: F9 vuelve a la factura para facturar remitos.'); return; }
    getJ(BASE + 'rem-lista&cli=' + encodeURIComponent(cli.codigo)).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudieron leer los remitos.'); return; }
      var usados = {};
      dets.forEach(function (r) { if (r.rem) usados[r.rem] = 1; });
      remLista = d.items.filter(function (o) { return !usados[o.id]; });
      if (!remLista.length) { say('No quedan remitos sin facturar para este cliente.'); return; }
      document.querySelector('#tblRemOrig tbody').innerHTML = remLista.map(function (o, i) {
        var arts = o.lineas.map(function (l) { return corto(l.cant) + ' × ' + l.codigo; }).join(', ');
        return '<tr><td><input type="checkbox" class="chkRem" data-i="' + i + '" checked aria-label="Facturar remito ' + esc(o.nro) + '"></td><td>'
          + esc(o.fecha.split('-').reverse().join('/')) + '</td><td>' + esc(o.nro) + '</td><td>' + esc(arts) + '</td><td><strong>' + money(o.total) + '</strong></td></tr>';
      }).join('');
      el('feRemModal').hidden = false;
      el('btnRemAgregar').focus();
    }).catch(function () { say('No se pudieron leer los remitos.'); });
  }
  function agregarRem() {
    if (dtoGral() > 0) { say('Con remitos no se aplica Dto. general: borralo primero.'); return; }
    var n = 0;
    document.querySelectorAll('#tblRemOrig .chkRem').forEach(function (c) {
      if (!c.checked) return;
      var o = remLista[Number(c.getAttribute('data-i'))];
      o.lineas.forEach(function (l) {
        dets.push({ rem: o.id, remNro: o.nro, codigo: l.codigo, nombre: l.nombre, umed: l.umed, kit: l.kit, comps: l.comps, partes: l.partes,
          cant: l.cant, pu: l.pu, total: l.total, lista: l.pu, base: l.pu, bonif: 0, stock: null });
      });
      n++;
    });
    if (!n) { say('Marcá al menos un remito.'); return; }
    el('feRemModal').hidden = true;
    avisoRem();
    renderDets();
    say(n + ' remito(s) agregado(s) a la factura.');
  }
  el('btnRemAgregar').addEventListener('click', agregarRem);
  el('btnRemCerrar').addEventListener('click', function () { el('feRemModal').hidden = true; });
  el('feRemModal').addEventListener('click', function (e) { if (e.target === this) this.hidden = true; });
  el('feRem').addEventListener('click', function (e) { if (e.target.closest('.btnVerRem')) abrirRem(); });
  function abrirNc() {
    if (!editando || grabando) return;
    if (presupuesto()) { say('Estás armando un presupuesto: destildá Es presupuesto para hacer una nota de crédito.'); return; }
    if (!cli) { say('Elegí primero el cliente.'); el('fCli').focus(); return; }
    if (nc) { say('Ya estás en una nota de crédito: Cancelar para salir.'); return; }
    getJ(BASE + 'nc-lista&cli=' + encodeURIComponent(cli.codigo)).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudieron leer los comprobantes.'); return; }
      if (!d.items.length) { say('El cliente no tiene comprobantes con saldo para acreditar.'); return; }
      document.querySelector('#tblNcOrig tbody').innerHTML = d.items.map(function (o) {
        return '<tr><td>' + esc(o.fecha.split('-').reverse().join('/')) + '</td><td>' + esc(o.tal + ' ' + o.nro) + '</td><td>' + money(o.total)
          + '</td><td>' + (o.acreditado > 0 ? money(o.acreditado) : '') + '</td><td><strong>' + money(o.disp) + '</strong></td><td>' + esc(o.nc)
          + '</td><td><button type="button" class="btn secondary btnNcElegir" data-id="' + o.id + '">Elegir</button></td></tr>';
      }).join('');
      el('feNcModal').hidden = false;
      var b = el('feNcModal').querySelector('.btnNcElegir');
      if (b) b.focus();
    }).catch(function () { say('No se pudieron leer los comprobantes.'); });
  }
  function elegirOrig(id) {
    getJ(BASE + 'nc-det&cli=' + encodeURIComponent(cli.codigo) + '&id=' + encodeURIComponent(id)).then(function (d) {
      if (!d.ok) { say(d.error || 'No se pudo leer el comprobante.'); return; }
      var o = d.orig;
      var lineas = o.lineas.filter(function (l) { return l.disp > 0.000001; });
      if (!lineas.length) { say('Ese comprobante ya está acreditado por completo.'); return; }
      if (dets.length && !window.confirm('Se descartan los renglones cargados para hacer la nota de crédito. ¿Seguir?')) return;
      cerrarModal();
      limpiarArt();
      nc = { orig: o, prev: null, error: '' };
      dets = lineas.map(function (l) {
        var sd = l.seriesDisp || [];
        var r = { idx: l.idx, codigo: l.codigo, nombre: l.nombre, umed: l.umed, kit: l.kit, cant: l.disp, disp: l.disp, cantOrig: l.cant, pu: l.pu, total: l.total,
          serie: !!l.serie, seriesDisp: sd, series: l.serie && sd.length === Math.round(l.disp) ? sd.slice() : [], compSerie: l.compSerie || [], compSer: {} };
        ncCompSerDefault(r);
        return r;
      });
      setVal('fDto', '');
      limpiarCobro();
      el('feMedios').innerHTML = '';
      el('feCobroRes').hidden = true;
      el('fTal').innerHTML = '<option value="' + esc(o.nc.cod) + '" data-letra="' + esc(o.nc.letra) + '" data-pv="' + esc(o.nc.pv) + '"'
        + (o.nc.interno ? ' data-int="1"' : '') + '>' + esc(o.nc.cod) + (o.nc.interno ? ' · Devolución interna' : ' · Nota de crédito ' + esc(o.nc.letra)) + '</option>';
      el('feNc').innerHTML = '<strong>' + (o.nc.interno ? 'Devolución interna ' : 'Nota de crédito ') + esc(o.nc.cod) + '</strong> de <strong>' + esc(o.tal + ' ' + o.nro)
        + '</strong> del ' + esc(o.fecha.split('-').reverse().join('/')) + ' (total $ ' + money(o.total) + (o.acreditado > 0 ? ', ya acreditado $ ' + money(o.acreditado) : '') + '). '
        + 'Bajá cantidades o quitá renglones para una parcial. La mercadería vuelve al stock; lo cobrado en cuenta corriente vuelve a la cuenta y el efectivo se devuelve en efectivo.'
        + (o.nc.interno ? ' No va a ARCA.' : CFG.fis ? ' Sale por la impresora fiscal con el tique asociado.' : ' Se pide CAE a ARCA con el comprobante asociado.') + ' Cancelar sale sin grabar.';
      el('feNc').hidden = false;
      el('fichaFe').classList.add('fe-modo-nc');
      bloquearNc();
      pintarTal();
      var c = document.querySelector('#tblFe .fe-nc-cant');
      if (c) { c.focus(); c.select(); }
    }).catch(function () { say('No se pudo leer el comprobante.'); });
  }
  el('tblNcOrig').addEventListener('click', function (e) {
    var b = e.target.closest('.btnNcElegir');
    if (b) elegirOrig(b.getAttribute('data-id'));
  });
  el('btnNcCerrar').addEventListener('click', cerrarModal);
  el('feNcModal').addEventListener('click', function (e) { if (e.target === this) cerrarModal(); });
  el('tblFe').addEventListener('input', function (e) {
    if (!nc || !e.target.classList.contains('fe-nc-cant')) return;
    var tr = e.target.closest('tr');
    var r = dets[Number(tr.getAttribute('data-i'))];
    var v = String(e.target.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
    var c = num(v);
    var mal = c <= 0 || c > r.disp + 0.000001;
    e.target.classList.toggle('is-bad', mal);
    if (mal) { nc.error = c <= 0 ? 'Renglón ' + r.codigo + ': la cantidad tiene que ser mayor a cero (o quitalo).' : 'Renglón ' + r.codigo + ': se pueden acreditar hasta ' + corto(r.disp) + '.'; nc.prev = null; renderTotNc(); return; }
    r.cant = c;
    if (r.serie || r.compSerie.length) {
      if (r.serie && r.series.length !== Math.round(c)) r.series = r.seriesDisp.length === Math.round(c) ? r.seriesDisp.slice() : [];
      ncCompSerDefault(r);
      tr.children[1].innerHTML = ncNombre(r);
    }
    tr.querySelector('.fe-nc-tot').innerHTML = '<strong>' + money(ncTotal(r)) + '</strong>';
    el('fUni').textContent = corto(dets.reduce(function (s, x) { return s + x.cant; }, 0));
    el('fTotG').textContent = money(dets.reduce(function (s, x) { return s + ncTotal(x); }, 0));
    nc.error = '';
    ncPreview();
  });

  // NC de un kit: si las series que pueden volver son justo las que hacen falta, quedan marcadas; si no, se eligen.
  function ncCompSerDefault(r) {
    r.compSerie.forEach(function (k) {
      var need = Math.round(k.cant * r.cant), act = r.compSer[k.codigo] || [];
      if (act.length !== need) r.compSer[k.codigo] = k.disp.length === need ? k.disp.slice() : [];
    });
  }
  function ncBody() {
    return { nc: nc.orig.id, cli: cli.codigo, fecha: val('fFec'), dets: dets.map(function (r) { return { idx: r.idx, cant: r.cant, series: r.series || [], compSer: r.compSer || {} }; }) };
  }

  // Cartel de comprobante grabado: texto a la izquierda, botones a la derecha.
  function verOk() {
    var box = el('feOk'), acc = box.querySelector('.fe-ok-acc'), txt = document.createElement('div');
    txt.className = 'fe-ok-txt';
    while (box.firstChild && box.firstChild !== acc) txt.appendChild(box.firstChild);
    box.insertBefore(txt, box.firstChild);
    box.hidden = false;
  }
  function mostrarOk(f, titulo) {
    if (f.fiscal) {
      el('feOk').innerHTML = '<strong>' + (titulo === 'Factura' ? 'Tique' : 'Tique ' + titulo.toLowerCase()) + ' ' + esc(f.nro) + ' impreso</strong>'
        + (f.impresora ? ' en ' + esc(f.impresora) : '') + ' · Total $ ' + money(f.total)
        + (f.entrenamiento ? ' · <strong>entrenamiento, sin validez fiscal</strong>' : '')
        + '<div class="fe-ok-acc"><a class="btn secondary" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&id=' + f.id + '">Ver en comprobantes</a></div>';
      verOk();
      return;
    }
    el('feOk').innerHTML = (f.interno
        ? '<strong>' + titulo + ' interna ' + esc(f.nro) + ' grabada</strong> · sin CAE · Total $ ' + money(f.total)
        : '<strong>' + titulo + ' ' + esc(f.nro) + ' grabada</strong> · comprobante ARCA ' + esc(f.nroFe)
          + ' · CAE <strong>' + esc(f.cae) + '</strong> vence ' + esc(f.vto.split('-').reverse().join('/')) + ' · Total $ ' + money(f.total))
      + (f.obs && f.obs.length ? '<br><small>Observaciones ARCA: ' + esc(f.obs.join(' / ')) + '</small>' : '')
      + '<div class="fe-ok-acc"><a class="btn" target="_blank" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=pdf&id=' + f.id + '">Imprimir</a>'
      + '<a class="btn secondary" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&id=' + f.id + '">Enviar por correo</a></div>';
    verOk();
  }

  function grabarNc() {
    if (!dets.length) { say('La nota de crédito no tiene renglones.'); return; }
    if (nc.error) { say(nc.error); return; }
    if (!nc.prev) { say('Esperá a que termine el cálculo.'); return; }
    var fs = faltanSeries();
    if (fs) { say(fs); window.alert(fs); return; }
    var p = nc.prev, o = nc.orig, esInt = o.nc.interno;
    var txt = '¿Grabar ' + o.nc.cod + ' por $ ' + money(p.total) + ' a ' + cli.razon + '?\n'
      + 'Acredita ' + o.tal + ' ' + o.nro + (p.completa ? ' (total: queda anulado).' : ' (parcial).') + '\n'
      + [['A cuenta corriente', p.ctacte], ['Anula cupones de tarjeta', p.tarjeta], ['Cheques que salen de la cartera', p.cheques], ['Transferencias que se borran', p.transf], ['Otros', p.otros], ['Devolver en efectivo', p.efectivo]]
        .filter(function (x) { return x[1] > 0.004; }).map(function (x) { return x[0] + ' $ ' + money(x[1]); }).join(' · ')
      + (p.notas && p.notas.length ? '\n' + p.notas.join('\n') : '')
      + (esInt ? '\nDevolución interna: no se informa a ARCA.' : CFG.fis ? '\nSe imprime en ' + fisNombre() + '.' : '\nSe pide el CAE a ARCA.');
    if (!esInt && CFG.fis && !fisListo()) return;
    if (!window.confirm(txt)) return;
    grabando = true;
    el('btnGrabar').disabled = true;
    el('btnGrabar').textContent = esInt ? 'Grabando…' : CFG.fis ? 'Imprimiendo…' : 'Pidiendo CAE…';
    var cuerpo = ncBody();
    fetch(BASE + 'grabar', {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(cuerpo)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { say(d.error || 'No se grabó.'); window.alert(d.error || 'No se grabó.'); if (CFG.fis) fisEstado(); return; }
      mostrarOk(d.fac, esInt ? 'Devolución' : 'Nota de crédito');
      say((esInt ? 'Devolución ' : 'Nota de crédito ') + d.fac.nro + ' grabada.');
      nueva(true);
    }).catch(function () {
      window.alert('Error de conexión: revisá en Comprobantes si la nota de crédito quedó grabada antes de repetirla.');
      if (CFG.fis) fisEstado();
    }).finally(function () { grabando = false; el('btnGrabar').textContent = 'F8 - Grabar'; el('btnGrabar').disabled = !editando; });
  }

  function falta(id, m) {
    say(m); window.alert(m);
    var n = id && el(id);
    if (n) { n.classList.add('is-bad'); n.focus(); }
  }
  ['input', 'change'].forEach(function (ev) {
    document.addEventListener(ev, function (e) { if (['fCli', 'fTal', 'fNro', 'fCae', 'fCaeVto', 'fArt'].indexOf(e.target.id) >= 0) e.target.classList.remove('is-bad'); }, true);
  });
  function grabar() {
    if (!editando || grabando) return;
    if (nroBloq && !CFG.reg) { say('No se puede facturar con este talonario.'); window.alert(nroBloq); return; }
    if (nc) { grabarNc(); return; }
    if (!cli) { falta('fCli', 'Elegí el cliente.'); return; }
    var errCli = interno() ? '' : (CFG.reg ? cli.percError : cli.ivaError || cli.percError);
    if (errCli) { say(errCli); window.alert(errCli); return; }
    if (!CFG.ven && CFG.vendedor) { falta('', 'El usuario ' + CFG.usuario + ' no tiene vendedor asignado (Tablas Generales › Usuarios).'); return; }
    if (CFG.reg && !el('fTal').selectedOptions[0]) { falta('fTal', 'Elegí el comprobante.'); return; }
    if (CFG.reg && !nroReg()) { falta('fNro', 'Cargá el número del comprobante.'); return; }
    if (CFG.reg && !interno()) {
      var cae = val('fCae').replace(/\D/g, '');
      if (cae && cae.length !== 14) { falta('fCae', 'El CAE tiene 14 dígitos.'); return; }
      if (cae && !val('fCaeVto')) { falta('fCaeVto', 'Cargá el vencimiento del CAE.'); return; }
      if (!cae && !window.confirm('¿Registrar el ' + val('fTal') + ' sin CAE?\n\nUn comprobante electrónico siempre tiene CAE (tocá "Consultar en ARCA" para traerlo). '
        + 'Dejalo vacío solo si es un tique de impresora fiscal.')) { el('fCae').focus(); return; }
    }
    if (!dets.length) { falta('fArt', presupuesto() ? 'El presupuesto no tiene renglones.' : 'La factura no tiene renglones.'); return; }
    if (presupuesto()) {
      if (!window.confirm('¿Grabar el presupuesto ' + val('fTal') + ' por $ ' + money(totalFac) + ' a ' + cli.razon + '?\nNo descuenta stock, no mueve caja y no va a ARCA.')) return;
      enviar(cuerpoFac());
      return;
    }
    if (faltanSeries()) {
      if (pidiendoSeries) return;
      pidiendoSeries = true;
      completarSeries().then(function (ok) {
        pidiendoSeries = false;
        if (ok) grabar();
        else say('Faltan series: cada unidad necesita la suya. Volvé a Grabar (F8) para cargarlas.');
      });
      return;
    }
    if (!remito()) { abrirCobro(); return; }
    if (!window.confirm('¿Grabar el remito ' + val('fTal') + ' por $ ' + money(totalFac) + ' a ' + cli.razon + '?\nDescuenta stock, sin cobro.')) return;
    enviar(cuerpoFac());
  }
  function aceptarCobro() {
    if (el('feCobModal').hidden || grabando) return;
    if (!el('cobForm').hidden) {
      agregarMedio();
      if (!el('cobForm').hidden) return;
    }
    pintarCobro();
    if (el('btnCobOk').disabled) {
      var st = estadoCobro();
      if (st.falta > 0.004) { say('Falta cobrar $ ' + money(st.falta) + '.'); el('cob_efe').focus(); return; }
      if (interesEst() > 0 && !recargoListo()) pedirRecargo();
      say(el('cobMsg').textContent || 'Esperá a que se calcule el recargo de tarjeta.');
      return;
    }
    var vuelto = estadoCobro().vuelto;
    if (vuelto > 0) say('Vuelto $ ' + money(vuelto) + '.');
    if (!interno() && CFG.fis && !fisListo()) return;
    enviar(cuerpoFac());
  }
  function enviar(cuerpo) {
    var esInt = interno();
    var txtBtn = esInt || CFG.reg ? 'Grabando…' : CFG.fis ? 'Imprimiendo…' : 'Pidiendo CAE…';
    grabando = true;
    el('btnGrabar').disabled = true;
    el('btnGrabar').textContent = txtBtn;
    el('btnCobOk').disabled = true;
    el('btnCobOk').textContent = txtBtn;
    fetch(BASE + 'grabar', {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(cuerpo)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { say(d.error || 'No se grabó.'); window.alert(d.error || 'No se grabó.'); if (CFG.fis) fisEstado(); return; }
      cerrarCobro();
      var f = d.fac;
      if (f.registro) {
        el('feOk').innerHTML = '<strong>' + esc(val('fTal')) + ' ' + esc(f.interno ? f.nro : f.nroFe) + ' registrado</strong>'
          + (f.interno ? '' : f.cae ? ' · CAE ' + esc(f.cae) : ' · sin CAE') + ' · Total $ ' + money(f.total)
          + (f.rems ? ' · ' + f.rems + ' remito(s) facturado(s)' : '')
          + '<div class="fe-ok-acc"><a class="btn" target="_blank" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=pdf&id=' + f.id + '">Imprimir</a>'
          + '<a class="btn secondary" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&id=' + f.id + '">Ver en comprobantes</a></div>';
        verOk();
        say('Comprobante registrado.');
        nueva(true);
        return;
      }
      if (f.presupuesto) {
        el('feOk').innerHTML = '<strong>Presupuesto ' + esc(f.nro) + ' grabado</strong> · sin CAE · no movió stock ni caja · Total $ ' + money(f.total)
          + '<div class="fe-ok-acc"><a class="btn" target="_blank" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=pdf&id=' + f.id + '">Imprimir</a>'
          + '<a class="btn secondary" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&id=' + f.id + '">Enviar por correo</a></div>';
        verOk();
      } else if (f.interno) {
        var ped = !f.remito;
        el('feOk').innerHTML = '<strong>' + (f.remito ? 'Remito ' : 'Pedido ') + esc(f.nro) + ' grabado</strong> · '
          + (f.remito ? 'descontó stock, queda pendiente de facturar' : 'sin CAE' + (CFG.pedImp ? ' · ticket enviado a la comandera' : '')) + ' · Total $ ' + money(f.total)
          + (f.rems ? ' · ' + f.rems + ' remito(s) facturado(s)' : '')
          + '<div class="fe-ok-acc">' + (ped ? '<button type="button" class="btn" id="btnFeTicket">' + (CFG.pedImp ? 'Reimprimir ticket' : 'Ticket comandera') + '</button>' : '')
          + '<a class="btn' + (ped ? ' secondary' : '') + '" target="_blank" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=pdf&id=' + f.id + '">' + (ped ? 'PDF A4' : 'Imprimir') + '</a>'
          + '<a class="btn secondary" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&id=' + f.id + '">Enviar por correo</a></div>';
        verOk();
        if (ped) {
          el('btnFeTicket').addEventListener('click', function () { LitCmd.imprimir(f.id, CFG.cmdAncho); });
          if (CFG.pedImp) LitCmd.imprimir(f.id, CFG.cmdAncho);
        }
      } else {
        mostrarOk(f, 'Factura');
        if (f.rems) el('feOk').insertAdjacentHTML('afterbegin', '<small>' + f.rems + ' remito(s) facturado(s). </small>');
      }
      if (f.avisos && f.avisos.length) {
        el('feOk').insertAdjacentHTML('beforeend', '<br><small>Cambio de precios, no impidió la factura: ' + esc(f.avisos.join(' · ')) + '</small>');
      }
      say(f.presupuesto ? 'Presupuesto ' + f.nro + ' grabado.' : f.remito ? 'Remito ' + f.nro + ' grabado.' : f.interno ? 'Comprobante interno ' + f.nro + ' grabado.' : f.fiscal ? 'Tique ' + f.nro + ' impreso y grabado.' : 'Factura ' + f.nro + ' grabada con CAE.');
      nueva(true);
    }).catch(function () {
      cerrarCobro();
      window.alert('Error de conexión: revisá en Comprobantes si la factura quedó grabada antes de repetirla.');
      if (CFG.fis) fisEstado();
    })
      .finally(function () {
        grabando = false;
        el('btnGrabar').textContent = CFG.reg ? 'F8 - Registrar' : 'F8 - Grabar';
        el('btnGrabar').disabled = !editando;
        el('btnCobOk').textContent = (CFG.reg ? 'Registrar' : 'Aceptar y grabar') + ' (F8)';
        if (!el('feCobModal').hidden) pintarCobro();
      });
  }
  el('btnGrabar').addEventListener('click', grabar);
  if (el('fPre')) {
    el('fPre').addEventListener('change', function () {
      if (grabando) { this.checked = !this.checked; return; }
      if (!marcarPresupuesto(this.checked)) { this.checked = false; syncPre(); }
    });
  }
  if (el('btnPres')) {
    el('btnPres').addEventListener('click', abrirPresupuestos);
    el('btnPreCerrar').addEventListener('click', function () { el('fePreModal').hidden = true; });
    el('btnPreAgregar').addEventListener('click', agregarPresupuestos);
    el('fePreModal').addEventListener('click', function (e) { if (e.target === this) this.hidden = true; });
  }
  var preLista = [];
  function abrirPresupuestos() {
    var modal = el('fePreModal');
    if (!modal) return;
    el('fePreTit').textContent = cli ? 'Presupuestos de ' + cli.razon : 'Presupuestos';
    var tb = document.querySelector('#tblPre tbody');
    var head = document.querySelector('#tblPre thead');
    var cols = cli ? 6 : 5;
    head.innerHTML = cli
      ? '<tr><th></th><th>Fecha</th><th>Número</th><th>Artículos</th><th>Total</th><th></th></tr>'
      : '<tr><th>Fecha</th><th>Número</th><th>Cliente</th><th>Total</th><th></th></tr>';
    el('btnPreAgregar').hidden = true;
    tb.innerHTML = '<tr><td colspan="' + cols + '">Buscando…</td></tr>';
    modal.hidden = false;
    var q = cli ? '&cli=' + encodeURIComponent(cli.codigo) + '&lista=' + encodeURIComponent(val('fLis')) : '';
    getJ(BASE + 'pre-lista' + q).then(function (d) {
      if (!d.ok) { tb.innerHTML = '<tr><td colspan="' + cols + '">' + esc(d.error || 'No se pudieron leer.') + '</td></tr>'; return; }
      var usados = {};
      dets.forEach(function (r) { if (r.pre) usados[r.pre] = 1; });
      preLista = (d.items || []).filter(function (o) { return !usados[o.id]; });
      if (!preLista.length) {
        tb.innerHTML = '<tr><td colspan="' + cols + '">' + (cli ? 'Este cliente no tiene presupuestos pendientes de facturar.' : 'No hay presupuestos pendientes de facturar.') + '</td></tr>';
        return;
      }
      el('btnPreAgregar').hidden = !cli;
      tb.innerHTML = preLista.map(function (o, i) {
        var arts = (o.lineas || []).map(function (l) { return corto(l.cant) + ' × ' + l.codigo; }).join(', ');
        var ver = '<a class="btn ghost" target="_blank" href="dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=pdf&id=' + o.id + '">Ver</a>';
        var fec = esc((o.fecha || '').split('-').reverse().join('/'));
        if (!cli) {
          return '<tr><td>' + fec + '</td><td>' + esc(o.nro) + '</td><td>' + esc((o.cli ? o.cli + ' · ' : '') + o.razon) + '</td><td><strong>' + money(o.total) + '</strong></td><td>' + ver + '</td></tr>';
        }
        return '<tr><td><input type="checkbox" class="chkPre" data-i="' + i + '" aria-label="Agregar presupuesto ' + esc(o.nro) + '"></td><td>'
          + fec + '</td><td>' + esc(o.nro) + '</td><td>' + esc(arts) + '</td><td><strong>' + money(o.total) + '</strong></td><td>' + ver + '</td></tr>';
      }).join('');
    }).catch(function () { tb.innerHTML = '<tr><td colspan="' + cols + '">No se pudieron leer los presupuestos.</td></tr>'; });
  }
  function agregarPresupuestos() {
    if (!cli) { say('Elegí primero el cliente.'); return; }
    if (presupuesto() || nc || remito()) { say('Volvé a la factura para levantar presupuestos.'); return; }
    var n = 0, avisos = [];
    document.querySelectorAll('#tblPre .chkPre').forEach(function (c) {
      if (!c.checked) return;
      var o = preLista[Number(c.getAttribute('data-i'))];
      if (!o) return;
      var entro = 0;
      (o.lineas || []).forEach(function (l) {
        var hoy = l.comodin ? l.pu : l.lista;
        if (!l.comodin && !(hoy > 0)) {
          avisos.push(o.nro + ' · ' + l.codigo + ' ' + l.nombre + ': no tiene precio en la lista de hoy, no se cargó.');
          return;
        }
        if (!l.comodin && Math.abs(hoy - l.pu) > 0.009) {
          avisos.push(o.nro + ' · ' + l.codigo + ' ' + l.nombre + ': en el presupuesto $ ' + money(l.pu) + ' y hoy la lista está en $ ' + money(hoy) + '. Se carga el precio de hoy.');
        }
        dets.push({
          pre: o.id, preNro: o.nro, prePu: l.pu, codigo: l.codigo, nombre: l.nombre, umed: l.umed, kit: !!l.kit, comodin: !!l.comodin,
          comps: l.comps || [], partes: l.partes || [], cant: l.cant, um: l.um || 1, eq: l.eq || 1, um2: l.um2 || null,
          pu: hoy, lista: hoy, base: hoy, bonif: 0,
          stock: l.stock, serie: !!l.serie, series: [], compSer: {}, extra: l.extra || ''
        });
        entro++;
      });
      if (entro) n++;
    });
    if (!n) {
      say(avisos.length ? avisos[0] : 'Marcá al menos un presupuesto.');
      if (avisos.length) window.alert(avisos.join('\n'));
      return;
    }
    el('fePreModal').hidden = true;
    renderDets();
    if (avisos.length) {
      say('Se cargó el precio de hoy. El cambio contra el presupuesto no impide facturar.');
      window.alert('Cambio de precios. No impide facturar: se carga el precio de hoy.\n\n' + avisos.join('\n'));
    } else {
      say(n + (n === 1 ? ' presupuesto agregado.' : ' presupuestos agregados.') + ' Los importes coinciden con la lista de hoy.');
    }
  }
  if (CFG.reg) {
    el('btnRegArca').addEventListener('click', consultarArca);
    el('fNro').addEventListener('input', function () { var v = this.value.replace(/\D/g, ''); if (this.value !== v) this.value = v; pintarArca(); });
    el('fNro').addEventListener('change', function () { if (nroReg()) setVal('fNro', nroReg()); pintarArca(); });
    el('fNro').addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); el(interno() ? 'fArt' : 'fCae').focus(); } });
    el('fCae').addEventListener('input', function () { var v = this.value.replace(/\D/g, ''); if (this.value !== v) this.value = v; });
    el('fFec').addEventListener('change', pintarArca);
    el('fTal').addEventListener('change', function () { talElegido = true; });
  }
  el('btnNc').addEventListener('click', abrirNc);
  el('btnRem').addEventListener('click', function () { if (editando && !grabando) alternarRemito(); });
  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey || e.altKey || e.shiftKey) return;
    if (!el('feCobModal').hidden) {
      if (e.key === 'Escape') {
        if (grabando) return;
        if (!el('cobForm').hidden) { cobTipo = ''; el('cobForm').hidden = true; pintarCobro(); el('btnCobOk').focus(); } else cerrarCobro();
        return;
      }
      if (e.key === 'F8') { e.preventDefault(); aceptarCobro(); return; }
      if (/^F\d+$/.test(e.key)) e.preventDefault();
      return;
    }
    if (e.key === 'Escape' && el('fePreModal') && !el('fePreModal').hidden) { el('fePreModal').hidden = true; return; }
    if (e.key === 'Escape' && !el('feNcModal').hidden) { cerrarModal(); return; }
    if (e.key === 'Escape' && !el('feRemModal').hidden) { el('feRemModal').hidden = true; return; }
    if (e.key === 'Escape' && el('feExtraModal') && !el('feExtraModal').hidden) { cerrarExtra(false); return; }
    if (e.key === 'F2') {
      e.preventDefault();
      if (!grabando) abrirExtra();
      return;
    }
    if (e.key === 'F9') {
      e.preventDefault();
      if (editando && !grabando && !CFG.reg) alternarRemito();
      return;
    }
    if (e.key === 'F1') {
      e.preventDefault();
      if (editando && !grabando && !CFG.reg) alternarInterno();
      return;
    }
    if (e.key === 'F10') {
      e.preventDefault();
      if (!CFG.reg) abrirNc();
      return;
    }
    if (e.key !== 'F8') return;
    e.preventDefault();
    grabar();
  });
  window.addEventListener('help', function (e) { e.preventDefault(); });
  el('fArtNom').addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter' || !pending || !pending.comodin) return;
    ev.preventDefault();
    el('fCan').focus();
    el('fCan').select();
  });
  ['fCan', 'fBon', 'fPu'].forEach(function (id) {
    el(id).addEventListener('input', totLinea);
    el(id).addEventListener('keydown', function (ev) {
      if (id === 'fCan' && (ev.key === 'u' || ev.key === 'U') && pending && pending.um2) {
        ev.preventDefault();
        setUm(pending.um === 2 ? 1 : 2, true);
        say('Se vende en ' + pending.umed + '.');
        return;
      }
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      var next = id === 'fCan' && !el('fBon').disabled ? 'fBon' : (id === 'fPu' ? null : 'fPu');
      if (next) { el(next).focus(); el(next).select(); } else addDet();
    });
  });
  el('fDto').addEventListener('change', function () {
    var g = num(val('fDto'));
    if (g < 0 || g >= 100) { setVal('fDto', ''); say('El Dto. general va de 0 a 99,99 %.'); }
    else if (g > CFG.dmax) { setVal('fDto', ''); say(CFG.dmax > 0 ? 'El Dto. general no puede ser mayor al ' + CFG.dmax + ' %.' : 'Tu usuario no tiene permitido el Dto. general.'); }
    else if (g > 0 && hayRems()) { setVal('fDto', ''); say('Con remitos no se aplica Dto. general: van al precio del remito.'); }
    else if (g > 0 && dets.some(function (r) { return r.bonif > 0; })) { setVal('fDto', ''); say('Solo se admite un tipo de descuento: hay renglones bonificados.'); }
    else if (g > 0) setVal('fDto', g.toFixed(2));
    el('fBon').disabled = !editando || !CFG.dumax || dtoGral() > 0;
    renderDets();
  });
  el('fLis').addEventListener('change', cambiarLista);
  el('fTal').addEventListener('change', pintarTal);
  el('btnAddDet').addEventListener('click', addDet);

  el('tblFe').addEventListener('click', function (e) {
    if (!editando) return;
    var ed = e.target.closest('.btnEditar');
    if (ed) { editarDet(ed.closest('tr')); return; }
    var b = e.target.closest('.btnQuitar');
    if (!b) return;
    dets.splice(Number(b.closest('tr').getAttribute('data-i')), 1);
    renderDets();
  });
  el('tblFe').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSeries');
    if (!b || !editando) return;
    var r = dets[Number(b.closest('tr').getAttribute('data-i'))];
    if (!r) return;
    var p = nc
      ? LitSerie.pedir({ titulo: 'Series que vuelven', cod: r.codigo, nombre: r.nombre, cant: r.cant, modo: 'elegir', disponibles: r.seriesDisp, actuales: r.series,
          nota: 'Marcá las unidades que devuelve el cliente (solo las vendidas en ese comprobante y que todavía no volvieron).' })
      : pedirSeries(r, r.series);
    p.then(function (l) { if (l) { r.series = l; renderDets(); } });
  });
  el('tblFe').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSeriesComp');
    if (!b || !editando) return;
    var r = dets[Number(b.closest('tr').getAttribute('data-i'))];
    if (!r) return;
    var cod = b.getAttribute('data-cod');
    if (nc) {
      var k = serieComps(r).filter(function (x) { return x.codigo === cod; })[0];
      if (!k) return;
      LitSerie.pedir({ titulo: 'Series que vuelven', cod: k.codigo, nombre: k.nombre + ' · kit ' + r.codigo, cant: Math.round(k.cant * r.cant), modo: 'elegir',
        disponibles: k.disp, actuales: r.compSer[cod] || [], nota: 'Marcá las unidades que devuelve el cliente (solo las vendidas en ese comprobante y que todavía no volvieron).' })
        .then(function (l) { if (l) { r.compSer[cod] = l; renderDets(); } });
      return;
    }
    pedirSeriesKit(r, r.compSer, cod).then(function () { renderDets(); });
  });
  el('tblFe').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitarRem');
    if (!b || !editando) return;
    var id = Number(b.getAttribute('data-rem'));
    dets = dets.filter(function (r) { return r.rem !== id; });
    avisoRem();
    renderDets();
  });
  el('tblFe').addEventListener('click', function (e) {
    var b = e.target.closest('.btnQuitarPre');
    if (!b || !editando) return;
    var id = Number(b.getAttribute('data-pre'));
    dets = dets.filter(function (r) { return r.pre !== id; });
    renderDets();
  });
  el('tblFe').addEventListener('dblclick', function (e) {
    if (!editando || nc || e.target.closest('button, input')) return;
    var tr = e.target.closest('tbody tr');
    if (tr) editarDet(tr);
  });
  function editarDet(tr) {
    if (pending || val('fArt')) { say('Terminá de sumar o borrá el artículo que está arriba antes de editar otro renglón.'); el('fArt').focus(); return; }
    var pos = Number(tr.getAttribute('data-i'));
    if (dets[pos] && dets[pos].rem) { say('Los renglones de remito no se editan: quitá el remito si no va.'); return; }
    var r = dets.splice(pos, 1)[0];
    if (!r) return;
    pending = { pos: pos, codigo: r.codigo, nombre: r.nombre, comodin: !!r.comodin, umed: r.umed, kit: r.kit, kitDto: r.kitDto, kitDtoTipo: r.kitDtoTipo, stock: r.stock, comps: r.comps, partes: r.partes, precio: r.lista, extra: r.extra || '',
      serie: r.serie, series: r.series || [], compSer: r.compSer || {},
      um: r.um || 1, eq: r.eq || 1, um2: r.um2 || null, umed1: r.umed1 || r.umed, precio1: r.precio1 != null ? r.precio1 : r.lista };
    pintarExtra();
    setVal('fArt', r.codigo); setVal('fArtNom', r.nombre + (r.kit ? ' (kit)' : '')); pintarNom(); setVal('fUme', r.umed);
    setVal('fStk', stockTxt(pending));
    pintarUm();
    setVal('fCan', r.cant); setVal('fBon', r.bonif || ''); setVal('fPu', r.base.toFixed(2));
    totLinea();
    renderDets();
    el('fCan').focus();
    el('fCan').select();
    say('Renglón ' + r.codigo + ' arriba: corregí y presioná Sumar.');
  }

  // La pantalla siempre está lista para facturar; tras grabar se deja a la vista el cartel de la anterior.
  function nueva(dejarOk) {
    limpiar();
    if (!dejarOk) el('feOk').hidden = true;
    setVal('fFec', hoy());
    if (CFG.reg) el('fFec').max = hoy();
    listaAnt = val('fLis');
    setEdit(true);
    el('fCli').focus();
  }
  el('btnCancelar').addEventListener('click', function () {
    if ((dets.length || nc) && !window.confirm(nc ? '¿Salir de la nota de crédito sin grabar?' : '¿Descartar esta factura y empezar de nuevo?')) return;
    nueva(false);
  });

  // ----- Impresora fiscal del puesto -----
  var fisInfo = null, fisOk = false;
  function fisNombre() { return fisInfo && fisInfo.imp ? fisInfo.imp.nombre : 'la impresora fiscal'; }
  function fisListo() {
    if (!fisInfo) { say('Todavía no se pudo consultar la impresora fiscal.'); window.alert(el('fisEstado').textContent); return false; }
    if (!fisInfo.imp) { say('Sin impresora fiscal asignada.'); window.alert(fisInfo.falta); return false; }
    if (fisInfo.pend.some(function (j) { return j.estado !== 'ERR'; })) { say('Hay comprobantes sin resolver en la impresora.'); window.alert('Tocá "Resolver pendientes" antes de seguir facturando.'); return false; }
    if (!fisOk) { say('La impresora no está lista.'); window.alert(el('fisEstado').textContent); return false; }
    if (fisInfo.estado.zAviso && !window.confirm(fisInfo.estado.zAviso + '\n\nLa impresora puede rechazar el tique hasta que se haga el Z.\n¿Facturar igual?')) return false;
    return true;
  }
  function fisPost(ajax, body) {
    body = body || {};
    return fetch(BASE + ajax, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  function fisPintar(err) {
    var est = el('fisEstado');
    fisOk = false;
    if (!fisInfo || !fisInfo.imp) {
      el('fisPuesto').textContent = fisInfo && fisInfo.puesto ? fisInfo.puesto : '—';
      el('fisImp').textContent = '—';
      est.className = 'fe-fis-est is-bad';
      est.textContent = fisInfo ? fisInfo.falta : (err || 'No se pudo consultar.');
      el('fisEntr').hidden = true; el('fisPend').hidden = true; el('btnFisResolver').hidden = true; el('fisZ').hidden = true;
      el('fisAcc').hidden = !fisInfo;
      el('btnFisCancelar').hidden = true;
      return;
    }
    var i = fisInfo, e = i.estado;
    el('fisAcc').hidden = false;
    el('btnFisCancelar').hidden = false;
    el('fisZ').hidden = !(e && e.zAviso);
    el('fisZTxt').textContent = e && e.zAviso ? e.zAviso : '';
    el('fisPuesto').textContent = i.puesto + ' · ' + i.usuario;
    el('fisImp').textContent = i.imp.nombre + ' · ' + (i.imp.conexion === 'RED' ? i.imp.direccion : 'USB') + ' · PV ' + String(i.imp.pv).padStart(5, '0')
      + ' · talonarios ' + i.imp.tals.slice(0, 3).join('/');
    if (i.error) {
      est.className = 'fe-fis-est is-bad'; est.textContent = 'No se detecta la impresora · ' + i.error;
    } else if (e.bloqueo) {
      est.className = 'fe-fis-est is-bad'; est.textContent = 'Detectada, pero no lista · ' + e.bloqueo;
    } else if (e.enCurso && e.enCurso !== 'NoDocumento') {
      est.className = 'fe-fis-est is-bad'; est.textContent = 'Detectada · tiene un comprobante abierto (' + e.enCurso + '). Si no es de este sistema, cancelalo.';
    } else {
      fisOk = true;
      est.className = 'fe-fis-est is-ok';
      est.textContent = 'Detectada · lista · ' + (e.jornada || 'sin dato de jornada') + (e.alertas.length ? ' · avisos: ' + e.alertas.join(', ') : '');
    }
    el('fisEntr').hidden = !(e && e.entrenamiento);
    var pend = i.pend || [];
    var bloq = pend.filter(function (j) { return j.estado !== 'ERR'; });
    el('btnFisResolver').hidden = !bloq.length;
    el('fisPend').hidden = !pend.length;
    el('fisPend').innerHTML = pend.length ? '<strong>Comprobantes de la impresora sin cerrar:</strong><ul>' + pend.map(function (j) {
      return '<li>' + esc(j.fecha) + ' · ' + esc(j.tal) + (j.nro ? ' Nº ' + j.nro : '') + ' · $ ' + money(j.total) + ' · '
        + ({ PEND: 'mandado a imprimir sin confirmar', IMP: 'impreso y sin grabar', ERR: 'revisar a mano (Registrar comprobante)' })[j.estado]
        + (j.error ? ' · ' + esc(j.error) : '') + '</li>';
    }).join('') + '</ul>' : '';
  }
  function fisEstado() {
    el('fisEstado').className = 'fe-fis-est';
    el('fisEstado').textContent = 'Buscando la impresora…';
    return getJ(BASE + 'fis-estado').then(function (d) {
      fisInfo = d.ok ? d.info : null;
      fisPintar(d.ok ? '' : d.error);
    }).catch(function () { fisInfo = null; fisPintar('Error de conexión con el servidor.'); });
  }
  if (CFG.fis) {
    el('btnFisEstado').addEventListener('click', function () { fisEstado(); });
    el('btnFisResolver').addEventListener('click', function () {
      var b = this; b.disabled = true; b.textContent = 'Resolviendo…';
      fisPost('fis-resolver').then(function (d) {
        if (!d.ok) { window.alert(d.error); return; }
        window.alert(d.items.length ? d.items.map(function (x) { return (x.error ? '✗ ' : '✓ ') + x.msg; }).join('\n') : 'No había pendientes.');
      }).catch(function () { window.alert('Error de conexión.'); })
        .finally(function () { b.disabled = false; b.textContent = 'Resolver pendientes'; fisEstado(); });
    });
    el('btnFisCancelar').addEventListener('click', function () {
      if (!window.confirm('¿Cancelar el comprobante que esté abierto en ' + fisNombre() + '? La impresora imprime la cancelación.')) return;
      var b = this; b.disabled = true;
      fisPost('fis-cancelar').then(function (d) { window.alert(d.ok ? d.msg : d.error); })
        .catch(function () { window.alert('Error de conexión.'); }).finally(function () { b.disabled = false; fisEstado(); });
    });
    fisEstado();
  }

  pintarLista();
  nueva(false);
})();
</script>
JS;
}
