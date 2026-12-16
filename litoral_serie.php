<?php
// Números de serie por unidad (trazabilidad). Un artículo con serie tiene una fila en lit_serie por cada unidad en stock:
// el stock_actual de cada sucursal tiene que ser igual a la cantidad de series en stock ahí. Todo lo que mueve stock
// (ventas, NC, compras, movimientos manuales) dice qué series mueve, y cada movimiento queda en lit_serie_mov con su comprobante.
// Orígenes de lit_serie_mov: ALTA (al activar), VTA (VentasCab: FC, internos, remitos, NC), CMP (compras), MOV (movim_cab).

const LITORAL_SERIE_LARGO = 60;

function litoral_serie_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'lit_art_serie')) {
        $pdo->exec("CREATE TABLE lit_art_serie (
            art_cod nvarchar(40) NOT NULL CONSTRAINT PK_lit_art_serie PRIMARY KEY,
            desde datetime NOT NULL CONSTRAINT DF_lit_art_serie_desde DEFAULT GETDATE(),
            usuario varchar(30) NULL
        )");
    }
    if (!litoral_tab_exists($pdo, 'lit_serie')) {
        $pdo->exec("CREATE TABLE lit_serie (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_serie PRIMARY KEY,
            art_cod nvarchar(40) NOT NULL,
            serie nvarchar(60) NOT NULL,
            suc_cod int NOT NULL,
            en_stock bit NOT NULL,
            alta datetime NOT NULL CONSTRAINT DF_lit_serie_alta DEFAULT GETDATE(),
            CONSTRAINT UQ_lit_serie UNIQUE (art_cod, serie)
        )");
        $pdo->exec('CREATE INDEX IX_lit_serie_stock ON lit_serie (art_cod, suc_cod, en_stock)');
    }
    if (!litoral_tab_exists($pdo, 'lit_serie_mov')) {
        $pdo->exec("CREATE TABLE lit_serie_mov (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_lit_serie_mov PRIMARY KEY,
            serie_id int NOT NULL,
            fecha datetime NOT NULL CONSTRAINT DF_lit_serie_mov_fecha DEFAULT GETDATE(),
            origen varchar(4) NOT NULL,
            ref_id bigint NOT NULL,
            cte varchar(40) NULL,
            quien nvarchar(80) NULL,
            suc_cod int NOT NULL,
            dir smallint NOT NULL,
            usuario varchar(30) NULL,
            anulado bit NOT NULL CONSTRAINT DF_lit_serie_mov_anu DEFAULT 0
        )");
        $pdo->exec('CREATE INDEX IX_lit_serie_mov_ref ON lit_serie_mov (origen, ref_id)');
        $pdo->exec('CREATE INDEX IX_lit_serie_mov_serie ON lit_serie_mov (serie_id)');
    }
    $ok = true;
}

/** Códigos de artículo que usan número de serie (set). */
function litoral_serie_arts(PDO $pdo, $refrescar = false)
{
    static $set = null;
    if ($set === null || $refrescar) {
        litoral_serie_ensure($pdo);
        $set = [];
        foreach ($pdo->query('SELECT LTRIM(RTRIM(art_cod)) FROM lit_art_serie')->fetchAll(PDO::FETCH_COLUMN) as $c) {
            $set[(string)$c] = true;
        }
    }
    return $set;
}

function litoral_serie_usa(PDO $pdo, $cod)
{
    return isset(litoral_serie_arts($pdo)[litoral_tab_str($cod)]);
}

function litoral_serie_norm($s)
{
    $s = strtoupper(trim(preg_replace('/\s+/u', ' ', (string)$s)));
    return mb_substr($s, 0, LITORAL_SERIE_LARGO);
}

/** Lista de series (array o texto separado por renglón, coma o punto y coma) normalizada; error si hay repetidas. */
function litoral_serie_parse($in)
{
    $lista = is_array($in) ? $in : preg_split('/[\r\n,;]+/', (string)$in);
    $out = [];
    foreach ($lista as $s) {
        $s = litoral_serie_norm($s);
        if ($s === '') {
            continue;
        }
        if (isset($out[$s])) {
            throw new DomainException('La serie ' . $s . ' está repetida.');
        }
        $out[$s] = true;
    }
    return array_keys($out);
}

