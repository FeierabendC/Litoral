<?php

function coscal_menu()
{
    $menu = [
        'facturacion' => [
            'label' => 'Facturación',
            'items' => [
                ['group' => 'Consumo', 'label' => 'Cargar por conexión', 'href' => 'cargaConexionCoscal.php'],
                ['group' => 'Informes', 'label' => 'Sin estado'],
                ['group' => 'Informes', 'label' => 'En negativo'],
                ['group' => 'Informes', 'label' => 'Variación'],
                ['group' => 'Informes', 'label' => 'Historial'],
                ['group' => 'Procesos', 'label' => 'Cambiar estado', 'href' => 'cambiarEstadoCoscal.php'],
                ['group' => 'Procesos', 'label' => 'Liquidación'],
                ['group' => 'Procesos', 'label' => 'Reliquidar'],
                ['group' => 'Procesos', 'label' => 'Imprimir boletas'],
                ['group' => 'Procesos', 'label' => 'Facturas manuales'],
                ['group' => 'Procesos', 'label' => 'Facturación de tubo'],
                ['group' => 'Procesos', 'label' => 'Facturar intereses'],
                ['group' => 'Electrónica', 'label' => 'Factura electrónica'],
                ['group' => 'Electrónica', 'label' => 'Nota de crédito'],
                ['group' => 'Comprobantes', 'label' => 'Alta comprobante'],
                ['group' => 'Comprobantes', 'label' => 'Baja comprobante'],
                ['group' => 'Comprobantes', 'label' => 'Cargar recargo'],
                ['group' => 'Utilidades', 'label' => 'Consumos relevantes'],
                ['group' => 'Utilidades', 'label' => 'Texto de factura'],
                ['group' => 'Utilidades', 'label' => 'Informe de facturación'],
                ['group' => 'Utilidades', 'label' => 'Módulo'],
                ['group' => 'Utilidades', 'label' => 'Exportador'],
            ],
        ],
        'electronica' => [
            'label' => 'Liq. electrónica',
            'items' => [
                ['group' => 'AFIP', 'label' => 'Nota de crédito'],
                ['group' => 'AFIP', 'label' => 'Factura'],
                ['group' => 'AFIP', 'label' => 'RC provisorio'],
                ['group' => 'Archivos', 'label' => 'Armar TXT'],
                ['group' => 'Archivos', 'label' => 'Libro IVA digital'],
                ['group' => 'Archivos', 'label' => 'Armar TXT DGR'],
            ],
        ],
        'pagos' => [
            'label' => 'Pagos',
            'items' => [
                ['group' => 'Caja', 'label' => 'Pagos (cooperativa)', 'href' => 'pagosCooperativaCoscal.php'],
                ['group' => 'Caja', 'label' => 'Pagos (bancos)'],
                ['group' => 'Caja', 'label' => 'Reimpresión recibo', 'href' => 'reimpresionReciboCoscal.php'],
                ['group' => 'Caja', 'label' => 'Imputar pago', 'href' => 'imputarPagoCoscal.php'],
                ['group' => 'Caja', 'label' => 'Pagos parciales'],
                ['group' => 'Caja', 'label' => 'Anular pago', 'href' => 'anularPagoCoscal.php'],
                ['group' => 'Caja', 'label' => 'Cierre de caja', 'href' => 'cierreCajaCoscal.php'],
                ['group' => 'Caja', 'label' => 'Cierre caja banco'],
                ['group' => 'Caja', 'label' => 'Caja de usuario', 'href' => 'cajaUsuarioCoscal.php'],
                ['group' => 'Caja', 'label' => 'Movimientos de caja', 'href' => 'movimientosCajaCoscal.php'],
                ['group' => 'Caja', 'label' => 'Transferencia a caja central'],
            ],
        ],
        'informes' => [
            'label' => 'Informes',
            'items' => [
                ['group' => 'Pagos', 'label' => 'Caja', 'href' => 'informeCajaCoscal.php'],
                ['group' => 'Pagos', 'label' => 'Caja diaria'],
                ['group' => 'Pagos', 'label' => 'Resumen de caja'],
                ['group' => 'Pagos', 'label' => 'Recargos'],
                ['group' => 'Pagos', 'label' => 'Facturas cobradas'],
                ['group' => 'Pagos', 'label' => 'Cobrado por concepto'],
                ['group' => 'Consumo', 'label' => 'Toma de estado'],
                ['group' => 'Consumo', 'label' => 'Clientes sin lectura'],
                ['group' => 'Consumo', 'label' => 'Por cantidad'],
                ['group' => 'Cuentas corrientes', 'label' => 'Estado de cuentas', 'href' => 'estadoCuentaCoscal.php'],
                ['group' => 'Cuentas corrientes', 'label' => 'Cortes'],
                ['group' => 'Facturación', 'label' => 'Conceptos por período'],
                ['group' => 'Facturación', 'label' => 'Conceptos por fecha'],
                ['group' => 'Facturación', 'label' => 'Conceptos de terceros · socios'],
                ['group' => 'Facturación', 'label' => 'Terceros por período'],
                ['group' => 'Facturación', 'label' => 'Terceros por fecha'],
                ['group' => 'Facturación', 'label' => 'Facturas emitidas'],
                ['group' => 'Facturación', 'label' => 'Litros facturados'],
            ],
        ],
        'socios' => [
            'label' => 'Socios',
            'items' => [
                ['group' => 'Cuentas', 'label' => 'Estado de cuentas', 'href' => 'estadoCuentaCoscal.php'],
                ['group' => 'Notas', 'label' => 'NC en base a comprobante'],
                ['group' => 'Notas', 'label' => 'NC por monto'],
                ['group' => 'Notas', 'label' => 'NC electrónica'],
                ['group' => 'Informes', 'label' => 'Socios'],
                ['group' => 'Informes', 'label' => 'Cuentas'],
                ['group' => 'Informes', 'label' => 'Certificado de deuda'],
                ['group' => 'Informes', 'label' => 'Al día'],
                ['group' => 'Informes', 'label' => 'Padrón'],
                ['group' => 'Informes', 'label' => 'Sorteo'],
                ['group' => 'Informes', 'label' => 'Capitales aportados'],
                ['group' => 'Informes', 'label' => 'Planilla toma de estado'],
                ['group' => 'Informes', 'label' => 'Conexiones por sit. IVA'],
            ],
        ],
        'trabajo' => [
            'label' => 'Órdenes de trabajo',
            'items' => [
                ['group' => 'OT', 'label' => 'Alta de orden'],
            ],
        ],
        'abm' => [
            'label' => 'ABM',
            'items' => [
                ['group' => 'Tablas', 'label' => 'Socio', 'href' => 'socioAbmCoscal.php'],
                ['group' => 'Tablas', 'label' => 'Actualizar CESP'],
                ['group' => 'Tablas', 'label' => 'Calles'],
                ['group' => 'Tablas', 'label' => 'Categorías'],
                ['group' => 'Tablas', 'label' => 'Tarifas'],
                ['group' => 'Tablas', 'label' => 'Conceptos'],
                ['group' => 'Tablas', 'label' => 'Personal COSCAL'],
                ['group' => 'Tablas', 'label' => 'Transferencias'],
                ['group' => 'Tablas', 'label' => 'Usuarios web'],
                ['group' => 'Tablas', 'label' => 'Usuarios'],
                ['group' => 'Tablas', 'label' => 'Intereses'],
            ],
        ],
        'exportacion' => [
            'label' => 'Exportación',
            'items' => [
                ['group' => 'Bejerman', 'label' => 'Comprobante'],
            ],
        ],
        'ajustes' => [
            'label' => 'Configuración',
            'items' => [
                ['group' => 'Impresión', 'label' => 'Comandera', 'href' => 'comanderaCoscal.php'],
            ],
        ],
    ];

    return $menu;
}

