<?php
// Litoral web · comprobante impreso (PDF con QR de ARCA) y envío por correo.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

require_once dirname(__DIR__) . '/litoral_vendor/vendor/autoload.php';

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

const LITORAL_FP_IVA = [
    '1' => 'IVA Responsable Inscripto', '2' => 'No Responsable', '3' => 'Consumidor Final',
    '5' => 'IVA Sujeto Exento', '6' => 'Responsable Monotributo', '7' => 'Sujeto No Categorizado',
];
const LITORAL_FP_TIPO = ['FC' => 'FACTURA', 'NC' => 'NOTA DE CRÉDITO', 'ND' => 'NOTA DE DÉBITO', 'PE' => 'PEDIDO', 'PR' => 'PRESUPUESTO', 'DV' => 'DEVOLUCIÓN', 'RE' => 'REMITO'];

function litoral_fp_t($s)
{
    return (string)iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', (string)$s);
}

function litoral_fp_m($n)
{
    return number_format((float)$n, 2, ',', '.');
}

function litoral_fp_fec($ymd)
{
    return $ymd ? implode('/', array_reverse(explode('-', substr((string)$ymd, 0, 10)))) : '';
}

function litoral_fp_cuit($c)
{
    $c = preg_replace('/\D+/', '', (string)$c);
    return strlen($c) === 11 ? substr($c, 0, 2) . '-' . substr($c, 2, 8) . '-' . substr($c, 10) : $c;
}

