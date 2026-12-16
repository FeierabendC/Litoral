<?php
/**
 * Configurar Reportes (solo Administrador), Nivel 1: por cada documento PDF se muestra el código de ejemplo que lo genera
 * y, al lado, el PDF tal como sale. Solo consulta: no graba nada ni consume números de comprobante.
 * Para agregar un documento: una función litoral_rc_ej_* que devuelve el PDF (string) y una entrada en litoral_rc_docs().
 */

/** Documentos que se muestran. 'ej' es la función de ejemplo: su código es el que se muestra y el que genera el PDF. */
function litoral_rc_docs()
{
    return [
        'cie' => ['label' => 'Cierre de caja', 'ej' => 'litoral_rc_ej_cie',
            'desc' => 'Comprobante CIE que sale al cerrar una caja. Datos de ejemplo, con faltante y un movimiento de cheques a Caja Central.'],
        'mov' => ['label' => 'Movimiento de caja (pase a otra caja)', 'ej' => 'litoral_rc_ej_mov',
            'desc' => 'Comprobante MOV de un pase de efectivo, cheques y transferencias a otra caja. Datos de ejemplo.'],
        'fac' => ['label' => 'Factura electrónica', 'ej' => 'litoral_rc_ej_fac',
            'desc' => 'Último comprobante fiscal emitido en esta base. Es un dato real y solo se lee; se muestra como quedó impreso.'],
    ];
}

/** Ejemplo: cierre de caja (CIE). Los importes son de muestra y no tienen relación con la base. */
function litoral_rc_ej_cie(PDO $pdo)
{
    require_once __DIR__ . '/litoral_caja_pdf.php';
    $comp = ['tipo' => 'CIE', 'nro' => 1, 'fecha' => date('Y-m-d H:i:s'), 'usuario' => 'cajero'];
    $d = [
        'v' => 1, 'tipo' => 'CIE', 'caja' => 'Caja Ventas', 'num' => 3, 'modo' => 'Por día', 'turno' => '',
        'usuario' => 'cajero', 'apertura_fecha' => date('Y-m-d'), 'cierre_fecha' => date('Y-m-d H:i:s'), 'apert' => 50000,
        'tot' => ['ini' => 50000, 'efe' => 186450, 'tarj' => 0, 'cheq' => 125000, 'otros' => 20000, 'nc' => 0, 'cc' => 0, 'ing' => 0, 'egr' => 0, 'n' => 12],
        'sistema' => 186450, 'rendido' => 186150, 'dif' => -300,
        'b' => [20000 => 5, 10000 => 3, 2000 => 10, 1000 => 15, 500 => 8, 200 => 5], 'm' => 16150, 'contado' => 186150,
        'obs' => 'Faltante de $300 por error al dar vuelto.',
        'movs' => [
            ['hora' => '11:20', 'detalle' => 'Gasto de limpieza', 'efe' => -5000, 'cheq' => 0, 'otros' => 0],
            ['hora' => '15:05', 'detalle' => 'Pase a Caja Central (cheques)', 'efe' => 0, 'cheq' => -125000, 'otros' => 0],
        ],
        'sig' => ['num' => 4, 'fecha' => date('Y-m-d', strtotime('+1 day')), 'apert' => 186150],
    ];
    return litoral_cjr_pdf_armar($pdo, $comp, $d, 0);
}

/** Ejemplo: movimiento de pase a otra caja (MOV). Importes de muestra. */
function litoral_rc_ej_mov(PDO $pdo)
{
    require_once __DIR__ . '/litoral_caja_pdf.php';
    $comp = ['tipo' => 'MOV', 'nro' => 2, 'fecha' => date('Y-m-d H:i:s'), 'usuario' => 'cajero'];
    $d = [
        'v' => 1, 'tipo' => 'MOV', 'caja' => 'Caja Ventas', 'num' => 3, 'pase' => true, 'destino' => 'Caja Central',
        'concepto' => ['cod' => 7, 'nom' => 'RENDICION DE DINERO'], 'sentido' => 'Egreso', 'detalle' => 'Rendición de la tarde',
        'usuario' => 'cajero', 'fecha_mov' => date('Y-m-d'), 'hora' => '15:05',
        'efe' => 30000, 'cheq' => 125000, 'otros' => 20000, 'total' => 175000,
        'despues' => ['efe' => 156450, 'cheq' => 0, 'otros' => 0],
    ];
    return litoral_cjr_pdf_armar($pdo, $comp, $d, 0);
}

/** Ejemplo: factura electrónica. Toma el último comprobante con CAE y lo arma con la misma función que usa la venta. */
function litoral_rc_ej_fac(PDO $pdo)
{
    $id = (int)$pdo->query("SELECT TOP 1 id FROM VentasCab WHERE RTRIM(ISNULL(CAE, '')) <> '' ORDER BY id DESC")->fetchColumn();
    if ($id <= 0) {
        return null;
    }
    return litoral_fp_pdf($pdo, $id)['pdf'];
}

/** Código de una función tal como está en su archivo (es el mismo que se ejecuta). */
function litoral_rc_codigo($fn)
{
    $r = new ReflectionFunction($fn);
    $lineas = file($r->getFileName());
    $cod = array_slice($lineas, $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1);
    return implode('', $cod);
}