/**
 * Valida las series de un artículo para una cantidad. Sin serie: devuelve [] (y no acepta series).
 * Con serie: cantidad entera y exactamente una serie por unidad.
 */
function litoral_serie_check(PDO $pdo, $cod, $cant, $series, $nombre = '')
{
    $cod = litoral_tab_str($cod);
    $lista = litoral_serie_parse($series ?? []);
    if (!litoral_serie_usa($pdo, $cod)) {
        return [];
    }
    $txt = $cod . ($nombre !== '' ? ' ' . $nombre : '');
    $cant = (float)$cant;
    if (abs($cant - round($cant)) > 0.000001) {
        throw new DomainException($txt . ' usa número de serie: la cantidad tiene que ser entera.');
    }
    $n = (int)round(abs($cant));
    if (count($lista) !== $n) {
        throw new DomainException($txt . ' usa número de serie: cargá ' . $n . ' serie(s) (hay ' . count($lista) . ').');
    }
    return $lista;
}

/** $ref = ['origen' => 'VTA|CMP|MOV|ALTA', 'id' => int, 'cte' => texto, 'quien' => cliente/proveedor]. */
function litoral_serie_mov_ins(PDO $pdo, $serieId, $suc, $dir, array $ref)
{
    $pdo->prepare('INSERT INTO lit_serie_mov (serie_id, origen, ref_id, cte, quien, suc_cod, dir, usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$serieId, $ref['origen'], (int)$ref['id'], mb_substr((string)($ref['cte'] ?? ''), 0, 40),
            mb_substr((string)($ref['quien'] ?? ''), 0, 80), (int)$suc, (int)$dir, litoral_usuario()]);
}

function litoral_serie_fila(PDO $pdo, $cod, $serie)
{
    $st = $pdo->prepare('SELECT id, suc_cod, en_stock FROM lit_serie WITH (UPDLOCK, HOLDLOCK) WHERE art_cod = ? AND serie = ?');
    $st->execute([$cod, $serie]);
    $r = $st->fetch();
    $st->closeCursor();
    return $r ?: null;
}

/**
 * Entran unidades: series nuevas, o que ya existieron y hoy están fuera de stock (vuelven).
 * $tolerar: el comprobante ya existe afuera (tique fiscal impreso): lo que no cuadra se saltea y queda como desfase en Diagnóstico.
 */
function litoral_serie_ingresar(PDO $pdo, $cod, $suc, array $series, array $ref, $tolerar = false)
{
    litoral_serie_ensure($pdo);
    $cod = litoral_tab_str($cod);
    foreach ($series as $s) {
        $r = litoral_serie_fila($pdo, $cod, $s);
        if ($r && (int)$r['en_stock'] === 1) {
            if ($tolerar) {
                continue;
            }
            throw new DomainException('La serie ' . $s . ' de ' . $cod . ' ya está en stock (sucursal ' . (int)$r['suc_cod'] . ').');
        }
        if ($r) {
            $pdo->prepare('UPDATE lit_serie SET en_stock = 1, suc_cod = ? WHERE id = ?')->execute([(int)$suc, (int)$r['id']]);
            $id = (int)$r['id'];
        } else {
            $st = $pdo->prepare('INSERT INTO lit_serie (art_cod, serie, suc_cod, en_stock) OUTPUT INSERTED.id VALUES (?, ?, ?, 1)');
            $st->execute([$cod, $s, (int)$suc]);
            $id = (int)$st->fetchColumn();
            $st->closeCursor();
        }
        litoral_serie_mov_ins($pdo, $id, $suc, 1, $ref);
    }
}

