<?php
// Cajas · PDF de los comprobantes de caja (cierre con rendición y movimientos / rendiciones a otra caja).
// Se arma siempre desde la foto guardada en caja_comp.datos: reimprimir da lo mismo que se imprimió el día del cierre.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

require_once __DIR__ . '/litoral_fac_pdf.php';

class LitoralCajaPdf extends LitoralFpPdf
{
    public $pie = '';

    public function Footer()
    {
        $this->SetY(-14);
        $this->SetDrawColor(214, 222, 233);
        $this->Line(10, $this->GetY(), 200, $this->GetY());
        $this->SetFont('Helvetica', '', 7.5);
        $this->SetTextColor(96, 112, 132);
        $this->Cell(150, 6, litoral_fp_t($this->pie), 0, 0, 'L');
        $this->Cell(40, 6, litoral_fp_t('Hoja ' . $this->PageNo() . ' de {nb}'), 0, 0, 'R');
    }
}

function litoral_cjr_pdf_m($n)
{
    return '$ ' . litoral_fp_m($n);
}

function litoral_cjr_pdf_f($s, $hora = false)
{
    $t = strtotime((string)$s);
    return $t ? date($hora ? 'd/m/Y H:i' : 'd/m/Y', $t) : '';
}

/** Título de sección: texto azul en mayúsculas con una línea debajo. */
function litoral_cjr_pdf_sec(LitoralCajaPdf $pdf, $txt)
{
    if ($pdf->GetY() > 250) {
        $pdf->AddPage();
    }
    $pdf->Ln(3);
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetTextColor(11, 61, 122);
    $pdf->Cell(190, 5, litoral_fp_t(mb_strtoupper($txt, 'UTF-8')), 0, 1, 'L');
    $pdf->SetDrawColor(23, 105, 201);
    $pdf->SetLineWidth(0.4);
    $pdf->Line(10, $pdf->GetY(), 200, $pdf->GetY());
    $pdf->SetLineWidth(0.2);
    $pdf->Ln(2);
}

/** Fila de datos "etiqueta: valor" en cajas de $n columnas. */
function litoral_cjr_pdf_kv(LitoralCajaPdf $pdf, array $items, $cols = 3)
{
    $w = 190 / $cols;
    $i = 0;
    $y0 = $pdf->GetY();
    foreach ($items as [$lab, $val]) {
        $col = $i % $cols;
        if ($col === 0 && $i > 0) {
            $y0 += 11;
        }
        $pdf->SetXY(10 + $col * $w, $y0);
        $pdf->SetFont('Helvetica', '', 7);
        $pdf->SetTextColor(96, 112, 132);
        $pdf->Cell($w, 3.6, litoral_fp_t($lab), 0, 2, 'L');
        $pdf->SetFont('Helvetica', 'B', 9.5);
        $pdf->SetTextColor(6, 26, 58);
        $pdf->Cell($w - 2, 5, litoral_fp_t(litoral_fp_corta($pdf, (string)$val, $w - 3)), 0, 0, 'L');
        $i++;
    }
    $pdf->SetY($y0 + 11);
}

function litoral_cjr_pdf_th(LitoralCajaPdf $pdf, array $cols)
{
    $pdf->SetFillColor(232, 240, 251);
    $pdf->SetTextColor(11, 61, 122);
    $pdf->SetFont('Helvetica', 'B', 8);
    foreach ($cols as [$w, $t, $al]) {
        $pdf->Cell($w, 5.4, litoral_fp_t($t), 0, 0, $al, true);
    }
    $pdf->Ln();
}

function litoral_cjr_pdf_td(LitoralCajaPdf $pdf, array $cols, $negrita = false)
{
    $pdf->SetFont('Helvetica', $negrita ? 'B' : '', 8.5);
    $pdf->SetTextColor(6, 26, 58);
    $pdf->SetDrawColor(226, 232, 242);
    foreach ($cols as [$w, $t, $al]) {
        $pdf->Cell($w, 5.2, litoral_fp_t(litoral_fp_corta($pdf, (string)$t, $w - 2)), 'B', 0, $al);
    }
    $pdf->Ln();
}

/** Color y rótulo de la diferencia. */
function litoral_cjr_dif_info($dif)
{
    $dif = round((float)$dif, 2);
    if (abs($dif) < 0.005) {
        return ['txt' => 'SIN DIFERENCIA', 'rgb' => [21, 128, 61]];
    }
    return $dif < 0 ? ['txt' => 'FALTANTE', 'rgb' => [180, 35, 24]] : ['txt' => 'SOBRANTE', 'rgb' => [180, 83, 9]];
}