// Datos que no están en la ficha de pantalla: códigos ARCA, documento del receptor y correo del cliente.
function litoral_fp_datos(PDO $pdo, $id)
{
    $f = litoral_fv_ficha($pdo, $id);
    $st = $pdo->prepare('SELECT RTRIM(c.tal_Cod) AS tal, CAST(t.cod_tipo_afip AS int) AS afip, RTRIM(ISNULL(NULLIF(NULLIF(RTRIM(t.pvta_fe), \'\'), \'0000\'), c.tal_PVta)) AS pv,
            CAST(c.tal_Nro AS bigint) AS nro, c.clitdc_Cod, c.cli_cuit, c.clisiv_cod, td.fact_elec AS doc_afip, RTRIM(ISNULL(td.tdc_Desc, \'\')) AS doc_nom,
            RTRIM(ISNULL(cl.email, \'\')) AS email, RTRIM(ISNULL(l.Nombre, \'\')) AS loc_nom
        FROM VentasCab c
        LEFT JOIN Talonarios t ON t.suc_cod = c.suc_cod AND RTRIM(t.tal_Cod) = RTRIM(c.tal_Cod)
        LEFT JOIN TipoDocum td ON td.tdc_Cod = c.clitdc_Cod
        LEFT JOIN clientes cl ON cl.cli_cod = c.cli_cod
        LEFT JOIN Localidad l ON CAST(l.Cod AS varchar(20)) = LTRIM(RTRIM(CAST(c.cli_loc AS varchar(20))))
        WHERE c.id = ?');
    $st->execute([(int)$id]);
    $x = $st->fetch();
    $st->closeCursor();
    try {
        $doc = litoral_fg_doc(['cli_cuit' => $x['cli_cuit'], 'clisiv_cod' => $x['clisiv_cod'], 'clitdc_Cod' => $x['clitdc_Cod'], 'doc_afip' => $x['doc_afip']],
            litoral_fe_cond_receptor($pdo, $x['clisiv_cod']));
    } catch (DomainException $e) {
        $doc = [99, '0'];
    }
    $f['tal'] = $x['tal'];
    $f['afip'] = (int)$x['afip'];
    $f['pv'] = (int)$x['pv'];
    $f['nroNum'] = (int)$x['nro'];
    $f['docTipo'] = (int)$doc[0];
    $f['docNro'] = (string)$doc[1];
    $f['docNom'] = litoral_tab_str($x['doc_nom']);
    $f['email'] = litoral_tab_str($x['email']);
    $f['locNom'] = litoral_tab_str($x['loc_nom']);
    $f['sivCod'] = litoral_cli_id($x['clisiv_cod']);
    return $f;
}

// QR de la RG 4892: https://www.afip.gob.ar/fe/qr/?p= + JSON en base64.
function litoral_fp_qr_url(array $f, $cuitEmisor)
{
    $j = [
        'ver' => 1, 'fecha' => $f['fecha'], 'cuit' => (int)$cuitEmisor, 'ptoVta' => $f['pv'], 'tipoCmp' => $f['afip'], 'nroCmp' => $f['nroNum'],
        'importe' => round($f['total'], 2), 'moneda' => 'PES', 'ctz' => 1,
        'tipoDocRec' => (int)$f['docTipo'], 'nroDocRec' => (int)$f['docNro'],
    ];
    $j['tipoCodAut'] = 'E';
    $j['codAut'] = (int)$f['cae'];
    return 'https://www.afip.gob.ar/fe/qr/?p=' . base64_encode(json_encode($j));
}

/** Ticket para el POS Android: los mismos datos del PDF (ficha, empresa, Parámetros y QR), en JSON. Solo comprobantes con CAE. */
function litoral_fp_ticket_pos(PDO $pdo, $id)
{
    $f = litoral_fp_datos($pdo, $id);
    if ($f['cae'] === '') {
        throw new DomainException('El comprobante ' . $f['nro'] . ' no tiene CAE: no se puede imprimir como factura electrónica.');
    }
    $emp = litoral_emp_row($pdo) ?: [];
    $par = litoral_par_get($pdo);
    $arca = litoral_arca_cfg($pdo);
    $cuit = (string)($emp['cuit'] ?? '');
    $dom = trim(($emp['calle'] ?? '') . ' ' . (($emp['numero'] ?? '0') !== '0' ? ($emp['numero'] ?? '') : ''));
    $loc = trim((($emp['cp'] ?? '') !== '' ? '(' . $emp['cp'] . ') ' : '') . ($emp['localidad_nom'] ?? ''));
    $letra = $f['letra'] !== '' ? $f['letra'] : 'C';

    $items = [];
    foreach ($f['det'] as $d) {
        if (!empty($d['comp'])) {
            continue;
        }
        $it = ['descripcion' => $d['des'], 'cant' => round($d['cant'], 4), 'precio' => round($d['punit'], 2), 'tasa' => round($d['tasa'], 2), 'importe' => round($d['total'], 2)];
        if ($d['idesc']) {
            $it['bonif'] = round($d['idesc'], 2);
        }
        $items[] = $it;
    }
    $iva = [];
    foreach ([[21, $f['subtotal'], $f['iva21']], [10.5, $f['subtotal1'], $f['iva105']]] as [$tasa, $neto, $imp]) {
        if (abs($imp) >= 0.005 || abs($neto) >= 0.005) {
            $iva[] = ['tasa' => $tasa, 'importe' => round($imp, 2), 'neto' => round($neto, 2)];
        }
    }
    $pagos = array_map(static function ($p) {
        return ['nombre' => mb_strtoupper($p['nom']), 'importe' => round($p['imp'], 2)];
    }, $f['pagos']);

    return [
        'prueba' => ($arca['modo'] ?? 'H') !== 'P',
        'emisor' => [
            'fantasia' => (string)($emp['fantasia'] ?? ''),
            'razon' => (string)($emp['razon'] ?? ''),
            'cuit' => $cuit,
            'iva' => LITORAL_FP_IVA[$emp['iva'] ?? ''] ?? '',
            'direccion' => trim($dom . ($dom !== '' && $loc !== '' ? ' - ' : '') . $loc),
            'inicio' => $par['inicio_act'],
            'iibb' => $par['ing_brutos'] !== '' ? $par['ing_brutos'] : (($emp['nroib'] ?? '') !== '' ? $emp['nroib'] : litoral_fp_cuit($cuit)),
        ],
        'comprobante' => [
            'id' => $f['id'],
            'tipo' => (LITORAL_FP_TIPO[substr($f['tal'], 0, 2)] ?? 'COMPROBANTE') . ' ' . $letra,
            'codAfip' => $f['afip'],
            'letra' => $letra,
            'pv' => $f['pv'],
            'numero' => $f['nroNum'],
            'nroArca' => str_pad((string)$f['pv'], 5, '0', STR_PAD_LEFT) . '-' . str_pad((string)$f['nroNum'], 8, '0', STR_PAD_LEFT),
            'fecha' => $f['fecha'],
            'hora' => $f['hora'],
        ],
        'receptor' => [
            'nombre' => $f['cli'],
            'iva' => LITORAL_FP_IVA[$f['sivCod']] ?? $f['iva'],
            'docTipo' => $f['docTipo'],
            'docNro' => $f['docNro'],
        ],
        'items' => $items,
        'descuento' => round($f['desc'], 2),
        'total' => round($f['total'], 2),
        'pago' => $pagos ? implode(' + ', array_column($pagos, 'nombre')) : mb_strtoupper($f['condicion']),
        'pagos' => $pagos,
        'iva' => $iva,
        'otrosImp' => 0,
        'iibb' => round($f['percDgr'] ?? 0, 2),
        'percMun' => round($f['percMun'] ?? 0, 2),
        'cae' => $f['cae'],
        'caeVto' => $f['caeVto'],
        'qr' => litoral_fp_qr_url($f, $cuit),
    ];
}

function litoral_fp_tmp_img($bytes, $ext)
{
    $p = tempnam(sys_get_temp_dir(), 'litfp');
    $q = $p . '.' . $ext;
    @rename($p, $q);
    file_put_contents($q, $bytes);
    return $q;
}

class LitoralFpPdf extends FPDF
{
    // $style: '', 'F', 'FD' o 'CLIP' (deja el contorno como zona de recorte).
    public function RoundedRect($x, $y, $w, $h, $r, $style = '')
    {
        $k = $this->k;
        $hp = $this->h;
        $op = $style === 'CLIP' ? 'W n' : ($style === 'F' ? 'f' : (in_array($style, ['FD', 'DF'], true) ? 'B' : 'S'));
        $a = 4 / 3 * (sqrt(2) - 1);
        $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        $xc = $x + $w - $r;
        $yc = $y + $r;
        $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - $y) * $k));
        $this->arco($xc + $r * $a, $yc - $r, $xc + $r, $yc - $r * $a, $xc + $r, $yc);
        $yc = $y + $h - $r;
        $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $yc) * $k));
        $this->arco($xc + $r, $yc + $r * $a, $xc + $r * $a, $yc + $r, $xc, $yc + $r);
        $xc = $x + $r;
        $this->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - ($y + $h)) * $k));
        $this->arco($xc - $r * $a, $yc + $r, $xc - $r, $yc + $r * $a, $xc - $r, $yc);
        $yc = $y + $r;
        $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $yc) * $k));
        $this->arco($xc - $r, $yc - $r * $a, $xc - $r * $a, $yc - $r, $xc, $yc - $r);
        $this->_out($op);
    }

    private function arco($x1, $y1, $x2, $y2, $x3, $y3)
    {
        $h = $this->h;
        $k = $this->k;
        $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x1 * $k, ($h - $y1) * $k, $x2 * $k, ($h - $y2) * $k, $x3 * $k, ($h - $y3) * $k));
    }

    // Degradado horizontal en franjas, recortado a un rectángulo redondeado.
    public function Degradado($x, $y, $w, $h, $r, array $stops)
    {
        $this->_out('q');
        $this->RoundedRect($x, $y, $w, $h, $r, 'CLIP');
        $n = 120;
        $tramos = count($stops) - 1;
        for ($i = 0; $i < $n; $i++) {
            $t = $i / ($n - 1) * $tramos;
            $j = min($tramos - 1, (int)floor($t));
            $u = $t - $j;
            $c = [];
            for ($q = 0; $q < 3; $q++) {
                $c[$q] = (int)round($stops[$j][$q] + ($stops[$j + 1][$q] - $stops[$j][$q]) * $u);
            }
            $this->SetFillColor($c[0], $c[1], $c[2]);
            $this->Rect($x + $w * $i / $n, $y, $w / $n + 0.2, $h, 'F');
        }
        $this->_out('Q');
    }
}