/** Salen unidades: cada serie tiene que estar en stock en esa sucursal. */
function litoral_serie_egresar(PDO $pdo, $cod, $suc, array $series, array $ref, $tolerar = false)
{
    litoral_serie_ensure($pdo);
    $cod = litoral_tab_str($cod);
    foreach ($series as $s) {
        $r = litoral_serie_fila($pdo, $cod, $s);
        if ($tolerar && (!$r || (int)$r['en_stock'] !== 1 || (int)$r['suc_cod'] !== (int)$suc)) {
            continue;
        }
        if (!$r || (int)$r['en_stock'] !== 1) {
            throw new DomainException('La serie ' . $s . ' de ' . $cod . ' no está en stock.');
        }
        if ((int)$r['suc_cod'] !== (int)$suc) {
            throw new DomainException('La serie ' . $s . ' de ' . $cod . ' está en la sucursal ' . (int)$r['suc_cod'] . ', no en la ' . (int)$suc . '.');
        }
        $pdo->prepare('UPDATE lit_serie SET en_stock = 0 WHERE id = ?')->execute([(int)$r['id']]);
        litoral_serie_mov_ins($pdo, $r['id'], $suc, -1, $ref);
    }
}

function litoral_serie_pasar(PDO $pdo, $cod, $suc1, $suc2, array $series, array $ref)
{
    litoral_serie_egresar($pdo, $cod, $suc1, $series, $ref);
    litoral_serie_ingresar($pdo, $cod, $suc2, $series, $ref);
}

