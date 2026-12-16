<?php

// Archivos de percepciones / retenciones para DGR Misiones y Municipalidad de Posadas (menú IVA del Visual:
// frm_genera_perc_dgr, frm_genera_rete_dgr, frm_genera_perc, frm_genera_rete). Mismos nombres y separadores que el Visual,
// texto en Windows-1252 con CRLF (StreamWriter con Encoding.Default).

const LITORAL_IVAR_ITEMS = [
    'iva-perc-dgr' => 'Percepciones DGR',
    'iva-ret-dgr' => 'Retenciones DGR',
    'iva-perc-mun' => 'Percepción municipal',
    'iva-ret-mun' => 'Retención municipal',
];

// frm_ordpago calcula la retención sobre el aplicado sin IVA (aplicado / 1,21) y guarda el aplicado en retencion*.importe.
const LITORAL_IVAR_IVA_OP = 1.21;

function litoral_ivar_items()
{
    return array_keys(LITORAL_IVAR_ITEMS);
}

function litoral_ivar_rango(array $f)
{
    $d = trim((string)($f['desde'] ?? ''));
    $h = trim((string)($f['hasta'] ?? ''));
    foreach ([$d, $h] as $x) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $x) || !strtotime($x)) {
            throw new DomainException('Completá las dos fechas.');
        }
    }
    if ($d > $h) {
        throw new DomainException('La fecha desde es posterior a la fecha hasta.');
    }
    return [$d, $h, substr($h, 0, 4) . substr($h, 5, 2), substr($h, 5, 2) . '/' . substr($h, 0, 4)];
}

function litoral_ivar_emp(PDO $pdo)
{
    $st = $pdo->prepare('SELECT RTRIM(emp_razsoc) AS razsoc, RTRIM(emp_cuit) AS cuit, RTRIM(ISNULL(emp_NroIB, \'\')) AS nroib FROM Empresa WHERE emp_codigo = ?');
    $st->execute([LITORAL_PAR_EMP]);
    $e = $st->fetch() ?: ['razsoc' => '', 'cuit' => '', 'nroib' => ''];
    $e['cuit'] = preg_replace('/\D+/', '', (string)$e['cuit']);
    return $e;
}

function litoral_ivar_cuit_guiones($c)
{
    $c = preg_replace('/\D+/', '', (string)$c);
    return strlen($c) === 11 ? substr($c, 0, 2) . '-' . substr($c, 2, 8) . '-' . substr($c, 10, 1) : $c;
}

function litoral_ivar_n($v)
{
    return number_format((float)$v, 2, '.', '');
}

/** Clase de comprobante por tipo ARCA del talonario (los fiscales EFA/HNA… no empiezan con FC/NC). */
function litoral_ivar_clase($tipoAfip)
{
    $t = (int)$tipoAfip;
    if (in_array($t, LITORAL_IVA_NC_AFIP, true)) {
        return 'NC';
    }
    return in_array($t, [2, 7, 12, 52, 115, 116, 117], true) ? 'ND' : 'FC';
}

function litoral_ivar_alic($imp, $base)
{
    return abs((float)$base) > 0.004 ? round(abs((float)$imp) / abs((float)$base) * 100, 2) : 0.0;
}

function litoral_ivar_avisos_cuit($cuit)
{
    $c = preg_replace('/\D+/', '', (string)$cuit);
    if ($c === '' || $c === LITORAL_FG_DOC_GENERICO) {
        return ['Sin CUIT.'];
    }
    if (strlen($c) !== 11 || (function_exists('litoral_fe_cuit_ok') && !litoral_fe_cuit_ok($c))) {
        return ['CUIT ' . $c . ' inválido.'];
    }
    return [];
}