/**
 * Marco blanco del logo. C = círculo, Q = cuadrado redondeado, H = horizontal.
 * @return array{x:float,w:float}
 */
function litoral_fp_logo_marco(FPDF $pdf, $forma, $logoImg, $logoW, $logoH, $donde = 'fac')
{
    $forma = in_array($forma, ['Q', 'H'], true) ? $forma : 'C';
    if ($donde === 'caja') {
        if ($forma === 'H') {
            $box = [14, 15.5, 34, 13, 2.5];
            $out = ['x' => 52, 'w' => 64];
        } elseif ($forma === 'Q') {
            $box = [14, 14, 22, 22, 3.5];
            $out = ['x' => 40, 'w' => 76];
        } else {
            $box = [14, 14, 22, 22, 11];
            $out = ['x' => 40, 'w' => 76];
        }
    } else {
        if ($forma === 'H') {
            $box = [14, 20.5, 32, 13, 2.5];
            $out = ['x' => 50, 'w' => 44];
        } elseif ($forma === 'Q') {
            $box = [14, 16, 26, 26, 4];
            $out = ['x' => 44, 'w' => 50];
        } else {
            $box = [14, 16, 26, 26, 13];
            $out = ['x' => 44, 'w' => 50];
        }
    }
    if ($donde === 'tarjeta') {
        if ($forma === 'H') {
            $box = [14, 30, 28, 12, 2.5];
            $out = ['x' => 46, 'w' => 148];
        } elseif ($forma === 'Q') {
            $box = [14, 30, 18, 18, 3];
            $out = ['x' => 36, 'w' => 158];
        } else {
            $box = [14, 30, 18, 18, 9];
            $out = ['x' => 36, 'w' => 158];
        }
    }
    [$x, $y, $w, $h, $r] = $box;
    $pdf->SetFillColor(255, 255, 255);
    $pdf->RoundedRect($x, $y, $w, $h, $r, 'F');
    if ($logoImg) {
        $margen = $forma === 'C' ? ($donde === 'caja' ? 3.5 : 4) : 2;
        $maxW = $w - $margen * 2;
        $maxH = $h - $margen * 2;
        $iw = $maxW;
        $ih = $iw * $logoH / max(1, $logoW);
        if ($ih > $maxH) {
            $ih = $maxH;
            $iw = $ih * $logoW / max(1, $logoH);
        }
        try {
            $pdf->Image($logoImg, $x + ($w - $iw) / 2, $y + ($h - $ih) / 2, $iw, $ih);
        } catch (Throwable $e) {
        }
    }
    $out['box'] = $box;
    return $out;
}

