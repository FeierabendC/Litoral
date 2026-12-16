<?php

/** Ítems que solo existen con Parámetros › Cierre de caja = Por turno. */
const LITORAL_MENU_SOLO_TURNO = ['caja-turnos', 'caja-cerrar'];

function litoral_menu_por_turno()
{
    static $v = null;
    if ($v === null) {
        $v = false;
        $pdo = function_exists('litoral_db') ? litoral_db() : null;
        if ($pdo) {
            try {
                $v = (int)$pdo->query('SELECT TOP 1 ISNULL(nocaja, 0) FROM configura')->fetchColumn() === 1;
            } catch (Throwable $e) {
                $v = false;
            }
        }
    }
    return $v;
}

function litoral_menu()
{
    $m = litoral_menu_base();
    $pdo = function_exists('litoral_plan_completo') && function_exists('litoral_db') ? litoral_db() : null;
    if ($pdo && !litoral_plan_completo($pdo)) {
        unset($m['ctacte'], $m['ctactep']);
    }
    $turno = litoral_menu_por_turno();
    $perm = function_exists('litoral_perm_puede');
    foreach ($m as $secId => $sec) {
        $m[$secId]['items'] = array_values(array_filter($sec['items'], function ($it) use ($turno, $perm) {
            if (!$turno && in_array($it['id'], LITORAL_MENU_SOLO_TURNO, true)) {
                return false;
            }
            if (!empty($it['admin']) && !(function_exists('litoral_perm_es_admin') && litoral_perm_es_admin())) {
                return false;
            }
            return !$perm || !empty($it['libre']) || litoral_perm_puede($it['id']);
        }));
        if (!$m[$secId]['items']) {
            unset($m[$secId]);
        }
    }
    return $m;
}