/**
 * @param array $comp fila de caja_comp (tipo, nro, fecha, usuario, reimp...)
 * @param array $d    foto guardada en datos
 * @return string PDF
 */
function litoral_cjr_pdf_armar(PDO $pdo, array $comp, array $d, $reimpNro = 0)
{
    $emp = litoral_emp_row($pdo) ?: [];
    $cie = $comp['tipo'] === 'CIE';
    $pase = !empty($d['pase']);
    if ($cie) {
        $titulo = 'CIERRE DE CAJA';
        $sub = 'Rendición del efectivo';
    } elseif ($pase) {
        $titulo = 'RENDICIÓN DE DINERO';
        $sub = 'Pase a otra caja';
    } else {
        $titulo = 'MOVIMIENTO DE CAJA';
        $sub = ($d['sentido'] ?? '') !== '' ? $d['sentido'] : 'Movimiento manual';
    }
    $nroTxt = $comp['tipo'] . '-' . str_pad((string)(int)$comp['nro'], 7, '0', STR_PAD_LEFT);

    $pdf = new LitoralCajaPdf('P', 'mm', 'A4');
    $pdf->AliasNbPages();
    $pdf->SetTitle(litoral_fp_t($titulo . ' ' . $nroTxt));
    $pdf->SetAutoPageBreak(true, 18);
    $pdf->SetMargins(10, 10, 10);
    $pdf->pie = 'Comprobante interno sin validez fiscal · Emitido por ' . ($comp['usuario'] ?? '') . ' · ' . litoral_cjr_pdf_f($comp['fecha'], true)
        . ($reimpNro > 0 ? ' · REIMPRESIÓN Nº ' . $reimpNro : '');
    $tmp = [];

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

    $pdf->AddPage();
    $pdf->Degradado(10, 10, 190, 30, 4, [[6, 26, 58], [11, 61, 122], [23, 105, 201]]);
    $formaLogo = function_exists('litoral_emp_logo_forma') ? litoral_emp_logo_forma($pdo) : 'C';
    $marco = litoral_fp_logo_marco($pdf, $formaLogo, $logoImg, $logoW, $logoH, 'caja');
    $razon = ($emp['fantasia'] ?? '') !== '' ? $emp['fantasia'] : ($emp['razon'] ?? 'Litoral');
    $dom = trim(($emp['calle'] ?? '') . ' ' . (($emp['numero'] ?? '0') !== '0' ? $emp['numero'] : ''));
    $loc = trim((($emp['cp'] ?? '') !== '' ? '(' . $emp['cp'] . ') ' : '') . ($emp['localidad_nom'] ?? ''));
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetXY($marco['x'], 15);
    $pdf->SetFont('Helvetica', 'B', 12.5);
    $pdf->Cell($marco['w'], 6, litoral_fp_t(litoral_fp_corta($pdf, $razon, $marco['w'] - 2)), 0, 2, 'L');
    $pdf->SetFont('Helvetica', '', 7.5);
    $pdf->Cell($marco['w'], 4, litoral_fp_t(litoral_fp_corta($pdf, trim($dom . ($loc !== '' ? ' - ' . $loc : '')), $marco['w'] - 2)), 0, 2, 'L');
    if (!empty($emp['cuit'])) {
        $pdf->Cell($marco['w'], 4, litoral_fp_t('CUIT ' . litoral_fp_cuit($emp['cuit'])), 0, 2, 'L');
    }
    $pdf->SetXY(120, 14);
    $pdf->SetFont('Helvetica', 'B', 13);
    $pdf->Cell(76, 7, litoral_fp_t($titulo), 0, 2, 'R');
    $pdf->SetFont('Helvetica', '', 8.5);
    $pdf->Cell(76, 4.5, litoral_fp_t($sub), 0, 2, 'R');
    $pdf->SetFont('Helvetica', 'B', 10.5);
    $pdf->Cell(76, 6, litoral_fp_t('Nº ' . $nroTxt), 0, 2, 'R');
    $pdf->SetFont('Helvetica', '', 8);
    $pdf->Cell(76, 4, litoral_fp_t(litoral_cjr_pdf_f($comp['fecha'], true)), 0, 2, 'R');
    $pdf->SetY(44);

    if ($reimpNro > 0) {
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->SetTextColor(180, 83, 9);
        $pdf->SetFillColor(255, 244, 224);
        $pdf->Cell(190, 6, litoral_fp_t('REIMPRESIÓN Nº ' . $reimpNro . ' · copia del comprobante original'), 0, 1, 'C', true);
        $pdf->Ln(1);
    }

    if ($cie) {
        litoral_cjr_pdf_cierre($pdf, $comp, $d);
    } else {
        litoral_cjr_pdf_mov($pdf, $comp, $d);
    }

    litoral_cjr_pdf_firmas($pdf, $cie ? ['Cajero / quien rinde', 'Supervisor / quien recibe'] : ($pase ? ['Entrega', 'Recibe'] : ['Responsable', 'Control']));

    $out = $pdf->Output('S');
    foreach ($tmp as $f) {
        @unlink($f);
    }
    return $out;
}