/** @return array{pdf:string,nombre:string,fac:array} */
function litoral_fp_pdf(PDO $pdo, $id)
{
    $f = litoral_fp_datos($pdo, $id);
    $emp = litoral_emp_row($pdo) ?: [];
    $arca = litoral_arca_cfg($pdo);
    $esPre = $f['tal'] === LITORAL_PRE_TAL;
    $interno = $esPre || in_array($f['tal'], array_merge(LITORAL_FE_INTERNOS, LITORAL_NC_INTERNOS, [LITORAL_REM_TAL]), true);
    $homo = !$interno && ($arca['modo'] ?? 'H') !== 'P';
    $cuitEmp = $emp['cuit'] ?? '';
    $letra = $f['letra'] !== '' ? $f['letra'] : 'C';
    $tipoNom = LITORAL_FP_TIPO[substr($f['tal'], 0, 2)] ?? 'COMPROBANTE';
    $azul = [11, 61, 122];
    $navy = [6, 26, 58];
    $gris = [96, 112, 132];
    $linea = [214, 222, 233];
    $tmp = [];

    $pdf = new LitoralFpPdf('P', 'mm', 'A4');
    $pdf->SetTitle(litoral_fp_t($tipoNom . ' ' . $f['nro']));
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(10, 10, 10);

    $logo = litoral_emp_logo_bytes($pdo);
    if ($logo === null && is_file(__DIR__ . '/litoral-logo.png')) {
        $logo = file_get_contents(__DIR__ . '/litoral-logo.png');
    }
    $logoImg = null;
    $logoW = $logoH = 1;
    if ($logo !== null && ($info = @getimagesizefromstring($logo))) {
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'][$info['mime']] ?? null;
        if ($ext) {
            $tmp[] = $logoImg = litoral_fp_tmp_img($logo, $ext);
            $logoW = $info[0];
            $logoH = $info[1];
        }
    }

    $par = litoral_par_get($pdo);
    $formaLogo = function_exists('litoral_emp_logo_forma') ? litoral_emp_logo_forma($pdo) : 'C';
    $palId = function_exists('litoral_emp_paleta') ? litoral_emp_paleta($pdo) : 'azul';
    $diseno = function_exists('litoral_emp_diseno') ? litoral_emp_diseno($pdo) : 'A';
    $pal = function_exists('litoral_emp_paleta_colores')
        ? litoral_emp_paleta_colores($palId)
        : ['navy' => [6, 26, 58], 'mid' => [11, 61, 122], 'acc' => [23, 105, 201], 'suave' => [243, 246, 251]];
    $navy = $pal['navy'];
    $azul = $pal['mid'];
    $suave = $pal['suave'];
    $leyenda = 'ORIGINAL';
    $cabecera = function () use ($pdf, $f, $emp, $par, $letra, $tipoNom, $homo, $interno, $esPre, $navy, $azul, $suave, $gris, $pal, $diseno, $logoImg, &$logoW, &$logoH, $formaLogo, &$leyenda) {
        $pdf->AddPage();
        if ($diseno === 'B') {
            $pdf->SetFillColor($pal['acc'][0], $pal['acc'][1], $pal['acc'][2]);
            $pdf->Rect(10, 10, 190, 2.6, 'F');
        } elseif ($diseno === 'D') {
            $pdf->SetFillColor($navy[0], $navy[1], $navy[2]);
            $pdf->Rect(0, 0, 8, 297, 'F');
        } elseif ($diseno === 'C') {
            $pdf->SetFillColor($navy[0], $navy[1], $navy[2]);
            $pdf->RoundedRect(10, 10, 190, 18, 3, 'F');
            $pdf->SetFillColor(255, 255, 255);
            $pdf->RoundedRect(148, 12.5, 14, 13, 2, 'F');
            $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
            $pdf->SetFont('Arial', 'B', 16);
            $pdf->SetXY(148, 14);
            $pdf->Cell(14, 10, $letra, 0, 0, 'C');
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('Arial', 'B', 11);
            $pdf->SetXY(46, 12);
            $pdf->Cell(98, 6, litoral_fp_t($tipoNom), 0, 0, 'R');
            [$pvR, $nroR] = array_pad(explode('-', preg_replace('/^\S+\s+/', '', $f['nro'])), 2, '');
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetXY(46, 18.2);
            $pdf->Cell(98, 5, litoral_fp_t('N° ' . $pvR . '-' . $nroR . '  ·  ' . litoral_fp_fec($f['fecha'])), 0, 0, 'R');
        } else {
            $pdf->Degradado(10, 10, 190, 38, 4, [$pal['navy'], $pal['mid'], $pal['acc']]);
        }
        $marco = litoral_fp_logo_marco($pdf, $formaLogo, $logoImg, $logoW, $logoH, $diseno === 'C' ? 'tarjeta' : 'fac');
        if ($diseno === 'B' && !empty($marco['box'])) {
            [$bx, $by, $bw, $bh, $br] = $marco['box'];
            $pdf->SetDrawColor($pal['acc'][0], $pal['acc'][1], $pal['acc'][2]);
            $pdf->SetLineWidth(0.35);
            $pdf->RoundedRect($bx, $by, $bw, $bh, $br, 'S');
            $pdf->SetLineWidth(0.2);
        }

        $razon = ($emp['fantasia'] ?? '') !== '' ? $emp['fantasia'] : ($emp['razon'] ?? '');
        $dom = trim(($emp['calle'] ?? '') . ' ' . (($emp['numero'] ?? '0') !== '0' ? $emp['numero'] : ''));
        $loc = trim((($emp['cp'] ?? '') !== '' ? '(' . $emp['cp'] . ') ' : '') . ($emp['localidad_nom'] ?? ''));
        $cuit = litoral_fp_cuit($emp['cuit'] ?? '');
        $lin = [];
        if (($emp['fantasia'] ?? '') !== '' && strcasecmp($emp['fantasia'], $emp['razon'] ?? '') !== 0) {
            $lin[] = $emp['razon'];
        }
        $lin[] = trim($dom . ($loc !== '' ? ' - ' . $loc : ''));
        $lin[] = LITORAL_FP_IVA[$emp['iva'] ?? ''] ?? '';
        $lin[] = 'CUIT ' . $cuit;
        $ib = $par['ing_brutos'] !== '' ? $par['ing_brutos'] : (($emp['nroib'] ?? '') !== '' ? $emp['nroib'] : $cuit);
        $lin[] = 'Ingresos Brutos ' . $ib . ($par['conv_multi'] ? ' (Conv. Multilateral)' : '');
        $fis = [];
        if ($par['inicio_act'] !== '') {
            $fis[] = 'Inicio act. ' . litoral_fp_fec($par['inicio_act']);
        }
        if ($fis) {
            $lin[] = implode(' · ', $fis);
        }
        if (($emp['tel'] ?? '') !== '') {
            $lin[] = 'Tel. ' . $emp['tel'];
        }
        $lin = array_slice(array_values(array_filter($lin)), 0, 7);
        $paso = count($lin) > 6 ? 3.35 : 3.9;
        $claro = $diseno === 'A';
        $pdf->SetTextColor($claro ? 255 : 25, $claro ? 255 : 35, $claro ? 255 : 50);
        $pdf->SetFont('Arial', 'B', 13);
        $yNom = $diseno === 'C' ? 30 : 14;
        $pdf->SetXY($marco['x'], $yNom);
        $pdf->Cell($diseno === 'C' ? 150 : $marco['w'], 7, litoral_fp_t(litoral_fp_corta($pdf, $razon, $diseno === 'C' ? 148 : $marco['w'])));
        $pdf->SetTextColor($claro ? 205 : $gris[0], $claro ? 220 : $gris[1], $claro ? 240 : $gris[2]);
        $pdf->SetFont('Arial', '', count($lin) > 6 ? 7 : 7.5);
        $yy = $diseno === 'C' ? 37 : 22;
        $anchoLin = $diseno === 'C' ? 150 : $marco['w'];
        foreach ($lin as $l) {
            if ($yy > 50) {
                break;
            }
            $pdf->SetXY($marco['x'], $yy);
            $pdf->Cell($anchoLin, $paso - 0.1, litoral_fp_t(litoral_fp_corta($pdf, $l, $anchoLin - 2)));
            $yy += $paso;
        }

        if ($diseno === 'D') {
            $pdf->SetFillColor($navy[0], $navy[1], $navy[2]);
            $pdf->RoundedRect(176, 14, 18, 18, 9, 'F');
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('Arial', 'B', 16);
            $pdf->SetXY(176, 16);
            $pdf->Cell(18, 14, $letra, 0, 0, 'C');
        } elseif ($diseno !== 'C') {
            $pdf->SetFillColor($claro ? 255 : $navy[0], $claro ? 255 : $navy[1], $claro ? 255 : $navy[2]);
            $pdf->RoundedRect(96, 14, 18, 18, 3, 'F');
            $pdf->SetTextColor($claro ? $navy[0] : 255, $claro ? $navy[1] : 255, $claro ? $navy[2] : 255);
            $pdf->SetFont('Arial', 'B', 24);
            $pdf->SetXY(96, 16);
            $pdf->Cell(18, 12, $letra, 0, 0, 'C');
            $pdf->SetTextColor($claro ? 255 : $azul[0], $claro ? 255 : $azul[1], $claro ? 255 : $azul[2]);
            $pdf->SetFont('Arial', 'B', 6.5);
            $pdf->SetXY(96, 33.5);
            $pdf->Cell(18, 4, litoral_fp_t($esPre ? 'PRESUPUESTO' : ($interno ? 'USO INTERNO' : 'COD. ' . str_pad((string)$f['afip'], 3, '0', STR_PAD_LEFT))), 0, 0, 'C');
        }

        if ($diseno !== 'C' && $diseno !== 'D') {
            [$pv, $nro] = array_pad(explode('-', preg_replace('/^\S+\s+/', '', $f['nro'])), 2, '');
            $pdf->SetTextColor($claro ? 190 : $gris[0], $claro ? 210 : $gris[1], $claro ? 235 : $gris[2]);
            $pdf->SetFont('Arial', 'B', 7);
            $pdf->SetXY(120, 14);
            $pdf->Cell(76, 4, $leyenda, 0, 0, 'R');
            $pdf->SetTextColor($claro ? 255 : $navy[0], $claro ? 255 : $navy[1], $claro ? 255 : $navy[2]);
            $pdf->SetFont('Arial', 'B', 17);
            $pdf->SetXY(120, 18.5);
            $pdf->Cell(76, 8, litoral_fp_t($tipoNom), 0, 0, 'R');
            $pdf->SetFont('Arial', 'B', 11);
            $pdf->SetXY(120, 27);
            $pdf->Cell(76, 6, litoral_fp_t('N° ' . $pv . '-' . $nro), 0, 0, 'R');
            $pdf->SetTextColor($claro ? 205 : $gris[0], $claro ? 220 : $gris[1], $claro ? 240 : $gris[2]);
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetXY(120, 34);
            $pdf->Cell(76, 4.5, litoral_fp_t('Punto de venta ' . $pv . ' · Comp. ' . $nro), 0, 0, 'R');
            $pdf->SetXY(120, 38.5);
            $pdf->Cell(76, 4.5, litoral_fp_t('Fecha de emisión ' . litoral_fp_fec($f['fecha'])), 0, 0, 'R');
        } elseif ($diseno === 'D') {
            [$pv, $nro] = array_pad(explode('-', preg_replace('/^\S+\s+/', '', $f['nro'])), 2, '');
            $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
            $pdf->SetFont('Arial', 'B', 7);
            $pdf->SetXY(98, 14);
            $pdf->Cell(74, 4, $leyenda, 0, 0, 'R');
            $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
            $pdf->SetFont('Arial', 'B', 14);
            $pdf->SetXY(98, 18.5);
            $pdf->Cell(74, 7, litoral_fp_t($tipoNom), 0, 0, 'R');
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetXY(98, 26);
            $pdf->Cell(74, 5, litoral_fp_t('N° ' . $pv . '-' . $nro), 0, 0, 'R');
            $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetXY(98, 32);
            $pdf->Cell(74, 4.5, litoral_fp_t('Fecha de emisión ' . litoral_fp_fec($f['fecha'])), 0, 0, 'R');
        }
        if ($diseno === 'B') {
            $pdf->SetDrawColor($pal['acc'][0], $pal['acc'][1], $pal['acc'][2]);
            $pdf->SetLineWidth(0.4);
            $pdf->Line(10, 50, 200, 50);
            $pdf->SetLineWidth(0.2);
        }

        if ($f['nc'] && $f['anu'] !== '') {
            $pdf->SetTextColor(70, 85, 105);
            $pdf->SetFont('Arial', 'B', 7.5);
            $pdf->SetXY(10, 49.5);
            $pdf->Cell(100, 5, litoral_fp_t('Comprobante asociado: ' . $f['anu']), 0, 0, 'L');
        }
        if ($homo || $f['anulado']) {
            $txt = litoral_fp_t(trim(($f['anulado'] ? 'ANULADA · ' : '') . ($homo ? 'HOMOLOGACIÓN ARCA · SIN VALIDEZ FISCAL' : ''), ' ·'));
            $pdf->SetFont('Arial', 'B', 7);
            $w = $pdf->GetStringWidth($txt) + 8;
            $pdf->SetFillColor(253, 232, 232);
            $pdf->RoundedRect(200 - $w, 49.5, $w, 5, 2.5, 'F');
            $pdf->SetTextColor(180, 30, 30);
            $pdf->SetXY(200 - $w, 49.5);
            $pdf->Cell($w, 5, $txt, 0, 0, 'C');
        }
        $pdf->SetTextColor(0, 0, 0);
    };

    $receptor = function () use ($pdf, $f, $azul, $gris, $suave) {
        $pdf->SetFillColor($suave[0], $suave[1], $suave[2]);
        $pdf->RoundedRect(10, 56, 190, 27, 3, 'F');
        $pdf->SetTextColor($azul[0], $azul[1], $azul[2]);
        $pdf->SetFont('Arial', 'B', 7);
        $pdf->SetXY(14, 58);
        $pdf->Cell(60, 4, 'CLIENTE');
        $docLbl = $f['docTipo'] === 80 ? 'CUIT' : ($f['docNom'] !== '' ? $f['docNom'] : 'Documento');
        $docVal = $f['docTipo'] === 99 ? 'Sin identificar' : ($f['docTipo'] === 80 ? litoral_fp_cuit($f['docNro']) : $f['docNro']);
        $dom = trim($f['direc'] . ($f['locNom'] !== '' ? ' - ' . $f['locNom'] : ''));
        $campos = [
            [14, 63, 124, 'Apellido y nombre / Razón social', $f['cliCod'] . ' - ' . $f['cli']],
            [142, 63, 54, $docLbl, $docVal],
            [14, 72.5, 60, 'Condición frente al IVA', LITORAL_FP_IVA[$f['sivCod']] ?? $f['iva']],
            [78, 72.5, 60, 'Domicilio', $dom !== '' ? $dom : '-'],
            [142, 72.5, 54, 'Condición de venta', count($f['pagos']) === 1 && $f['ctacte'] > 0 ? 'Cuenta corriente' : $f['condicion']],
        ];
        foreach ($campos as $c) {
            $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
            $pdf->SetFont('Arial', '', 6.5);
            $pdf->SetXY($c[0], $c[1]);
            $pdf->Cell($c[2], 3.5, litoral_fp_t(mb_strtoupper($c[3])));
            $pdf->SetTextColor(25, 35, 50);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->SetXY($c[0], $c[1] + 3.5);
            $pdf->Cell($c[2], 5, litoral_fp_t(litoral_fp_corta($pdf, $c[4], $c[2] - 2)));
        }
        $pdf->SetTextColor(0, 0, 0);
    };

    $cols = [['Código', 22, 'L'], ['Producto / Servicio', 64, 'L'], ['Cantidad', 16, 'R'], ['U. medida', 15, 'C'],
        ['Precio unit.', 21, 'R'], ['% Bonif.', 14, 'R'], ['Imp. bonif.', 17, 'R'], ['Subtotal', 21, 'R']];
    $tablaCab = function ($y) use ($pdf, $cols, $azul) {
        $pdf->SetFillColor($azul[0], $azul[1], $azul[2]);
        $pdf->RoundedRect(10, $y, 190, 7, 2, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 7.5);
        $pdf->SetXY(10, $y);
        foreach ($cols as $c) {
            $pdf->Cell($c[1], 7, litoral_fp_t(mb_strtoupper($c[0])), 0, 0, $c[2]);
        }
        $pdf->SetTextColor(25, 35, 50);
        $pdf->SetFont('Arial', '', 8.5);
        return $y + 7;
    };

    $armar = function () use ($pdf, $f, $cabecera, $receptor, $tablaCab, $cols, $linea, $gris, $letra, $navy, $azul, $suave, $cuitEmp, $interno, $esPre, &$tmp) {
        $pagDesde = $pdf->PageNo();
        $yTabla = 87;
        $cabecera();
    $receptor();
    $y = $tablaCab($yTabla);
    $pdf->SetDrawColor($linea[0], $linea[1], $linea[2]);
    $pdf->SetLineWidth(0.2);
    $subtotal = 0.0;
    foreach ($f['det'] as $d) {
        if ($y > 216) {
            $cabecera();
            $receptor();
            $y = $tablaCab($yTabla);
        }
        $subtotal += $d['total'];
        $cant = rtrim(rtrim(number_format($d['cant'], 2, ',', '.'), '0'), ',');
        $vals = !empty($d['comp'])
            ? ['', '   · ' . $d['cod'] . ' ' . $d['des'], $cant, $d['umed'], '', '', '', '']
            : [$d['cod'], $d['des'] . ($d['kit'] ? ' (kit)' : ''), $cant, $d['umed'], litoral_fp_m($d['punit']),
                $d['pdesc'] ? litoral_fp_m($d['pdesc']) : '', $d['idesc'] ? litoral_fp_m($d['idesc']) : '', litoral_fp_m($d['total'])];
        $pdf->SetXY(10, $y);
        foreach ($cols as $i => $c) {
            $pdf->SetFont('Arial', $i === 7 ? 'B' : '', 8.5);
            $pdf->Cell($c[1], 7, litoral_fp_t(litoral_fp_corta($pdf, $vals[$i], $c[1] - 2)), 0, 0, $c[2]);
        }
        $y += 7;
        if (($d['extra'] ?? '') !== '' && empty($d['comp'])) {
            $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
            $pdf->SetFont('Arial', 'I', 7.5);
            $pdf->SetXY(32, $y - 1.5);
            $pdf->Cell(166, 4.5, litoral_fp_t(litoral_fp_corta($pdf, $d['extra'], 164)));
            $pdf->SetTextColor(25, 35, 50);
            $y += 3.5;
        }
        if (!empty($d['series'])) {
            $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
            $pdf->SetFont('Arial', '', 7.5);
            $renglon = '';
            $renglones = [];
            foreach ($d['series'] as $k => $s) {
                $prueba = ($renglon === '' ? 'S/N: ' : $renglon . ', ') . $s;
                if ($renglon !== '' && $pdf->GetStringWidth(litoral_fp_t($prueba)) > 164) {
                    $renglones[] = $renglon . ',';
                    $prueba = '        ' . $s;
                }
                $renglon = $prueba;
            }
            $renglones[] = $renglon;
            foreach ($renglones as $txt) {
                if ($y > 222) {
                    $cabecera();
                    $receptor();
                    $y = $tablaCab($yTabla);
                    $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
                    $pdf->SetFont('Arial', '', 7.5);
                }
                $pdf->SetXY(32, $y - 1.5);
                $pdf->Cell(166, 4.5, litoral_fp_t($txt));
                $y += 3.5;
            }
            $pdf->SetTextColor(25, 35, 50);
        }
        $pdf->Line(10, $y, 200, $y);
    }

    // Totales y pie (CAE + QR) siempre al final de la última hoja.
    $tot = [];
    if ($letra === 'A') {
        if ($f['subtotal']) {
            $tot[] = ['Neto gravado 21%', $f['subtotal']];
            $tot[] = ['IVA 21%', $f['iva21']];
        }
        if ($f['subtotal1']) {
            $tot[] = ['Neto gravado 10,5%', $f['subtotal1']];
            $tot[] = ['IVA 10,5%', $f['iva105']];
        }
        if ($f['exento']) {
            $tot[] = ['Exento', $f['exento']];
        }
    } else {
        $tot[] = ['Subtotal', $subtotal];
        if ($f['desc']) {
            $tot[] = ['Descuento general ' . str_replace('.', ',', (string)round($f['pdesc'], 2)) . '%', -$f['desc']];
        }
    }
    if ($f['percDgr'] ?? 0) {
        $tot[] = ['Percepción IIBB', $f['percDgr']];
    }
    if ($f['percMun'] ?? 0) {
        $tot[] = ['Percepción municipal', $f['percMun']];
    }
    if (!($f['percDgr'] ?? 0) && !($f['percMun'] ?? 0)) {
        $tot[] = ['Otros tributos', 0];
    }
    $yy = 244 - count($tot) * 5.5;
    foreach ($tot as $t) {
        $pdf->SetXY(120, $yy);
        $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->Cell(48, 5.5, litoral_fp_t($t[0]), 0, 0, 'R');
        $pdf->SetTextColor(25, 35, 50);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(28, 5.5, '$ ' . litoral_fp_m($t[1]), 0, 0, 'R');
        $yy += 5.5;
    }
    $pdf->SetFillColor($navy[0], $navy[1], $navy[2]);
    $pdf->RoundedRect(120, 245, 80, 11, 3, 'F');
    $pdf->SetTextColor(190, 210, 235);
    $pdf->SetFont('Arial', 'B', 8);
    $pdf->SetXY(124, 245);
    $pdf->Cell(30, 11, 'TOTAL');
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->SetXY(140, 245);
    $pdf->Cell(56, 11, '$ ' . litoral_fp_m($f['total']), 0, 0, 'R');

    // Formas de pago: una por renglón; si son muchas, en dos columnas para no pisar el recuadro de la Ley 27.743.
    $pagos = $f['pagos'];
    if ($pagos) {
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(25, 35, 50);
        $dosCol = count($pagos) > 3;
        $w = $dosCol ? 52 : 80;
        foreach (array_slice($pagos, 0, 6) as $i => $p) {
            $col = $dosCol ? intdiv($i, 3) : 0;
            $pdf->SetXY(10 + $col * 53, 221.5 + ($i % 3) * 4);
            $pdf->Cell($w - 22, 4, litoral_fp_t(litoral_fp_corta($pdf, $p['nom'] . ':', $w - 23)));
            $pdf->Cell(22, 4, '$ ' . litoral_fp_m($p['imp']), 0, 0, 'R');
        }
    }
    // Ley 27.743: en la factura B al consumidor final se informa el IVA contenido.
    if ($letra === 'B') {
        $pdf->SetFillColor($suave[0], $suave[1], $suave[2]);
        $pdf->RoundedRect(10, 236, 104, 20, 3, 'F');
        $pdf->SetTextColor($azul[0], $azul[1], $azul[2]);
        $pdf->SetFont('Arial', 'B', 7.5);
        $pdf->SetXY(14, 238);
        $pdf->Cell(96, 4.5, litoral_fp_t('Régimen de Transparencia Fiscal al Consumidor (Ley 27.743)'));
        $pdf->SetTextColor(25, 35, 50);
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetXY(14, 243.5);
        $pdf->Cell(60, 5, litoral_fp_t('IVA contenido'));
        $pdf->Cell(36, 5, '$ ' . litoral_fp_m($f['iva21'] + $f['iva105']), 0, 0, 'R');
        $pdf->SetXY(14, 248.5);
        $pdf->Cell(60, 5, litoral_fp_t('Otros impuestos nacionales indirectos'));
        $pdf->Cell(36, 5, '$ ' . litoral_fp_m(0), 0, 0, 'R');
    }

    $pdf->SetDrawColor($linea[0], $linea[1], $linea[2]);
    $pdf->Line(10, 260, 200, 260);
    if ($f['cae'] !== '') {
        $opt = new QROptions(['outputType' => QROutputInterface::GDIMAGE_PNG, 'outputBase64' => false, 'scale' => 6, 'eccLevel' => EccLevel::M, 'quietzoneSize' => 1]);
        $tmp[] = $qr = litoral_fp_tmp_img((new QRCode($opt))->render(litoral_fp_qr_url($f, $cuitEmp)), 'png');
        $pdf->Image($qr, 10, 262, 28, 28);
        $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
        $pdf->SetXY(42, 265);
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(40, 7, 'ARCA');
        $pdf->SetXY(42, 272);
        $pdf->SetFont('Arial', 'BI', 9);
        $pdf->Cell(60, 5, 'Comprobante Autorizado');
        $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
        $pdf->SetXY(42, 277);
        $pdf->SetFont('Arial', 'I', 6.5);
        $pdf->Cell(80, 4, litoral_fp_t('Esta Agencia no se responsabiliza por los datos ingresados en el detalle de la operación'));
        $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetXY(150, 265);
        $pdf->Cell(50, 4, litoral_fp_t('CAE N°'), 0, 0, 'R');
        $pdf->SetXY(150, 276);
        $pdf->Cell(50, 4, 'VENCIMIENTO CAE', 0, 0, 'R');
        $pdf->SetTextColor(25, 35, 50);
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetXY(130, 269);
        $pdf->Cell(70, 6, $f['cae'], 0, 0, 'R');
        $pdf->SetXY(130, 280);
        $pdf->Cell(70, 6, litoral_fp_fec($f['caeVto']), 0, 0, 'R');
    } elseif ($esPre) {
        $pdf->SetXY(10, 266);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
        $pdf->Cell(190, 6, litoral_fp_t('Presupuesto · no válido como factura.'), 0, 0, 'C');
    } elseif ($interno) {
        $pdf->SetXY(10, 266);
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
        $pdf->Cell(190, 6, litoral_fp_t('Documento de uso interno · no válido como factura.'), 0, 0, 'C');
    } else {
        $pdf->SetXY(10, 266);
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetTextColor(190, 30, 30);
        $pdf->Cell(190, 6, litoral_fp_t('Comprobante sin CAE: no es válido como factura electrónica.'), 0, 0, 'C');
    }
        $hechas = max(1, $pdf->PageNo() - $pagDesde);
        $pdf->SetTextColor($gris[0], $gris[1], $gris[2]);
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetXY(150, 289);
        $pdf->Cell(50, 4, litoral_fp_t('Pág. ' . $hechas . '/' . $hechas), 0, 0, 'R');
    };
    $armar();
    if (!$interno) {
        $leyenda = 'DUPLICADO';
        $armar();
    }

    $out = $pdf->Output('S');
    foreach ($tmp as $p) {
        @unlink($p);
    }
    $nombre = preg_replace('/[^A-Za-z0-9-]+/', '_', $f['nro']) . '.pdf';
    return ['pdf' => $out, 'nombre' => $nombre, 'fac' => $f];
}

