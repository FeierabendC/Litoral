<?php
// Litoral web · ticket para comandera (80 / 58 mm), con el logo de Datos empresa, por el cuadro de impresión del navegador:
// no usa comandos de ninguna marca, sirve con cualquier comandera instalada en Windows (el driver Generic / Text Only no imprime el logo).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LITORAL_TK_ANCHOS = [80, 58];

function litoral_tk_ancho($v)
{
    return in_array((int)$v, LITORAL_TK_ANCHOS, true) ? (int)$v : 80;
}

function litoral_tk_m($n)
{
    return number_format((float)$n, 2, ',', '.');
}

function litoral_tk_cant($n)
{
    $s = rtrim(rtrim(number_format((float)$n, 4, ',', ''), '0'), ',');
    return $s === '' || $s === '-0' ? '0' : $s;
}

/** Encabezado común: nombre de la empresa, domicilio y CUIT. */
function litoral_tk_empresa(PDO $pdo)
{
    $emp = litoral_emp_row($pdo) ?: [];
    $nom = ($emp['fantasia'] ?? '') !== '' ? $emp['fantasia'] : ($emp['razon'] ?? '');
    $dom = trim(($emp['calle'] ?? '') . ' ' . (($emp['numero'] ?? '0') !== '0' ? ($emp['numero'] ?? '') : ''));
    $loc = trim((($emp['cp'] ?? '') !== '' ? '(' . $emp['cp'] . ') ' : '') . ($emp['localidad_nom'] ?? ''));
    $lin = [];
    if (trim($dom . $loc) !== '') {
        $lin[] = trim($dom . ($dom !== '' && $loc !== '' ? ' - ' : '') . $loc);
    }
    if (($emp['cuit'] ?? '') !== '') {
        $lin[] = 'CUIT ' . litoral_fp_cuit($emp['cuit']);
    }
    if (($emp['tel'] ?? '') !== '') {
        $lin[] = 'Tel. ' . $emp['tel'];
    }
    $logo = litoral_emp_logo_bytes($pdo);
    if ($logo === null && is_file(__DIR__ . '/litoral-logo.png')) {
        $logo = file_get_contents(__DIR__ . '/litoral-logo.png');
    }
    $info = $logo !== null && $logo !== false ? @getimagesizefromstring($logo) : false;
    $src = $info && in_array($info['mime'], ['image/png', 'image/jpeg', 'image/gif'], true) ? 'data:' . $info['mime'] . ';base64,' . base64_encode($logo) : '';
    return ['nombre' => $nom, 'lineas' => $lin, 'logo' => $src, 'logoForma' => $emp['logoForma'] ?? 'C'];
}

function litoral_tk_pedido(PDO $pdo, $id)
{
    $f = litoral_fv_ficha($pdo, $id);
    $tal = strtok($f['nro'], ' ');
    if (!in_array($tal, LITORAL_FE_INTERNOS, true)) {
        throw new DomainException('El ticket de comandera es para pedidos (' . implode(', ', LITORAL_FE_INTERNOS) . ').');
    }
    $items = [];
    $uni = 0;
    foreach ($f['det'] as $d) {
        if ($d['comp']) {
            $items[] = ['comp' => true, 'cant' => litoral_tk_cant($d['cant']), 'des' => $d['des'] . (!empty($d['series']) ? ' ' . litoral_serie_txt($d['series']) : ''), 'cod' => $d['cod']];
            continue;
        }
        $uni += $d['cant'];
        $items[] = [
            'cant' => litoral_tk_cant($d['cant']) . ($d['umed'] !== '' && !in_array(strtoupper($d['umed']), ['U', 'UN', 'UNI', 'UNID', 'UNIDAD'], true) ? ' ' . $d['umed'] : ''),
            'cod' => $d['cod'], 'des' => $d['des'] . ($d['kit'] ? ' (kit)' : ''),
            'extra' => trim($d['extra'] . "\n" . litoral_serie_txt($d['series'] ?? [])),
            'punit' => $d['punit'], 'pdesc' => $d['pdesc'], 'total' => $d['total'],
        ];
    }
    $datos = ['Fecha: ' . litoral_fp_fec($f['fecha']) . ($f['hora'] !== '' ? ' ' . $f['hora'] : '')];
    $datos[] = 'Cliente: ' . $f['cliCod'] . ' - ' . $f['cli'];
    if ($f['direc'] !== '') {
        $datos[] = $f['direc'];
    }
    if (trim($f['ven'], ' ·0') !== '') {
        $datos[] = 'Vendedor: ' . $f['ven'];
    }
    if ($f['usuario'] !== '') {
        $datos[] = 'Usuario: ' . $f['usuario'];
    }
    $tot = [];
    if ($f['desc'] > 0) {
        $tot[] = ['Descuento ' . litoral_tk_cant($f['pdesc']) . ' %', '-' . litoral_tk_m($f['desc'])];
    }
    // Con un solo medio en efectivo no hace falta detallar el cobro.
    $cobro = [];
    if (count($f['pagos']) > 1 || $f['ctacte'] > 0 || ($f['pagos'] && $f['pagos'][0]['corto'] !== 'Contado')) {
        foreach ($f['pagos'] as $p) {
            $cobro[] = [$p['nom'], litoral_tk_m($p['imp'])];
        }
    }
    return [
        'empresa' => litoral_tk_empresa($pdo),
        'titulo' => 'PEDIDO',
        'numero' => 'N° ' . preg_replace('/^\S+\s+/', '', $f['nro']),
        'anulado' => $f['anulado'],
        'datos' => $datos,
        'items' => $items,
        'resumen' => count(array_filter($items, static function ($i) { return empty($i['comp']); })) . ' ítem(s) · ' . litoral_tk_cant($uni) . ' unidad(es)',
        'totales' => $tot,
        'total' => $f['total'],
        'cobro' => $cobro,
        'pie' => ['Comprobante interno', 'No válido como factura'],
    ];
}