function coscal_menu_icons()
{
    return [
        'facturacion' => '<path d="M7 3h10v18H7z"/><path d="M10 7h4M10 11h4M10 15h2"/>',
        'electronica' => '<path d="M13 2 6 13h6l-1 9 7-11h-6z"/>',
        'pagos' => '<circle cx="12" cy="12" r="8"/><path d="M12 7v10M9.5 9.5c.8-1 4.2-1 5 1s-1.5 2.5-2.5 2.5-3.3.6-2.5 2.5"/>',
        'planes' => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/>',
        'informes' => '<path d="M4 19V9M10 19V5M16 19v-7M20 19H3"/>',
        'socios' => '<circle cx="9" cy="8" r="2.4"/><circle cx="16" cy="9" r="2"/><path d="M4.5 18c.6-3 2.4-4.5 4.5-4.5S13 15 13.6 18M14 14.2c1.6 0 3.2 1.2 3.8 3.8"/>',
        'trabajo' => '<path d="M14.7 6.3 17 4a3.5 3.5 0 0 1 3 3l-2.3 2.3M4 20l7.8-7.8"/><path d="m12 8 4 4"/>',
        'abm' => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 9h8M8 12h8M8 15h5"/>',
        'tablas' => '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 9h8M8 12h8M8 15h5"/>',
        'articulos' => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="m3.3 7 8.7 5 8.7-5M12 22V12"/>',
        'stock' => '<path d="M3 21V9l9-6 9 6v12"/><path d="M7 21v-8h10v8M7 17h10"/>',
        'arca' => '<path d="M12 3 4 6v6c0 5 3.4 8.3 8 9 4.6-.7 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'cajas' => '<rect x="4" y="7" width="16" height="12" rx="2"/><path d="M4 11h16M9 7V5h6v2M9 15h6"/>',
        'bancos' => '<path d="M3 9.5 12 4l9 5.5"/><path d="M4 10h16M6 10v7M10 10v7M14 10v7M18 10v7M3.5 20h17M4.5 17h15"/>',
        'mp' => '<rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h2v2h-2zM18 14h2M14 18v2M18 18h2v2"/>',
        'compras' => '<path d="M3 4h2l2.4 11.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.1L21 8H6.2"/><circle cx="9.5" cy="20" r="1.3"/><circle cx="17" cy="20" r="1.3"/>',
        'iva' => '<path d="M19 5 5 19"/><circle cx="7" cy="7" r="2.5"/><circle cx="17" cy="17" r="2.5"/>',
        'config' => '<circle cx="12" cy="12" r="3"/><path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1"/>',
        'exportacion' => '<path d="M12 4v10"/><path d="m8 10 4 4 4-4"/><path d="M5 18h14"/>',
        'ajustes' => '<path d="M7 9V4h10v5"/><rect x="4" y="9" width="16" height="7" rx="1.5"/><path d="M7 14h10v6H7z"/><path d="M16.5 11.5h.01"/>',
        'cooplus' => '<path d="M12 3 4 7v5c0 5 3.4 8.4 8 9 4.6-.6 8-4 8-9V7z"/><path d="M9 12h6M12 9v6"/>',
    ];
}

function coscal_icon_svg($id)
{
    $icons = coscal_menu_icons();
    $path = $icons[$id] ?? $icons['informes'];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
}