function litoral_menu_base()
{
    return [
        'tablas' => [
            'label' => 'Tablas Generales',
            'items' => [
                ['id' => 'clientes', 'group' => 'Personas', 'label' => 'Clientes', 'sim' => true],
                ['id' => 'proveedores', 'group' => 'Personas', 'label' => 'Proveedores', 'sim' => true],
                ['id' => 'vendedores', 'group' => 'Personas', 'label' => 'Vendedores', 'sim' => true],
                ['id' => 'cobradores', 'group' => 'Personas', 'label' => 'Cobradores', 'sim' => true],
                ['id' => 'usuarios', 'group' => 'Personas', 'label' => 'Usuarios', 'sim' => true],
                ['id' => 'perfiles', 'group' => 'Personas', 'label' => 'Perfiles', 'sim' => true],
                ['id' => 'empresa', 'group' => 'Puntos de venta', 'label' => 'Datos empresa', 'sim' => true],
                ['id' => 'correo-envio', 'group' => 'Puntos de venta', 'label' => 'Correo de envío', 'sim' => true],
                ['id' => 'sucursales', 'group' => 'Puntos de venta', 'label' => 'Sucursales', 'sim' => true],
                ['id' => 'puntos-venta', 'group' => 'Puntos de venta', 'label' => 'Puntos de venta', 'sim' => true],
                ['id' => 'condiciones-venta', 'group' => 'Comercial', 'label' => 'Condiciones de venta', 'sim' => true],
                ['id' => 'zonas', 'group' => 'Comercial', 'label' => 'Zonas de clientes', 'sim' => true],
                ['id' => 'tarjetas', 'group' => 'Comercial', 'label' => 'Tarjetas', 'sim' => true],
                ['id' => 'bancos-tab', 'group' => 'Comercial', 'label' => 'Bancos', 'sim' => true],
                ['id' => 'tasas-iva', 'group' => 'Fiscal', 'label' => 'Tasas IVA', 'sim' => true],
                ['id' => 'imp-arca', 'group' => 'Fiscal', 'label' => 'Imp. mínimo ARCA', 'sim' => true],
                ['id' => 'no-gravado', 'group' => 'Fiscal', 'label' => 'No gravado', 'sim' => true],
                ['id' => 'regimenes', 'group' => 'Fiscal', 'label' => 'Regímenes especiales', 'sim' => true],
                ['id' => 'dolar', 'group' => 'Fiscal', 'label' => 'Cotización dólar', 'sim' => true],
                ['id' => 'monedas', 'group' => 'Fiscal', 'label' => 'Monedas', 'sim' => true],
                ['id' => 'provincias', 'group' => 'Geografía', 'label' => 'Provincias', 'sim' => true],
                ['id' => 'localidades', 'group' => 'Geografía', 'label' => 'Localidades', 'sim' => true],
                ['id' => 'conceptos', 'group' => 'Otros', 'label' => 'Conceptos', 'sim' => true],
                ['id' => 'tasas-interes', 'group' => 'Otros', 'label' => 'Tasas de interés', 'sim' => true],
                ['id' => 'talonarios', 'group' => 'Otros', 'label' => 'Talonarios', 'sim' => true],
            ],
        ],
        'articulos' => [
            'label' => 'Artículos',
            'items' => [
                ['id' => 'articulos-abm', 'group' => 'Maestros', 'label' => 'Artículos', 'sim' => true],
                ['id' => 'articulos-importar', 'group' => 'Maestros', 'label' => 'Importar artículos', 'sim' => true],
                ['id' => 'clasificacion', 'group' => 'Maestros', 'label' => 'Clasificación', 'sim' => true],
                ['id' => 'kits', 'group' => 'Maestros', 'label' => 'Kits de artículos', 'sim' => true],
                ['id' => 'unidades', 'group' => 'Maestros', 'label' => 'Unidades de medida', 'sim' => true],
                ['id' => 'etiquetas', 'group' => 'Maestros', 'label' => 'Etiquetas', 'sim' => true],
                ['id' => 'listas', 'group' => 'Precios', 'label' => 'Definición de listas', 'sim' => true],
                ['id' => 'listas-costos', 'group' => 'Precios', 'label' => 'Actualizar lista de costos', 'sim' => true],
                ['id' => 'listas-precios', 'group' => 'Precios', 'label' => 'Actualizar lista de precios', 'sim' => true],
                ['id' => 'listas-imprimir', 'group' => 'Precios', 'label' => 'Imprimir listas de precios', 'sim' => true],
            ],
        ],
        'stock' => [
            'label' => 'Stock',
            'items' => [
                ['id' => 'stock-ingreso', 'group' => 'Movimientos', 'label' => 'Ingresos manuales', 'sim' => true],
                ['id' => 'stock-egreso', 'group' => 'Movimientos', 'label' => 'Egresos manuales', 'sim' => true],
                ['id' => 'stock-sucursales', 'group' => 'Movimientos', 'label' => 'Movimientos entre sucursales', 'sim' => true],
                ['id' => 'stock-modifica', 'group' => 'Movimientos', 'label' => 'Modifica movimientos', 'sim' => true],
                ['id' => 'stock-cero', 'group' => 'Movimientos', 'label' => 'Dejar en cero', 'sim' => true],
                ['id' => 'stock-control', 'group' => 'Movimientos', 'label' => 'Control de stock', 'sim' => true],
                ['id' => 'stock-inf-mov', 'group' => 'Informes', 'label' => 'Movimientos de stock', 'sim' => true],
                ['id' => 'stock-inf-exist', 'group' => 'Informes', 'label' => 'Existencias', 'sim' => true],
                ['id' => 'stock-inf-prov', 'group' => 'Informes', 'label' => 'Artículos por proveedor', 'sim' => true],
                ['id' => 'stock-inf-salida', 'group' => 'Informes', 'label' => 'Salida de artículos por fecha', 'sim' => true],
                ['id' => 'stock-series', 'group' => 'Informes', 'label' => 'Números de serie', 'sim' => true],
            ],
        ],
        'cajas' => [
            'label' => 'Cajas',
            'items' => [
                ['id' => 'caja-abm', 'group' => 'Maestros', 'label' => 'ABM Cajas', 'sim' => true],
                ['id' => 'caja-conceptos', 'group' => 'Maestros', 'label' => 'Conceptos de caja', 'sim' => true],
                ['id' => 'caja-turnos', 'group' => 'Maestros', 'label' => 'Turnos', 'sim' => true],
                ['id' => 'caja-apertura', 'group' => 'Operación', 'label' => 'Apertura / Cierre', 'sim' => true],
                ['id' => 'caja-cerrar', 'group' => 'Operación', 'label' => 'Cerrar caja (turno)', 'sim' => true],
                ['id' => 'caja-mov', 'group' => 'Operación', 'label' => 'Movimientos manuales', 'sim' => true],
                ['id' => 'caja-detalle', 'group' => 'Informes', 'label' => 'Detalle de caja', 'sim' => true],
            ['id' => 'caja-comprobantes', 'group' => 'Informes', 'label' => 'Comprobantes de caja', 'sim' => true],
            ],
        ],
        'facturacion' => [
            'label' => 'Facturación',
            'items' => [
                ['id' => 'fac-emitir', 'group' => 'Comprobantes', 'label' => 'Emitir factura electrónica', 'sim' => true],
                ['id' => 'fac-fiscal', 'group' => 'Comprobantes', 'label' => 'Emitir factura fiscal', 'sim' => true],
                ['id' => 'fac-registrar', 'group' => 'Comprobantes', 'label' => 'Registrar comprobante', 'sim' => true],
                ['id' => 'fac-ver', 'group' => 'Comprobantes', 'label' => 'Ver facturas emitidas', 'sim' => true],
                ['id' => 'fis-cierre-x', 'group' => 'Impresora fiscal', 'label' => 'Cierre fiscal X', 'sim' => true],
                ['id' => 'fis-cierre-z', 'group' => 'Impresora fiscal', 'label' => 'Cierre fiscal Z', 'sim' => true],
            ],
        ],
        'ctacte' => [
            'label' => 'CtaCte Clientes',
            'items' => [
                ['id' => 'cc-cobro', 'group' => 'Operación', 'label' => 'Pagos ctas ctes (recibo)', 'sim' => true],
                ['id' => 'cc-aplicar', 'group' => 'Operación', 'label' => 'Imputar pagos', 'sim' => true],
                ['id' => 'cc-recibos', 'group' => 'Operación', 'label' => 'Anular recibo', 'sim' => true],
                ['id' => 'cc-abm', 'group' => 'Ajustes', 'label' => 'Ajustes manuales', 'sim' => true],
                ['id' => 'cc-inf', 'group' => 'Informes', 'label' => 'Informe de ctas ctes', 'sim' => true],
            ],
        ],
        'ctactep' => [
            'label' => 'CtaCte Proveedores',
            'items' => [
                ['id' => 'ccp-op', 'group' => 'Operación', 'label' => 'Órdenes de pago', 'sim' => true],
                ['id' => 'ccp-aplicar', 'group' => 'Operación', 'label' => 'Aplica pago a cta', 'sim' => true],
                ['id' => 'ccp-anular', 'group' => 'Operación', 'label' => 'Anular / reimprimir O.P.', 'sim' => true],
                ['id' => 'ccp-abm', 'group' => 'Ajustes', 'label' => 'Ajustes manuales', 'sim' => true],
                ['id' => 'ccp-inf', 'group' => 'Informes', 'label' => 'Informe de ctas ctes', 'sim' => true],
                ['id' => 'ccp-pagos', 'group' => 'Informes', 'label' => 'Informes de pagos', 'sim' => true],
                ['id' => 'ccp-resumen', 'group' => 'Informes', 'label' => 'Resumen cta cte', 'sim' => true],
            ],
        ],
        'bancos' => [
            'label' => 'Bancos',
            'items' => [
                ['id' => 'bco-ctas', 'group' => 'Cuentas', 'label' => 'Cuentas bancarias', 'sim' => true],
                ['id' => 'bco-che3', 'group' => 'Cheques de terceros', 'label' => 'Cartera de cheques de 3ros', 'sim' => true],
                ['id' => 'bco-che3-inf', 'group' => 'Informes', 'label' => 'Informe de cheques de 3ros', 'sim' => true],
            ],
        ],
        'mp' => [
            'label' => 'Mercado Pago',
            'items' => [
                ['id' => 'mp-config', 'group' => 'Configuración', 'label' => 'Cuenta y cajas QR', 'sim' => true],
                ['id' => 'mp-prueba', 'group' => 'Validar', 'label' => 'Cobro de prueba (QR)', 'sim' => true],
                ['id' => 'mp-validar', 'group' => 'Validar', 'label' => 'Validar operación', 'sim' => true],
                ['id' => 'mp-movs', 'group' => 'Informes', 'label' => 'Últimos movimientos', 'sim' => true],
            ],
        ],
        'compras' => [
            'label' => 'Compras',
            'items' => [
                ['id' => 'compras-carga', 'group' => 'Proveedores', 'label' => 'Cargar comprobante de proveedor', 'sim' => true],
                ['id' => 'compras-informe', 'group' => 'Informes', 'label' => 'Informe de compras', 'sim' => true],
            ],
        ],
        'iva' => [
            'label' => 'IVA',
            'items' => [
                ['id' => 'iva-ventas-abm', 'group' => 'Ventas', 'label' => 'ABM IVA Ventas', 'sim' => true],
                ['id' => 'iva-ventas-libro', 'group' => 'Ventas', 'label' => 'Libro IVA Ventas', 'sim' => true],
        ['id' => 'iva-ventas-digital', 'group' => 'Ventas', 'label' => 'Libro IVA Digital Ventas', 'sim' => true],
                ['id' => 'iva-compras-abm', 'group' => 'Compras', 'label' => 'ABM IVA Compras', 'sim' => true],
                ['id' => 'iva-compras-libro', 'group' => 'Compras', 'label' => 'Libro IVA Compras', 'sim' => true],
                ['id' => 'iva-compras-digital', 'group' => 'Compras', 'label' => 'Libro IVA Digital Compras', 'sim' => true],
                ['id' => 'iva-perc-dgr', 'group' => 'Archivos DGR / Municipalidad', 'label' => 'Archivo percepciones DGR', 'sim' => true],
                ['id' => 'iva-ret-dgr', 'group' => 'Archivos DGR / Municipalidad', 'label' => 'Archivo retenciones DGR', 'sim' => true],
                ['id' => 'iva-perc-mun', 'group' => 'Archivos DGR / Municipalidad', 'label' => 'Archivo percepción municipal', 'sim' => true],
                ['id' => 'iva-ret-mun', 'group' => 'Archivos DGR / Municipalidad', 'label' => 'Archivo retención municipal', 'sim' => true],
            ],
        ],
        'arca' => [
            'label' => 'ARCA',
            'items' => [
                ['id' => 'certificado', 'group' => 'Configuración', 'label' => 'Certificado y conexión', 'sim' => true],
            ],
        ],
        'config' => [
            'label' => 'Configuración',
            'items' => [
                ['id' => 'parametros', 'group' => 'General', 'label' => 'Parámetros generales', 'sim' => true],
                ['id' => 'fis-config', 'group' => 'Impresión', 'label' => 'Impresoras fiscales', 'sim' => true],
                ['id' => 'reportes-config', 'group' => 'Impresión', 'label' => 'Configurar Reportes', 'sim' => true, 'admin' => true],
                ['id' => 'diagnostico', 'group' => 'Sistema', 'label' => 'Diagnóstico', 'sim' => true, 'admin' => true],
            ],
        ],
        'ayuda' => [
            'label' => 'Ayuda',
            'items' => [
                ['id' => 'ayuda', 'group' => 'Ayuda', 'label' => 'Preguntas frecuentes', 'sim' => true, 'libre' => true],
                ['id' => 'ayuda-consulta', 'group' => 'Ayuda', 'label' => 'Consulta', 'sim' => true, 'libre' => true],
            ],
        ],
    ];
}

function litoral_menu_item($itemId)
{
    $itemId = (string)$itemId;
    foreach (litoral_menu() as $secId => $sec) {
        foreach ($sec['items'] as $item) {
            if (($item['id'] ?? '') === $itemId) {
                $item['section'] = $secId;
                $item['section_label'] = $sec['label'];
                return $item;
            }
        }
    }
    return null;
}