function litoral_cjr_pdf_firmas(LitoralCajaPdf $pdf, array $quien)
{
    if ($pdf->GetY() > 245) {
        $pdf->AddPage();
    }
    $y = max($pdf->GetY() + 18, 248);
    if ($y > 265) {
        $pdf->AddPage();
        $y = 40;
    }
    $pdf->SetDrawColor(96, 112, 132);
    $pdf->SetFont('Helvetica', '', 8);
    $pdf->SetTextColor(96, 112, 132);
    $pdf->Line(18, $y, 88, $y);
    $pdf->Line(122, $y, 192, $y);
    $pdf->SetXY(18, $y + 1);
    $pdf->Cell(70, 4, litoral_fp_t($quien[0]), 0, 0, 'C');
    $pdf->SetXY(122, $y + 1);
    $pdf->Cell(70, 4, litoral_fp_t($quien[1]), 0, 0, 'C');
    $pdf->SetXY(18, $y + 5);
    $pdf->Cell(70, 4, litoral_fp_t('Firma y aclaración'), 0, 0, 'C');
    $pdf->SetXY(122, $y + 5);
    $pdf->Cell(70, 4, litoral_fp_t('Firma y aclaración'), 0, 0, 'C');
}

function litoral_cjr_pdf_cierre(LitoralCajaPdf $pdf, array $comp, array $d)
{
    $tot = $d['tot'] ?? [];
    litoral_cjr_pdf_sec($pdf, 'Datos de la caja');
    litoral_cjr_pdf_kv($pdf, [
        ['Caja', $d['caja'] ?? ''],
        ['Nº de caja', ($d['num'] ?? 0) > 0 ? (string)$d['num'] : '-'],
        ['Modo de cierre', ($d['modo'] ?? '') . (($d['turno'] ?? '') !== '' ? ' · ' . $d['turno'] : '')],
        ['Usuario que rinde', $d['usuario'] ?? ''],
        ['Fecha de apertura', litoral_cjr_pdf_f($d['apertura_fecha'] ?? '')],
        ['Cierre', litoral_cjr_pdf_f($d['cierre_fecha'] ?? '', true)],
    ]);

    litoral_cjr_pdf_sec($pdf, 'Resumen de la caja por medio de pago');
    litoral_cjr_pdf_th($pdf, [[130, 'Concepto', 'L'], [60, 'Importe', 'R']]);
    $ini = (float)($tot['ini'] ?? 0);
    $filas = [
        ['Saldo inicial (efectivo)', $ini, true],
        ['Efectivo cobrado y movimientos de efectivo', round((float)($d['sistema'] ?? 0) - $ini, 2), true],
        ['Tarjeta', $tot['tarj'] ?? 0, false],
        ['Cheques en la caja', $tot['cheq'] ?? 0, true],
        ['Transferencias en la caja', $tot['otros'] ?? 0, true],
        ['Otros medios', $tot['nc'] ?? 0, false],
        ['Cuenta corriente', $tot['cc'] ?? 0, false],
    ];
    foreach ($filas as [$t, $n, $siempre]) {
        if ($siempre || abs((float)$n) >= 0.005) {
            litoral_cjr_pdf_td($pdf, [[130, $t, 'L'], [60, litoral_cjr_pdf_m($n), 'R']]);
        }
    }
    litoral_cjr_pdf_td($pdf, [[130, 'EFECTIVO EN CAJA SEGÚN EL SISTEMA', 'L'], [60, litoral_cjr_pdf_m($d['sistema'] ?? 0), 'R']], true);
    $pdf->SetFont('Helvetica', 'I', 7.5);
    $pdf->SetTextColor(96, 112, 132);
    $pdf->MultiCell(190, 4, litoral_fp_t('Solo el efectivo se rinde en el cierre. Los cheques y transferencias que queden en la caja se envían a la caja central con un Movimiento de caja (genera su propio comprobante).'), 0, 'L');

    // Rendición: sistema / rendido / diferencia
    litoral_cjr_pdf_sec($pdf, 'Rendición del efectivo');
    $dif = round((float)($d['dif'] ?? 0), 2);
    $di = litoral_cjr_dif_info($dif);
    $y = $pdf->GetY();
    $pdf->SetFillColor(247, 249, 253);
    $pdf->SetDrawColor(201, 214, 234);
    $pdf->RoundedRect(10, $y, 190, 20, 3, 'FD');
    $cols = [['Efectivo según sistema', litoral_cjr_pdf_m($d['sistema'] ?? 0), [6, 26, 58]],
        ['Efectivo rendido (contado)', litoral_cjr_pdf_m($d['rendido'] ?? 0), [6, 26, 58]],
        [$di['txt'], litoral_cjr_pdf_m($dif), $di['rgb']]];
    foreach ($cols as $i => [$lab, $val, $rgb]) {
        $pdf->SetXY(14 + $i * 62, $y + 3);
        $pdf->SetFont('Helvetica', '', 7.5);
        $pdf->SetTextColor(96, 112, 132);
        $pdf->Cell(58, 4, litoral_fp_t($lab), 0, 2, 'L');
        $pdf->SetFont('Helvetica', 'B', 13);
        $pdf->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
        $pdf->Cell(58, 8, litoral_fp_t($val), 0, 0, 'L');
    }
    $pdf->SetY($y + 22);
    if (($d['obs'] ?? '') !== '') {
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetTextColor(6, 26, 58);
        $pdf->Cell(190, 4.5, litoral_fp_t('Observación'), 0, 1, 'L');
        $pdf->SetFont('Helvetica', '', 8.5);
        $pdf->MultiCell(190, 4.5, litoral_fp_t((string)$d['obs']), 0, 'L');
    }

    // Arqueo
    $b = $d['b'] ?? [];
    $monedas = round((float)($d['m'] ?? 0), 2);
    $hayArq = $monedas > 0;
    foreach ($b as $q) {
        if ((int)$q > 0) {
            $hayArq = true;
        }
    }
    if ($hayArq) {
        litoral_cjr_pdf_sec($pdf, 'Arqueo de billetes');
        litoral_cjr_pdf_th($pdf, [[70, 'Denominación', 'L'], [50, 'Cantidad', 'R'], [70, 'Subtotal', 'R']]);
        $suma = 0.0;
        foreach ($b as $den => $q) {
            $q = (int)$q;
            if ($q <= 0) {
                continue;
            }
            $sub = $q * (int)$den;
            $suma += $sub;
            litoral_cjr_pdf_td($pdf, [[70, 'Billetes de $ ' . number_format((int)$den, 0, ',', '.'), 'L'], [50, (string)$q, 'R'], [70, litoral_cjr_pdf_m($sub), 'R']]);
        }
        if ($monedas > 0) {
            $suma += $monedas;
            litoral_cjr_pdf_td($pdf, [[70, 'Monedas / otros', 'L'], [50, '', 'R'], [70, litoral_cjr_pdf_m($monedas), 'R']]);
        }
        litoral_cjr_pdf_td($pdf, [[70, 'TOTAL CONTADO', 'L'], [50, '', 'R'], [70, litoral_cjr_pdf_m($suma), 'R']], true);
    }

    // Movimientos manuales de la caja
    $movs = $d['movs'] ?? [];
    if ($movs) {
        litoral_cjr_pdf_sec($pdf, 'Movimientos manuales de la caja (gastos, retiros, rendiciones)');
        litoral_cjr_pdf_th($pdf, [[14, 'Hora', 'L'], [78, 'Concepto / detalle', 'L'], [32, 'Efectivo', 'R'], [32, 'Cheques', 'R'], [34, 'Transf.', 'R']]);
        foreach ($movs as $m) {
            litoral_cjr_pdf_td($pdf, [[14, $m['hora'] ?? '', 'L'], [78, $m['detalle'] ?? '', 'L'], [32, litoral_fp_m($m['efe'] ?? 0), 'R'],
                [32, litoral_fp_m($m['cheq'] ?? 0), 'R'], [34, litoral_fp_m($m['otros'] ?? 0), 'R']]);
        }
    }

    if (!empty($d['sig'])) {
        $s = $d['sig'];
        $pdf->Ln(3);
        $pdf->SetFont('Helvetica', '', 8.5);
        $pdf->SetTextColor(52, 69, 85);
        $pdf->MultiCell(190, 4.5, litoral_fp_t('Siguiente caja: Nº ' . ($s['num'] ?? '-') . ' del ' . litoral_cjr_pdf_f($s['fecha'] ?? '') . ' con un saldo inicial de '
            . litoral_cjr_pdf_m($s['apert'] ?? 0) . ' (el efectivo rendido).'), 0, 'L');
    }
}