function litoral_tk_prueba(PDO $pdo, $ancho)
{
    return [
        'empresa' => litoral_tk_empresa($pdo),
        'titulo' => 'PRUEBA DE COMANDERA',
        'numero' => '',
        'anulado' => false,
        'datos' => ['Fecha: ' . date('d/m/Y H:i'), 'Papel: ' . $ancho . ' mm'],
        'items' => [
            ['cant' => '2', 'cod' => 'ART-0001', 'des' => 'Artículo de prueba con una descripción larga para ver el corte de línea', 'extra' => '', 'punit' => 1500, 'pdesc' => 0, 'total' => 3000],
            ['cant' => '1', 'cod' => 'ART-0002', 'des' => 'Otro artículo', 'extra' => 'Texto adicional del renglón', 'punit' => 2000, 'pdesc' => 10, 'total' => 1800],
        ],
        'resumen' => '2 ítem(s) · 3 unidad(es)',
        'totales' => [],
        'total' => 4800,
        'cobro' => [],
        'pie' => ['Si se lee bien y cortó el papel,', 'la comandera quedó lista.'],
    ];
}

function litoral_tk_html(array $t, $ancho, $auto)
{
    $h = 'coscal_h';
    $ancho = litoral_tk_ancho($ancho);
    $fs = $ancho === 58 ? 11 : 12.5;
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . $h(trim($t['titulo'] . ' ' . $t['numero'])) . '</title><style>'
        . '@page{size:' . $ancho . 'mm auto;margin:0}'
        . '*{box-sizing:border-box}'
        . 'html,body{margin:0;background:#e9e9e9}'
        . '.tk{width:' . $ancho . 'mm;margin:16px auto;background:#fff;padding:2mm 3mm 8mm;color:#000;font:' . $fs . 'px/1.3 Arial,Helvetica,sans-serif}'
        . '.logo{display:block;width:' . ($ancho === 58 ? 28 : 36) . 'mm;max-height:' . ($ancho === 58 ? 22 : 28) . 'mm;object-fit:contain;margin:0 auto 1.5mm;filter:grayscale(1) brightness(.8) contrast(1.9)}'
        . '.logo.logo-h{width:' . ($ancho === 58 ? 48 : 62) . 'mm;max-height:16mm}'
        . '.c{text-align:center}.b{font-weight:700}'
        . '.emp{font-size:1.25em;font-weight:700}.sm{font-size:.88em}'
        . '.tit{font-size:1.45em;font-weight:700;margin-top:1.5mm;letter-spacing:.5px}'
        . '.anu{border:2px solid #000;font-weight:700;padding:1mm;margin:1.5mm 0}'
        . 'hr{border:0;border-top:1px dashed #000;margin:1.8mm 0}'
        . '.r{display:flex;justify-content:space-between;gap:2mm}.r span:last-child{white-space:nowrap;font-variant-numeric:tabular-nums}'
        . '.it{margin-bottom:1.4mm}.it .q{font-weight:700}.it .x{padding-left:3mm;font-style:italic}.comp{padding-left:4mm;font-size:.9em}'
        . '.tot{font-size:1.4em;font-weight:700;margin-top:1mm}'
        . '.bar{text-align:center;margin:16px}.bar button{font:600 14px Arial;padding:10px 26px;border:0;border-radius:8px;background:#0b3d7a;color:#fff;cursor:pointer}'
        . '@media print{html,body{background:#fff}.tk{margin:0}.bar{display:none}}'
        . '</style></head><body>';
    echo '<div class="bar"><button type="button" onclick="window.print()">Imprimir ticket</button></div>';
    echo '<div class="tk">';
    if ($t['empresa']['logo'] !== '') {
        $formaTk = ($t['empresa']['logoForma'] ?? 'C') === 'H' ? ' logo-h' : '';
        echo '<img class="logo' . $formaTk . '" src="' . $t['empresa']['logo'] . '" alt="">';
    }
    echo '<div class="c emp">' . $h($t['empresa']['nombre']) . '</div>';
    foreach ($t['empresa']['lineas'] as $l) {
        echo '<div class="c sm">' . $h($l) . '</div>';
    }
    echo '<div class="c tit">' . $h($t['titulo']) . '</div>';
    if ($t['numero'] !== '') {
        echo '<div class="c b">' . $h($t['numero']) . '</div>';
    }
    if ($t['anulado']) {
        echo '<div class="c anu">ANULADO</div>';
    }
    echo '<hr>';
    foreach ($t['datos'] as $l) {
        echo '<div>' . $h($l) . '</div>';
    }
    echo '<hr>';
    foreach ($t['items'] as $it) {
        if (!empty($it['comp'])) {
            echo '<div class="comp">· ' . $h($it['cant'] . ' ' . $it['des']) . '</div>';
            continue;
        }
        echo '<div class="it">';
        echo '<div><span class="q">' . $h($it['cant']) . ' x</span> ' . $h($it['des']) . '</div>';
        echo '<div class="r sm"><span>' . $h($it['cod']) . ' · $ ' . litoral_tk_m($it['punit']) . ($it['pdesc'] > 0 ? ' -' . $h(litoral_tk_cant($it['pdesc'])) . '%' : '') . '</span><span>$ ' . litoral_tk_m($it['total']) . '</span></div>';
        if ($it['extra'] !== '') {
            echo '<div class="x sm">' . nl2br($h($it['extra'])) . '</div>';
        }
        echo '</div>';
    }
    echo '<hr><div class="sm">' . $h($t['resumen']) . '</div>';
    foreach ($t['totales'] as $r) {
        echo '<div class="r"><span>' . $h($r[0]) . '</span><span>$ ' . $h($r[1]) . '</span></div>';
    }
    echo '<div class="r tot"><span>TOTAL</span><span>$ ' . litoral_tk_m($t['total']) . '</span></div>';
    foreach ($t['cobro'] as $r) {
        echo '<div class="r sm"><span>' . $h($r[0]) . '</span><span>$ ' . $h($r[1]) . '</span></div>';
    }
    if ($t['pie']) {
        echo '<hr>';
        foreach ($t['pie'] as $l) {
            echo '<div class="c sm">' . $h($l) . '</div>';
        }
    }
    echo '</div>';
    if ($auto) {
        echo '<script>window.addEventListener("load",function(){setTimeout(function(){window.print();},250);});</script>';
    }
    echo '</body></html>';
    exit;
}

/** GET ...&ajax=ticket&id=N|prueba[&ancho=80|58][&print=1] */
function litoral_tk_ajax()
{
    $pdo = litoral_db();
    if (!$pdo) {
        http_response_code(500);
        exit('No se pudo abrir la base.');
    }
    $par = litoral_par_get($pdo);
    $ancho = litoral_tk_ancho($_GET['ancho'] ?? $par['cmd_ancho']);
    $id = (string)($_GET['id'] ?? '');
    try {
        $t = $id === 'prueba' ? litoral_tk_prueba($pdo, $ancho) : litoral_tk_pedido($pdo, (int)$id);
    } catch (DomainException $e) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit($e->getMessage());
    }
    header('Content-Type: text/html; charset=utf-8');
    litoral_tk_html($t, $ancho, isset($_GET['print']));
}
