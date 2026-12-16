<?php
require_once __DIR__ . '/litoral_db.php';

function litoral_tab_ids()
{
    return [
        'usuarios', 'perfiles', 'puntos-venta',
        'condiciones-venta', 'zonas', 'tarjetas', 'bancos-tab',
        'tasas-iva', 'imp-arca', 'no-gravado', 'regimenes',
        'dolar', 'monedas', 'provincias', 'localidades',
        'conceptos', 'tasas-interes', 'talonarios', 'unidades',
    ];
}

function litoral_tab_str($v)
{
    return litoral_sim_val($v);
}

function litoral_tab_int($v)
{
    $s = litoral_tab_str($v);
    if ($s === '') {
        return '';
    }
    if (preg_match('/^(\d+)\.0+$/', $s, $m)) {
        return $m[1];
    }
    if (preg_match('/^-?\d+$/', $s)) {
        return (string)((int)$s);
    }
    return $s;
}

function litoral_tab_dec($v, $dec = 2)
{
    $s = str_replace(',', '.', litoral_tab_str($v));
    if ($s === '' || !is_numeric($s)) {
        return '';
    }
    return number_format((float)$s, $dec, '.', '');
}

function litoral_tab_bit($v)
{
    $s = strtoupper(litoral_tab_str($v));
    return $s === '1' || $s === 'S' || $s === 'TRUE';
}

function litoral_tab_cast($col)
{
    return 'LTRIM(RTRIM(CAST(' . $col . ' AS varchar(40))))';
}