/** Atiende el PDF de un documento (dashboardLitoral.php?item=reportes-config&ajax=pdf&doc=…). Solo Administrador. */
function litoral_rc_ajax()
{
    if (!litoral_perm_es_admin()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Solo el Administrador puede ver los reportes.';
        exit;
    }
    $docs = litoral_rc_docs();
    $doc = (string)($_GET['doc'] ?? '');
    if (!isset($docs[$doc])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Documento inexistente.';
        exit;
    }
    $pdo = litoral_db();
    try {
        $pdf = call_user_func($docs[$doc]['ej'], $pdo);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'No se pudo armar el ejemplo: ' . $e->getMessage();
        exit;
    }
    if (!$pdf) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Todavía no hay un comprobante fiscal emitido para mostrar.';
        exit;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="ejemplo-' . $doc . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit;
}

/** Pantalla Configurar Reportes: código de ejemplo a la izquierda, PDF a la derecha. */
function litoral_sim_reportes_cfg()
{
    if (!litoral_perm_es_admin()) {
        echo '<div class="dash-empty"><strong>Sin acceso</strong><span>Configurar Reportes es solo para el Administrador.</span></div>';
        return;
    }
    echo '<style>
        .rc-doc{border:1px solid #d9dee8;border-radius:10px;padding:12px 14px;margin:0 0 16px;background:#fff}
        .rc-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:10px}
        .rc-head strong{display:block;font-size:1.05rem}
        .rc-head span{color:#5b6472;font-size:.9rem}
        .rc-head a{white-space:nowrap;font-size:.9rem}
        .rc-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}
        .rc-cap{font-size:.8rem;text-transform:uppercase;letter-spacing:.04em;color:#5b6472;margin-bottom:4px}
        .rc-pre{margin:0;max-height:560px;overflow:auto;background:#0f172a;color:#e2e8f0;border-radius:8px;padding:10px;font-size:.78rem;line-height:1.45}
        .rc-frame{width:100%;height:560px;border:1px solid #d9dee8;border-radius:8px;background:#f4f6fa}
        .rc-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:4px 0 14px}
        .rc-btn{border:1px solid #c9d1de;background:#fff;color:#1f2937;border-radius:8px;padding:8px 14px;cursor:pointer;font-size:.92rem}
        .rc-btn:hover{border-color:#2563eb;color:#2563eb}
        .rc-btn.on{background:#2563eb;border-color:#2563eb;color:#fff}
        .rc-vacio{color:#5b6472;font-size:.95rem;margin:12px 2px}
        @media (max-width:900px){.rc-grid{grid-template-columns:1fr}}
    </style>';
    echo '<div class="cli-abm rc">';
    echo '<p class="abm-hint">Elegí un documento: se muestra su código de ejemplo a la izquierda y cómo se ve impreso a la derecha. '
        . 'Los datos son de ejemplo, salvo la factura, que es el último comprobante real (solo se lee). Esta pantalla no graba ni consume números.</p>';
    echo '<div class="rc-tabs" role="group" aria-label="Documentos">';
    foreach (litoral_rc_docs() as $id => $d) {
        echo '<button type="button" class="rc-btn" data-rc="' . coscal_h($id) . '">' . coscal_h($d['label']) . '</button>';
    }
    echo '</div>';
    echo '<div class="rc-vacio" id="rc-vacio">Tocá un botón para ver el documento.</div>';
    foreach (litoral_rc_docs() as $id => $d) {
        $url = 'dashboardLitoral.php?menu=config&item=reportes-config&ajax=pdf&doc=' . $id;
        echo '<section class="rc-doc" id="rc-' . coscal_h($id) . '" hidden>';
        echo '<div class="rc-head"><div><strong>' . coscal_h($d['label']) . '</strong><span>' . coscal_h($d['desc']) . '</span></div>'
            . '<a href="' . coscal_h($url) . '" target="_blank" rel="noopener">Abrir PDF</a></div>';
        echo '<div class="rc-grid">';
        echo '<div><div class="rc-cap">Código de ejemplo (' . coscal_h($d['ej']) . ')</div><pre class="rc-pre"><code>'
            . coscal_h(litoral_rc_codigo($d['ej'])) . '</code></pre></div>';
        // El PDF se pide recién al elegir el documento (data-src), así no se generan todos al abrir la pantalla.
        echo '<div><div class="rc-cap">Cómo se ve</div><iframe class="rc-frame" data-src="' . coscal_h($url) . '" title="' . coscal_h($d['label']) . '"></iframe></div>';
        echo '</div></section>';
    }
    echo '<script>(function(){
        var root = document.querySelector(".cli-abm.rc");
        if (!root) return;
        var botones = root.querySelectorAll(".rc-btn");
        var vacio = document.getElementById("rc-vacio");
        function mostrar(id) {
            for (var i = 0; i < botones.length; i++) {
                botones[i].classList.toggle("on", botones[i].getAttribute("data-rc") === id);
            }
            var secs = root.querySelectorAll(".rc-doc");
            for (var j = 0; j < secs.length; j++) {
                var activo = secs[j].id === "rc-" + id;
                secs[j].hidden = !activo;
                if (activo) {
                    var fr = secs[j].querySelector("iframe[data-src]");
                    if (fr) { fr.src = fr.getAttribute("data-src"); fr.removeAttribute("data-src"); }
                }
            }
            if (vacio) vacio.hidden = true;
        }
        for (var k = 0; k < botones.length; k++) {
            botones[k].addEventListener("click", function () { mostrar(this.getAttribute("data-rc")); });
        }
    })();</script>';
    echo '</div>';
}
