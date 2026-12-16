<?php
/**
 * Stock › Control de stock (toma de inventario).
 * Estados: PEND → CONTEO → AUTORIZAR → CERRADA | ANULADA
 * El stock solo cambia al autorizar. La APK cuenta sin ver el teórico (ciego).
 */

function litoral_inv_estados()
{
    return [
        'PEND' => 'Pendiente de conteo',
        'CONTEO' => 'En conteo',
        'AUTORIZAR' => 'Por autorizar',
        'CERRADA' => 'Cerrada',
        'ANULADA' => 'Anulada',
    ];
}

function litoral_inv_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    litoral_stm_ensure($pdo);
    if (!litoral_tab_exists($pdo, 'lit_inv_cab')) {
        $pdo->exec("CREATE TABLE lit_inv_cab (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_inv_cab PRIMARY KEY,
            suc_cod int NOT NULL,
            estado varchar(12) NOT NULL CONSTRAINT DF_lit_inv_cab_est DEFAULT 'PEND',
            nota varchar(200) NULL,
            filtro nvarchar(400) NULL,
            art_d varchar(40) NULL,
            art_h varchar(40) NULL,
            prv_d int NULL,
            prv_h int NULL,
            nodo varchar(20) NULL,
            solo_stock tinyint NOT NULL CONSTRAINT DF_lit_inv_cab_ss DEFAULT 0,
            fec_alta datetime NOT NULL CONSTRAINT DF_lit_inv_cab_fa DEFAULT GETDATE(),
            usu_alta varchar(30) NULL,
            fec_conteo datetime NULL,
            usu_conteo varchar(30) NULL,
            fec_cierre datetime NULL,
            usu_cierre varchar(30) NULL,
            fec_aut datetime NULL,
            usu_aut varchar(30) NULL,
            id_mov bigint NULL
        )");
        litoral_tab_exists($pdo, 'lit_inv_cab', true);
    }
    if (!litoral_tab_exists($pdo, 'lit_inv_det')) {
        $pdo->exec("CREATE TABLE lit_inv_det (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_inv_det PRIMARY KEY,
            id_inv int NOT NULL,
            art_cod varchar(40) NOT NULL,
            nombre varchar(100) NULL,
            barras varchar(40) NULL,
            stock_teo float NOT NULL CONSTRAINT DF_lit_inv_det_teo DEFAULT 0,
            stock_cont float NULL,
            contado tinyint NOT NULL CONSTRAINT DF_lit_inv_det_ok DEFAULT 0,
            fec_cont datetime NULL,
            usu_cont varchar(30) NULL,
            CONSTRAINT UQ_lit_inv_det UNIQUE (id_inv, art_cod)
        )");
        $pdo->exec('CREATE INDEX IX_lit_inv_det_inv ON lit_inv_det (id_inv)');
        litoral_tab_exists($pdo, 'lit_inv_det', true);
    }
    if (!litoral_tab_exists($pdo, 'lit_inv_token')) {
        $pdo->exec("CREATE TABLE lit_inv_token (
            token varchar(64) NOT NULL CONSTRAINT PK_lit_inv_token PRIMARY KEY,
            usuario varchar(30) NOT NULL,
            vence datetime NOT NULL,
            fec_alta datetime NOT NULL CONSTRAINT DF_lit_inv_token_fa DEFAULT GETDATE()
        )");
        litoral_tab_exists($pdo, 'lit_inv_token', true);
    }
    $ok = true;
}

function litoral_inv_filtro(array $f)
{
    $modo = litoral_tab_str($f['modo'] ?? 'art');
    if (!in_array($modo, ['art', 'prv', 'uno', 'cods'], true)) {
        $modo = 'art';
    }
    $artD = litoral_tab_str($f['artD'] ?? '');
    $artH = litoral_tab_str($f['artH'] ?? '');
    $prvD = litoral_tab_str($f['prvD'] ?? '');
    $prvH = litoral_tab_str($f['prvH'] ?? '');
    $cod = litoral_tab_str($f['cod'] ?? '');
    $codigos = [];
    if ($modo === 'cods') {
        $raw = $f['codigos'] ?? [];
        if (!is_array($raw)) {
            $raw = [];
        }
        foreach ($raw as $c) {
            $c = litoral_tab_str($c);
            if ($c !== '') {
                $codigos[$c] = $c;
            }
        }
        $codigos = array_values($codigos);
        $artD = $artH = $prvD = $prvH = '';
    } elseif ($modo === 'uno') {
        if ($cod !== '') {
            $artD = $artH = $cod;
        } elseif ($artD !== '' && $artH === '') {
            $artH = $artD;
        }
        $prvD = $prvH = '';
    } elseif ($modo === 'art') {
        $prvD = $prvH = '';
    } else {
        $artD = $artH = '';
    }
    return [
        'modo' => $modo,
        'suc' => (int)($f['suc'] ?? 1),
        'artD' => $artD,
        'artH' => $artH,
        'prvD' => $prvD,
        'prvH' => $prvH,
        'codigos' => $codigos,
        'nodo' => litoral_tab_str($f['nodo'] ?? ''),
        'soloStock' => !empty($f['soloStock']),
        'nota' => mb_substr(litoral_tab_str($f['nota'] ?? ''), 0, 200),
    ];
}