function litoral_ivar_ventas(PDO $pdo, $campo, $d, $h)
{
    $st = $pdo->prepare("SELECT P.id, CONVERT(char(10), P.fecha, 120) AS fecha, RTRIM(P.tal_Cod) AS tal, RTRIM(P.tal_Letra) AS letra,
            RIGHT('0000' + RTRIM(P.tal_PVta), 4) AS pv, RIGHT('00000000' + RTRIM(P.tal_Nro), 8) AS nro, RTRIM(P.cli_razsoc) AS nombre, RTRIM(P.cli_cuit) AS cuit,
            ISNULL(P.subtotal, 0) + ISNULL(P.subtotal1, 0) AS base, P.$campo AS imp, ISNULL(t.cod_tipo_afip, 0) AS tipo,
            RTRIM(ISNULL(P.tal_cod_anu, '')) AS tal_anu, RTRIM(ISNULL(P.nro_anu, '')) AS nro_anu, CONVERT(char(10), F.fecha, 120) AS fecha_ori,
            ISNULL(tf.cod_tipo_afip, 0) AS tipo_ori, RTRIM(ISNULL(F.tal_Letra, '')) AS letra_ori
        FROM VentasCab P
        OUTER APPLY (SELECT TOP 1 cod_tipo_afip FROM Talonarios WHERE RTRIM(tal_Cod) = RTRIM(P.tal_Cod)) t
        OUTER APPLY (SELECT TOP 1 fecha, tal_Cod, tal_Letra FROM VentasCab F WHERE ISNULL(P.nro_anu, '') <> '' AND RTRIM(F.tal_Cod) = RTRIM(P.tal_cod_anu)
            AND RIGHT('0000' + RTRIM(F.tal_PVta), 4) = LEFT(RTRIM(P.nro_anu), 4) AND RIGHT('00000000' + RTRIM(F.tal_Nro), 8) = RIGHT(RTRIM(P.nro_anu), 8) ORDER BY F.id) F
        OUTER APPLY (SELECT TOP 1 cod_tipo_afip FROM Talonarios WHERE RTRIM(tal_Cod) = RTRIM(F.tal_Cod)) tf
        WHERE P.fecha >= ? AND P.fecha < DATEADD(day, 1, CAST(? AS date)) AND ISNULL(P.$campo, 0) <> 0
        ORDER BY P.fecha, P.tal_Nro, P.id");
    $st->execute([$d, $h]);
    return $st->fetchAll();
}

/** frm_genera_perc_dgr: perc_DGR_AAAAMM.txt (facturas y ND) + NC_DGR_AAAAMM.txt (notas de crédito con la factura asociada). */
function litoral_ivar_perc_dgr(PDO $pdo, array $f)
{
    [$d, $h, $am] = litoral_ivar_rango($f);
    $fc = $nc = $rows = [];
    $tot = ['base' => 0, 'imp' => 0];
    foreach (litoral_ivar_ventas($pdo, 'perc_dgr', $d, $h) as $r) {
        $clase = litoral_ivar_clase($r['tipo']);
        $l = $r['letra'];
        $tipo = $clase === 'NC' ? 'NC_' . $l : ($clase === 'ND' ? 'ND_' . $l : 'F' . $l . '_' . $l);
        $alic = litoral_ivar_alic($r['imp'], $r['base']);
        $av = litoral_ivar_avisos_cuit($r['cuit']);
        if ((int)$r['tipo'] <= 0) {
            $av[] = 'El talonario ' . $r['tal'] . ' no tiene tipo ARCA.';
        }
        if ($alic <= 0) {
            $av[] = 'Sin neto gravado.';
        }
        $cols = [date('d-m-Y', strtotime($r['fecha'])), $tipo, $r['pv'] . $r['nro'], str_replace(',', '', $r['nombre']), litoral_ivar_cuit_guiones($r['cuit']),
            litoral_ivar_n(abs($r['base'])), litoral_iva_tasa_txt($alic)];
        if ($clase === 'NC') {
            $lo = $r['letra_ori'] !== '' ? $r['letra_ori'] : $l;
            $cOri = litoral_ivar_clase($r['tipo_ori']);
            if ($r['fecha_ori'] === null) {
                $av[] = 'No se encontró la factura asociada (' . ($r['tal_anu'] !== '' ? $r['tal_anu'] . ' ' . $r['nro_anu'] : 'sin dato') . ').';
            }
            $cols = array_merge($cols, [$cOri === 'ND' ? 'ND_' . $lo : 'F' . $lo . '_' . $lo, $r['nro_anu'],
                $r['fecha_ori'] !== null ? date('d-m-Y', strtotime($r['fecha_ori'])) : '', litoral_ivar_cuit_guiones($r['cuit'])]);
            $nc[] = implode(',', $cols);
        } else {
            $fc[] = implode(',', array_merge($cols, ['', '', '', '']));
        }
        $rows[] = ['fecha' => $r['fecha'], 'cte' => $r['tal'] . ' ' . $r['pv'] . '-' . $r['nro'], 'archivo' => $clase === 'NC' ? 'NC' : 'Perc.', 'nombre' => $r['nombre'],
            'cuit' => litoral_ivar_cuit_guiones($r['cuit']), 'base' => round(abs($r['base']), 2), 'alic' => $alic, 'imp' => round(abs($r['imp']), 2), 'avisos' => $av];
        $sg = $clase === 'NC' ? -1 : 1;
        $tot['base'] += $sg * abs($r['base']);
        $tot['imp'] += $sg * abs($r['imp']);
    }
    return litoral_ivar_salida($rows, $tot, [
        'perc' => ['nombre' => 'perc_DGR_' . $am . '.txt', 'lineas' => $fc],
        'nc' => ['nombre' => 'NC_DGR_' . $am . '.txt', 'lineas' => $nc],
    ]);
}

/** frm_genera_perc: Perc_PSS_AAAAMM.txt, separado por punto y coma, con la cabecera del agente. */
function litoral_ivar_perc_mun(PDO $pdo, array $f)
{
    [$d, $h, $am, $per] = litoral_ivar_rango($f);
    $e = litoral_ivar_emp($pdo);
    $lin = [
        'numero_habilitacion;cuit;agente;periodo;tipo_declaracion;operaciones_excluidas',
        $e['nroib'] . ';' . $e['cuit'] . ';' . str_replace(';', '', $e['razsoc']) . ';' . $per . ';percepcion',
        '',
        'cuit;contribuyente;comprobante_numero;comprobante_tipo;comprobante_fecha_emision;importe_operacion;alicuota;importe_a_depositar',
    ];
    $rows = [];
    $tot = ['base' => 0, 'imp' => 0];
    foreach (litoral_ivar_ventas($pdo, 'perc_mun', $d, $h) as $r) {
        $alic = litoral_ivar_alic($r['imp'], $r['base']);
        $av = litoral_ivar_avisos_cuit($r['cuit']);
        if ($alic <= 0) {
            $av[] = 'Sin neto gravado.';
        }
        $lin[] = implode(';', [preg_replace('/\D+/', '', $r['cuit']), str_replace(';', '', $r['nombre']), $r['pv'] . $r['nro'],
            litoral_ivar_clase($r['tipo']) . '(' . $r['letra'] . ')', date('d/m/Y', strtotime($r['fecha'])), litoral_ivar_n($r['base']),
            litoral_iva_tasa_txt($alic), litoral_ivar_n($r['imp'])]);
        $rows[] = ['fecha' => $r['fecha'], 'cte' => $r['tal'] . ' ' . $r['pv'] . '-' . $r['nro'], 'archivo' => '', 'nombre' => $r['nombre'],
            'cuit' => litoral_ivar_cuit_guiones($r['cuit']), 'base' => round((float)$r['base'], 2), 'alic' => $alic, 'imp' => round((float)$r['imp'], 2), 'avisos' => $av];
        $sg = litoral_ivar_clase($r['tipo']) === 'NC' ? -1 : 1;
        $tot['base'] += $sg * abs($r['base']);
        $tot['imp'] += $sg * abs($r['imp']);
    }
    $av = $e['nroib'] === '' ? ['La empresa no tiene número de Ingresos Brutos / habilitación (Tablas › Empresa).'] : [];
    return litoral_ivar_salida($rows, $tot, ['perc' => ['nombre' => 'Perc_PSS_' . $am . '.txt', 'lineas' => $rows ? $lin : []]], $av);
}

/** Retenciones grabadas por la orden de pago, con el neto de la OP (OPCab) solo para avisar si falta la orden. */
function litoral_ivar_retenciones(PDO $pdo, $tabla, $d, $h)
{
    $alic = $tabla === 'retencion_dgr' ? 'R.alicuota' : 'CAST(NULL AS float)';
    $st = $pdo->prepare("SELECT R.id, CONVERT(char(10), R.fecha, 120) AS fecha, RTRIM(R.certificado) AS certificado, RTRIM(R.proveedor) AS nombre, RTRIM(R.cuit) AS cuit,
            RTRIM(R.nro_fac) AS nro_fac, R.importe, R.retenido, $alic AS alicuota, O.neto AS op_neto
        FROM $tabla R
        OUTER APPLY (SELECT TOP 1 neto FROM OPCab O WHERE RIGHT(RTRIM(O.op_nro), 8) = RIGHT('00000000' + RTRIM(R.nro_fac), 8) ORDER BY O.op_id DESC) O
        WHERE R.fecha >= ? AND R.fecha < DATEADD(day, 1, CAST(? AS date))
        ORDER BY R.fecha, R.certificado");
    $st->execute([$d, $h]);
    return $st->fetchAll();
}

/** frm_genera_rete_dgr: Ret_DGR_AAAAMM.txt, separado por comas con anchos fijos en algunos campos (igual que el Visual). */
function litoral_ivar_ret_dgr(PDO $pdo, array $f)
{
    [$d, $h, $am] = litoral_ivar_rango($f);
    $lin = $rows = [];
    $tot = ['base' => 0, 'imp' => 0];
    foreach (litoral_ivar_retenciones($pdo, 'retencion_dgr', $d, $h) as $r) {
        $av = litoral_ivar_avisos_cuit($r['cuit']);
        $base = round((float)$r['importe'] / LITORAL_IVAR_IVA_OP, 2);
        if ($r['op_neto'] === null) {
            $av[] = 'No se encontró la orden de pago ' . $r['nro_fac'] . '.';
        }
        $cert = $r['certificado'];
        $lin[] = implode(',', [date('d-m-Y', strtotime($r['fecha'])), 'CR', ' ' . str_pad(substr($cert, -8), 14), mb_str_pad(str_replace(',', '', $r['nombre']), 30),
            litoral_ivar_cuit_guiones($r['cuit']), ' ' . str_pad(litoral_ivar_n($base), 10, ' ', STR_PAD_LEFT), str_pad(litoral_ivar_n($r['alicuota']), 11, ' ', STR_PAD_LEFT),
            '', '', '', '']);
        $rows[] = ['fecha' => $r['fecha'], 'cte' => 'CR ' . $cert, 'archivo' => 'OP ' . $r['nro_fac'], 'nombre' => $r['nombre'], 'cuit' => litoral_ivar_cuit_guiones($r['cuit']),
            'base' => round((float)$base, 2), 'alic' => round((float)$r['alicuota'], 2), 'imp' => round((float)$r['retenido'], 2), 'avisos' => $av];
        $tot['base'] += (float)$base;
        $tot['imp'] += (float)$r['retenido'];
    }
    return litoral_ivar_salida($rows, $tot, ['ret' => ['nombre' => 'Ret_DGR_' . $am . '.txt', 'lineas' => $lin]]);
}

/** frm_genera_rete: Ret_PSS_AAAAMM.txt, separado por comas, con la cabecera del agente. La alícuota va en milésimos (0,70 % → 700). */
function litoral_ivar_ret_mun(PDO $pdo, array $f)
{
    [$d, $h, $am, $per] = litoral_ivar_rango($f);
    $e = litoral_ivar_emp($pdo);
    $pct = $pdo->query("SELECT TOP 1 porcentaje FROM regimenes WHERE RTRIM(codigo) = 'RMN' ORDER BY ISNULL(articulo, '')")->fetchColumn();
    $pct = $pct !== false && (float)$pct > 0 ? (float)$pct : 0.7;
    $lin = [
        'numero_habilitacion,cuit,agente,periodo,tipo_declaracion,operaciones_excluidas',
        $e['nroib'] . ',' . $e['cuit'] . ',' . str_replace(',', '', $e['razsoc']) . ',' . $per . ',retencion,0',
        '',
        'cuit,contribuyente,comprobante_numero,comprobante_tipo,comprobante_fecha_emision,importe_operacion,alicuota,importe_a_depositar',
    ];
    $rows = [];
    $tot = ['base' => 0, 'imp' => 0];
    foreach (litoral_ivar_retenciones($pdo, 'retencion', $d, $h) as $r) {
        $av = litoral_ivar_avisos_cuit($r['cuit']);
        $base = round((float)$r['importe'] / LITORAL_IVAR_IVA_OP, 2);
        if ($r['op_neto'] === null) {
            $av[] = 'No se encontró la orden de pago ' . $r['nro_fac'] . '.';
        }
        $cert = $r['certificado'];
        $nro = strpos($cert, '-') !== false ? explode('-', $cert)[1] : $cert;
        $lin[] = implode(',', [preg_replace('/\D+/', '', $r['cuit']), str_replace(',', '', $r['nombre']), ' ' . $nro, 'CONSTANCIA', date('d/m/Y', strtotime($r['fecha'])),
            litoral_ivar_n($base), str_repeat(' ', 8) . (int)round($pct * 1000), litoral_ivar_n($r['retenido'])]);
        $rows[] = ['fecha' => $r['fecha'], 'cte' => 'CONSTANCIA ' . $cert, 'archivo' => 'OP ' . $r['nro_fac'], 'nombre' => $r['nombre'], 'cuit' => litoral_ivar_cuit_guiones($r['cuit']),
            'base' => round((float)$base, 2), 'alic' => litoral_ivar_alic($r['retenido'], $base), 'imp' => round((float)$r['retenido'], 2), 'avisos' => $av];
        $tot['base'] += (float)$base;
        $tot['imp'] += (float)$r['retenido'];
    }
    $av = $e['nroib'] === '' ? ['La empresa no tiene número de Ingresos Brutos / habilitación (Tablas › Empresa).'] : [];
    return litoral_ivar_salida($rows, $tot, ['ret' => ['nombre' => 'Ret_PSS_' . $am . '.txt', 'lineas' => $rows ? $lin : []]], $av);
}

function litoral_ivar_salida(array $rows, array $tot, array $arch, array $generales = [])
{
    $avisos = count($generales);
    foreach ($rows as $r) {
        $avisos += count($r['avisos']);
    }
    $out = [];
    foreach ($arch as $k => $a) {
        $out[$k] = ['nombre' => $a['nombre'], 'renglones' => count($a['lineas']), 'txt' => $a['lineas'] ? implode("\r\n", $a['lineas']) . "\r\n" : ''];
    }
    return ['rows' => $rows, 'tot' => array_map(function ($v) { return round($v, 2); }, $tot), 'avisos' => $avisos, 'generales' => $generales, 'archivos' => $out];
}

function litoral_ivar_datos(PDO $pdo, $itemId, array $f)
{
    switch ($itemId) {
        case 'iva-perc-dgr':
            return litoral_ivar_perc_dgr($pdo, $f);
        case 'iva-ret-dgr':
            return litoral_ivar_ret_dgr($pdo, $f);
        case 'iva-perc-mun':
            return litoral_ivar_perc_mun($pdo, $f);
        default:
            return litoral_ivar_ret_mun($pdo, $f);
    }
}

function litoral_ivar_1252($s)
{
    return mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
}

function litoral_ivar_descargar(array $d, array $f)
{
    $arch = array_filter($d['archivos'], function ($a) { return $a['txt'] !== ''; });
    if (!$arch) {
        throw new DomainException('No hay datos en el rango elegido.');
    }
    $k = (string)($f['arch'] ?? '');
    if (isset($arch[$k]) || count($arch) === 1) {
        $a = $arch[$k] ?? reset($arch);
        $txt = litoral_ivar_1252($a['txt']);
        header('Content-Type: text/plain; charset=windows-1252');
        header('Content-Disposition: attachment; filename="' . $a['nombre'] . '"');
        header('Content-Length: ' . strlen($txt));
        echo $txt;
        exit;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'ivar');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo armar el ZIP.');
    }
    foreach ($arch as $a) {
        $zip->addFromString($a['nombre'], litoral_ivar_1252($a['txt']));
    }
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . substr(reset($arch)['nombre'], 0, -4) . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function litoral_ivar_ajax(PDO $pdo, $itemId, $ajax)
{
    if ($ajax !== 'datos' && $ajax !== 'txt') {
        return;
    }
    $d = litoral_ivar_datos($pdo, $itemId, $_GET);
    if ($ajax === 'txt') {
        litoral_ivar_descargar($d, $_GET);
    }
    litoral_json(['ok' => true] + $d);
}

function litoral_sim_iva_arch(PDO $pdo, $itemId)
{
    $txt = [
        'iva-perc-dgr' => 'Arma los archivos de percepciones de Ingresos Brutos para la DGR Misiones: <strong>perc_DGR_AAAAMM.txt</strong> (facturas y notas de débito) y '
            . '<strong>NC_DGR_AAAAMM.txt</strong> (notas de crédito con la factura que anulan). Salen de los comprobantes emitidos con percepción IIBB.',
        'iva-ret-dgr' => 'Arma <strong>Ret_DGR_AAAAMM.txt</strong> para la DGR Misiones con los certificados de retención de IIBB que generaron las órdenes de pago.',
        'iva-perc-mun' => 'Arma <strong>Perc_PSS_AAAAMM.txt</strong> para la Municipalidad de Posadas con los comprobantes emitidos con percepción municipal.',
        'iva-ret-mun' => 'Arma <strong>Ret_PSS_AAAAMM.txt</strong> para la Municipalidad de Posadas con las constancias de retención municipal de las órdenes de pago.',
    ];
    $ret = in_array($itemId, ['iva-ret-dgr', 'iva-ret-mun'], true);
    $ini = date('Y-m-01', strtotime('first day of last month'));
    $fin = date('Y-m-t', strtotime($ini));
    echo '<div class="cli-abm lit-inf lit-iva">';
    echo '<p class="abm-hint">' . $txt[$itemId] . ' El nombre del archivo toma el mes de la fecha hasta. Revisá los avisos antes de presentar.</p>';
    echo '<section class="abm-ficha" id="arFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w2"><label for="arDesde">Desde</label><input id="arDesde" type="date" value="' . $ini . '"></div>';
    echo '<div class="w2"><label for="arHasta">Hasta</label><input id="arHasta" type="date" value="' . $fin . '"></div>';
    echo '<div class="w4"><label>Rango rápido</label><div class="iva-ar-rap">'
        . '<button type="button" class="btn ghost" data-r="q1">1ª quincena</button><button type="button" class="btn ghost" data-r="q2">2ª quincena</button>'
        . '<button type="button" class="btn ghost" data-r="mes">Mes</button></div></div>';
    litoral_cli_sec_close();
    echo '<div id="arErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnArVer">Ver datos</button>';
    echo '<button type="button" class="btn secondary" id="btnArBajar" disabled>Descargar</button>';
    echo '</div></section>';
    echo '<section class="abm-ficha" id="arRes" hidden>';
    litoral_cli_sec_open('Vista previa');
    echo '<p class="abm-hint w12" id="arResumen"></p>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det iva-dig"><thead><tr><th>Fecha</th><th>' . ($ret ? 'Certificado' : 'Comprobante') . '</th><th>'
        . ($ret ? 'Orden de pago' : 'Archivo') . '</th><th>' . ($ret ? 'Proveedor' : 'Cliente') . '</th><th>CUIT</th>'
        . '<th class="num">' . ($ret ? 'Importe operación' : 'Base imponible') . '</th><th class="num">Alíc. %</th><th class="num">' . ($ret ? 'Retenido' : 'Percibido') . '</th><th>Avisos</th></tr></thead>'
        . '<tbody id="arBody"></tbody><tfoot id="arFoot"></tfoot></table></div></div>';
    echo '<div class="w12" id="arArch"></div>';
    litoral_cli_sec_close();
    echo '</section></div>';
    echo '<script>window.LIT_IVAR = ' . json_encode(['base' => 'dashboardLitoral.php?menu=iva&item=' . $itemId . '&ajax='], JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var B = window.LIT_IVAR.base;
  function el(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function qs() { return 'desde=' + encodeURIComponent(el('arDesde').value) + '&hasta=' + encodeURIComponent(el('arHasta').value); }
  function err(t) { var b = el('arErr'); b.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(t) + '</li></ul>'; b.hidden = false; }
  function limpiar() { el('btnArBajar').disabled = true; el('arRes').hidden = true; }
  var ocupado = false;
  function ver() {
    if (ocupado) return;
    el('arErr').hidden = true; limpiar();
    if (!el('arDesde').value || !el('arHasta').value) { err('Completá las dos fechas.'); return; }
    ocupado = true; el('btnArVer').disabled = true; el('btnArVer').textContent = 'Armando…';
    fetch(B + 'datos&' + qs(), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { err(d.error || 'Error.'); return; }
      var R = d.rows || [];
      el('arBody').innerHTML = R.length ? R.map(function (r) {
        var av = (r.avisos || []).map(function (a) { return '<div class="iva-dig-av">' + esc(a) + '</div>'; }).join('');
        return '<tr' + (av ? ' class="iva-dig-mal"' : '') + '><td>' + esc(fechaEs(r.fecha)) + '</td><td>' + esc(r.cte) + '</td><td>' + esc(r.archivo) + '</td><td>' + esc(r.nombre) + '</td><td>' + esc(r.cuit) + '</td>'
          + '<td class="num">' + money(r.base) + '</td><td class="num">' + money(r.alic) + '</td><td class="num"><strong>' + money(r.imp) + '</strong></td><td>' + (av || '<span class="iva-dig-ok">OK</span>') + '</td></tr>';
      }).join('') : '<tr><td colspan="9">No hay movimientos en el rango.</td></tr>';
      el('arFoot').innerHTML = R.length ? '<tr><td colspan="5">' + R.length + ' renglón(es)</td><td class="num">' + money(d.tot.base) + '</td><td></td><td class="num">' + money(d.tot.imp) + '</td><td></td></tr>' : '';
      var arch = Object.keys(d.archivos).map(function (k) { return d.archivos[k]; });
      var gen = (d.generales || []).map(function (a) { return ' · <span class="iva-dig-av">' + esc(a) + '</span>'; }).join('');
      el('arResumen').innerHTML = arch.map(function (a) { return esc(a.nombre) + ': <strong>' + a.renglones + '</strong> renglón(es)'; }).join(' · ')
        + gen + (d.avisos ? ' · <span class="iva-dig-av">' + d.avisos + ' aviso(s).</span>' : ' · Sin avisos.');
      el('arArch').innerHTML = arch.filter(function (a) { return a.txt; }).map(function (a) {
        return '<div class="iva-ar-txt"><div class="iva-ar-nom">' + esc(a.nombre) + '</div><pre>' + esc(a.txt) + '</pre></div>';
      }).join('');
      el('arRes').hidden = false;
      el('btnArBajar').disabled = !arch.some(function (a) { return a.txt; });
      el('btnArBajar').textContent = arch.filter(function (a) { return a.txt; }).length > 1 ? 'Descargar ZIP' : 'Descargar TXT';
    }).catch(function () { err('Error de conexión.'); })
      .finally(function () { ocupado = false; el('btnArVer').disabled = false; el('btnArVer').textContent = 'Ver datos'; });
  }
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  document.querySelectorAll('.iva-ar-rap [data-r]').forEach(function (b) {
    b.addEventListener('click', function () {
      var p = (el('arHasta').value || el('arDesde').value || iso(new Date())).split('-');
      var y = +p[0], m = +p[1] - 1, ult = new Date(y, m + 1, 0).getDate(), r = b.getAttribute('data-r');
      el('arDesde').value = iso(new Date(y, m, r === 'q2' ? 16 : 1));
      el('arHasta').value = iso(new Date(y, m, r === 'q1' ? 15 : ult));
      limpiar();
    });
  });
  el('btnArVer').addEventListener('click', ver);
  el('btnArBajar').addEventListener('click', function () { window.location.href = B + 'txt&' + qs(); });
  ['arDesde', 'arHasta'].forEach(function (id) {
    el(id).addEventListener('change', limpiar);
    el(id).addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); ver(); } });
  });
})();
</script>
JS;
}