/** Deshace todo lo que movió un comprobante (al borrarlo), del último movimiento al primero. */
function litoral_serie_revertir(PDO $pdo, $origen, $refId)
{
    litoral_serie_ensure($pdo);
    $st = $pdo->prepare('SELECT m.id, m.serie_id, m.suc_cod, m.dir, s.serie, LTRIM(RTRIM(s.art_cod)) AS cod, s.en_stock, s.suc_cod AS suc_hoy
        FROM lit_serie_mov m JOIN lit_serie s WITH (UPDLOCK, HOLDLOCK) ON s.id = m.serie_id
        WHERE m.origen = ? AND m.ref_id = ? AND m.anulado = 0 ORDER BY m.id DESC');
    $st->execute([$origen, (int)$refId]);
    $movs = $st->fetchAll();
    $estado = [];
    foreach ($movs as $m) {
        $k = (int)$m['serie_id'];
        $estado[$k] = $estado[$k] ?? ['en' => (int)$m['en_stock'] === 1, 'suc' => (int)$m['suc_hoy']];
        $e = $estado[$k];
        if ((int)$m['dir'] > 0) {
            if (!$e['en'] || $e['suc'] !== (int)$m['suc_cod']) {
                throw new DomainException('La serie ' . $m['serie'] . ' de ' . $m['cod'] . ' ya salió del stock después: primero hay que anular ese movimiento.');
            }
            $estado[$k] = ['en' => false, 'suc' => $e['suc']];
        } else {
            if ($e['en']) {
                throw new DomainException('La serie ' . $m['serie'] . ' de ' . $m['cod'] . ' volvió a entrar al stock después: primero hay que anular ese movimiento.');
            }
            $estado[$k] = ['en' => true, 'suc' => (int)$m['suc_cod']];
        }
    }
    $up = $pdo->prepare('UPDATE lit_serie SET en_stock = ?, suc_cod = ? WHERE id = ?');
    foreach ($estado as $id => $e) {
        $up->execute([$e['en'] ? 1 : 0, $e['suc'], $id]);
    }
    if ($movs) {
        $pdo->prepare('UPDATE lit_serie_mov SET anulado = 1 WHERE origen = ? AND ref_id = ? AND anulado = 0')->execute([$origen, (int)$refId]);
    }
    return count($estado);
}

/** Series que movió un comprobante: [art_cod => [series]]. $refIds puede ser un id o varios (factura + sus remitos). */
function litoral_serie_de_ref(PDO $pdo, $origen, $refIds)
{
    litoral_serie_ensure($pdo);
    $ids = array_values(array_filter(array_map('intval', (array)$refIds)));
    if (!$ids) {
        return [];
    }
    $st = $pdo->prepare('SELECT LTRIM(RTRIM(s.art_cod)) AS cod, s.serie FROM lit_serie_mov m JOIN lit_serie s ON s.id = m.serie_id
        WHERE m.origen = ? AND m.ref_id IN (' . implode(',', $ids) . ') AND m.anulado = 0 ORDER BY m.id');
    $st->execute([$origen]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[litoral_tab_str($r['cod'])][] = $r['serie'];
    }
    foreach ($out as $c => $l) {
        $out[$c] = array_values(array_unique($l));
    }
    return $out;
}

/** Series en stock de un artículo (opcional: de una sucursal). */
function litoral_serie_stock(PDO $pdo, $cod, $suc = null)
{
    litoral_serie_ensure($pdo);
    $sql = 'SELECT serie, suc_cod FROM lit_serie WHERE art_cod = ? AND en_stock = 1';
    $args = [litoral_tab_str($cod)];
    if ($suc !== null) {
        $sql .= ' AND suc_cod = ?';
        $args[] = (int)$suc;
    }
    $st = $pdo->prepare($sql . ' ORDER BY serie');
    $st->execute($args);
    return $suc !== null ? $st->fetchAll(PDO::FETCH_COLUMN) : $st->fetchAll();
}

/**
 * Series que una NC puede devolver: vendidas en el comprobante origen (o en sus remitos) y que desde entonces no volvieron.
 * [art_cod => [series]].
 */
function litoral_serie_para_nc(PDO $pdo, array $refIds)
{
    litoral_serie_ensure($pdo);
    $ids = array_values(array_filter(array_map('intval', $refIds)));
    if (!$ids) {
        return [];
    }
    $st = $pdo->query('SELECT LTRIM(RTRIM(s.art_cod)) AS cod, s.serie FROM lit_serie s
        JOIN lit_serie_mov m ON m.serie_id = s.id AND m.anulado = 0 AND m.origen = \'VTA\' AND m.dir = -1 AND m.ref_id IN (' . implode(',', $ids) . ')
        WHERE s.en_stock = 0
          AND NOT EXISTS (SELECT 1 FROM lit_serie_mov x WHERE x.serie_id = s.id AND x.anulado = 0 AND x.id > m.id)
        ORDER BY s.serie');
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[litoral_tab_str($r['cod'])][] = $r['serie'];
    }
    return $out;
}

/** Un comprobante de venta y los remitos que facturó (las series del remito son las de la factura). */
function litoral_serie_refs_venta(PDO $pdo, $id)
{
    $ids = [(int)$id];
    if (litoral_tab_exists($pdo, 'lit_rel_rem_fac')) {
        $st = $pdo->prepare('SELECT id_rem FROM lit_rel_rem_fac WHERE id_fac = ?');
        $st->execute([(int)$id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $r) {
            $ids[] = (int)$r;
        }
    }
    return $ids;
}

/** Suma la serie de un renglón al acumulado por artículo ($necesita[cod]['series']); repetida entre renglones = error. */
function litoral_serie_acumular(array &$necesita, $cod, array $series)
{
    if (!$series) {
        return;
    }
    $ya = $necesita[$cod]['series'] ?? [];
    foreach ($series as $s) {
        if (in_array($s, $ya, true)) {
            throw new DomainException('La serie ' . $s . ' de ' . $cod . ' está en dos renglones.');
        }
        $ya[] = $s;
    }
    $necesita[$cod]['series'] = $ya;
}

/**
 * Antes de grabar (y antes de imprimir el tique fiscal): las series que salen tienen que estar en stock en la sucursal;
 * las que vuelven, fuera de stock y (si hay origen) entre las que se vendieron en ese comprobante.
 */
function litoral_serie_validar_venta(PDO $pdo, array $necesita, $vuelve, $suc, ?array $permitidas = null)
{
    foreach ($necesita as $cod => $x) {
        $series = $x['series'] ?? [];
        if (!$series) {
            continue;
        }
        if (!$vuelve) {
            $hay = array_flip(litoral_serie_stock($pdo, $cod, $suc));
            $faltan = array_values(array_filter($series, static function ($s) use ($hay) {
                return !isset($hay[$s]);
            }));
            if ($faltan) {
                throw new DomainException('Serie(s) de ' . $cod . ' que no están en stock: ' . implode(', ', $faltan) . '.');
            }
            continue;
        }
        if ($permitidas !== null) {
            $ok = array_flip($permitidas[(string)$cod] ?? []);
            $mal = array_values(array_filter($series, static function ($s) use ($ok) {
                return !isset($ok[$s]);
            }));
            if ($mal) {
                throw new DomainException('Serie(s) de ' . $cod . ' que no se vendieron en ese comprobante (o ya volvieron): ' . implode(', ', $mal) . '.');
            }
            continue;
        }
        $en = array_flip(litoral_serie_stock($pdo, $cod));
        foreach ($series as $s) {
            if (isset($en[$s])) {
                throw new DomainException('La serie ' . $s . ' de ' . $cod . ' ya está en stock.');
            }
        }
    }
}

/** Artículo apto para serie: existe, controla stock y no es kit. Devuelve el texto del problema o ''. */
function litoral_serie_apto(PDO $pdo, $cod)
{
    $a = litoral_kit_art($pdo, $cod);
    if (!$a) {
        return 'El artículo no existe.';
    }
    if ($a['kit']) {
        return 'Es un kit: el número de serie va en sus componentes.';
    }
    if ($a['nostock']) {
        return 'El artículo no controla stock (Cont. stock = N): activalo primero.';
    }
    return '';
}

/**
 * Unidades físicas por sucursal: [suc => disponible + comprometido en kits armados].
 * Las unidades comprometidas siguen con su serie en stock: la serie se elige recién al vender el kit.
 */
function litoral_serie_stock_sucs(PDO $pdo, $cod)
{
    $st = $pdo->prepare('SELECT suc_cod, stock_actual + ISNULL(stock_comp, 0) AS q FROM stock_art WHERE art_cod = ? ORDER BY suc_cod');
    $st->execute([litoral_tab_str($cod)]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[(int)$r['suc_cod']] = (float)$r['q'];
    }
    return $out;
}

/**
 * Series de los componentes de un renglón de kit. $in = [comp_cod => series]; $comps = [{codigo, cant}] (cant por kit).
 * Devuelve [comp_cod => series] solo de los componentes con serie; error si faltan o sobran.
 */
function litoral_serie_check_kit(PDO $pdo, array $comps, $cantKits, $in, $txt)
{
    $in = is_array($in) ? $in : [];
    $out = [];
    foreach ($comps as $c) {
        $cc = litoral_tab_str($c['codigo']);
        if (!litoral_serie_usa($pdo, $cc)) {
            continue;
        }
        $series = litoral_serie_check($pdo, $cc, (float)$c['cant'] * (float)$cantKits, $in[$cc] ?? [], ($c['nombre'] ?? '') . ' (' . $txt . ')');
        if (isset($out[$cc])) {
            $out[$cc] = array_merge($out[$cc], $series);
        } else {
            $out[$cc] = $series;
        }
    }
    return $out;
}

/** Activa el número de serie: hay que cargar TODAS las unidades en stock de cada sucursal (todas o ninguna). */
function litoral_serie_activar(PDO $pdo, $cod, array $porSuc)
{
    litoral_serie_ensure($pdo);
    $cod = litoral_tab_str($cod);
    $p = litoral_serie_apto($pdo, $cod);
    if ($p !== '') {
        throw new DomainException($p);
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT 1 FROM lit_art_serie WITH (UPDLOCK, HOLDLOCK) WHERE art_cod = ?');
        $st->execute([$cod]);
        if ($st->fetchColumn()) {
            throw new DomainException('El artículo ya usa número de serie.');
        }
        $st->closeCursor();
        $pdo->prepare('SELECT stock_actual FROM stock_art WITH (UPDLOCK, HOLDLOCK) WHERE art_cod = ?')->execute([$cod]);
        $stock = litoral_serie_stock_sucs($pdo, $cod);
        $listas = [];
        $todas = [];
        foreach ($stock + array_fill_keys(array_map('intval', array_keys($porSuc)), 0.0) as $suc => $q) {
            $lista = litoral_serie_parse($porSuc[$suc] ?? []);
            if ($q < -0.000001) {
                throw new DomainException('La sucursal ' . $suc . ' tiene stock negativo (' . litoral_num_corto($q) . '): primero ajustalo con un movimiento de stock.');
            }
            if (abs($q - round($q)) > 0.000001) {
                throw new DomainException('La sucursal ' . $suc . ' tiene stock con decimales (' . litoral_num_corto($q) . '): con serie el stock va por unidad.');
            }
            if (count($lista) !== (int)round($q)) {
                throw new DomainException('Sucursal ' . $suc . ': hay ' . litoral_num_corto($q) . ' en stock (contando las comprometidas en kits) y cargaste ' . count($lista)
                    . ' serie(s). Tienen que estar todas las unidades, para que la trazabilidad quede completa.');
            }
            foreach ($lista as $s) {
                if (isset($todas[$s])) {
                    throw new DomainException('La serie ' . $s . ' está cargada en dos sucursales.');
                }
                $todas[$s] = true;
            }
            $listas[$suc] = $lista;
        }
        $pdo->prepare('INSERT INTO lit_art_serie (art_cod, usuario) VALUES (?, ?)')->execute([$cod, litoral_usuario()]);
        foreach ($listas as $suc => $lista) {
            litoral_serie_ingresar($pdo, $cod, $suc, $lista, ['origen' => 'ALTA', 'id' => 0, 'cte' => 'Alta de series', 'quien' => 'Stock inicial']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    litoral_serie_arts($pdo, true);
    return $cod . ' ahora usa número de serie' . ($todas ? ': ' . count($todas) . ' serie(s) cargada(s).' : '. Las series se cargan al ingresar stock (compras o ingresos).');
}

/** Desactiva solo con stock 0 en todas las sucursales; el historial de series queda para consultar. */
function litoral_serie_desactivar(PDO $pdo, $cod)
{
    litoral_serie_ensure($pdo);
    $cod = litoral_tab_str($cod);
    foreach (litoral_serie_stock_sucs($pdo, $cod) as $suc => $q) {
        if (abs($q) > 0.000001) {
            throw new DomainException('Para dejar de usar número de serie el stock tiene que estar en 0 en todas las sucursales (sucursal ' . $suc . ': ' . litoral_num_corto($q) . ').');
        }
    }
    if (litoral_serie_stock($pdo, $cod)) {
        throw new DomainException('Quedan series en stock de ese artículo: sacalas con un egreso antes de desactivar.');
    }
    $pdo->prepare('DELETE FROM lit_art_serie WHERE art_cod = ?')->execute([$cod]);
    litoral_serie_arts($pdo, true);
    return $cod . ' dejó de usar número de serie. El historial de sus series sigue disponible en Stock › Números de serie.';
}

/** Artículos con serie cuyo stock no coincide con las series en stock: [{cod, suc, stock, series}]. */
function litoral_serie_desfases(PDO $pdo)
{
    litoral_serie_ensure($pdo);
    $st = $pdo->query('SELECT x.art_cod, x.suc_cod, ISNULL(sa.stock_actual, 0) + ISNULL(sa.stock_comp, 0) AS stock, ISNULL(z.n, 0) AS series
        FROM (SELECT LTRIM(RTRIM(a.art_cod)) AS art_cod, s.suc_cod FROM lit_art_serie a CROSS JOIN (SELECT DISTINCT suc_cod FROM stock_art) s) x
        LEFT JOIN stock_art sa ON sa.art_cod = x.art_cod AND sa.suc_cod = x.suc_cod
        LEFT JOIN (SELECT art_cod, suc_cod, COUNT(*) AS n FROM lit_serie WHERE en_stock = 1 GROUP BY art_cod, suc_cod) z
            ON z.art_cod = x.art_cod AND z.suc_cod = x.suc_cod
        WHERE ABS(ISNULL(sa.stock_actual, 0) + ISNULL(sa.stock_comp, 0) - ISNULL(z.n, 0)) > 0.000001
        ORDER BY x.art_cod, x.suc_cod');
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['cod' => litoral_tab_str($r['art_cod']), 'suc' => (int)$r['suc_cod'], 'stock' => (float)$r['stock'], 'series' => (int)$r['series']];
    }
    return $out;
}

/** Trazabilidad: series que coinciden con el texto (o de un artículo), con su historial. */
function litoral_serie_buscar(PDO $pdo, $q, $cod = '')
{
    litoral_serie_ensure($pdo);
    $sql = 'SELECT TOP 100 s.id, LTRIM(RTRIM(s.art_cod)) AS cod, s.serie, s.suc_cod, s.en_stock, RTRIM(ISNULL(a.Descripcion, \'\')) AS nombre
        FROM lit_serie s LEFT JOIN Articulos a ON LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) = LTRIM(RTRIM(s.art_cod)) WHERE 1 = 1';
    $args = [];
    $q = litoral_serie_norm($q);
    if ($q !== '') {
        $sql .= ' AND s.serie LIKE ?';
        $args[] = '%' . $q . '%';
    }
    if (litoral_tab_str($cod) !== '') {
        $sql .= ' AND s.art_cod = ?';
        $args[] = litoral_tab_str($cod);
    }
    $st = $pdo->prepare($sql . ' ORDER BY s.art_cod, s.serie');
    $st->execute($args);
    $rows = $st->fetchAll();
    if (!$rows) {
        return [];
    }
    $hist = [];
    $h = $pdo->query('SELECT serie_id, fecha, origen, ref_id, cte, quien, suc_cod, dir, usuario, anulado FROM lit_serie_mov
        WHERE serie_id IN (' . implode(',', array_map(static function ($r) { return (int)$r['id']; }, $rows)) . ') ORDER BY id');
    foreach ($h->fetchAll() as $m) {
        $hist[(int)$m['serie_id']][] = [
            'fecha' => date('d/m/Y H:i', strtotime((string)$m['fecha'])),
            'que' => litoral_serie_que($m['origen'], (int)$m['dir']),
            'cte' => litoral_tab_str($m['cte']),
            'origen' => litoral_tab_str($m['origen']),
            'ref' => (int)$m['ref_id'],
            'quien' => litoral_tab_str($m['quien']),
            'suc' => (int)$m['suc_cod'],
            'dir' => (int)$m['dir'],
            'usuario' => litoral_tab_str($m['usuario']),
            'anulado' => (int)$m['anulado'] === 1,
        ];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'cod' => litoral_tab_str($r['cod']),
            'nombre' => litoral_tab_str($r['nombre']),
            'serie' => $r['serie'],
            'estado' => (int)$r['en_stock'] === 1 ? 'En stock · sucursal ' . (int)$r['suc_cod'] : 'Fuera de stock',
            'enStock' => (int)$r['en_stock'] === 1,
            'hist' => $hist[(int)$r['id']] ?? [],
        ];
    }
    return $out;
}

function litoral_serie_que($origen, $dir)
{
    $m = [
        'ALTA' => [1 => 'Alta (stock inicial)'],
        'VTA' => [1 => 'Devolución de cliente (NC)', -1 => 'Venta / remito'],
        'CMP' => [1 => 'Compra', -1 => 'Devolución a proveedor'],
        'MOV' => [1 => 'Ingreso de stock', -1 => 'Egreso de stock'],
    ];
    return $m[$origen][$dir] ?? ($origen . ($dir > 0 ? ' +' : ' −'));
}

/** Texto para imprimir debajo del renglón: "S/N: A1, A2". */
function litoral_serie_txt(array $series)
{
    return $series ? 'S/N: ' . implode(', ', $series) : '';
}