function litoral_tab_exists(PDO $pdo, $table, $refresh = false)
{
    static $cache = [];
    $k = strtolower((string)$table);
    if (!$refresh && isset($cache[$k])) {
        return $cache[$k];
    }
    try {
        $st = $pdo->prepare('SELECT 1 FROM sys.tables WHERE name = ?');
        $st->execute([$table]);
        $cache[$k] = (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        $cache[$k] = false;
    }
    return $cache[$k];
}

function litoral_tab_hascol(PDO $pdo, $table, $col)
{
    try {
        $st = $pdo->prepare('SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID(?) AND name = ?');
        $st->execute([$table, $col]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function litoral_tab_sel($pdo, $sql)
{
    $out = [];
    if (!$pdo) {
        return $out;
    }
    try {
        foreach ($pdo->query($sql) as $r) {
            $out[] = [
                'id' => litoral_tab_str($r['id'] ?? ''),
                'nom' => litoral_tab_str($r['nom'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $out;
}

function litoral_tab_cats(PDO $pdo = null, array $need = [])
{
    $out = [
        'provincias' => [],
        'sucursales' => [],
        'pvs' => [],
        'perfiles' => [],
        'empresas' => [],
        'vendedores' => [],
        'ing_egr' => [
            ['id' => '0', 'nom' => 'Egreso'],
            ['id' => '1', 'nom' => 'Ingreso'],
            ['id' => '2', 'nom' => 'Venta / caja'],
        ],
        'met_calc' => [
            ['id' => '0', 'nom' => 'Ganancias'],
            ['id' => '1', 'nom' => 'Percepción'],
            ['id' => '2', 'nom' => 'Retención'],
        ],
        'nograv_mod' => [
            ['id' => '3', 'nom' => 'Monto fijo por unidad'],
            ['id' => '1', 'nom' => 'Tasa sobre precio de costo'],
            ['id' => '2', 'nom' => 'Tasa sobre precio de venta'],
        ],
        'nograv_aplica' => [
            ['id' => '1', 'nom' => 'Neto gravado'],
            ['id' => '2', 'nom' => 'Gravado + no gravado'],
        ],
    ];
    if (!$pdo) {
        return $out;
    }
    if (in_array('provincias', $need, true)) {
        $out['provincias'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('prv_codigo') . ' AS id, RTRIM(ISNULL(prv_descrip,\'\')) AS nom FROM Provincias ORDER BY prv_codigo');
    }
    if (in_array('sucursales', $need, true)) {
        $out['sucursales'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('suc_cod') . ' AS id, RTRIM(ISNULL(suc_nombre,\'\')) AS nom FROM Sucursales ORDER BY suc_cod');
    }
    if (in_array('pvs', $need, true)) {
        $out['pvs'] = litoral_tab_sel($pdo, 'SELECT DISTINCT ' . litoral_tab_cast('tal_PVta') . ' AS id, ' . litoral_tab_cast('tal_PVta') . ' AS nom FROM Talonarios ORDER BY 1');
    }
    if (in_array('perfiles', $need, true)) {
        $out['perfiles'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('perfil_id') . ' AS id, RTRIM(ISNULL(perfil_desc,\'\')) AS nom FROM perfil_cab ORDER BY perfil_id');
    }
    if (in_array('empresas', $need, true)) {
        $out['empresas'] = litoral_tab_sel($pdo, 'SELECT RTRIM(ISNULL(emp_codigo,\'\')) AS id, RTRIM(ISNULL(emp_razsoc,\'\')) AS nom FROM Empresa ORDER BY emp_codigo');
    }
    if (in_array('vendedores', $need, true)) {
        $out['vendedores'] = litoral_tab_sel($pdo, 'SELECT ' . litoral_tab_cast('ven_Cod') . ' AS id, RTRIM(ISNULL(ven_Desc,\'\')) AS nom FROM vendedor ORDER BY ven_Cod');
    }
    return $out;
}

function litoral_cat_defs()
{
    return [
        'condiciones-venta' => [
            'kind' => 'cat',
            'table' => 'condvta',
            'noun' => 'condición de venta',
            'art' => 'una',
            'label' => 'Condición de venta',
            'codeCol' => 'codigo',
            'nameCol' => 'descripcion',
            'idMode' => 'int',
            'listEmpty' => true,
            'extraCol' => 'dias_vto',
            'extraPref' => 'Días ',
            'sections' => [
                ['title' => 'Condición', 'fields' => [
                    ['id' => 'mCod', 'col' => 'codigo', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 8, 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'descripcion', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w7', 'req' => true, 'max' => 40],
                    ['id' => 'mDias', 'col' => 'dias_vto', 'label' => 'Días de vencimiento', 'type' => 'num', 'w' => 'w3', 'req' => true, 'max' => 4],
                ]],
            ],
        ],
        'zonas' => [
            'kind' => 'cat',
            'table' => 'Zona',
            'noun' => 'zona',
            'art' => 'una',
            'label' => 'Zona de clientes',
            'codeCol' => 'zon_cod',
            'nameCol' => 'zon_desc',
            'idMode' => 'int',
            'listEmpty' => true,
            'sections' => [
                ['title' => 'Zona', 'fields' => [
                    ['id' => 'mCod', 'col' => 'zon_cod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 8, 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'zon_desc', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w10', 'req' => true, 'max' => 40],
                ]],
            ],
        ],
        'tasas-iva' => [
            'kind' => 'cat',
            'table' => 'TIva',
            'noun' => 'tasa IVA',
            'art' => 'una',
            'label' => 'Tasa IVA',
            'codeCol' => 'tiv_Cod',
            'nameCol' => 'tiv_Insc',
            'idMode' => 'raw',
            'listEmpty' => true,
            'extraCol' => 'tiv_NoInsc',
            'extraPref' => 'No insc. ',
            'sections' => [
                ['title' => 'Alícuotas', 'fields' => [
                    ['id' => 'mCod', 'col' => 'tiv_Cod', 'label' => 'Código', 'type' => 'text', 'w' => 'w2', 'req' => true, 'max' => 4, 'idMode' => 'raw'],
                    ['id' => 'mInsc', 'col' => 'tiv_Insc', 'label' => '% Inscripto', 'type' => 'dec', 'w' => 'w3', 'req' => true],
                    ['id' => 'mNoInsc', 'col' => 'tiv_NoInsc', 'label' => '% No inscripto', 'type' => 'dec', 'w' => 'w3', 'req' => true],
                    ['id' => 'mHab', 'col' => 'tiv_habili', 'label' => 'Habilitada', 'type' => 'check', 'w' => 'w2'],
                    ['id' => 'mPrin', 'col' => 'tiv_principal', 'label' => 'Principal', 'type' => 'check', 'w' => 'w2'],
                ]],
            ],
        ],
        'regimenes' => [
            'kind' => 'cat',
            'table' => 'regimenes',
            'noun' => 'régimen',
            'art' => 'un',
            'label' => 'Régimen especial',
            'codeCol' => 'codigo',
            'nameCol' => 'descripcion',
            'idMode' => 'raw',
            'pk' => ['codigo', 'articulo'],
            'pkEmpty' => ['articulo'],
            'listEmpty' => true,
            'extraCol' => 'articulo',
            'extraPref' => 'Art. ',
            'need' => ['met_calc'],
            'sections' => [
                ['title' => 'Régimen', 'fields' => [
                    ['id' => 'mCod', 'col' => 'codigo', 'label' => 'Código', 'type' => 'text', 'w' => 'w3', 'req' => true, 'max' => 12, 'idMode' => 'raw'],
                    ['id' => 'mArt', 'col' => 'articulo', 'label' => 'Artículo', 'type' => 'text', 'w' => 'w2', 'max' => 8, 'idMode' => 'raw'],
                    ['id' => 'mNom', 'col' => 'descripcion', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w7', 'req' => true, 'max' => 60],
                    ['id' => 'mMet', 'col' => 'met_calculo', 'label' => 'Método', 'type' => 'select', 'w' => 'w4', 'req' => true, 'itemsKey' => 'met_calc', 'idMode' => 'int'],
                    ['id' => 'mMin', 'col' => 'imp_minimo', 'label' => 'Importe mínimo', 'type' => 'dec', 'w' => 'w4', 'req' => true],
                    ['id' => 'mPor', 'col' => 'porcentaje', 'label' => '%', 'type' => 'dec', 'w' => 'w2', 'req' => true],
                    ['id' => 'mPrg', 'col' => 'prg', 'label' => 'Programa', 'type' => 'num', 'w' => 'w2', 'max' => 4, 'idMode' => 'int'],
                ]],
            ],
        ],
        'bancos-tab' => [
            'kind' => 'cat',
            'table' => 'Bancos',
            'noun' => 'banco',
            'art' => 'un',
            'label' => 'Banco',
            'codeCol' => 'bco_codigo',
            'nameCol' => 'bco_descrip',
            'idMode' => 'raw',
            'listEmpty' => true,
            'hint' => 'Bancos de los cheques y transferencias (código del BCRA, 3 dígitos). Inhabilitar lo saca de los combos sin tocar los cheques ni las cuentas que ya lo usan.',
            'sections' => [
                ['title' => 'Banco', 'fields' => [
                    ['id' => 'mCod', 'col' => 'bco_codigo', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 3, 'pad' => 3, 'idMode' => 'raw'],
                    ['id' => 'mNom', 'col' => 'bco_descrip', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w8', 'req' => true, 'max' => 30],
                    ['id' => 'mHab', 'col' => 'bco_habili', 'label' => 'Habilitado', 'type' => 'check', 'w' => 'w2'],
                ]],
            ],
        ],
        'provincias' => [
            'kind' => 'cat',
            'table' => 'Provincias',
            'noun' => 'provincia',
            'art' => 'una',
            'label' => 'Provincia',
            'codeCol' => 'prv_codigo',
            'nameCol' => 'prv_descrip',
            'idMode' => 'int',
            'listEmpty' => true,
            'sections' => [
                ['title' => 'Provincia', 'fields' => [
                    ['id' => 'mCod', 'col' => 'prv_codigo', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 4, 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'prv_descrip', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w10', 'req' => true, 'max' => 40],
                ]],
            ],
        ],
        'localidades' => [
            'kind' => 'cat',
            'table' => 'Localidad',
            'noun' => 'localidad',
            'art' => 'una',
            'label' => 'Localidad',
            'codeCol' => 'Cod',
            'nameCol' => 'Nombre',
            'idMode' => 'int',
            'listEmpty' => true,
            'extraCol' => 'CodPostal',
            'extraPref' => 'CP ',
            'need' => ['provincias'],
            'sections' => [
                ['title' => 'Localidad', 'fields' => [
                    ['id' => 'mCod', 'col' => 'Cod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 8, 'idMode' => 'int'],
                    ['id' => 'mPrv', 'col' => 'CodProv', 'label' => 'Provincia', 'type' => 'select', 'w' => 'w4', 'req' => true, 'itemsKey' => 'provincias', 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'Nombre', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w4', 'req' => true, 'max' => 50],
                    ['id' => 'mCp', 'col' => 'CodPostal', 'label' => 'C.P.', 'type' => 'num', 'w' => 'w2', 'max' => 8],
                ]],
            ],
        ],
        'conceptos' => [
            'kind' => 'cat',
            'table' => 'conce_caja',
            'noun' => 'concepto',
            'art' => 'un',
            'label' => 'Concepto de caja',
            'codeCol' => 'conc_cod',
            'nameCol' => 'conc_des',
            'idMode' => 'int',
            'listEmpty' => true,
            'hint' => 'En la base vive en conce_caja (no está la tabla Conceptos de Visual).',
            'need' => ['ing_egr'],
            'sections' => [
                ['title' => 'Concepto', 'fields' => [
                    ['id' => 'mCod', 'col' => 'conc_cod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 6, 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'conc_des', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w7', 'req' => true, 'max' => 40],
                    ['id' => 'mTipo', 'col' => 'Ing_Egr', 'label' => 'Tipo', 'type' => 'select', 'w' => 'w3', 'req' => true, 'itemsKey' => 'ing_egr', 'idMode' => 'int'],
                    ['id' => 'mPase', 'col' => 'lit_pase', 'label' => 'Pase a otra caja (rendición): en Movimientos manuales pide la caja destino', 'type' => 'check', 'w' => 'w12'],
                ]],
            ],
        ],
        'no-gravado' => [
            'kind' => 'cat',
            'table' => 'NoGravado',
            'optional' => true,
            'noun' => 'concepto no gravado',
            'art' => 'un',
            'label' => 'No gravado',
            'codeCol' => 'cod',
            'nameCol' => 'descripcion',
            'idMode' => 'int',
            'listEmpty' => true,
            'nextCod' => true,
            'hint' => 'Conceptos que se asignan al artículo (ej.: cigarrillos, impuestos internos). En Compras, si la factura trae un artículo con concepto, pide su importe. Si la descripción dice "INTERNO", en el Libro IVA va a la columna Impuestos internos.',
            'need' => ['nograv_mod', 'nograv_aplica'],
            'defaults' => ['usuario' => 'web'],
            'sections' => [
                ['title' => 'Concepto', 'fields' => [
                    ['id' => 'mCod', 'col' => 'cod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 8, 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'descripcion', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w6', 'req' => true, 'max' => 50],
                    ['id' => 'mHab', 'col' => 'habilitado', 'label' => 'Habilitado', 'type' => 'check', 'w' => 'w2'],
                    ['id' => 'mCons', 'col' => 'considera_costo', 'label' => 'Suma al costo', 'type' => 'check', 'w' => 'w2'],
                ]],
                ['title' => 'Importe sugerido en Compras', 'fields' => [
                    ['id' => 'mMod', 'col' => 'mod_calculo', 'label' => 'Cálculo', 'type' => 'select', 'w' => 'w4', 'itemsKey' => 'nograv_mod', 'idMode' => 'int'],
                    ['id' => 'mMonto', 'col' => 'monto', 'label' => 'Monto por unidad', 'type' => 'dec', 'w' => 'w2'],
                    ['id' => 'mTNeto', 'col' => 'tasa_neto', 'label' => 'Tasa s/ neto %', 'type' => 'dec', 'w' => 'w2'],
                    ['id' => 'mTEf', 'col' => 'tasa_efect', 'label' => 'Tasa efectiva %', 'type' => 'dec', 'w' => 'w2'],
                    ['id' => 'mApl', 'col' => 'aplica_Sobre', 'label' => 'Aplica sobre', 'type' => 'select', 'w' => 'w2', 'itemsKey' => 'nograv_aplica', 'idMode' => 'int'],
                ]],
            ],
        ],
        'monedas' => [
            'kind' => 'cat',
            'table' => 'moneda',
            'optional' => true,
            'noun' => 'moneda',
            'art' => 'una',
            'label' => 'Moneda',
            'codeCol' => 'mon_cod',
            'nameCol' => 'mon_desc',
            'idMode' => 'raw',
            'listEmpty' => true,
            'hint' => 'La tabla moneda no está en la base. El alta se simula igual.',
            'sections' => [
                ['title' => 'Moneda', 'fields' => [
                    ['id' => 'mCod', 'col' => 'mon_cod', 'label' => 'Código', 'type' => 'text', 'w' => 'w2', 'req' => true, 'max' => 8, 'idMode' => 'raw'],
                    ['id' => 'mNom', 'col' => 'mon_desc', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w6', 'req' => true, 'max' => 40],
                    ['id' => 'mSim', 'col' => 'mon_simb', 'label' => 'Símbolo', 'type' => 'text', 'w' => 'w2', 'max' => 6],
                    ['id' => 'mLoc', 'col' => 'mon_local', 'label' => 'Moneda local', 'type' => 'check', 'w' => 'w2'],
                    ['id' => 'mHab', 'col' => 'habilitado', 'label' => 'Habilitada', 'type' => 'check', 'w' => 'w2'],
                ]],
            ],
        ],
        'unidades' => [
            'kind' => 'cat',
            'table' => 'UniMed',
            'noun' => 'unidad de medida',
            'art' => 'una',
            'label' => 'Unidad de medida',
            'codeCol' => 'ume_Cod',
            'nameCol' => 'ume_Desc',
            'idMode' => 'raw',
            'listEmpty' => true,
            'nextCod' => true,
            'hardDelete' => true,
            'borrarLabel' => 'Eliminar',
            'protect' => ['1', '2'],
            'defaults' => ['ep2g' => 0],
            'hint' => 'Catálogo de UniMed. unidad (1) y litros (2) no se pueden borrar. La descripción lleva hasta 10 caracteres (límite de la tabla).',
            'sections' => [
                ['title' => 'Unidad', 'fields' => [
                    ['id' => 'mCod', 'col' => 'ume_Cod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 6, 'idMode' => 'raw'],
                    ['id' => 'mNom', 'col' => 'ume_Desc', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w10', 'req' => true, 'max' => 10],
                ]],
            ],
        ],
        'perfiles' => [
            'kind' => 'cat',
            'table' => 'perfil_cab',
            'noun' => 'perfil',
            'art' => 'un',
            'label' => 'Perfil',
            'codeCol' => 'perfil_id',
            'nameCol' => 'perfil_desc',
            'idMode' => 'int',
            'listEmpty' => true,
            'hint' => 'El detalle de menú se arma después. Acá va la cabecera del perfil.',
            'sections' => [
                ['title' => 'Perfil', 'fields' => [
                    ['id' => 'mCod', 'col' => 'perfil_id', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 8, 'idMode' => 'int'],
                    ['id' => 'mNom', 'col' => 'perfil_desc', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w8', 'req' => true, 'max' => 40],
                    ['id' => 'mHab', 'col' => 'perfil_activo', 'label' => 'Habilitado', 'type' => 'check', 'w' => 'w2'],
                ]],
            ],
        ],
        'puntos-venta' => [
            'kind' => 'pv',
            'noun' => 'punto de venta',
            'art' => 'un',
            'label' => 'Punto de venta',
            'listEmpty' => true,
            'hint' => 'Los códigos salen de Talonarios.tal_PVta. En la base no está PuntosVenta; el nombre se simula.',
            'sections' => [
                ['title' => 'Punto de venta', 'fields' => [
                    ['id' => 'mCod', 'col' => 'codigo', 'label' => 'Código', 'type' => 'text', 'w' => 'w3', 'req' => true, 'max' => 8, 'idMode' => 'raw'],
                    ['id' => 'mNom', 'col' => 'nombre', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w9', 'req' => true, 'max' => 40],
                ]],
            ],
        ],
    ];
}

function litoral_cat_fields(array $d)
{
    $out = [];
    foreach ($d['sections'] ?? [] as $sec) {
        foreach ($sec['fields'] ?? [] as $f) {
            $out[] = $f;
        }
    }
    return $out;
}

function litoral_tab_code($v, $mode)
{
    return $mode === 'raw' ? litoral_tab_str($v) : litoral_tab_int($v);
}

function litoral_cat_map_row(array $d, array $r)
{
    $out = [];
    foreach (litoral_cat_fields($d) as $f) {
        $col = $f['col'] ?? '';
        $mode = $f['idMode'] ?? ($d['idMode'] ?? 'int');
        $type = $f['type'] ?? 'text';
        $raw = $r[$col] ?? '';
        if ($type === 'check') {
            $out[$f['id']] = litoral_tab_bit($raw);
        } elseif ($type === 'dec') {
            $out[$f['id']] = litoral_tab_dec($raw, 4);
        } elseif ($type === 'num' || $type === 'select') {
            $out[$f['id']] = litoral_tab_code($raw, $mode);
        } else {
            $out[$f['id']] = $mode === 'raw' ? litoral_tab_str($raw) : litoral_tab_code($raw, $mode);
        }
    }
    $codeCol = $d['codeCol'] ?? 'mCod';
    $out['_id'] = litoral_tab_code($r[$codeCol] ?? ($out['mCod'] ?? ''), $d['idMode'] ?? 'int');
    if (!empty($d['pk']) && count($d['pk']) > 1) {
        $parts = [];
        foreach ($d['pk'] as $c) {
            $parts[] = litoral_tab_str($r[$c] ?? '');
        }
        $out['_id'] = implode('|', $parts);
    }
    return $out;
}

function litoral_cat_buscar(PDO $pdo, array $d, $q)
{
    $q = trim((string)$q);
    if (!empty($d['optional']) && !litoral_tab_exists($pdo, $d['table'])) {
        return function_exists('litoral_overlay_cat_items') ? litoral_overlay_cat_items($d, $q) : [];
    }
    $cod = litoral_tab_cast($d['codeCol']);
    $name = litoral_tab_cast($d['nameCol']);
    $extra = $d['extraCol'] ?? null;
    $where = [];
    $args = [];
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = $name . ' LIKE ? OR ' . $cod . ' LIKE ?';
        $args[] = $like;
        $args[] = $like;
        if ($extra) {
            $where[count($where) - 1] .= ' OR ' . litoral_tab_cast($extra) . ' LIKE ?';
            $args[] = $like;
        }
        if (!empty($d['pk'])) {
            foreach ($d['pk'] as $c) {
                if ($c === $d['codeCol'] || $c === $name || $c === $extra) {
                    continue;
                }
                $where[count($where) - 1] .= ' OR ' . litoral_tab_cast($c) . ' LIKE ?';
                $args[] = $like;
            }
        }
    }
    $sql = 'SELECT TOP 40 * FROM ' . $d['table'];
    if ($where) {
        $sql .= ' WHERE ' . implode(' OR ', $where);
    }
    $sql .= ' ORDER BY ' . $d['codeCol'];
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $row = litoral_cat_map_row($d, $r);
            $extraTxt = '';
            if ($extra) {
                $extraTxt = ($d['extraPref'] ?? '') . litoral_tab_str($r[$extra] ?? '');
            }
            $nom = $row['mNom'] ?? ($row['mInsc'] ?? litoral_tab_str($r[$name] ?? ''));
            if (($d['codeCol'] ?? '') === 'tiv_Cod') {
                $nom = 'Insc. ' . litoral_tab_dec($r['tiv_Insc'] ?? '', 2) . '%';
            }
            $items[] = [
                'codigo' => $row['_id'],
                'nombre' => $nom,
                'extra' => $extraTxt,
            ];
        }
        return $items;
    } catch (Throwable $e) {
        return [];
    }
}

function litoral_cat_ficha(PDO $pdo, array $d, $id)
{
    $id = trim((string)$id);
    if ($id === '') {
        return null;
    }
    if (!empty($d['optional']) && !litoral_tab_exists($pdo, $d['table'])) {
        return function_exists('litoral_overlay_cat_row') ? litoral_overlay_cat_row($d, $id) : null;
    }
    try {
        if (!empty($d['pk']) && count($d['pk']) > 1) {
            $parts = explode('|', $id, count($d['pk']));
            $w = [];
            $args = [];
            foreach ($d['pk'] as $i => $c) {
                $w[] = litoral_tab_cast($c) . ' = ?';
                $args[] = $parts[$i] ?? '';
            }
            $st = $pdo->prepare('SELECT TOP 1 * FROM ' . $d['table'] . ' WHERE ' . implode(' AND ', $w));
            $st->execute($args);
        } else {
            $st = $pdo->prepare('SELECT TOP 1 * FROM ' . $d['table'] . ' WHERE ' . litoral_tab_cast($d['codeCol']) . ' = ?');
            $st->execute([$id]);
        }
        $r = $st->fetch();
        return $r ? litoral_cat_map_row($d, $r) : null;
    } catch (Throwable $e) {
        return null;
    }
}

function litoral_pv_list(PDO $pdo)
{
    $items = [];
    $nombres = [];
    try {
        if (litoral_tab_exists($pdo, 'PuntosVenta')) {
            foreach ($pdo->query('SELECT ' . litoral_tab_cast('pto_cod') . ' AS codigo, RTRIM(ISNULL(pto_nombre,\'\')) AS nombre FROM PuntosVenta') as $r) {
                $nombres[litoral_tab_str($r['codigo'])] = litoral_tab_str($r['nombre']);
            }
        }
        if (function_exists('litoral_overlay_bag')) {
            foreach (litoral_overlay_bag('pv') as $cod => $row) {
                $nom = is_array($row) ? (string)($row['nombre'] ?? '') : (string)$row;
                if ($nom !== '') {
                    $nombres[(string)$cod] = $nom;
                }
            }
        }
    } catch (Throwable $e) {
        $nombres = [];
    }
    try {
        foreach ($pdo->query('SELECT DISTINCT ' . litoral_tab_cast('tal_PVta') . ' AS codigo FROM Talonarios ORDER BY 1') as $r) {
            $cod = litoral_tab_str($r['codigo']);
            $nom = $nombres[$cod] ?? '';
            $items[] = [
                'codigo' => $cod,
                'nombre' => $nom !== '' ? $nom : ('Punto de venta ' . $cod),
                'extra' => $nom,
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $items;
}

function litoral_tarj_ficha(PDO $pdo, $id)
{
    $id = litoral_tab_int($id);
    if ($id === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT TOP 1 tar_cod, tar_desc, especial FROM ttarjetas WHERE ' . litoral_tab_cast('tar_cod') . ' = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $planes = [];
    try {
        $sp = $pdo->prepare('SELECT id, tar_cod, cuotas, interes, limite_dto_porc, limite_dto_mon FROM tarj_planes WHERE ' . litoral_tab_cast('tar_cod') . ' = ? ORDER BY cuotas, id');
        $sp->execute([$id]);
        foreach ($sp->fetchAll() as $p) {
            $planes[] = [
                'id' => litoral_tab_int($p['id'] ?? ''),
                'cuotas' => litoral_tab_int($p['cuotas'] ?? ''),
                'interes' => litoral_tab_dec($p['interes'] ?? '', 2),
                'lim_porc' => litoral_tab_dec($p['limite_dto_porc'] ?? '', 2),
                'lim_mon' => litoral_tab_dec($p['limite_dto_mon'] ?? '', 2),
            ];
        }
    } catch (Throwable $e) {
        $planes = [];
    }
    return [
        'mCod' => litoral_tab_int($r['tar_cod']),
        'mNom' => litoral_tab_str($r['tar_desc']),
        'mEsp' => litoral_tab_bit($r['especial'] ?? 0),
        'planes' => $planes,
        '_id' => litoral_tab_int($r['tar_cod']),
    ];
}

function litoral_tal_ficha(PDO $pdo, $id)
{
    $id = trim((string)$id);
    $parts = explode('|', $id, 2);
    if (count($parts) < 2) {
        return null;
    }
    $st = $pdo->prepare('SELECT TOP 1 * FROM Talonarios WHERE ' . litoral_tab_cast('suc_cod') . ' = ? AND ' . litoral_tab_cast('tal_Cod') . ' = ?');
    $st->execute([$parts[0], $parts[1]]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    return [
        'mSuc' => litoral_tab_int($r['suc_cod'] ?? ''),
        'mCod' => litoral_tab_str($r['tal_Cod'] ?? ''),
        'mNom' => litoral_tab_str($r['tal_Desc'] ?? ''),
        'mLet' => litoral_tab_str($r['tal_Letra'] ?? ''),
        'mPv' => litoral_tab_str($r['tal_PVta'] ?? ''),
        'mDes' => litoral_tab_str($r['tal_DesdeNro'] ?? ''),
        'mHas' => litoral_tab_str($r['tal_HastaNro'] ?? ''),
        'mAct' => litoral_tab_str($r['tal_ActualNro'] ?? ''),
        'mEmp' => litoral_tab_bit($r['tal_DatosEmpresa'] ?? 0),
        'mFis' => litoral_tab_bit($r['tal_Fiscal'] ?? 0),
        'mCaj' => litoral_tab_str($r['tal_caja'] ?? ''),
        'mAbr' => litoral_tab_str($r['tal_abrev'] ?? ''),
        'mAfi' => litoral_tab_str($r['cod_tipo_afip'] ?? ''),
        '_id' => litoral_tab_int($r['suc_cod'] ?? '') . '|' . litoral_tab_str($r['tal_Cod'] ?? ''),
    ];
}

function litoral_usu_ficha(PDO $pdo, $id)
{
    $id = litoral_tab_int($id);
    if ($id === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT TOP 1 * FROM UsuCab WHERE ' . litoral_tab_cast('usu_Id') . ' = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $pvs = [];
    foreach (litoral_pv_list($pdo) as $pv) {
        $pvs[] = $pv['codigo'];
    }
    $emp = '0001';
    try {
        $e = $pdo->query('SELECT TOP 1 emp_codigo FROM Empresa')->fetch();
        if ($e) {
            $emp = litoral_tab_str($e['emp_codigo']);
        }
    } catch (Throwable $ex) {
        $emp = '0001';
    }
    $todos = false;
    $picked = [];
    if (function_exists('litoral_overlay_bag')) {
        $ov = litoral_overlay_bag('usu_pv')[$id] ?? null;
        if (is_array($ov)) {
            $todos = !empty($ov['todos']);
            $picked = is_array($ov['pvs'] ?? null) ? $ov['pvs'] : [];
            if ((string)($ov['emp'] ?? '') !== '') {
                $emp = (string)$ov['emp'];
            }
        }
    }
    return [
        'mCod' => litoral_tab_int($r['usu_Id']),
        'mNom' => litoral_tab_str($r['usu_nombre'] ?? ''),
        'mPerf' => litoral_tab_int($r['perfil_id'] ?? ''),
        'mTope' => litoral_tab_dec($r['usu_monto_tope'] ?? '', 2),
        'mVen' => litoral_tab_int($r['ven_cod'] ?? ''),
        'mPend' => litoral_tab_bit($r['ver_pendientes'] ?? 0),
        'mClave' => '',
        'mEmp' => $emp,
        'mTodos' => $todos,
        'mPvs' => $picked,
        '_id' => litoral_tab_int($r['usu_Id']),
        'pvs_disp' => $pvs,
    ];
}

function litoral_tab_ajax($itemId)
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $cats = litoral_cat_defs();
    if ($itemId === 'conceptos' && function_exists('litoral_cj_ensure')) {
        litoral_cj_ensure($pdo);
    }
    if ($itemId === 'no-gravado') {
        litoral_nograv_ensure($pdo);
    }

    if ($itemId === 'tarjetas') {
        if ($ajax === 'buscar') {
            $q = trim((string)($_GET['q'] ?? ''));
            $items = [];
            $sql = 'SELECT TOP 40 tar_cod, tar_desc FROM ttarjetas';
            $args = [];
            if ($q !== '') {
                $sql .= ' WHERE tar_desc LIKE ? OR ' . litoral_tab_cast('tar_cod') . ' LIKE ?';
                $args = ['%' . $q . '%', '%' . $q . '%'];
            }
            $sql .= ' ORDER BY tar_cod';
            $st = $pdo->prepare($sql);
            $st->execute($args);
            foreach ($st->fetchAll() as $r) {
                $items[] = [
                    'codigo' => litoral_tab_int($r['tar_cod']),
                    'nombre' => litoral_tab_str($r['tar_desc']),
                    'extra' => '',
                ];
            }
            litoral_json(['ok' => true, 'items' => $items]);
        }
        if ($ajax === 'ficha') {
            $row = litoral_tarj_ficha($pdo, (string)($_GET['id'] ?? ''));
            if (!$row) {
                litoral_json(['ok' => false, 'error' => 'No se encontró la tarjeta.']);
            }
            litoral_json(['ok' => true, 'row' => $row]);
        }
        if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $body = litoral_body();
            litoral_grabar_try(static function () use ($pdo, $body) {
                litoral_tarj_grabar($pdo, array_merge($body['values'] ?? [], ['planes' => $body['planes'] ?? []]), !empty($body['alta']));
            });
        }
    }

    if ($itemId === 'talonarios') {
        if ($ajax === 'buscar') {
            $q = trim((string)($_GET['q'] ?? ''));
            $sql = 'SELECT TOP 300 suc_cod, tal_Cod, tal_Desc, tal_Letra, tal_PVta, cod_tipo_afip, tal_DesdeNro, tal_HastaNro, tal_ActualNro, tal_Fiscal FROM Talonarios';
            $args = [];
            if ($q !== '') {
                $sql .= ' WHERE tal_Desc LIKE ? OR ' . litoral_tab_cast('tal_Cod') . ' LIKE ? OR ' . litoral_tab_cast('tal_PVta') . ' LIKE ? OR tal_Letra LIKE ?';
                $like = '%' . $q . '%';
                $args = [$like, $like, $like, $like];
            }
            $sql .= ' ORDER BY suc_cod, tal_Cod';
            $st = $pdo->prepare($sql);
            $st->execute($args);
            $items = [];
            foreach ($st->fetchAll() as $r) {
                $cod = litoral_tab_int($r['suc_cod']) . '|' . litoral_tab_str($r['tal_Cod']);
                $items[] = [
                    'codigo' => $cod,
                    'nombre' => litoral_tab_str($r['tal_Desc']),
                    'extra' => litoral_tab_str($r['tal_Letra']) . ' · PV ' . litoral_tab_str($r['tal_PVta']),
                    'cols' => [
                        litoral_tab_int($r['suc_cod']),
                        litoral_tab_str($r['tal_Cod']),
                        litoral_tab_str($r['tal_Desc']),
                        litoral_tab_str($r['tal_Letra']),
                        litoral_tab_str($r['tal_PVta']),
                        litoral_tab_str($r['cod_tipo_afip']),
                        litoral_tab_str($r['tal_DesdeNro']),
                        litoral_tab_str($r['tal_HastaNro']),
                        litoral_tab_str($r['tal_ActualNro']),
                        litoral_tab_bit($r['tal_Fiscal'] ?? 0) ? 'Sí' : 'No',
                    ],
                ];
            }
            litoral_json(['ok' => true, 'items' => $items]);
        }
        if ($ajax === 'ficha') {
            $row = litoral_tal_ficha($pdo, (string)($_GET['id'] ?? ''));
            if (!$row) {
                litoral_json(['ok' => false, 'error' => 'No se encontró el talonario.']);
            }
            litoral_json(['ok' => true, 'row' => $row]);
        }
        if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $body = litoral_body();
            litoral_grabar_try(static function () use ($pdo, $body) {
                litoral_tal_grabar($pdo, $body['values'] ?? [], !empty($body['alta']));
            });
        }
    }

    if ($itemId === 'usuarios') {
        if ($ajax === 'buscar') {
            $q = trim((string)($_GET['q'] ?? ''));
            $sql = 'SELECT TOP 40 usu_Id, usu_nombre FROM UsuCab';
            $args = [];
            if ($q !== '') {
                $sql .= ' WHERE usu_nombre LIKE ? OR ' . litoral_tab_cast('usu_Id') . ' LIKE ?';
                $args = ['%' . $q . '%', '%' . $q . '%'];
            }
            $sql .= ' ORDER BY usu_nombre';
            $st = $pdo->prepare($sql);
            $st->execute($args);
            $items = [];
            foreach ($st->fetchAll() as $r) {
                $items[] = [
                    'codigo' => litoral_tab_int($r['usu_Id']),
                    'nombre' => litoral_tab_str($r['usu_nombre']),
                    'extra' => '',
                ];
            }
            litoral_json(['ok' => true, 'items' => $items]);
        }
        if ($ajax === 'ficha') {
            $row = litoral_usu_ficha($pdo, (string)($_GET['id'] ?? ''));
            if (!$row) {
                litoral_json(['ok' => false, 'error' => 'No se encontró el usuario.']);
            }
            litoral_json(['ok' => true, 'row' => $row]);
        }
        if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $body = litoral_body();
            litoral_grabar_try(static function () use ($pdo, $body) {
                litoral_usu_grabar($pdo, $body['values'] ?? [], !empty($body['alta']));
            });
        }
    }

    if ($itemId === 'puntos-venta') {
        if ($ajax === 'buscar') {
            $q = trim((string)($_GET['q'] ?? ''));
            $items = [];
            foreach (litoral_pv_list($pdo) as $it) {
                if ($q === '' || stripos($it['codigo'] . ' ' . $it['nombre'], $q) !== false) {
                    $items[] = $it;
                }
            }
            litoral_json(['ok' => true, 'items' => array_slice($items, 0, 40)]);
        }
        if ($ajax === 'ficha') {
            $id = trim((string)($_GET['id'] ?? ''));
            foreach (litoral_pv_list($pdo) as $it) {
                if ($it['codigo'] === $id) {
                    litoral_json(['ok' => true, 'row' => [
                        'mCod' => $it['codigo'],
                        'mNom' => $it['nombre'],
                        '_id' => $it['codigo'],
                    ]]);
                }
            }
            litoral_json(['ok' => false, 'error' => 'No se encontró el punto de venta.']);
        }
    }

    if (isset($cats[$itemId])) {
        $d = $cats[$itemId];
        if ($ajax === 'prox') {
            $n = 1;
            try {
                $col = litoral_ident($d['codeCol']);
                $tbl = litoral_ident($d['table']);
                $st = $pdo->query('SELECT ISNULL(MAX(TRY_CAST(' . $col . ' AS int)), 0) + 1 FROM ' . $tbl);
                $n = (int)$st->fetchColumn();
            } catch (Throwable $e) {
                $n = 1;
            }
            if ($n < 1) {
                $n = 1;
            }
            litoral_json(['ok' => true, 'codigo' => (string)$n]);
        }
        if ($ajax === 'buscar') {
            litoral_json(['ok' => true, 'items' => litoral_cat_buscar($pdo, $d, (string)($_GET['q'] ?? ''))]);
        }
        if ($ajax === 'ficha') {
            $row = litoral_cat_ficha($pdo, $d, (string)($_GET['id'] ?? ''));
            if (!$row) {
                litoral_json(['ok' => false, 'error' => 'No se encontró el registro.']);
            }
            litoral_json(['ok' => true, 'row' => $row]);
        }
        if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (($d['kind'] ?? '') === 'pv') {
                $body = litoral_body();
                litoral_grabar_try(static function () use ($body) {
                    litoral_pv_grabar($body['values'] ?? []);
                });
            }
            $body = litoral_body();
            litoral_grabar_try(static function () use ($pdo, $d, $body) {
                litoral_cat_grabar($pdo, $d, $body['values'] ?? [], !empty($body['baja']), !empty($body['alta']));
            });
        }
    }

    if ($ajax === 'grabar' && $itemId === 'dolar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_dolar_grabar($pdo, $body['values'] ?? []);
        });
    }
    if ($ajax === 'grabar' && $itemId === 'tasas-interes' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_tasas_grabar($pdo, $body['values'] ?? []);
        });
    }
    if ($ajax === 'grabar' && $itemId === 'imp-arca' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($body) {
            litoral_arca_grabar($body['values'] ?? []);
        });
    }

    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_tab_field(array $f, array $cats)
{
    $id = $f['id'];
    $w = $f['w'] ?? 'w4';
    $req = !empty($f['req']);
    $type = $f['type'] ?? 'text';
    if ($type === 'check') {
        echo '<div class="' . $w . ' chk-end"><label class="check"><input type="checkbox" id="' . $id . '"> ' . coscal_h($f['label']) . '</label></div>';
        return;
    }
    if ($type === 'select') {
        $items = $cats[$f['itemsKey'] ?? ''] ?? [];
        litoral_cli_select($id, $f['label'], $w, $items, $req);
        return;
    }
    if ($type === 'password') {
        echo '<div class="' . $w . '">';
        litoral_cli_lbl($id, $f['label'], $req);
        echo '<input id="' . $id . '" type="password" autocomplete="new-password" maxlength="' . (int)($f['max'] ?? 40) . '"></div>';
        return;
    }
    $ph = $f['ph'] ?? '';
    $max = (int)($f['max'] ?? 0);
    echo '<div class="' . $w . '">';
    litoral_cli_lbl($id, $f['label'], $req);
    echo '<input id="' . $id . '" type="text"';
    if ($type === 'num') {
        echo ' inputmode="numeric" class="cli-num" autocomplete="off"';
    } elseif ($type === 'dec') {
        echo ' inputmode="decimal" class="cli-dec" autocomplete="off"';
    }
    if ($max > 0) {
        echo ' maxlength="' . $max . '"';
    }
    if (!empty($f['pad'])) {
        echo ' data-pad="' . (int)$f['pad'] . '"';
    }
    if ($ph !== '') {
        echo ' placeholder="' . coscal_h($ph) . '"';
    }
    echo '></div>';
}

function litoral_tab_actions($borrar = 'Inhabilitar')
{
    echo '<div id="tabErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled>' . coscal_h($borrar) . '</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div>';
}

function litoral_tab_shell_open($hint, $searchLabel, $showSearch, $ph = 'Código o nombre…', array $gridCols = [])
{
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">' . $hint . '</p>';
    if ($showSearch) {
        echo '<div class="panel search-panel">';
        echo '<label for="qTab">' . coscal_h($searchLabel) . '</label>';
        echo '<div class="live-search">';
        echo '<input id="qTab" type="text" autocomplete="off" maxlength="80" placeholder="' . coscal_h($ph) . ($gridCols ? ' Filtra la lista' : ' Enter lista todo') . '">';
        echo '<div id="suggestTab" class="suggest" hidden></div>';
        echo '</div>';
        if ($gridCols) {
            echo '<p class="tab-grid-sel" id="gridSel">Ninguno seleccionado · hacé clic en una fila para verla y poder modificarla.</p>';
            echo '<div class="cat-scroll tab-grid"><table class="cat-det" id="gridTab"><thead><tr>';
            foreach ($gridCols as $c) {
                echo '<th>' . coscal_h($c) . '</th>';
            }
            echo '</tr></thead><tbody><tr><td colspan="' . count($gridCols) . '">Cargando…</td></tr></tbody></table></div>';
        }
        echo '</div>';
    } else {
        echo '<input type="hidden" id="qTab"><div id="suggestTab" hidden></div>';
    }
    echo '<section class="abm-ficha" id="fichaTab">';
    echo '<p class="socio-modo" id="lblModoTab">Modo: Solo lectura</p>';
    echo '<p class="abm-hint abm-req-hint"><span class="req">*</span> obligatorio · el resto se puede dejar vacío, pero no a medias</p>';
}

function litoral_tab_shell_close(array $cfg)
{
    echo '</section></div>';
    echo '<script>window.LIT_TAB = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    litoral_tab_js();
}

function litoral_sim_tab($itemId)
{
    if ($itemId === 'tarjetas') {
        litoral_sim_tarjetas();
        return;
    }
    if ($itemId === 'talonarios') {
        litoral_sim_talonarios();
        return;
    }
    if ($itemId === 'usuarios') {
        litoral_sim_usuarios();
        return;
    }
    if ($itemId === 'dolar') {
        litoral_sim_dolar();
        return;
    }
    if ($itemId === 'tasas-interes') {
        litoral_sim_param_tasas();
        return;
    }
    if ($itemId === 'imp-arca') {
        litoral_sim_param_arca();
        return;
    }
    $defs = litoral_cat_defs();
    if (!isset($defs[$itemId])) {
        litoral_sim_soon($itemId);
        return;
    }
    if ($itemId === 'no-gravado' && ($pdo = litoral_db())) {
        litoral_nograv_ensure($pdo);
    }
    litoral_sim_catalog($itemId, $defs[$itemId]);
}

function litoral_sim_catalog($itemId, array $d)
{
    $pdo = litoral_db();
    $need = $d['need'] ?? [];
    $cats = litoral_tab_cats($pdo, $need);
    $fields = [];
    foreach (litoral_cat_fields($d) as $f) {
        $fields[] = [
            'id' => $f['id'],
            'type' => $f['type'] ?? 'text',
            'req' => !empty($f['req']),
            'max' => (int)($f['max'] ?? 0),
            'label' => $f['label'],
        ];
    }
    $art = $d['art'] ?? 'un';
    $hint = $d['hint'] ?? ('Buscá ' . $art . ' ' . $d['noun'] . ' o presioná Agregar.');
    litoral_tab_shell_open($hint, $d['label'], true);
    foreach ($d['sections'] as $sec) {
        litoral_cli_sec_open($sec['title']);
        foreach ($sec['fields'] as $f) {
            litoral_tab_field($f, $cats);
        }
        litoral_cli_sec_close();
    }
    litoral_tab_actions($d['borrarLabel'] ?? 'Inhabilitar');
    litoral_tab_shell_close([
        'item' => $itemId,
        'kind' => $d['kind'] ?? 'cat',
        'noun' => $d['noun'],
        'label' => $d['label'],
        'listEmpty' => !empty($d['listEmpty']),
        'minq' => (int)($d['minq'] ?? 0),
        'fields' => $fields,
        'lockCod' => false,
        'noBorrar' => empty($d['hardDelete']) && empty($d['optional'])
            && !array_intersect(array_merge(array_column(litoral_cat_fields($d), 'col'), array_keys($d['defaults'] ?? [])), LITORAL_CAT_FLAGS),
        'nextCod' => !empty($d['nextCod']),
        'hardDelete' => !empty($d['hardDelete']),
        'protect' => array_values($d['protect'] ?? []),
        'clearOnGrabar' => true,
    ]);
}

function litoral_sim_tarjetas()
{
    litoral_tab_shell_open('Los planes van adentro de cada tarjeta.', 'Tarjeta', true);
    litoral_cli_sec_open('Tarjeta');
    litoral_tab_field(['id' => 'mCod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 6], []);
    litoral_tab_field(['id' => 'mNom', 'label' => 'Nombre', 'type' => 'text', 'w' => 'w8', 'req' => true, 'max' => 40], []);
    litoral_tab_field(['id' => 'mEsp', 'label' => 'Especial', 'type' => 'check', 'w' => 'w2'], []);
    litoral_cli_sec_close();
    echo '<fieldset class="abm-sec"><legend>Planes</legend>';
    echo '<div class="cat-scroll"><table class="cat-det" id="tblPlanes"><thead><tr><th>Cuotas</th><th>% Interés</th><th>Tope dto %</th><th>Tope dto $</th><th></th></tr></thead><tbody></tbody></table></div>';
    echo '<div class="form-actions" style="margin-top:10px"><button type="button" class="btn secondary" id="btnAddPlan" disabled>Agregar plan</button></div>';
    echo '</fieldset>';
    litoral_tab_actions();
    litoral_tab_shell_close([
        'item' => 'tarjetas',
        'kind' => 'tarj',
        'noun' => 'tarjeta',
        'label' => 'Tarjeta',
        'listEmpty' => true,
        'minq' => 0,
        'fields' => [
            ['id' => 'mCod', 'type' => 'num', 'req' => true, 'max' => 6, 'label' => 'Código'],
            ['id' => 'mNom', 'type' => 'text', 'req' => true, 'max' => 40, 'label' => 'Nombre'],
            ['id' => 'mEsp', 'type' => 'check', 'req' => false, 'label' => 'Especial'],
        ],
    ]);
}

function litoral_sim_talonarios()
{
    $pdo = litoral_db();
    $cats = litoral_tab_cats($pdo, ['sucursales', 'pvs']);
    litoral_tab_shell_open('Elegí un talonario de la lista o filtrá por descripción, letra o punto de venta.', 'Talonario', true, 'Descripción, código, PV…',
        ['Suc.', 'Código', 'Descripción', 'Letra', 'PV', 'Tipo AFIP', 'Desde', 'Hasta', 'Actual', 'Fiscal']);
    litoral_cli_sec_open('Identificación');
    litoral_tab_field(['id' => 'mSuc', 'label' => 'Sucursal', 'type' => 'select', 'w' => 'w4', 'req' => true, 'itemsKey' => 'sucursales'], $cats);
    litoral_tab_field(['id' => 'mCod', 'label' => 'Código', 'type' => 'text', 'w' => 'w3', 'req' => true, 'max' => 12], []);
    litoral_tab_field(['id' => 'mNom', 'label' => 'Descripción', 'type' => 'text', 'w' => 'w5', 'req' => true, 'max' => 40], []);
    litoral_tab_field(['id' => 'mLet', 'label' => 'Letra', 'type' => 'text', 'w' => 'w2', 'req' => true, 'max' => 2], []);
    litoral_tab_field(['id' => 'mPv', 'label' => 'Punto de venta', 'type' => 'select', 'w' => 'w3', 'req' => true, 'itemsKey' => 'pvs'], $cats);
    litoral_tab_field(['id' => 'mAbr', 'label' => 'Abreviatura', 'type' => 'text', 'w' => 'w3', 'max' => 8], []);
    litoral_tab_field(['id' => 'mAfi', 'label' => 'Tipo AFIP', 'type' => 'text', 'w' => 'w2', 'max' => 4], []);
    litoral_tab_field(['id' => 'mCaj', 'label' => 'Caja', 'type' => 'text', 'w' => 'w2', 'max' => 6], []);
    litoral_cli_sec_close();
    litoral_cli_sec_open('Numeración');
    litoral_tab_field(['id' => 'mDes', 'label' => 'Desde', 'type' => 'num', 'w' => 'w4', 'req' => true, 'max' => 8], []);
    litoral_tab_field(['id' => 'mHas', 'label' => 'Hasta', 'type' => 'num', 'w' => 'w4', 'req' => true, 'max' => 8], []);
    litoral_tab_field(['id' => 'mAct', 'label' => 'Actual', 'type' => 'num', 'w' => 'w4', 'req' => true, 'max' => 8], []);
    litoral_cli_sec_close();
    litoral_cli_sec_open('Opciones');
    litoral_tab_field(['id' => 'mEmp', 'label' => 'Imprime datos empresa', 'type' => 'check', 'w' => 'w4'], []);
    litoral_tab_field(['id' => 'mFis', 'label' => 'Fiscal / electrónico', 'type' => 'check', 'w' => 'w4'], []);
    litoral_cli_sec_close();
    litoral_tab_actions();
    litoral_tab_shell_close([
        'item' => 'talonarios',
        'kind' => 'tal',
        'grid' => true,
        'noun' => 'talonario',
        'label' => 'Talonario',
        'listEmpty' => true,
        'minq' => 0,
        'fields' => [
            ['id' => 'mSuc', 'type' => 'select', 'req' => true, 'label' => 'Sucursal'],
            ['id' => 'mCod', 'type' => 'text', 'req' => true, 'max' => 12, 'label' => 'Código'],
            ['id' => 'mNom', 'type' => 'text', 'req' => true, 'max' => 40, 'label' => 'Descripción'],
            ['id' => 'mLet', 'type' => 'text', 'req' => true, 'max' => 2, 'label' => 'Letra'],
            ['id' => 'mPv', 'type' => 'select', 'req' => true, 'label' => 'Punto de venta'],
            ['id' => 'mDes', 'type' => 'num', 'req' => true, 'max' => 8, 'label' => 'Desde'],
            ['id' => 'mHas', 'type' => 'num', 'req' => true, 'max' => 8, 'label' => 'Hasta'],
            ['id' => 'mAct', 'type' => 'num', 'req' => true, 'max' => 8, 'label' => 'Actual'],
        ],
    ]);
}

function litoral_sim_usuarios()
{
    $pdo = litoral_db();
    $cats = litoral_tab_cats($pdo, ['perfiles', 'empresas', 'pvs', 'vendedores']);
    litoral_tab_shell_open('Usuario y clave con los que se entra a Litoral. El perfil define qué módulos ve: se tildan en Tablas › Perfiles (el perfil 1, Administrador, ve todo).', 'Usuario', true);
    litoral_cli_sec_open('Usuario');
    litoral_tab_field(['id' => 'mCod', 'label' => 'Código', 'type' => 'num', 'w' => 'w2', 'req' => true, 'max' => 8], []);
    litoral_tab_field(['id' => 'mNom', 'label' => 'Usuario', 'type' => 'text', 'w' => 'w4', 'req' => true, 'max' => 30], []);
    litoral_tab_field(['id' => 'mClave', 'label' => 'Clave', 'type' => 'password', 'w' => 'w3', 'max' => 30, 'ph' => 'Vacía = no cambia'], []);
    litoral_tab_field(['id' => 'mVen', 'label' => 'Vendedor', 'type' => 'select', 'w' => 'w3', 'itemsKey' => 'vendedores'], $cats);
    litoral_tab_field(['id' => 'mTope', 'label' => 'Tope de descuento', 'type' => 'dec', 'w' => 'w3'], []);
    litoral_tab_field(['id' => 'mPend', 'label' => 'Ver pendientes', 'type' => 'check', 'w' => 'w3'], []);
    litoral_cli_sec_close();
    litoral_cli_sec_open('Empresa y puntos de venta');
    litoral_tab_field(['id' => 'mEmp', 'label' => 'Empresa', 'type' => 'select', 'w' => 'w5', 'req' => true, 'itemsKey' => 'empresas'], $cats);
    litoral_tab_field(['id' => 'mPerf', 'label' => 'Perfil en esa empresa', 'type' => 'select', 'w' => 'w5', 'req' => true, 'itemsKey' => 'perfiles'], $cats);
    litoral_tab_field(['id' => 'mTodos', 'label' => 'Todos los puntos de venta', 'type' => 'check', 'w' => 'w2'], []);
    echo '<div class="w12"><span class="mini-lbl">Puntos de venta de la empresa</span><div class="pv-checks" id="pvBox">';
    foreach ($cats['pvs'] as $pv) {
        $cid = 'pv_' . preg_replace('/\W+/', '', $pv['id']);
        echo '<label class="check"><input type="checkbox" class="pv-chk" data-pv="' . coscal_h($pv['id']) . '" id="' . coscal_h($cid) . '"> ' . coscal_h($pv['id']) . '</label>';
    }
    if (!$cats['pvs']) {
        echo '<span class="abm-hint">No hay puntos de venta en Talonarios.</span>';
    }
    echo '</div></div>';
    litoral_cli_sec_close();
    litoral_tab_actions();
    $pvIds = array_map(static function ($x) {
        return $x['id'];
    }, $cats['pvs']);
    litoral_tab_shell_close([
        'item' => 'usuarios',
        'kind' => 'usu',
        'noun' => 'usuario',
        'label' => 'Usuario',
        'listEmpty' => true,
        'minq' => 0,
        'pvs' => $pvIds,
        'fields' => [
            ['id' => 'mCod', 'type' => 'num', 'req' => true, 'max' => 8, 'label' => 'Código'],
            ['id' => 'mNom', 'type' => 'text', 'req' => true, 'max' => 30, 'label' => 'Usuario'],
            ['id' => 'mClave', 'type' => 'password', 'req' => false, 'max' => 30, 'label' => 'Clave'],
            ['id' => 'mEmp', 'type' => 'select', 'req' => true, 'label' => 'Empresa'],
            ['id' => 'mPerf', 'type' => 'select', 'req' => true, 'label' => 'Perfil'],
            ['id' => 'mTope', 'type' => 'dec', 'req' => false, 'label' => 'Tope'],
            ['id' => 'mPend', 'type' => 'check', 'req' => false, 'label' => 'Pendientes'],
            ['id' => 'mTodos', 'type' => 'check', 'req' => false, 'label' => 'Todos'],
        ],
    ]);
}

function litoral_sim_dolar()
{
    $pdo = litoral_db();
    $hist = [];
    if ($pdo) {
        try {
            foreach ($pdo->query('SELECT TOP 20 dol_cot, fecha FROM cotizacion ORDER BY fecha DESC') as $r) {
                $fec = $r['fecha'];
                if ($fec instanceof DateTimeInterface) {
                    $fec = $fec->format('d/m/Y H:i');
                } else {
                    $t = strtotime((string)$fec);
                    $fec = $t ? date('d/m/Y H:i', $t) : litoral_tab_str($fec);
                }
                $hist[] = [
                    'valor' => litoral_tab_dec($r['dol_cot'] ?? '', 2),
                    'fecha' => $fec,
                ];
            }
        } catch (Throwable $e) {
            $hist = [];
        }
    }
    $last = $hist[0]['valor'] ?? '';
    litoral_tab_shell_open('La base guarda solo valor y fecha (sin código de moneda).', 'Cotización', false);
    echo '<fieldset class="abm-sec"><legend>Historial</legend><div class="cat-scroll"><table class="cat-det" id="tblHist"><thead><tr><th>Fecha</th><th>Cotización</th></tr></thead><tbody>';
    foreach ($hist as $h) {
        echo '<tr><td>' . coscal_h($h['fecha']) . '</td><td>' . coscal_h($h['valor']) . '</td></tr>';
    }
    if (!$hist) {
        echo '<tr><td colspan="2">Sin cotizaciones en la base.</td></tr>';
    }
    echo '</tbody></table></div></fieldset>';
    litoral_cli_sec_open('Nueva cotización');
    litoral_tab_field(['id' => 'mCod', 'label' => 'Valor', 'type' => 'dec', 'w' => 'w4', 'req' => true, 'ph' => '0.00'], []);
    echo '<input type="hidden" id="mNom">';
    litoral_cli_sec_close();
    litoral_tab_actions();
    litoral_tab_shell_close([
        'item' => 'dolar',
        'kind' => 'param',
        'noun' => 'cotización',
        'label' => 'Cotización dólar',
        'listEmpty' => false,
        'noSearch' => true,
        'noBorrar' => true,
        'preload' => $last !== '' ? ['mCod' => $last, 'mNom' => $last] : null,
        'fields' => [
            ['id' => 'mCod', 'type' => 'dec', 'req' => true, 'label' => 'Valor'],
        ],
    ]);
}

function litoral_sim_param_tasas()
{
    $pdo = litoral_db();
    $row = null;
    if ($pdo) {
        try {
            $r = $pdo->query('SELECT TOP 1 empr, tasa_int, tasa_fin FROM tas_int')->fetch();
            if ($r) {
                $row = [
                    'mCod' => litoral_tab_str($r['empr'] ?? '0001'),
                    'mNom' => litoral_tab_dec($r['tasa_int'] ?? '', 3),
                    'mFin' => litoral_tab_dec($r['tasa_fin'] ?? '', 3),
                ];
            }
        } catch (Throwable $e) {
            $row = null;
        }
    }
    litoral_tab_shell_open('Un registro por empresa (tas_int). No se agrega un segundo.', 'Tasas', false);
    litoral_cli_sec_open('Tasas');
    litoral_tab_field(['id' => 'mCod', 'label' => 'Empresa', 'type' => 'text', 'w' => 'w3', 'req' => true, 'max' => 8], []);
    litoral_tab_field(['id' => 'mNom', 'label' => '% Interés punitorio', 'type' => 'dec', 'w' => 'w4', 'req' => true], []);
    litoral_tab_field(['id' => 'mFin', 'label' => '% Interés financiero', 'type' => 'dec', 'w' => 'w5', 'req' => true], []);
    litoral_cli_sec_close();
    litoral_tab_actions();
    litoral_tab_shell_close([
        'item' => 'tasas-interes',
        'kind' => 'param',
        'noun' => 'tasa',
        'label' => 'Tasas de interés',
        'noSearch' => true,
        'noBorrar' => true,
        'lockCod' => true,
        'preload' => $row,
        'exists' => $row !== null,
        'fields' => [
            ['id' => 'mCod', 'type' => 'text', 'req' => true, 'max' => 8, 'label' => 'Empresa'],
            ['id' => 'mNom', 'type' => 'dec', 'req' => true, 'label' => 'Interés punitorio'],
            ['id' => 'mFin', 'type' => 'dec', 'req' => true, 'label' => 'Interés financiero'],
        ],
    ]);
}

function litoral_sim_param_arca()
{
    $preload = null;
    if (function_exists('litoral_overlay_bag')) {
        $p = litoral_overlay_bag('param')['imp-arca'] ?? null;
        if (is_array($p) && (string)($p['mCod'] ?? '') !== '') {
            $preload = ['mCod' => (string)$p['mCod'], 'mNom' => (string)$p['mCod']];
        }
    }
    litoral_tab_shell_open('En la base no hay tabla propia: el mínimo real vive en cada régimen. El valor general se guarda acá (archivo local).', 'Importe', false);
    litoral_cli_sec_open('Parámetro');
    litoral_tab_field(['id' => 'mCod', 'label' => 'Importe mínimo ARCA', 'type' => 'dec', 'w' => 'w6', 'req' => true, 'ph' => '0.00'], []);
    echo '<input type="hidden" id="mNom">';
    litoral_cli_sec_close();
    litoral_tab_actions();
    litoral_tab_shell_close([
        'item' => 'imp-arca',
        'kind' => 'param',
        'noun' => 'importe mínimo',
        'label' => 'Imp. mínimo ARCA',
        'noSearch' => true,
        'noBorrar' => true,
        'preload' => $preload,
        'exists' => $preload !== null,
        'fields' => [
            ['id' => 'mCod', 'type' => 'dec', 'req' => true, 'label' => 'Importe mínimo ARCA'],
        ],
    ]);
}

function litoral_tab_js()
{
    echo <<<'JS'
<script>
(function () {
  var cfg = window.LIT_TAB || {};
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2200);
  }
  function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function setVal(id, v) {
    var n = el(id);
    if (!n) return;
    if (n.type === 'checkbox') n.checked = !!v;
    else n.value = v == null ? '' : String(v);
  }
  function val(id) {
    var n = el(id);
    if (!n) return '';
    if (n.type === 'checkbox') return n.checked;
    return String(n.value || '').trim();
  }
  function digitsOnly(inp) {
    if (!inp || inp.type === 'hidden' || inp.type === 'checkbox') return;
    inp.addEventListener('keydown', function (ev) {
      if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
      var allow = ['Backspace','Delete','Tab','Escape','Enter','ArrowLeft','ArrowRight','Home','End'];
      if (allow.indexOf(ev.key) !== -1) return;
      if (!/^\d$/.test(ev.key)) ev.preventDefault();
    });
    inp.addEventListener('input', function () {
      var v = (inp.value || '').replace(/\D+/g, '');
      if (inp.maxLength > 0) v = v.slice(0, inp.maxLength);
      if (inp.value !== v) inp.value = v;
    });
  }
  function decOnly(inp) {
    if (!inp) return;
    inp.addEventListener('input', function () {
      var v = String(inp.value || '').replace(',', '.').replace(/[^0-9.]/g, '');
      var p = v.split('.');
      if (p.length > 2) v = p[0] + '.' + p.slice(1).join('');
      if (inp.value !== v) inp.value = v;
    });
  }
  var msgs = [];
  var bad = [];
  function clearErr() {
    var box = el('tabErr');
    if (box) { box.hidden = true; box.innerHTML = ''; }
    document.querySelectorAll('#fichaTab .is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
  }
  function fail(id, msg) {
    var n = el(id);
    if (n) { n.classList.add('is-bad'); bad.push(n); }
    msgs.push(msg);
  }
  function validar() {
    msgs = []; bad = []; clearErr();
    (cfg.fields || []).forEach(function (f) {
      var v = val(f.id);
      if (f.type === 'check') return;
      if (f.req && (v === '' || v === false)) fail(f.id, f.label + ' es obligatorio.');
      if (v === '' || v === false) return;
      if (f.type === 'num' && !/^\d+$/.test(String(v))) fail(f.id, f.label + ' solo admite números.');
      if (f.type === 'dec') {
        var n = Number(String(v).replace(',', '.'));
        if (isNaN(n) || n < 0) fail(f.id, f.label + ' tiene que ser un número válido.');
      }
      if (f.id === 'mClave' && String(v).length && String(v).length < 3) fail(f.id, 'La clave, si se carga, lleva al menos 3 caracteres.');
    });
    if (cfg.kind === 'tarj') {
      document.querySelectorAll('#tblPlanes tbody tr').forEach(function (tr, i) {
        var c = (tr.querySelector('[data-k=cuotas]') || {}).value || '';
        var it = (tr.querySelector('[data-k=interes]') || {}).value || '';
        if (c && !/^\d+$/.test(c)) fail('', 'Plan ' + (i + 1) + ': cuotas numéricas.');
        if (it && isNaN(Number(String(it).replace(',', '.')))) fail('', 'Plan ' + (i + 1) + ': interés numérico.');
      });
    }
    if (cfg.kind === 'usu' && !val('mTodos')) {
      var any = false;
      document.querySelectorAll('.pv-chk').forEach(function (c) { if (c.checked) any = true; });
      if (!any) msgs.push('Marcá al menos un punto de venta, o “Todos los puntos de venta”.');
    }
    var box = el('tabErr');
    if (msgs.length) {
      box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
      box.hidden = false;
      if (bad[0]) {
        var fs = bad[0].closest('fieldset');
        if (fs && fs.scrollIntoView) fs.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        bad[0].focus();
      }
      say('Hay campos incompletos o mal cargados.');
      return false;
    }
    return true;
  }
  function planRow(p) {
    p = p || {};
    return '<tr><td><input data-k="cuotas" class="cli-num" value="' + esc(p.cuotas || '') + '" maxlength="3"></td>'
      + '<td><input data-k="interes" class="cli-dec" value="' + esc(p.interes || '') + '"></td>'
      + '<td><input data-k="lim_porc" class="cli-dec" value="' + esc(p.lim_porc || '') + '"></td>'
      + '<td><input data-k="lim_mon" class="cli-dec" value="' + esc(p.lim_mon || '') + '"></td>'
      + '<td><button type="button" class="btn ghost btnDelPlan">Quitar</button></td></tr>';
  }
  function setPlanes(rows, edit) {
    var tb = document.querySelector('#tblPlanes tbody');
    if (!tb) return;
    tb.innerHTML = (rows || []).map(planRow).join('') || '';
    tb.querySelectorAll('input').forEach(function (n) { n.disabled = !edit; });
    tb.querySelectorAll('.btnDelPlan').forEach(function (n) { n.disabled = !edit; });
  }
  function setPvs(list, todos, edit) {
    list = list || [];
    document.querySelectorAll('.pv-chk').forEach(function (c) {
      c.checked = !!todos || list.indexOf(c.getAttribute('data-pv')) !== -1;
      c.disabled = !edit || !!todos;
    });
    var t = el('mTodos');
    if (t) t.disabled = !edit;
  }
  function fill(d) {
    clearErr();
    (cfg.fields || []).forEach(function (f) {
      if (f.type === 'check') setVal(f.id, !!d[f.id]);
      else setVal(f.id, d[f.id] == null ? '' : d[f.id]);
    });
    ['mFin','mLet','mPv','mAbr','mAfi','mCaj','mDes','mHas','mAct','mSuc','mVen','mEmp','mPerf','mEsp','mFis','mEmp'].forEach(function (id) {
      if (d[id] !== undefined && !cfg.fields.some(function (f) { return f.id === id; })) setVal(id, d[id]);
    });
    if (d.mEmp !== undefined) setVal('mEmp', d.mEmp);
    if (d.mFis !== undefined) setVal('mFis', d.mFis);
    if (d.mEsp !== undefined) setVal('mEsp', d.mEsp);
    if (cfg.kind === 'tarj') setPlanes(d.planes || [], false);
    if (cfg.kind === 'usu') setPvs(d.mPvs || [], !!d.mTodos, false);
  }
  function limpiar() {
    clearErr();
    document.querySelectorAll('#fichaTab input[type="text"], #fichaTab input[type="password"], #fichaTab input.cli-num, #fichaTab input.cli-dec').forEach(function (n) { n.value = ''; });
    document.querySelectorAll('#fichaTab select').forEach(function (n) { n.selectedIndex = 0; });
    document.querySelectorAll('#fichaTab input[type="checkbox"]').forEach(function (n) { n.checked = false; });
    if (cfg.kind === 'tarj') setPlanes([], true);
    if (cfg.kind === 'usu') setPvs([], false, true);
  }
  function setFichaEdit(on) {
    document.querySelectorAll('#fichaTab input, #fichaTab select, #fichaTab textarea').forEach(function (n) {
      if (n.id === 'qTab') return;
      if ((n.id === 'mCod' || (cfg.kind === 'tal' && n.id === 'mSuc') || (cfg.item === 'regimenes' && n.id === 'mArt')) && (modo === 'edicion' || (cfg.lockCod && modo === 'consulta')) && cfg.kind !== 'param') {
        n.disabled = true;
        return;
      }
      n.disabled = !on;
    });
    var add = el('btnAddPlan');
    if (add) add.disabled = !on;
    if (cfg.kind === 'tarj') {
      document.querySelectorAll('#tblPlanes input, #tblPlanes .btnDelPlan').forEach(function (n) { n.disabled = !on; });
    }
    if (cfg.kind === 'usu') setPvs(pickedPvs(), val('mTodos'), on);
  }
  function pickedPvs() {
    var out = [];
    document.querySelectorAll('.pv-chk:checked').forEach(function (c) { out.push(c.getAttribute('data-pv')); });
    return out;
  }
  var modo = 'idle';
  function setModo(m) {
    modo = m;
    var on = {
      idle:     { g: false, a: true,  mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' },
      alta:     { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Alta' },
      consulta: { g: false, a: true,  mo: true,  b: !cfg.noBorrar, c: true, edit: false, lbl: 'Modo: Consulta' },
      edicion:  { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Edición' }
    }[m] || { g: false, a: true, mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' };
    if (cfg.kind === 'param' && cfg.exists) {
      on.a = false;
    }
    if (on.b && cfg.protect && cfg.protect.indexOf(String(val('mCod'))) !== -1) on.b = false;
    el('btnGrabar').disabled = !on.g;
    el('btnAgregar').disabled = !on.a;
    el('btnModificar').disabled = !on.mo;
    el('btnBorrar').disabled = !on.b;
    el('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    var extra = val('mCod');
    if (typeof extra === 'boolean') extra = '';
    el('lblModoTab').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  function jumpables() {
    return Array.prototype.filter.call(document.querySelectorAll('#fichaTab input, #fichaTab select'), function (n) {
      if (n.disabled || n.type === 'hidden' || n.type === 'checkbox' || n.id === 'qTab') return false;
      if (n.closest('[hidden]')) return false;
      var st = window.getComputedStyle(n);
      return st.display !== 'none' && st.visibility !== 'hidden';
    });
  }
  function nextField(n) {
    var list = jumpables();
    var i = list.indexOf(n);
    if (i < 0) return;
    if (i < list.length - 1) {
      list[i + 1].focus();
      if (list[i + 1].select) try { list[i + 1].select(); } catch (e) {}
      return;
    }
    var g = el('btnGrabar');
    if (g && !g.disabled) g.focus();
  }
  var q = el('qTab');
  var box = el('suggestTab');
  var t = null;
  var grid = cfg.grid ? el('gridTab') : null;
  var gridRows = [];
  var gridSelCod = '';
  function marcarGrid(cod) {
    gridSelCod = cod || '';
    if (!grid) return;
    grid.querySelectorAll('tbody tr[data-cod]').forEach(function (tr) {
      tr.classList.toggle('is-sel', tr.getAttribute('data-cod') === gridSelCod);
    });
    var it = gridRows.filter(function (r) { return r.codigo === gridSelCod; })[0];
    var lbl = el('gridSel');
    if (lbl) {
      lbl.classList.toggle('is-on', !!it);
      lbl.textContent = it
        ? 'Seleccionado: ' + it.cols[1] + ' · ' + it.nombre + ' (Suc. ' + it.cols[0] + ', PV ' + it.cols[4] + ') · usá Modificar para editarlo.'
        : 'Ninguno seleccionado · hacé clic en una fila para verla y poder modificarla.';
    }
  }
  function pintarGrid(items) {
    gridRows = items || [];
    var tb = grid.querySelector('tbody');
    var n = grid.querySelectorAll('thead th').length;
    tb.innerHTML = gridRows.length
      ? gridRows.map(function (it) {
          return '<tr data-cod="' + esc(it.codigo) + '">' + (it.cols || []).map(function (c) { return '<td>' + esc(c) + '</td>'; }).join('') + '</tr>';
        }).join('')
      : '<tr><td colspan="' + n + '">No hay talonarios que coincidan.</td></tr>';
    marcarGrid(gridSelCod);
  }
  if (grid) {
    grid.addEventListener('click', function (e) {
      var tr = e.target.closest('tr[data-cod]');
      if (!tr) return;
      if (modo === 'alta' || modo === 'edicion') { say('Terminá o cancelá la carga antes de elegir otro.'); return; }
      elegir(tr.getAttribute('data-cod'));
    });
  }
  function elegir(cod) {
    if (!cod) return;
    if (!grid && q && q.type !== 'hidden') q.value = String(cod).split('|')[0];
    if (box) box.hidden = true;
    marcarGrid(cod);
    fetch('dashboardLitoral.php?menu=tablas&item=' + encodeURIComponent(cfg.item) + '&ajax=ficha&id=' + encodeURIComponent(cod), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo abrir.'); return; }
        fill(d.row);
        setModo('consulta');
      })
      .catch(function () { say('Error al abrir.'); });
  }
  function buscar(v) {
    if (!box || cfg.noSearch) return;
    fetch('dashboardLitoral.php?menu=tablas&item=' + encodeURIComponent(cfg.item) + '&ajax=buscar&q=' + encodeURIComponent(v), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) return;
        if (grid) { pintarGrid(d.items); return; }
        if (!d.items.length) { box.hidden = true; box.innerHTML = ''; return; }
        box.innerHTML = d.items.map(function (it) {
          return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '"><strong>'
            + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
        }).join('');
        box.hidden = false;
      });
  }
  if (q && !cfg.noSearch) {
    q.addEventListener('input', function () {
      clearTimeout(t);
      var v = q.value.trim();
      if (grid) { t = setTimeout(function () { buscar(v); }, 220); return; }
      if (!v) { box.hidden = true; box.innerHTML = ''; return; }
      t = setTimeout(function () { buscar(v); }, 220);
    });
    q.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      var v = q.value.trim();
      if (grid) {
        if (gridRows.length === 1 && modo !== 'alta' && modo !== 'edicion') elegir(gridRows[0].codigo);
        else buscar(v);
        return;
      }
      if (!v) { buscar(''); return; }
      var first = box.querySelector('.suggest-item');
      if (first) elegir(first.getAttribute('data-cod'));
      else buscar(v);
    });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.suggest-item');
      if (b) elegir(b.getAttribute('data-cod'));
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('.live-search')) box.hidden = true;
    });
  }
  function collectFicha() {
    var values = {};
    document.querySelectorAll('#fichaTab input, #fichaTab select, #fichaTab textarea').forEach(function (n) {
      if (!n.id || n.id === 'qTab') return;
      if (n.type === 'checkbox') values[n.id] = !!n.checked;
      else values[n.id] = n.value;
    });
    if (cfg.kind === 'usu') values.mPvs = pickedPvs();
    return values;
  }
  function collectPlanes() {
    var out = [];
    document.querySelectorAll('#tblPlanes tbody tr').forEach(function (tr) {
      out.push({
        cuotas: (tr.querySelector('[data-k=cuotas]') || {}).value || '',
        interes: (tr.querySelector('[data-k=interes]') || {}).value || '',
        lim_porc: (tr.querySelector('[data-k=lim_porc]') || {}).value || '',
        lim_mon: (tr.querySelector('[data-k=lim_mon]') || {}).value || ''
      });
    });
    return out;
  }
  function postGrabar(extra, done) {
    extra = extra || {};
    var btn = el('btnGrabar');
    if (btn) btn.disabled = true;
    var body = { values: collectFicha(), baja: !!extra.baja, alta: modo === 'alta' };
    if (cfg.kind === 'tarj') body.planes = collectPlanes();
    fetch('dashboardLitoral.php?item=' + encodeURIComponent(cfg.item) + '&ajax=grabar', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('tabErr', d.error || 'No se pudo grabar.'); if (btn) btn.disabled = false; return; }
      say(d.msg || 'Grabado en la base.');
      if (done) done(d);
    }).catch(function () { say('No se pudo grabar.'); if (btn) btn.disabled = false; });
  }
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!validar()) return;
    postGrabar({}, function () {
      if (cfg.kind === 'param') {
        cfg.exists = true;
        cfg.preload = { mCod: val('mCod'), mNom: val('mNom'), mFin: val('mFin') };
        setModo('consulta');
        return;
      }
      cerrar();
    });
  });
  el('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    var n = el('mNom') || el('mCod');
    if (n) n.focus();
  });
  el('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!window.confirm((cfg.hardDelete ? '¿Eliminar ' : '¿Inhabilitar ') + (cfg.noun || 'el registro') + ' ' + val('mCod') + (val('mNom') ? ' · ' + val('mNom') : '') + '?'
      + (cfg.hardDelete ? '\nNo se puede deshacer.' : ''))) return;
    postGrabar({ baja: true }, cerrar);
  });
  function cerrar() {
    limpiar();
    if (q && q.type !== 'hidden') q.value = '';
    setModo('idle');
    if (grid) { marcarGrid(''); buscar(''); }
    if (q && q.type !== 'hidden') q.focus();
  }
  el('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiar();
    if (grid) marcarGrid('');
    else if (q && q.type !== 'hidden') q.value = '';
    setModo('alta');
    var c = el('mCod');
    if (cfg.nextCod) {
      fetch('dashboardLitoral.php?item=' + encodeURIComponent(cfg.item) + '&ajax=prox', { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (d && d.ok && d.codigo) setVal('mCod', d.codigo);
          if (el('mNom')) el('mNom').focus();
        })
        .catch(function () { if (c && !c.disabled) c.focus(); });
    } else if (c && !c.disabled) c.focus();
    say('Alta: cargá los datos. Solo Grabar y Cancelar quedan activos.');
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    if (cfg.kind === 'param' && cfg.preload) {
      fill(cfg.preload);
      setModo('consulta');
      return;
    }
    cerrar();
  });
  var addPlan = el('btnAddPlan');
  if (addPlan) {
    addPlan.addEventListener('click', function () {
      if (this.disabled) return;
      var tb = document.querySelector('#tblPlanes tbody');
      tb.insertAdjacentHTML('beforeend', planRow({}));
      tb.querySelectorAll('input').forEach(function (n) { n.disabled = false; });
    });
    document.getElementById('tblPlanes').addEventListener('click', function (e) {
      var b = e.target.closest('.btnDelPlan');
      if (!b || b.disabled) return;
      var tr = b.closest('tr');
      if (tr) tr.remove();
    });
  }
  var todos = el('mTodos');
  if (todos) {
    todos.addEventListener('change', function () {
      setPvs(pickedPvs(), todos.checked, true);
    });
  }
  document.querySelectorAll('#fichaTab input.cli-num').forEach(digitsOnly);
  document.querySelectorAll('#fichaTab input.cli-dec').forEach(decOnly);
  document.getElementById('fichaTab').addEventListener('keydown', function (ev) {
    if (ev.key !== 'Enter') return;
    var n = ev.target;
    if (!n || n.tagName === 'BUTTON') return;
    ev.preventDefault();
    nextField(n);
  });
  document.getElementById('fichaTab').addEventListener('change', function (ev) {
    var n = ev.target;
    if (n && n.tagName === 'SELECT' && n.value) nextField(n);
  });
  if (grid) buscar('');
  if (cfg.preload) {
    fill(cfg.preload);
    setModo('consulta');
  } else {
    setFichaEdit(false);
    setModo('idle');
    if (q && q.type !== 'hidden') q.focus();
  }
})();
</script>
JS;
}