function litoral_fp_corta(FPDF $pdf, $s, $max)
{
    $s = (string)$s;
    if ($pdf->GetStringWidth(litoral_fp_t($s)) <= $max) {
        return $s;
    }
    while ($s !== '' && $pdf->GetStringWidth(litoral_fp_t($s . '…')) > $max) {
        $s = mb_substr($s, 0, -1);
    }
    return $s . '…';
}

function litoral_fp_enviar_pdf(PDO $pdo, $id)
{
    $r = litoral_fp_pdf($pdo, $id);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $r['nombre'] . '"');
    header('Content-Length: ' . strlen($r['pdf']));
    header('Cache-Control: private, no-store');
    echo $r['pdf'];
    exit;
}

function litoral_fp_log($linea)
{
    @file_put_contents(litoral_data_dir() . '/litoral_fe_mail.log', '[' . date('Y-m-d H:i:s') . '] ' . $linea . PHP_EOL, FILE_APPEND);
}

// Sale por la casilla de Tablas Generales › Correo de envío (empresa_mail).
function litoral_fp_mail(PDO $pdo, $id, $email, $guardar)
{
    $email = trim((string)$email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('El correo no es válido.');
    }
    $cfg = litoral_mail_smtp_cfg($pdo);
    $r = litoral_fp_pdf($pdo, $id);
    $f = $r['fac'];
    $interno = $f['tal'] === LITORAL_PRE_TAL || in_array($f['tal'], array_merge(LITORAL_FE_INTERNOS, LITORAL_NC_INTERNOS, [LITORAL_REM_TAL]), true);
    if ($f['cae'] === '' && !$interno) {
        throw new DomainException('La factura no tiene CAE; no se envía.');
    }
    $empNom = $cfg['from_name'];
    $homo = !$interno && (litoral_arca_cfg($pdo)['modo'] ?? 'H') !== 'P';
    $tipoNom = LITORAL_FP_TIPO[substr($f['tal'], 0, 2)] ?? 'Comprobante';
    $tipoNom = mb_convert_case(mb_strtolower($tipoNom), MB_CASE_TITLE);

    $subject = ($homo ? '[PRUEBA] ' : '') . $tipoNom . ' ' . $f['letra'] . ' ' . preg_replace('/^\S+\s+/', '', $f['nro']) . ' - ' . $empNom;
    $body = [];
    if ($homo) {
        $body[] = '*** Comprobante de prueba (homologación ARCA): sin validez fiscal ***';
        $body[] = '';
    }
    $body[] = 'Hola ' . $f['cli'] . ',';
    $body[] = '';
    $body[] = 'Te enviamos adjunto el comprobante ' . $tipoNom . ' ' . $f['letra'] . ' ' . preg_replace('/^\S+\s+/', '', $f['nro'])
        . ' del ' . litoral_fp_fec($f['fecha']) . ' por $ ' . litoral_fp_m($f['total']) . '.';
    if (count($f['pagos']) > 1) {
        $body[] = 'Forma de pago: ' . implode(' · ', array_map(static function ($p) {
            return $p['nom'] . ' $ ' . litoral_fp_m($p['imp']);
        }, $f['pagos'])) . '.';
    }
    if ($f['ctacte'] > 0) {
        $body[] = 'Quedó en cuenta corriente $ ' . litoral_fp_m($f['ctacte']) . ($f['ccVto'] ? ', con vencimiento el ' . litoral_fp_fec($f['ccVto']) : '') . '.';
    }
    $body[] = '';
    $body[] = 'Saludos,';
    $body[] = $empNom;

    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'litfac_' . bin2hex(random_bytes(6)) . '.pdf';
    file_put_contents($tmp, $r['pdf']);
    require_once __DIR__ . '/portal_litoral_smtp.php';
    try {
        $mailer = new PortalLitoralSmtp($cfg);
        $msgid = $mailer->send($email, $f['cli'], $subject, implode("\r\n", $body), [['path' => $tmp, 'name' => $r['nombre']]],
            $cfg['copia'] ? [$cfg['from_email']] : []);
    } catch (Throwable $e) {
        litoral_fp_log('ERR id=' . (int)$id . ' ' . $f['nro'] . ' to=' . $email . ' ' . $e->getMessage());
        throw new DomainException('No se pudo enviar el correo: ' . $e->getMessage());
    } finally {
        @unlink($tmp);
    }
    litoral_fp_log('OK id=' . (int)$id . ' ' . $f['nro'] . ' to=' . $email . ' usuario=' . litoral_usuario() . ' msgid=' . $msgid);

    $guardado = false;
    if ($guardar && strcasecmp($email, $f['email']) !== 0) {
        $st = $pdo->prepare('UPDATE clientes SET email = ? WHERE cli_cod = ?');
        $st->execute([$email, (int)$f['cliCod']]);
        $guardado = $st->rowCount() > 0;
    }
    return ['email' => $email, 'guardado' => $guardado];
}