function litoral_cjr_pdf_mov(LitoralCajaPdf $pdf, array $comp, array $d)
{
    $pase = !empty($d['pase']);
    litoral_cjr_pdf_sec($pdf, 'Datos del movimiento');
    $items = [
        ['Caja de origen', $d['caja'] ?? ''],
        ['Nº de caja', ($d['num'] ?? 0) > 0 ? (string)$d['num'] : '-'],
        ['Fecha y hora', litoral_cjr_pdf_f($d['fecha_mov'] ?? '') . ' ' . ($d['hora'] ?? '')],
        ['Concepto', ($d['concepto']['cod'] ?? '') . ' · ' . ($d['concepto']['nom'] ?? '')],
        [$pase ? 'Caja que recibe' : 'Sentido', $pase ? ($d['destino'] ?? '') : ($d['sentido'] ?? '')],
        ['Usuario', $d['usuario'] ?? ''],
    ];
    litoral_cjr_pdf_kv($pdf, $items);
    if (($d['detalle'] ?? '') !== '') {
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetTextColor(6, 26, 58);
        $pdf->Cell(190, 4.5, litoral_fp_t('Detalle'), 0, 1, 'L');
        $pdf->SetFont('Helvetica', '', 8.5);
        $pdf->MultiCell(190, 4.5, litoral_fp_t((string)$d['detalle']), 0, 'L');
    }

    litoral_cjr_pdf_sec($pdf, $pase ? 'Valores entregados' : 'Importe');
    litoral_cjr_pdf_th($pdf, [[120, 'Medio', 'L'], [70, 'Importe', 'R']]);
    $hay = false;
    foreach ([['Efectivo', 'efe'], ['Cheques', 'cheq'], ['Transferencias', 'otros']] as [$t, $k]) {
        if (($d[$k] ?? 0) > 0.004 || $k === 'efe') {
            litoral_cjr_pdf_td($pdf, [[120, $t, 'L'], [70, litoral_cjr_pdf_m($d[$k] ?? 0), 'R']]);
            $hay = true;
        }
    }
    litoral_cjr_pdf_td($pdf, [[120, 'TOTAL', 'L'], [70, litoral_cjr_pdf_m($d['total'] ?? 0), 'R']], true);
    unset($hay);

    if (!empty($d['despues'])) {
        litoral_cjr_pdf_sec($pdf, 'Saldo de la caja luego del movimiento');
        litoral_cjr_pdf_th($pdf, [[120, 'Medio', 'L'], [70, 'Queda en la caja', 'R']]);
        litoral_cjr_pdf_td($pdf, [[120, 'Efectivo', 'L'], [70, litoral_cjr_pdf_m($d['despues']['efe'] ?? 0), 'R']]);
        litoral_cjr_pdf_td($pdf, [[120, 'Cheques', 'L'], [70, litoral_cjr_pdf_m($d['despues']['cheq'] ?? 0), 'R']]);
        litoral_cjr_pdf_td($pdf, [[120, 'Transferencias', 'L'], [70, litoral_cjr_pdf_m($d['despues']['otros'] ?? 0), 'R']]);
    }
    if ($pase) {
        $pdf->Ln(3);
        $pdf->SetFont('Helvetica', 'I', 7.5);
        $pdf->SetTextColor(96, 112, 132);
        $pdf->MultiCell(190, 4, litoral_fp_t('Respaldo de la rendición: el importe salió de la caja de origen y entró en la caja que recibe en el mismo momento.'), 0, 'L');
    }
}
