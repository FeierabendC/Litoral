<?php

// Encabezado común de todos los informes impresos: nombre, datos y logo salen de Tablas Generales › Empresa.
function litoral_rpt_empresa(PDO $pdo = null)
{
    $e = $pdo ? litoral_emp_row($pdo) : null;
    if (!$e) {
        return ['razon' => 'Litoral · Barrios Computación', 'linea1' => '', 'linea2' => '', 'logo' => litoral_emp_logo_url($pdo), 'logoForma' => 'C'];
    }
    $dom = trim($e['calle'] . ' ' . ($e['numero'] !== '0' ? $e['numero'] : ''));
    $loc = trim(($e['cp'] !== '' ? 'C.P. ' . $e['cp'] . ' · ' : '') . $e['localidad_nom']);
    $cuit = $e['cuit'];
    if (strlen($cuit) === 11) {
        $cuit = substr($cuit, 0, 2) . '-' . substr($cuit, 2, 8) . '-' . substr($cuit, 10);
    }
    $razon = $e['razon'] !== '' ? $e['razon'] : 'Litoral · Barrios Computación';
    $fant = $e['fantasia'] !== '' && strcasecmp($e['fantasia'], $razon) !== 0 ? $e['fantasia'] : '';
    return [
        'razon' => $fant !== '' ? $fant : $razon,
        'linea1' => implode(' · ', array_filter([$fant !== '' ? $razon : '', $dom, $loc, $e['tel'] !== '' ? 'Tel. ' . $e['tel'] : ''])),
        'linea2' => $cuit !== '' ? 'C.U.I.T. ' . $cuit : '',
        'logo' => $e['logoUrl'],
        'logoForma' => $e['logoForma'] ?? 'C',
    ];
}

// Franja superior del informe. $metaHtml: párrafos extra bajo el título (emisión, etc.), ya escapados.
function litoral_rpt_head(?PDO $pdo, $kicker, $titulo, $metaHtml = '')
{
    $emp = litoral_rpt_empresa($pdo);
    $h = litoral_rpt_page_css() . '<header class="lit-rpt-band">';
    $forma = ($emp['logoForma'] ?? 'C') === 'H' ? 'forma-h' : ((($emp['logoForma'] ?? 'C') === 'Q') ? 'forma-q' : 'forma-c');
    $h .= '<div class="lit-rpt-brand"><span class="lit-rpt-logo ' . $forma . '"><img src="' . coscal_h($emp['logo']) . '" alt="' . coscal_h($emp['razon']) . '"></span>';
    $h .= '<div class="lit-rpt-emp"><strong>' . coscal_h($emp['razon']) . '</strong>';
    if ($emp['linea1'] !== '') {
        $h .= '<small>' . coscal_h($emp['linea1']) . '</small>';
    }
    if ($emp['linea2'] !== '') {
        $h .= '<small>' . coscal_h($emp['linea2']) . '</small>';
    }
    $h .= '</div></div>';
    $h .= '<div class="lit-rpt-title"><span>' . coscal_h($kicker) . '</span><strong>' . coscal_h($titulo) . '</strong>' . $metaHtml . '</div>';
    return $h . '</header>';
}

// Con contenido propio en los márgenes, Chrome deja de imprimir su encabezado/pie (fecha, título, URL).
function litoral_rpt_page_css()
{
    return '<style>@page{size:A4 portrait;margin:10mm 10mm 12mm;'
        . '@top-left{content:""}@top-center{content:""}@top-right{content:""}'
        . '@bottom-left{content:""}@bottom-center{content:""}'
        . '@bottom-right{content:"Hoja " counter(page) " de " counter(pages);font:9px Arial,sans-serif;color:#555}}</style>';
}

// Fila de chips con el filtro aplicado; el JS del informe la completa.
function litoral_rpt_chips($id = 'rptFiltro')
{
    return '<div class="lit-rpt-chips" id="' . coscal_h($id) . '"></div>';
}