/** Buscador para suggest (sin kits ni series). Enter vacío lista los primeros. */
function litoral_inv_buscar(PDO $pdo, $q)
{
    $cod = 'LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))';
    $sql = 'SELECT TOP 40 ' . $cod . ' AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre,
            RTRIM(ISNULL(a.CodigoB,\'\')) AS barras
        FROM Articulos a
        WHERE ISNULL(a.Activo, \'S\') <> \'N\'
          AND ISNULL(a.Kit, \'N\') <> \'S\'
          AND NOT EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $cod . ')';
    $args = [];
    if (litoral_tab_exists($pdo, 'lit_art_serie')) {
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM lit_art_serie se WHERE se.art_cod = ' . $cod . ')';
    }
    $q = trim((string)$q);
    if ($q !== '') {
        $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(a.CodigoB,\'\') LIKE ?)';
        $like = '%' . $q . '%';
        $args = [$like, $like, $like];
    }
    $sql .= ' ORDER BY a.Descripcion, ' . $cod;
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $barras = litoral_tab_str($r['barras']);
        $items[] = [
            'codigo' => litoral_tab_str($r['codigo']),
            'nombre' => litoral_tab_str($r['nombre']),
            'extra' => $barras !== '' && $barras !== '0' ? $barras : '',
        ];
    }
    return $items;
}

/** Artículos candidatos (sin kits ni series). */
function litoral_inv_arts(PDO $pdo, array $f)
{
    $f = litoral_inv_filtro($f);
    if ($f['suc'] < 1) {
        throw new DomainException('Elegí la sucursal.');
    }
    $sucs = litoral_stm_sucursales($pdo);
    if (!isset($sucs[$f['suc']])) {
        throw new DomainException('La sucursal no existe.');
    }
    if ($f['modo'] === 'cods' && !$f['codigos']) {
        throw new DomainException('La lista de artículos está vacía.');
    }
    if ($f['modo'] === 'art' && $f['artD'] === '' && $f['artH'] === '') {
        throw new DomainException('Indicá desde y/o hasta artículo (código).');
    }
    if ($f['modo'] === 'prv' && $f['prvD'] === '' && $f['prvH'] === '') {
        throw new DomainException('Indicá desde y/o hasta proveedor.');
    }
    if ($f['modo'] === 'uno' && $f['artD'] === '') {
        throw new DomainException('Buscá y elegí un artículo de la lista.');
    }
    if ($f['modo'] === 'art' && $f['artD'] !== '' && $f['artH'] !== '' && strcasecmp($f['artD'], $f['artH']) > 0) {
        throw new DomainException('El artículo desde no puede ser mayor que el hasta.');
    }
    if ($f['modo'] === 'prv' && $f['prvD'] !== '' && $f['prvH'] !== '' && (int)$f['prvD'] > (int)$f['prvH']) {
        throw new DomainException('El proveedor desde no puede ser mayor que el hasta.');
    }
    $cod = 'LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))';
    $sql = 'SELECT ' . $cod . ' AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre,
            RTRIM(ISNULL(a.CodigoB,\'\')) AS barras, ISNULL(s.stock_actual, 0) AS stock
        FROM Articulos a
        LEFT JOIN stock_art s ON s.suc_cod = ? AND s.art_cod = ' . $cod . '
        WHERE ISNULL(a.Activo, \'S\') <> \'N\'
          AND ISNULL(a.Kit, \'N\') <> \'S\'
          AND NOT EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $cod . ')';
    $args = [$f['suc']];
    if (litoral_tab_exists($pdo, 'lit_art_serie')) {
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM lit_art_serie se WHERE se.art_cod = ' . $cod . ')';
    }
    if ($f['modo'] === 'cods') {
        $ph = implode(',', array_fill(0, count($f['codigos']), '?'));
        $sql .= ' AND ' . $cod . ' IN (' . $ph . ')';
        foreach ($f['codigos'] as $c) {
            $args[] = $c;
        }
    } elseif ($f['modo'] === 'uno') {
        $sql .= ' AND ' . $cod . ' = ?';
        $args[] = $f['artD'];
    } else {
        if ($f['artD'] !== '') {
            $sql .= ' AND ' . $cod . ' >= ?';
            $args[] = $f['artD'];
        }
        if ($f['artH'] !== '') {
            $sql .= ' AND ' . $cod . ' <= ?';
            $args[] = $f['artH'];
        }
        if ($f['prvD'] !== '') {
            $sql .= ' AND a.CodP >= ?';
            $args[] = (int)$f['prvD'];
        }
        if ($f['prvH'] !== '') {
            $sql .= ' AND a.CodP <= ?';
            $args[] = (int)$f['prvH'];
        }
    }
    if ($f['soloStock']) {
        $sql .= ' AND ISNULL(s.stock_actual, 0) <> 0';
    }
    $sql .= ' ORDER BY ' . $cod;
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $enNodo = $f['nodo'] !== '' ? litoral_stm_clasif_codigos($f['nodo']) : null;
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $c = litoral_tab_str($r['codigo']);
        if ($enNodo !== null && !isset($enNodo[$c])) {
            continue;
        }
        $barras = litoral_tab_str($r['barras']);
        if ($barras === '' || $barras === '0') {
            $barras = $c;
        }
        $out[] = [
            'codigo' => $c,
            'nombre' => litoral_tab_str($r['nombre']),
            'barras' => $barras,
            'stock' => round((float)$r['stock'], 4),
        ];
        if (count($out) >= 2000) {
            break;
        }
    }
    return $out;
}

function litoral_inv_filtro_txt(array $f, PDO $pdo)
{
    $f = litoral_inv_filtro($f);
    $t = [];
    $sucs = litoral_stm_sucursales($pdo);
    $t[] = 'Suc. ' . $f['suc'] . (isset($sucs[$f['suc']]) ? ' · ' . $sucs[$f['suc']] : '');
    if ($f['modo'] === 'cods') {
        $t[] = 'Lista de ' . count($f['codigos']) . ' artículo(s)';
    } elseif ($f['modo'] === 'uno' && $f['artD'] !== '') {
        $t[] = 'Art. ' . $f['artD'];
    } elseif ($f['artD'] !== '' || $f['artH'] !== '') {
        $t[] = 'Art. ' . ($f['artD'] !== '' ? $f['artD'] : '…') . ' a ' . ($f['artH'] !== '' ? $f['artH'] : '…');
    }
    if ($f['prvD'] !== '' || $f['prvH'] !== '') {
        $t[] = 'Prov. ' . ($f['prvD'] !== '' ? $f['prvD'] : '…') . ' a ' . ($f['prvH'] !== '' ? $f['prvH'] : '…');
    }
    if ($f['nodo'] !== '') {
        $t[] = 'Clasif. ' . $f['nodo'];
    }
    if ($f['soloStock']) {
        $t[] = 'Solo con stock ≠ 0';
    }
    if ($f['nota'] !== '') {
        $t[] = $f['nota'];
    }
    return implode(' · ', $t);
}

function litoral_inv_crear(PDO $pdo, array $f)
{
    $f = litoral_inv_filtro($f);
    $arts = litoral_inv_arts($pdo, $f);
    if (!$arts) {
        throw new DomainException('No hay artículos para ese filtro (se excluyen kits y los de serie).');
    }
    // No dos órdenes abiertas que se pisen el mismo artículo en la misma sucursal.
    $abiertos = $pdo->prepare("SELECT d.art_cod FROM lit_inv_det d
        INNER JOIN lit_inv_cab c ON c.id = d.id_inv
        WHERE c.suc_cod = ? AND c.estado IN ('PEND','CONTEO','AUTORIZAR')");
    $abiertos->execute([$f['suc']]);
    $enUso = array_flip($abiertos->fetchAll(PDO::FETCH_COLUMN));
    $chocan = [];
    foreach ($arts as $a) {
        if (isset($enUso[$a['codigo']])) {
            $chocan[] = $a['codigo'];
            if (count($chocan) >= 8) {
                break;
            }
        }
    }
    if ($chocan) {
        throw new DomainException('Ya hay una toma abierta con: ' . implode(', ', $chocan)
            . (count($chocan) >= 8 ? '…' : '') . '. Cerrala o anulala antes.');
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('INSERT INTO lit_inv_cab (suc_cod, estado, nota, filtro, art_d, art_h, prv_d, prv_h, nodo, solo_stock, usu_alta)
            OUTPUT INSERTED.id VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $f['suc'], 'PEND', $f['nota'] !== '' ? $f['nota'] : null, litoral_inv_filtro_txt($f, $pdo),
            $f['artD'] !== '' ? $f['artD'] : null, $f['artH'] !== '' ? $f['artH'] : null,
            $f['prvD'] !== '' ? (int)$f['prvD'] : null, $f['prvH'] !== '' ? (int)$f['prvH'] : null,
            $f['nodo'] !== '' ? $f['nodo'] : null, $f['soloStock'] ? 1 : 0, litoral_usuario(),
        ]);
        $id = (int)$st->fetchColumn();
        $st->closeCursor();
        $ins = $pdo->prepare('INSERT INTO lit_inv_det (id_inv, art_cod, nombre, barras, stock_teo) VALUES (?,?,?,?,?)');
        foreach ($arts as $a) {
            $ins->execute([$id, $a['codigo'], mb_substr($a['nombre'], 0, 100), mb_substr($a['barras'], 0, 40), $a['stock']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id, 'items' => count($arts), 'filtro' => litoral_inv_filtro_txt($f, $pdo)];
}

function litoral_inv_lista(PDO $pdo, array $f = [])
{
    $est = litoral_tab_str($f['estado'] ?? '');
    $sql = 'SELECT c.id, c.suc_cod, c.estado, RTRIM(ISNULL(c.filtro,\'\')) AS filtro, RTRIM(ISNULL(c.nota,\'\')) AS nota,
            c.fec_alta, RTRIM(ISNULL(c.usu_alta,\'\')) AS usu_alta,
            c.fec_cierre, RTRIM(ISNULL(c.usu_cierre,\'\')) AS usu_cierre,
            c.fec_aut, RTRIM(ISNULL(c.usu_aut,\'\')) AS usu_aut,
            (SELECT COUNT(*) FROM lit_inv_det d WHERE d.id_inv = c.id) AS tot,
            (SELECT COUNT(*) FROM lit_inv_det d WHERE d.id_inv = c.id AND d.contado = 1) AS ok
        FROM lit_inv_cab c WHERE 1=1';
    $args = [];
    if ($est !== '' && isset(litoral_inv_estados()[$est])) {
        $sql .= ' AND c.estado = ?';
        $args[] = $est;
    }
    if (isset($f['suc']) && (int)$f['suc'] > 0) {
        $sql .= ' AND c.suc_cod = ?';
        $args[] = (int)$f['suc'];
    }
    $sql .= ' ORDER BY c.id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $noms = litoral_inv_estados();
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            'suc' => (int)$r['suc_cod'],
            'estado' => litoral_tab_str($r['estado']),
            'estadoNom' => $noms[litoral_tab_str($r['estado'])] ?? $r['estado'],
            'filtro' => litoral_tab_str($r['filtro']),
            'nota' => litoral_tab_str($r['nota']),
            'fecha' => $r['fec_alta'] ? date('Y-m-d', strtotime($r['fec_alta'])) : '',
            'fecAlta' => $r['fec_alta'] ? date('d/m/Y H:i', strtotime($r['fec_alta'])) : '',
            'usuAlta' => litoral_tab_str($r['usu_alta']),
            'fecCierre' => $r['fec_cierre'] ? date('d/m/Y H:i', strtotime($r['fec_cierre'])) : '',
            'usuCierre' => litoral_tab_str($r['usu_cierre']),
            'fecAut' => $r['fec_aut'] ? date('d/m/Y H:i', strtotime($r['fec_aut'])) : '',
            'usuAut' => litoral_tab_str($r['usu_aut']),
            'tot' => (int)$r['tot'],
            'ok' => (int)$r['ok'],
        ];
    }
    return $out;
}

function litoral_inv_cab(PDO $pdo, $id, $lock = false)
{
    $st = $pdo->prepare('SELECT * FROM lit_inv_cab' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . ' WHERE id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

function litoral_inv_nro($id)
{
    return 'OC-' . str_pad((string)(int)$id, 5, '0', STR_PAD_LEFT);
}

/** Estados que entiende BarriosPOS. */
function litoral_inv_est_pos($interno)
{
    $m = [
        'PEND' => 'PENDIENTE',
        'CONTEO' => 'EN_CURSO',
        'AUTORIZAR' => 'CONTADA',
        'CERRADA' => 'AUTORIZADA',
        'ANULADA' => 'ANULADA',
    ];
    $k = litoral_tab_str($interno);
    return $m[$k] ?? $k;
}

function litoral_inv_dep_nom(PDO $pdo, $suc)
{
    $sucs = litoral_stm_sucursales($pdo);
    $suc = (int)$suc;
    return isset($sucs[$suc]) ? $sucs[$suc] : ('Suc. ' . $suc);
}

function litoral_inv_ficha(PDO $pdo, $id, $ciego = false)
{
    $c = litoral_inv_cab($pdo, $id);
    if (!$c) {
        throw new DomainException('La orden no existe.');
    }
    $st = $pdo->prepare('SELECT id, art_cod, nombre, barras, stock_teo, stock_cont, contado, fec_cont, usu_cont
        FROM lit_inv_det WHERE id_inv = ? ORDER BY art_cod');
    $st->execute([(int)$id]);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $teo = round((float)$r['stock_teo'], 4);
        $cont = $r['stock_cont'] === null ? null : round((float)$r['stock_cont'], 4);
        $row = [
            'id' => (int)$r['id'],
            'codigo' => litoral_tab_str($r['art_cod']),
            'nombre' => litoral_tab_str($r['nombre']),
            'barras' => litoral_tab_str($r['barras']),
            'contado' => (int)$r['contado'] === 1,
            'cant' => $cont,
            'fecCont' => $r['fec_cont'] ? date('d/m/Y H:i', strtotime($r['fec_cont'])) : '',
            'usuCont' => litoral_tab_str($r['usu_cont']),
        ];
        if (!$ciego) {
            $row['teo'] = $teo;
            $row['diff'] = $cont === null ? null : round($cont - $teo, 4);
        }
        $items[] = $row;
    }
    $noms = litoral_inv_estados();
    $est = litoral_tab_str($c['estado']);
    return [
        'id' => (int)$c['id'],
        'nro' => litoral_inv_nro($c['id']),
        'suc' => (int)$c['suc_cod'],
        'estado' => $est,
        'estadoNom' => $noms[$est] ?? $est,
        'estadoPos' => litoral_inv_est_pos($est),
        'filtro' => litoral_tab_str($c['filtro']),
        'nota' => litoral_tab_str($c['nota']),
        'fecAlta' => $c['fec_alta'] ? date('d/m/Y H:i', strtotime($c['fec_alta'])) : '',
        'usuAlta' => litoral_tab_str($c['usu_alta']),
        'fecCierre' => $c['fec_cierre'] ? date('d/m/Y H:i', strtotime($c['fec_cierre'])) : '',
        'usuCierre' => litoral_tab_str($c['usu_cierre']),
        'fecAut' => $c['fec_aut'] ? date('d/m/Y H:i', strtotime($c['fec_aut'])) : '',
        'usuAut' => litoral_tab_str($c['usu_aut']),
        'tot' => count($items),
        'ok' => count(array_filter($items, static function ($x) {
            return !empty($x['contado']);
        })),
        'items' => $items,
    ];
}

/** Listado para BarriosPOS (misma sesión web). */
function litoral_inv_lista_pos(PDO $pdo, array $f = [])
{
    $rows = litoral_inv_lista($pdo, $f);
    $out = [];
    foreach ($rows as $r) {
        $est = $r['estado'];
        // La app lista para trabajar: pendientes/en curso; también muestra contadas (espera aut.).
        if (!in_array($est, ['PEND', 'CONTEO', 'AUTORIZAR'], true)) {
            continue;
        }
        $out[] = [
            'id' => $r['id'],
            'nro' => litoral_inv_nro($r['id']),
            'fecha' => $r['fecha'] !== '' ? $r['fecha'] : date('Y-m-d'),
            'deposito' => litoral_inv_dep_nom($pdo, $r['suc']),
            'items' => $r['tot'],
            'contados' => $r['ok'],
            'estado' => litoral_inv_est_pos($est),
            'nota' => $r['nota'] !== '' ? $r['nota'] : $r['filtro'],
        ];
    }
    return $out;
}

/** Ficha POS: items con id de renglón, umed, sistema, codigos[]. */
function litoral_inv_ficha_pos(PDO $pdo, $id)
{
    $web = litoral_inv_ficha($pdo, $id, false);
    $c = litoral_inv_cab($pdo, $id);
    $items = [];
    foreach ($web['items'] as $x) {
        $cod = $x['codigo'];
        $barras = litoral_tab_str($x['barras']);
        $codigos = [$cod];
        if ($barras !== '' && strcasecmp($barras, $cod) !== 0) {
            $codigos[] = $barras;
        }
        $items[] = [
            'id' => (int)$x['id'],
            'codigo' => $cod,
            'nombre' => $x['nombre'],
            'umed' => litoral_stm_umed($pdo, $cod),
            'sistema' => isset($x['teo']) ? $x['teo'] : null,
            'contado' => !empty($x['contado']) ? $x['cant'] : null,
            'codigos' => $codigos,
            'serie' => false,
        ];
    }
    return [
        'orden' => [
            'id' => $web['id'],
            'nro' => $web['nro'],
            'deposito' => litoral_inv_dep_nom($pdo, $web['suc']),
            'estado' => litoral_inv_est_pos($web['estado']),
            'nota' => $web['nota'] !== '' ? $web['nota'] : $web['filtro'],
        ],
        'items' => $items,
    ];
}

function litoral_inv_buscar_codigo(PDO $pdo, $idInv, $q)
{
    $q = litoral_tab_str($q);
    if ($q === '') {
        throw new DomainException('Falta el código escaneado.');
    }
    $c = litoral_inv_cab($pdo, $idInv);
    if (!$c) {
        throw new DomainException('La orden no existe.');
    }
    $est = litoral_tab_str($c['estado']);
    if (!in_array($est, ['PEND', 'CONTEO'], true)) {
        throw new DomainException('Esa orden ya no admite conteo (' . litoral_inv_est_pos($est) . ').');
    }
    $st = $pdo->prepare('SELECT TOP 1 id, art_cod, nombre, barras FROM lit_inv_det
        WHERE id_inv = ? AND (art_cod = ? OR RTRIM(ISNULL(barras,\'\')) = ?)');
    $st->execute([(int)$idInv, $q, $q]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    return [
        'id' => (int)$r['id'],
        'codigo' => litoral_tab_str($r['art_cod']),
        'nombre' => litoral_tab_str($r['nombre']),
    ];
}

/**
 * Guardar conteo desde BarriosPOS.
 * $items: [{id: detId, contado: n}, ...]
 * $final false → EN_CURSO; true → todos contados → CONTADA (AUTORIZAR).
 */
function litoral_inv_guardar(PDO $pdo, $id, array $items, $final, $usuario)
{
    $usuario = mb_substr(litoral_tab_str($usuario), 0, 30);
    $final = (bool)$final;
    $pdo->beginTransaction();
    try {
        $c = litoral_inv_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('La orden no existe.');
        }
        $est = litoral_tab_str($c['estado']);
        if ($est === 'AUTORIZAR') {
            // Idempotente: ya CONTADA, no reabre.
            $st = $pdo->prepare('SELECT COUNT(*) tot, SUM(CASE WHEN contado = 1 THEN 1 ELSE 0 END) ok FROM lit_inv_det WHERE id_inv = ?');
            $st->execute([(int)$id]);
            $n = $st->fetch();
            $pdo->commit();
            return [
                'estado' => 'CONTADA',
                'contados' => (int)$n['ok'],
                'items' => (int)$n['tot'],
            ];
        }
        if ($est === 'CERRADA') {
            throw new DomainException('La orden ya está AUTORIZADA. No se puede volver a contar.');
        }
        if ($est === 'ANULADA') {
            throw new DomainException('La orden está ANULADA.');
        }
        if (!in_array($est, ['PEND', 'CONTEO'], true)) {
            throw new DomainException('La orden no admite conteo (' . litoral_inv_est_pos($est) . ').');
        }
        $up = $pdo->prepare('UPDATE lit_inv_det SET stock_cont = ?, contado = 1, fec_cont = GETDATE(), usu_cont = ?
            WHERE id_inv = ? AND id = ?');
        $n = 0;
        foreach ($items as $it) {
            $detId = (int)($it['id'] ?? 0);
            if ($detId < 1) {
                continue;
            }
            if (!array_key_exists('contado', $it) && !isset($it['cant']) && !isset($it['cantidad'])) {
                throw new DomainException('Falta la cantidad del ítem #' . $detId . '.');
            }
            $cant = (float)str_replace(',', '.', (string)($it['contado'] ?? $it['cant'] ?? $it['cantidad']));
            if ($cant < 0) {
                throw new DomainException('La cantidad del ítem #' . $detId . ' no puede ser negativa.');
            }
            $up->execute([round($cant, 4), $usuario, (int)$id, $detId]);
            if ($up->rowCount() > 0) {
                $n++;
            } else {
                throw new DomainException('El ítem #' . $detId . ' no pertenece a esta orden.');
            }
        }
        if ($n < 1 && !$final) {
            throw new DomainException('No hay cantidades para guardar.');
        }
        if ($final) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM lit_inv_det WHERE id_inv = ? AND contado = 0');
            $st->execute([(int)$id]);
            $faltan = (int)$st->fetchColumn();
            if ($faltan > 0) {
                throw new DomainException('Para cerrar el conteo faltan ' . $faltan . ' artículo(s) sin cantidad (0 vale).');
            }
            $pdo->prepare("UPDATE lit_inv_cab SET estado = 'AUTORIZAR', fec_conteo = GETDATE(), usu_conteo = ?,
                fec_cierre = GETDATE(), usu_cierre = ? WHERE id = ?")
                ->execute([$usuario, $usuario, (int)$id]);
            $estOut = 'CONTADA';
        } else {
            $pdo->prepare("UPDATE lit_inv_cab SET estado = 'CONTEO', fec_conteo = GETDATE(), usu_conteo = ? WHERE id = ?")
                ->execute([$usuario, (int)$id]);
            $estOut = 'EN_CURSO';
        }
        $st = $pdo->prepare('SELECT COUNT(*) tot, SUM(CASE WHEN contado = 1 THEN 1 ELSE 0 END) ok FROM lit_inv_det WHERE id_inv = ?');
        $st->execute([(int)$id]);
        $n = $st->fetch();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return [
        'estado' => $estOut,
        'contados' => (int)$n['ok'],
        'items' => (int)$n['tot'],
    ];
}

function litoral_inv_contar(PDO $pdo, $id, array $items, $usuario)
{
    $usuario = mb_substr(litoral_tab_str($usuario), 0, 30);
    if ($usuario === '') {
        throw new DomainException('Falta el usuario.');
    }
    $pdo->beginTransaction();
    try {
        $c = litoral_inv_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('La orden no existe.');
        }
        $est = litoral_tab_str($c['estado']);
        if (!in_array($est, ['PEND', 'CONTEO'], true)) {
            throw new DomainException('La orden no admite conteo (estado ' . $est . ').');
        }
        $up = $pdo->prepare('UPDATE lit_inv_det SET stock_cont = ?, contado = 1, fec_cont = GETDATE(), usu_cont = ?
            WHERE id_inv = ? AND art_cod = ?');
        $n = 0;
        foreach ($items as $it) {
            $cod = litoral_tab_str($it['codigo'] ?? $it['cod'] ?? '');
            if ($cod === '') {
                continue;
            }
            if (!isset($it['cant']) && !isset($it['cantidad'])) {
                throw new DomainException('Falta la cantidad de ' . $cod . '.');
            }
            $cant = (float)str_replace(',', '.', (string)($it['cant'] ?? $it['cantidad']));
            if ($cant < 0) {
                throw new DomainException('La cantidad de ' . $cod . ' no puede ser negativa.');
            }
            $up->execute([round($cant, 4), $usuario, (int)$id, $cod]);
            if ($up->rowCount() > 0) {
                $n++;
            }
        }
        if ($n && $est === 'PEND') {
            $pdo->prepare("UPDATE lit_inv_cab SET estado = 'CONTEO', fec_conteo = GETDATE(), usu_conteo = ? WHERE id = ?")
                ->execute([$usuario, (int)$id]);
        } elseif ($n) {
            $pdo->prepare('UPDATE lit_inv_cab SET fec_conteo = GETDATE(), usu_conteo = ? WHERE id = ?')
                ->execute([$usuario, (int)$id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['grabados' => $n];
}

function litoral_inv_cerrar(PDO $pdo, $id, $usuario)
{
    $usuario = mb_substr(litoral_tab_str($usuario), 0, 30);
    $pdo->beginTransaction();
    try {
        $c = litoral_inv_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('La orden no existe.');
        }
        $est = litoral_tab_str($c['estado']);
        if (!in_array($est, ['PEND', 'CONTEO'], true)) {
            throw new DomainException('Solo se cierra una toma en conteo.');
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM lit_inv_det WHERE id_inv = ? AND contado = 1');
        $st->execute([(int)$id]);
        $ok = (int)$st->fetchColumn();
        if ($ok < 1) {
            throw new DomainException('No hay ningún artículo contado. Contá al menos uno antes de cerrar.');
        }
        $pdo->prepare("UPDATE lit_inv_cab SET estado = 'AUTORIZAR', fec_cierre = GETDATE(), usu_cierre = ? WHERE id = ?")
            ->execute([$usuario, (int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return true;
}

function litoral_inv_anular(PDO $pdo, $id)
{
    $pdo->beginTransaction();
    try {
        $c = litoral_inv_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('La orden no existe.');
        }
        $est = litoral_tab_str($c['estado']);
        if ($est === 'CERRADA') {
            throw new DomainException('Una toma ya autorizada no se anula (el stock ya se ajustó).');
        }
        if ($est === 'ANULADA') {
            throw new DomainException('Ya está anulada.');
        }
        $pdo->prepare("UPDATE lit_inv_cab SET estado = 'ANULADA' WHERE id = ?")->execute([(int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return true;
}

function litoral_inv_autorizar(PDO $pdo, $id)
{
    $pdo->beginTransaction();
    try {
        $c = litoral_inv_cab($pdo, $id, true);
        if (!$c) {
            throw new DomainException('La orden no existe.');
        }
        if (litoral_tab_str($c['estado']) !== 'AUTORIZAR') {
            throw new DomainException('La orden no está pendiente de autorización.');
        }
        $suc = (int)$c['suc_cod'];
        $st = $pdo->prepare('SELECT art_cod, stock_cont FROM lit_inv_det WHERE id_inv = ? AND contado = 1');
        $st->execute([(int)$id]);
        $dets = $st->fetchAll();
        if (!$dets) {
            throw new DomainException('No hay ítems contados para ajustar.');
        }
        $delta = [];
        $ing = [];
        $egr = [];
        $usu = litoral_usuario();
        $fecha = date('Ymd');
        $nro = 'INV-' . str_pad((string)(int)$id, 8, '0', STR_PAD_LEFT);
        foreach ($dets as $d) {
            $cod = litoral_tab_str($d['art_cod']);
            $cont = round((float)$d['stock_cont'], 4);
            $act = litoral_stock_get($pdo, $cod, $suc, true);
            $actual = $act ? (float)$act['actual'] : 0.0;
            $dif = round($cont - $actual, 4);
            if (abs($dif) < 0.00005) {
                continue;
            }
            $key = $suc . '|' . $cod;
            $delta[$key] = ($delta[$key] ?? 0) + $dif;
            if ($dif > 0) {
                $ing[$cod] = ($ing[$cod] ?? 0) + $dif;
            } else {
                $egr[$cod] = ($egr[$cod] ?? 0) + (-$dif);
            }
        }
        $idMov = null;
        if ($delta) {
            litoral_stm_aplicar($pdo, $delta);
            // Kardex: un id_ingreso sintético en movim_cab si existe; si no, solo mov_stock.
            if (litoral_tab_exists($pdo, 'movim_cab')) {
                $ins = $pdo->prepare('INSERT INTO movim_cab (fecha, tal_Cod, tal_nro, suc_1, suc_2, tipo, autorizado)
                    OUTPUT INSERTED.id_ingreso VALUES (?, \'INV\', ?, ?, 0, 1, 0)');
                $ins->execute([$fecha, $nro, $suc]);
                $idMov = (int)$ins->fetchColumn();
                $ins->closeCursor();
                $mix = $ing;
                foreach ($egr as $cod => $cant) {
                    $mix[$cod] = ($mix[$cod] ?? 0) - $cant;
                }
                if ($mix) {
                    litoral_stm_det_ins($pdo, $idMov, $mix);
                }
            }
            $ks = $pdo->prepare('INSERT INTO mov_stock (suc_cod, art_cod, fecha, tal_Cod, tal_nro, nombre, pro_cod, ingresos, egresos,
                    umed, usuario, id_ingreso, id_egreso, cli_cod, ven_cod)
                VALUES (?, ?, ?, \'INV\', ?, \'Control de stock\', 0, ?, ?, ?, ?, ?, 0, 0, 0)');
            foreach ($ing as $cod => $cant) {
                $ks->execute([$suc, $cod, $fecha, $nro, $cant, 0, litoral_stm_umed($pdo, $cod), $usu, $idMov ?: 0]);
            }
            foreach ($egr as $cod => $cant) {
                $ks->execute([$suc, $cod, $fecha, $nro, 0, $cant, litoral_stm_umed($pdo, $cod), $usu, $idMov ?: 0]);
            }
        }
        $pdo->prepare("UPDATE lit_inv_cab SET estado = 'CERRADA', fec_aut = GETDATE(), usu_aut = ?, id_mov = ? WHERE id = ?")
            ->execute([$usu, $idMov, (int)$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return [
        'ajustes' => count($ing ?? []) + count($egr ?? []),
        'nro' => $nro ?? '',
    ];
}

/* ---------- tokens APK ---------- */

function litoral_inv_token_crear(PDO $pdo, $usuario)
{
    litoral_inv_ensure($pdo);
    $token = bin2hex(random_bytes(24));
    $pdo->prepare('DELETE FROM lit_inv_token WHERE usuario = ? OR vence < GETDATE()')->execute([litoral_tab_str($usuario)]);
    $pdo->prepare('INSERT INTO lit_inv_token (token, usuario, vence) VALUES (?, ?, DATEADD(day, 7, GETDATE()))')
        ->execute([$token, mb_substr(litoral_tab_str($usuario), 0, 30)]);
    return $token;
}

function litoral_inv_token_usu(PDO $pdo, $token)
{
    $token = litoral_tab_str($token);
    if ($token === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT RTRIM(usuario) FROM lit_inv_token WHERE token = ? AND vence >= GETDATE()');
    $st->execute([$token]);
    $u = $st->fetchColumn();
    return $u !== false ? litoral_tab_str($u) : null;
}

function litoral_inv_login_ok(PDO $pdo, $user, $pass)
{
    $st = $pdo->prepare('SELECT TOP 1 RTRIM(usu_nombre) AS u, RTRIM(ISNULL(usu_Clave,\'\')) AS c, ISNULL(activo,1) AS a
        FROM UsuCab WHERE RTRIM(usu_nombre) = ?');
    $st->execute([litoral_tab_str($user)]);
    $r = $st->fetch();
    if (!$r || !(int)$r['a']) {
        return false;
    }
    return hash_equals((string)$r['c'], (string)$pass);
}

function litoral_inv_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    try {
        litoral_inv_ensure($pdo);
        $post = $_SERVER['REQUEST_METHOD'] === 'POST';
        $body = $post ? litoral_body() : [];
        if ($ajax === 'sucursales') {
            $out = [];
            foreach (litoral_stm_sucursales($pdo) as $cod => $nom) {
                $out[] = ['cod' => $cod, 'nom' => $nom];
            }
            litoral_json(['ok' => true, 'items' => $out]);
        }
        if ($ajax === 'buscar') {
            litoral_json(['ok' => true, 'items' => litoral_inv_buscar($pdo, (string)($_GET['q'] ?? ''))]);
        }
        if ($ajax === 'previa' || $ajax === 'agregar') {
            $arts = litoral_inv_arts($pdo, $_GET);
            litoral_json([
                'ok' => true,
                'total' => count($arts),
                'filtro' => litoral_inv_filtro_txt($_GET, $pdo),
                'rows' => $arts,
                'muestra' => array_slice($arts, 0, 30),
            ]);
        }
        if ($ajax === 'crear' && $post) {
            $f = $body['f'] ?? $body;
            if (!empty($body['codigos']) && is_array($body['codigos'])) {
                $f['modo'] = 'cods';
                $f['codigos'] = $body['codigos'];
            }
            $r = litoral_inv_crear($pdo, $f);
            litoral_json(['ok' => true, 'msg' => 'Orden #' . $r['id'] . ' creada con ' . $r['items'] . ' artículo(s).', 'id' => $r['id']]);
        }
        if ($ajax === 'listar') {
            litoral_json(['ok' => true, 'rows' => litoral_inv_lista($pdo, $_GET)]);
        }
        /* —— BarriosPOS (misma sesión cookie; no mueve stock) —— */
        if ($ajax === 'lista') {
            litoral_json(['ok' => true, 'rows' => litoral_inv_lista_pos($pdo, $_GET)]);
        }
        if ($ajax === 'ficha') {
            $id = (int)($_GET['id'] ?? 0);
            $pos = litoral_inv_ficha_pos($pdo, $id);
            // Web usa `row`; la app usa `orden` + `items`.
            litoral_json([
                'ok' => true,
                'row' => litoral_inv_ficha($pdo, $id, false),
                'orden' => $pos['orden'],
                'items' => $pos['items'],
            ]);
        }
        if ($ajax === 'buscar-codigo') {
            $item = litoral_inv_buscar_codigo($pdo, (int)($_GET['orden'] ?? 0), (string)($_GET['q'] ?? ''));
            if (!$item) {
                litoral_json(['ok' => false, 'error' => 'Ese código no está en esta orden.']);
            }
            litoral_json(['ok' => true, 'item' => $item]);
        }
        if ($ajax === 'guardar' && $post) {
            $r = litoral_inv_guardar(
                $pdo,
                (int)($body['id'] ?? 0),
                is_array($body['items'] ?? null) ? $body['items'] : [],
                !empty($body['final']),
                litoral_usuario()
            );
            litoral_json(['ok' => true, 'estado' => $r['estado'], 'contados' => $r['contados'], 'items' => $r['items']]);
        }
        if ($ajax === 'anular' && $post) {
            litoral_inv_anular($pdo, (int)($body['id'] ?? 0));
            litoral_json(['ok' => true, 'msg' => 'Orden anulada.']);
        }
        if ($ajax === 'autorizar' && $post) {
            $r = litoral_inv_autorizar($pdo, (int)($body['id'] ?? 0));
            litoral_json(['ok' => true, 'msg' => 'Autorizada. Ajustes: ' . $r['ajustes'] . ($r['nro'] ? ' · ' . $r['nro'] : '') . '.']);
        }
        if ($ajax === 'cerrar' && $post) {
            litoral_inv_cerrar($pdo, (int)($body['id'] ?? 0), litoral_usuario());
            litoral_json(['ok' => true, 'msg' => 'Orden enviada a autorizar.']);
        }
        litoral_json(['ok' => false, 'error' => 'Pedido no reconocido.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('litoral_inv: ' . $e->getMessage());
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}

function litoral_sim_inventario()
{
    $pdo = litoral_db();
    $sucs = [];
    $prvs = [];
    if ($pdo) {
        litoral_inv_ensure($pdo);
        $sucs = litoral_stm_sucursales($pdo);
        $prvs = litoral_stm_proveedores($pdo);
    }
    $sucOpts = '';
    foreach ($sucs as $cod => $nom) {
        $sucOpts .= '<option value="' . (int)$cod . '">' . (int)$cod . ' · ' . coscal_h($nom) . '</option>';
    }
    $sucFilt = '<option value="0">Todas</option>' . $sucOpts;
    uksort($prvs, static function ($a, $b) {
        return (int)$a <=> (int)$b;
    });
    $prvOpts = '';
    foreach ($prvs as $cod => $nom) {
        $prvOpts .= '<option value="' . coscal_h($cod) . '">' . coscal_h($cod . ' · ' . $nom) . '</option>';
    }
    $claOpts = '<option value="">Todas</option>';
    foreach (litoral_stm_clasif_opciones() as $o) {
        $claOpts .= '<option value="' . coscal_h($o[0]) . '">' . coscal_h($o[1]) . '</option>';
    }
    $estOpts = '<option value="">Todas</option>';
    foreach (litoral_inv_estados() as $k => $n) {
        $estOpts .= '<option value="' . coscal_h($k) . '">' . coscal_h($n) . '</option>';
    }

    echo '<div class="cli-abm lit-inv">';
    echo '<p class="abm-hint">Armás la lista sumando de a poco (como en Etiquetas): un rango de artículos, un rango de proveedores o un artículo suelto. '
        . 'Cada <strong>Agregar a la lista</strong> acumula. Después <strong>Crear orden</strong>. El encargado cuenta en la APK; acá autorizás. '
        . 'Kits y artículos con serie quedan fuera. Lo no contado <strong>no</strong> se pone en cero.</p>';

    echo '<section class="abm-ficha" id="invNueva">';
    litoral_cli_sec_open('Agregar a la lista');
    echo '<div class="w3">';
    litoral_cli_lbl('iSuc', 'Sucursal', true);
    echo '<select id="iSuc">' . $sucOpts . '</select></div>';
    echo '<div class="w3"><label for="iCla">Clasificación (opcional)</label><select id="iCla">' . $claOpts . '</select></div>';
    echo '<div class="w3 chk-end"><label class="chk"><input type="checkbox" id="iSolo"> Solo con stock ≠ 0</label></div>';
    echo '<div class="w3"><label for="iNota">Nota de la orden</label><input id="iNota" type="text" maxlength="200" placeholder="Opcional"></div>';

    echo '<div class="w3"><label for="iModo">Filtrar por</label><select id="iModo">'
        . '<option value="art">Rango de artículos</option>'
        . '<option value="prv">Rango de proveedores</option>'
        . '<option value="uno">Un artículo</option>'
        . '</select></div>';

    echo '<div class="w3 live-search inv-m-art eti-art-ini"><label for="iArtD">Desde artículo</label>'
        . '<input id="iArtD" type="text" maxlength="40" autocomplete="off" placeholder="Código, descripción o barras…">'
        . '<div id="suggestArtD" class="suggest" hidden></div></div>';
    echo '<div class="w9 inv-m-art eti-nom-sel" id="iArtDNom" aria-live="polite"></div>';
    echo '<div class="w3 live-search inv-m-art eti-art-ini"><label for="iArtH">Hasta artículo</label>'
        . '<input id="iArtH" type="text" maxlength="40" autocomplete="off" placeholder="Código, descripción o barras…">'
        . '<div id="suggestArtH" class="suggest" hidden></div></div>';
    echo '<div class="w9 inv-m-art eti-nom-sel" id="iArtHNom" aria-live="polite"></div>';

    echo '<div class="w4 inv-m-prv" hidden><label for="iPrvD">Desde proveedor</label>'
        . '<select id="iPrvD"><option value="">(el primero)</option>' . $prvOpts . '</select></div>';
    echo '<div class="w4 inv-m-prv" hidden><label for="iPrvH">Hasta proveedor</label>'
        . '<select id="iPrvH"><option value="">(el último)</option>' . $prvOpts . '</select></div>';

    echo '<div class="w6 live-search inv-m-uno" hidden><label for="iUno">Artículo</label>'
        . '<input id="iUno" type="text" maxlength="80" autocomplete="off" placeholder="Código, descripción o barras…">'
        . '<input type="hidden" id="iUnoCod" value="">'
        . '<div id="suggestUno" class="suggest" hidden></div></div>';

    echo '<p class="abm-hint w12" id="iModoHint">Escribí y elegí de la lista. Podés dejar desde o hasta vacío.</p>';
    echo '<div class="form-actions w12">';
    echo '<button type="button" class="btn" id="btnAdd">Agregar a la lista</button>';
    echo '<button type="button" class="btn secondary" id="btnVaciar" disabled>Vaciar lista</button>';
    echo '<button type="button" class="btn" id="btnCrear" disabled>Crear orden</button>';
    echo '</div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="invSel" hidden>';
    litoral_cli_sec_open('Lista para la orden');
    echo '<p class="abm-hint w12" id="iListaTxt"></p>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblLista"><thead><tr>';
    echo '<th>Código</th><th>Artículo</th><th>Barras</th><th class="num">Stock teórico</th><th style="width:44px"></th>';
    echo '</tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="invLista">';
    litoral_cli_sec_open('Órdenes');
    echo '<div class="w3"><label for="lSuc">Sucursal</label><select id="lSuc">' . $sucFilt . '</select></div>';
    echo '<div class="w3"><label for="lEst">Estado</label><select id="lEst">' . $estOpts . '</select></div>';
    echo '<div class="w2 chk-end"><button type="button" class="btn secondary" id="btnListar">Actualizar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblOrd"><thead><tr>';
    echo '<th>#</th><th>Suc.</th><th>Estado</th><th>Filtro</th><th>Contados</th><th>Alta</th><th>Usuario</th>';
    echo '</tr></thead><tbody><tr><td colspan="7">Cargando…</td></tr></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="invFicha" hidden>';
    litoral_cli_sec_open('Detalle de la orden', 'invFichaTit');
    echo '<p class="abm-hint w12" id="fMeta"></p>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblFicha"><thead><tr>';
    echo '<th>Código</th><th>Artículo</th><th class="num">Teórico</th><th class="num">Contado</th><th class="num">Dif.</th><th>Estado</th>';
    echo '</tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="form-actions w12">';
    echo '<button type="button" class="btn secondary" id="btnVolver">Volver al listado</button>';
    echo '<button type="button" class="btn secondary" id="btnCerrar" hidden>Cerrar conteo</button>';
    echo '<button type="button" class="btn" id="btnAut" hidden>Autorizar ajustes</button>';
    echo '<button type="button" class="btn secondary" id="btnAnular" hidden>Anular orden</button>';
    echo '</div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<div id="invErr" class="cli-err" hidden></div>';
    echo '</div>';

    echo <<<'JS'
<script>
(function () {
  var BASE = 'dashboardLitoral.php?menu=stock&item=stock-control&ajax=';
  var toast = document.getElementById('toast');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast';
    toast.className = 'toast';
    document.body.appendChild(toast);
  }
  var timer, byCod = {}, ocupado = false, fichaId = 0, sucLista = '';
  function say(t) {
    toast.textContent = t;
    toast.classList.add('show');
    clearTimeout(timer);
    timer = setTimeout(function () { toast.classList.remove('show'); }, 3200);
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function corto(n) {
    if (n == null || n === '') return '—';
    var x = Math.round(Number(n) * 10000) / 10000;
    return String(x);
  }
  function err(m) {
    var n = el('invErr');
    if (!m) { n.hidden = true; n.textContent = ''; return; }
    n.hidden = false; n.textContent = m;
  }
  function getJ(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function postJ(ajax, body) {
    return fetch(BASE + ajax, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body || {})
    }).then(function (r) { return r.json(); });
  }
  function modo() { return val('iModo') || 'art'; }
  var hints = {
    art: 'Escribí y elegí de la lista. Podés dejar desde o hasta vacío. Después Agregar a la lista.',
    prv: 'Elegí desde y/o hasta proveedor y tocá Agregar. Se suma a lo que ya tengas.',
    uno: 'Escribí, elegí el artículo y tocá Agregar a la lista.'
  };
  function setArtNom(nomId, nom) {
    var n = el(nomId);
    if (!n) return;
    n.textContent = nom || '';
    n.title = nom || '';
  }
  function mostrarModo() {
    var m = modo();
    document.querySelectorAll('.inv-m-art').forEach(function (n) { n.hidden = m !== 'art'; });
    document.querySelectorAll('.inv-m-prv').forEach(function (n) { n.hidden = m !== 'prv'; });
    document.querySelectorAll('.inv-m-uno').forEach(function (n) { n.hidden = m !== 'uno'; });
    document.querySelectorAll('#invNueva .suggest').forEach(function (n) { n.hidden = true; n.innerHTML = ''; });
    if (m !== 'art') {
      setArtNom('iArtDNom', '');
      setArtNom('iArtHNom', '');
    }
    el('iModoHint').textContent = hints[m] || '';
  }
  function enfocar(n) {
    if (!n || n.disabled || n.offsetParent === null) return;
    n.focus();
    if (n.tagName === 'INPUT' && (n.type === 'text' || n.type === 'search' || !n.type)) {
      try { n.select(); } catch (e) {}
    }
  }
  function trasElegir(inp) {
    if (!inp) return;
    if (inp.id === 'iModo') {
      var m = modo();
      if (m === 'art') enfocar(el('iArtD'));
      else if (m === 'prv') enfocar(el('iPrvD'));
      else enfocar(el('iUno'));
      return;
    }
    if (inp.id === 'iArtD') { enfocar(el('iArtH')); return; }
    if (inp.id === 'iArtH' || inp.id === 'iUno' || inp.id === 'iPrvH') { enfocar(el('btnAdd')); return; }
    if (inp.id === 'iPrvD') { enfocar(el('iPrvH')); return; }
  }
  function filtro() {
    var m = modo();
    var f = {
      modo: m, suc: val('iSuc'), nodo: val('iCla'),
      soloStock: el('iSolo').checked ? 1 : 0, nota: val('iNota'),
      artD: '', artH: '', prvD: '', prvH: '', cod: ''
    };
    if (m === 'art') { f.artD = val('iArtD'); f.artH = val('iArtH'); }
    if (m === 'prv') { f.prvD = val('iPrvD'); f.prvH = val('iPrvH'); }
    if (m === 'uno') { f.cod = val('iUnoCod'); }
    return f;
  }
  function q(f) {
    return Object.keys(f).map(function (k) {
      return encodeURIComponent(k) + '=' + encodeURIComponent(f[k] == null ? '' : f[k]);
    }).join('&');
  }
  function refrescarBotones() {
    var n = Object.keys(byCod).length;
    el('btnCrear').disabled = n < 1;
    el('btnVaciar').disabled = n < 1;
    el('invSel').hidden = n < 1;
    el('iListaTxt').textContent = n ? (n + ' artículo(s) en la lista. Podés seguir agregando con otro filtro.') : '';
  }
  function pintarLista() {
    var tb = document.querySelector('#tblLista tbody');
    var keys = Object.keys(byCod).sort();
    if (!keys.length) {
      tb.innerHTML = '';
      refrescarBotones();
      return;
    }
    tb.innerHTML = keys.map(function (c) {
      var r = byCod[c];
      return '<tr data-cod="' + esc(c) + '"><td>' + esc(r.codigo) + '</td><td>' + esc(r.nombre)
        + '</td><td>' + esc(r.barras) + '</td><td class="num">' + corto(r.stock)
        + '</td><td><button type="button" class="btn secondary inv-del" title="Quitar">×</button></td></tr>';
    }).join('');
    refrescarBotones();
  }
  function mergeRows(nuevos) {
    var add = 0, skip = 0;
    (nuevos || []).forEach(function (r) {
      if (!r || !r.codigo) return;
      if (byCod[r.codigo]) { skip++; return; }
      byCod[r.codigo] = {
        codigo: r.codigo, nombre: r.nombre || '', barras: r.barras || r.codigo, stock: r.stock
      };
      add++;
    });
    return { add: add, skip: skip };
  }
  function vaciarLista() {
    byCod = {};
    sucLista = '';
    pintarLista();
  }

  var porTecla = false;
  el('iModo').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== 'Tab') porTecla = true;
  });
  el('iModo').addEventListener('change', function () {
    mostrarModo();
    if (!porTecla) setTimeout(function () { trasElegir(el('iModo')); }, 0);
    porTecla = false;
  });
  el('iSuc').addEventListener('change', function () {
    if (Object.keys(byCod).length && sucLista && sucLista !== val('iSuc')) {
      if (confirm('Cambió la sucursal: se vacía la lista armada (el teórico es por sucursal). ¿Seguir?')) {
        vaciarLista();
      } else {
        el('iSuc').value = sucLista;
      }
    }
  });
  ['iPrvD', 'iPrvH'].forEach(function (id) {
    var n = el(id), tecla = false;
    n.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== 'Tab') tecla = true;
      if (e.key === 'Enter') { e.preventDefault(); trasElegir(n); }
    });
    n.addEventListener('change', function () {
      if (!tecla) setTimeout(function () { trasElegir(n); }, 0);
      tecla = false;
    });
  });

  function wireSug(inpId, boxId, onPick) {
    var inp = el(inpId), box = el(boxId), t = null;
    function cerrar() { box.hidden = true; box.innerHTML = ''; }
    function pintar(items) {
      if (!items.length) {
        box.innerHTML = '<div class="suggest-empty">Sin coincidencias</div>';
        box.hidden = false;
        return;
      }
      box.innerHTML = items.map(function (it) {
        return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '" data-nom="' + esc(it.nombre) + '"><strong>'
          + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
      }).join('');
      box.hidden = false;
    }
    function pedir(forzar) {
      var qq = String(inp.value || '').trim();
      if (!qq && !forzar) { cerrar(); return; }
      fetch(BASE + 'buscar&q=' + encodeURIComponent(qq), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { cerrar(); return; }
          pintar(d.items || []);
        }).catch(function () { cerrar(); });
    }
    function elegir(cod, nom) {
      onPick(cod, nom);
      cerrar();
      trasElegir(inp);
    }
    inp.addEventListener('input', function () {
      clearTimeout(t);
      t = setTimeout(function () { pedir(false); }, 220);
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { cerrar(); return; }
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var first = box.querySelector('.suggest-item');
      if (first) {
        elegir(first.getAttribute('data-cod') || '', first.getAttribute('data-nom') || '');
        return;
      }
      pedir(true);
    });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.suggest-item');
      if (!b) return;
      elegir(b.getAttribute('data-cod') || '', b.getAttribute('data-nom') || '');
    });
    inp.addEventListener('focus', function () {
      if (String(inp.value || '').trim()) pedir(false);
    });
  }
  wireSug('iArtD', 'suggestArtD', function (cod, nom) {
    el('iArtD').value = cod;
    setArtNom('iArtDNom', nom);
  });
  wireSug('iArtH', 'suggestArtH', function (cod, nom) {
    el('iArtH').value = cod;
    setArtNom('iArtHNom', nom);
  });
  wireSug('iUno', 'suggestUno', function (cod, nom) {
    el('iUnoCod').value = cod;
    el('iUno').value = cod + ' · ' + nom;
  });
  el('iArtD').addEventListener('input', function () { setArtNom('iArtDNom', ''); });
  el('iArtH').addEventListener('input', function () { setArtNom('iArtHNom', ''); });
  el('iUno').addEventListener('input', function () { el('iUnoCod').value = ''; });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.live-search')) {
      document.querySelectorAll('#invNueva .suggest').forEach(function (n) { n.hidden = true; });
    }
  });
  mostrarModo();

  el('btnAdd').onclick = function () {
    if (ocupado) return;
    err('');
    var f = filtro();
    if (f.modo === 'art' && !f.artD && !f.artH) { err('Indicá desde y/o hasta artículo (código).'); return; }
    if (f.modo === 'prv' && !f.prvD && !f.prvH) { err('Indicá desde y/o hasta proveedor.'); return; }
    if (f.modo === 'uno' && !f.cod) { err('Buscá y elegí un artículo de la lista.'); return; }
    if (sucLista && sucLista !== f.suc && Object.keys(byCod).length) {
      err('La lista es de otra sucursal. Vaciala o volvé a esa sucursal.');
      return;
    }
    ocupado = true;
    el('btnAdd').disabled = true;
    getJ(BASE + 'agregar&' + q(f)).then(function (d) {
      if (!d || !d.ok) { err((d && d.error) || 'No se pudo agregar.'); return; }
      var m = mergeRows(d.rows || []);
      sucLista = f.suc;
      pintarLista();
      say('+' + m.add + (m.skip ? (' · ' + m.skip + ' ya estaban') : '') + ' · total ' + Object.keys(byCod).length);
      if (!m.add && !m.skip) err('Sin artículos para ese filtro.');
    }).catch(function () { err('Error de red al agregar.'); })
      .finally(function () { ocupado = false; el('btnAdd').disabled = false; });
  };

  el('btnVaciar').onclick = function () {
    if (!Object.keys(byCod).length) return;
    if (!confirm('¿Vaciar la lista armada?')) return;
    vaciarLista();
    say('Lista vacía.');
  };

  el('tblLista').addEventListener('click', function (e) {
    var b = e.target.closest('.inv-del');
    if (!b) return;
    var tr = b.closest('tr[data-cod]');
    if (!tr) return;
    delete byCod[tr.getAttribute('data-cod')];
    if (!Object.keys(byCod).length) sucLista = '';
    pintarLista();
  });

  el('btnCrear').onclick = function () {
    var codigos = Object.keys(byCod);
    if (!codigos.length) return;
    err('');
    el('btnCrear').disabled = true;
    postJ('crear', {
      modo: 'cods',
      suc: val('iSuc') || sucLista,
      nota: val('iNota'),
      codigos: codigos
    }).then(function (d) {
      if (!d || !d.ok) {
        err((d && d.error) || 'No se pudo crear.');
        el('btnCrear').disabled = false;
        return;
      }
      say(d.msg || 'Orden creada.');
      vaciarLista();
      listar();
    }).catch(function () {
      err('Error de red al crear.');
      el('btnCrear').disabled = false;
    });
  };

  function listar() {
    err('');
    var u = BASE + 'listar&suc=' + encodeURIComponent(val('lSuc'))
      + '&estado=' + encodeURIComponent(val('lEst'));
    getJ(u).then(function (d) {
      var tb = document.querySelector('#tblOrd tbody');
      if (!d || !d.ok) {
        tb.innerHTML = '<tr><td colspan="7">' + esc((d && d.error) || 'Error') + '</td></tr>';
        return;
      }
      if (!d.rows.length) {
        tb.innerHTML = '<tr><td colspan="7">No hay órdenes con ese filtro.</td></tr>';
        return;
      }
      tb.innerHTML = d.rows.map(function (r) {
        return '<tr data-id="' + r.id + '" style="cursor:pointer"><td>' + r.id + '</td><td>' + r.suc
          + '</td><td>' + esc(r.estadoNom) + '</td><td>' + esc(r.filtro) + '</td><td>'
          + r.ok + ' / ' + r.tot + '</td><td>' + esc(r.fecAlta) + '</td><td>' + esc(r.usuAlta) + '</td></tr>';
      }).join('');
      Array.prototype.forEach.call(tb.querySelectorAll('tr[data-id]'), function (tr) {
        tr.onclick = function () { abrir(+tr.getAttribute('data-id')); };
      });
    });
  }
  el('btnListar').onclick = listar;
  el('lSuc').onchange = listar;
  el('lEst').onchange = listar;

  function abrir(id) {
    err('');
    getJ(BASE + 'ficha&id=' + id).then(function (d) {
      if (!d || !d.ok) { err((d && d.error) || 'No se pudo abrir.'); return; }
      var r = d.row;
      fichaId = r.id;
      el('invNueva').hidden = true;
      el('invLista').hidden = true;
      el('invFicha').hidden = false;
      el('fMeta').innerHTML = '<strong>#' + r.id + '</strong> · Suc. ' + r.suc + ' · <strong>'
        + esc(r.estadoNom) + '</strong> · ' + esc(r.filtro)
        + (r.nota ? ' · ' + esc(r.nota) : '')
        + ' · Contados ' + r.ok + '/' + r.tot
        + (r.usuCierre ? ' · Cierre: ' + esc(r.usuCierre) + ' ' + esc(r.fecCierre) : '')
        + (r.usuAut ? ' · Aut.: ' + esc(r.usuAut) + ' ' + esc(r.fecAut) : '');
      var tb = document.querySelector('#tblFicha tbody');
      tb.innerHTML = (r.items || []).map(function (x) {
        var dif = x.diff == null ? '—' : corto(x.diff);
        var st = x.contado ? 'Contado' : 'Pendiente';
        var cls = (x.diff != null && Math.abs(x.diff) > 0.00005) ? ' style="font-weight:700"' : '';
        return '<tr' + cls + '><td>' + esc(x.codigo) + '</td><td>' + esc(x.nombre)
          + '</td><td class="num">' + corto(x.teo) + '</td><td class="num">' + corto(x.cant)
          + '</td><td class="num">' + dif + '</td><td>' + st + '</td></tr>';
      }).join('') || '<tr><td colspan="6">Sin ítems.</td></tr>';
      el('btnAut').hidden = r.estado !== 'AUTORIZAR';
      el('btnCerrar').hidden = !(r.estado === 'PEND' || r.estado === 'CONTEO');
      el('btnAnular').hidden = !(r.estado === 'PEND' || r.estado === 'CONTEO' || r.estado === 'AUTORIZAR');
    });
  }

  el('btnVolver').onclick = function () {
    el('invFicha').hidden = true;
    el('invNueva').hidden = false;
    el('invLista').hidden = false;
    fichaId = 0;
    listar();
  };
  el('btnAnular').onclick = function () {
    if (!fichaId || !confirm('¿Anular la orden #' + fichaId + '? No mueve stock.')) return;
    postJ('anular', { id: fichaId }).then(function (d) {
      if (!d || !d.ok) { err((d && d.error) || 'No se pudo anular.'); return; }
      say(d.msg || 'Anulada.');
      el('btnVolver').onclick();
    });
  };
  el('btnCerrar').onclick = function () {
    if (!fichaId || !confirm('¿Cerrar el conteo de #' + fichaId + ' y pasarla a autorizar?')) return;
    postJ('cerrar', { id: fichaId }).then(function (d) {
      if (!d || !d.ok) { err((d && d.error) || 'No se pudo cerrar.'); return; }
      say(d.msg || 'Cerrada.');
      abrir(fichaId);
    });
  };
  el('btnAut').onclick = function () {
    if (!fichaId || !confirm('¿Autorizar #' + fichaId + '? Se ajusta el stock con las diferencias contadas.')) return;
    postJ('autorizar', { id: fichaId }).then(function (d) {
      if (!d || !d.ok) { err((d && d.error) || 'No se pudo autorizar.'); return; }
      say(d.msg || 'Autorizada.');
      abrir(fichaId);
    });
  };

  listar();
})();
</script>
JS;
}
