<?php

// Tipos de movim_cab, igual que el Visual: 1 ingreso, 2 egreso, 3 egreso suc_1 + ingreso suc_2.
function litoral_stm_tipo($itemId)
{
    return ['stock-egreso' => 2, 'stock-sucursales' => 3][$itemId] ?? 1;
}

function litoral_stm_tipo_nom($tipo)
{
    return [1 => 'Ingreso', 2 => 'Egreso', 3 => 'Entre sucursales'][(int)$tipo] ?? 'Otro';
}

function litoral_stm_kardex_nom($tipo)
{
    return [1 => 'Ingreso Gral', 2 => 'Egreso gral', 3 => 'Mov. entre sucursales'][(int)$tipo] ?? '';
}

function litoral_stm_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    litoral_kit_ensure($pdo);
    litoral_stock_ensure($pdo);
    if (!litoral_tab_exists($pdo, 'movim_log')) {
        $pdo->exec("CREATE TABLE movim_log (
            id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_movim_log PRIMARY KEY,
            id_ingreso bigint NOT NULL,
            fecha datetime NOT NULL CONSTRAINT DF_movim_log_fecha DEFAULT GETDATE(),
            usuario varchar(30) NULL,
            accion varchar(20) NOT NULL,
            comprobante varchar(30) NULL,
            detalle nvarchar(max) NULL
        )");
    }
    $ok = true;
}

function litoral_stm_talonarios(PDO $pdo, $suc)
{
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc,'')) AS des, RTRIM(tal_Letra) AS letra,
            RTRIM(tal_PVta) AS pv, RTRIM(ISNULL(tal_ActualNro,'')) AS nro
        FROM Talonarios WHERE suc_cod = ? AND tal_abrev = 'REM' ORDER BY tal_Cod");
    $st->execute([(int)$suc]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'cod' => litoral_tab_str($r['cod']),
            'des' => litoral_tab_str($r['des']),
            'prox' => litoral_tab_str($r['letra']) . litoral_tab_str($r['pv']) . '-' . litoral_tab_str($r['nro']),
        ];
    }
    return $out;
}

function litoral_stm_sucursales(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT suc_cod, RTRIM(ISNULL(suc_nombre,\'\')) AS nom FROM Sucursales ORDER BY suc_cod')->fetchAll() as $r) {
        $out[(int)$r['suc_cod']] = litoral_tab_str($r['nom']);
    }
    return $out;
}

function litoral_stm_umed(PDO $pdo, $artCod)
{
    $st = $pdo->prepare('SELECT TOP 1 a.UnidadMedida, RTRIM(ISNULL(u.ume_Desc, \'\')) AS des
        FROM Articulos a LEFT JOIN UniMed u ON u.ume_Cod = a.UnidadMedida
        WHERE LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) = ?');
    $st->execute([(string)$artCod]);
    $r = $st->fetch();
    $st->closeCursor();
    $des = litoral_tab_str($r['des'] ?? '');
    if ($des !== '') {
        return strtoupper(substr($des, 0, 3));
    }
    // Bejerman importa el código ARCA de unidad: 7 = unidades.
    return (int)($r['UnidadMedida'] ?? 7) === 7 ? 'UNI' : substr(litoral_tab_str($r['UnidadMedida'] ?? ''), 0, 6);
}

function litoral_stm_art(PDO $pdo, $cod, $suc)
{
    $row = litoral_kit_art($pdo, $cod);
    if (!$row) {
        return null;
    }
    $row['umed'] = litoral_stm_umed($pdo, $row['codigo']);
    $s = litoral_stock_get($pdo, $row['codigo'], $suc);
    $row['stock'] = litoral_num_corto($s ? $s['actual'] : 0);
    $row['serie'] = litoral_serie_usa($pdo, $row['codigo']);
    return $row;
}

function litoral_stm_fecha($v)
{
    $fecha = trim((string)$v);
    $dt = DateTime::createFromFormat('Y-m-d', $fecha);
    if (!$dt || $dt->format('Y-m-d') !== $fecha) {
        throw new DomainException('Ingresá la fecha correctamente.');
    }
    return $dt;
}

function litoral_stm_sucs(PDO $pdo, $tipo, $suc1, $suc2)
{
    $sucs = litoral_stm_sucursales($pdo);
    if (!isset($sucs[$suc1])) {
        throw new DomainException('El código de sucursal no existe.');
    }
    if ($tipo !== 3) {
        return 0;
    }
    if (!isset($sucs[$suc2])) {
        throw new DomainException('Elegí la sucursal de destino.');
    }
    if ($suc1 === $suc2) {
        throw new DomainException('La sucursal de destino debe ser distinta a la de origen.');
    }
    return $suc2;
}

// $permitidos: códigos que ya estaban en el movimiento (pueden haber pasado a baja después).
function litoral_stm_items(PDO $pdo, array $dets, array $permitidos = [])
{
    $items = [];
    foreach ($dets as $d) {
        $cod = litoral_tab_str($d['codigo'] ?? '');
        if ($cod === '') {
            continue;
        }
        $cant = str_replace(',', '.', trim((string)($d['cant'] ?? '')));
        if (!is_numeric($cant) || (float)$cant <= 0) {
            throw new DomainException('La cantidad de ' . $cod . ' tiene que ser mayor a cero.');
        }
        $items[$cod] = round(($items[$cod] ?? 0) + (float)$cant, 2);
    }
    if (!$items) {
        throw new DomainException('Cargá al menos un artículo.');
    }
    foreach (array_keys($items) as $cod) {
        if (isset($permitidos[$cod])) {
            continue;
        }
        $a = litoral_kit_art($pdo, $cod);
        if (!$a) {
            throw new DomainException('El artículo ' . $cod . ' no existe.');
        }
        if ($a['baja']) {
            throw new DomainException('El artículo ' . $cod . ' no está activo.');
        }
        if ($a['kit']) {
            throw new DomainException('El artículo ' . $cod . ' es un kit: los kits no se mueven en esta pantalla.');
        }
    }
    return $items;
}

// Series por artículo de los renglones (los artículos con serie necesitan una por unidad del total del movimiento).
function litoral_stm_series(PDO $pdo, array $dets, array $items)
{
    $porArt = [];
    foreach ($dets as $d) {
        $cod = litoral_tab_str($d['codigo'] ?? '');
        if ($cod !== '' && !empty($d['series'])) {
            litoral_serie_acumular($porArt, $cod, litoral_serie_parse($d['series']));
        }
    }
    $out = [];
    foreach ($items as $cod => $cant) {
        $s = litoral_serie_check($pdo, $cod, $cant, $porArt[$cod]['series'] ?? []);
        if ($s) {
            $out[$cod] = $s;
        }
    }
    return $out;
}

function litoral_stm_series_aplicar(PDO $pdo, array $cab, array $series)
{
    $ref = ['origen' => 'MOV', 'id' => $cab['id'], 'cte' => $cab['tal'] . ' ' . $cab['nro'],
        'quien' => ($cab['nombre'] ?? '') !== '' ? $cab['nombre'] : litoral_stm_kardex_nom($cab['tipo'])];
    foreach ($series as $cod => $lista) {
        if ($cab['tipo'] === 1) {
            litoral_serie_ingresar($pdo, $cod, $cab['suc1'], $lista, $ref);
        } elseif ($cab['tipo'] === 2) {
            litoral_serie_egresar($pdo, $cod, $cab['suc1'], $lista, $ref);
        } else {
            litoral_serie_pasar($pdo, $cod, $cab['suc1'], $cab['suc2'], $lista, $ref);
        }
    }
}

// Efecto de un movimiento sobre stock_art: "suc|art" => cantidad con signo.
function litoral_stm_efecto($tipo, $suc1, $suc2, array $items, $signo = 1)
{
    $out = [];
    foreach ($items as $cod => $cant) {
        $q = (float)$cant * $signo;
        if ($tipo === 1) {
            $out[$suc1 . '|' . $cod] = ($out[$suc1 . '|' . $cod] ?? 0) + $q;
        } elseif ($tipo === 2) {
            $out[$suc1 . '|' . $cod] = ($out[$suc1 . '|' . $cod] ?? 0) - $q;
        } else {
            $out[$suc1 . '|' . $cod] = ($out[$suc1 . '|' . $cod] ?? 0) - $q;
            $out[$suc2 . '|' . $cod] = ($out[$suc2 . '|' . $cod] ?? 0) + $q;
        }
    }
    return $out;
}

function litoral_stm_sumar_efectos(array $a, array $b)
{
    foreach ($b as $k => $q) {
        $a[$k] = ($a[$k] ?? 0) + $q;
    }
    return $a;
}

function litoral_stm_aplicar(PDO $pdo, array $delta)
{
    ksort($delta);
    $usu = litoral_usuario();
    $faltan = [];
    $upd = [];
    foreach ($delta as $key => $q) {
        if (abs($q) < 0.000001) {
            continue;
        }
        [$suc, $cod] = explode('|', $key, 2);
        litoral_stock_row($pdo, $cod, (int)$suc);
        $s = litoral_stock_get($pdo, $cod, (int)$suc, true);
        if ($q < 0 && $s['actual'] + $q < -0.000001) {
            $a = litoral_kit_art($pdo, $cod);
            $faltan[] = $cod . ' (' . ($a['nombre'] ?? '') . ') en sucursal ' . $suc . ': hay '
                . litoral_num_corto($s['actual']) . ', hacen falta ' . litoral_num_corto(-$q);
            continue;
        }
        $upd[] = [$q, $usu, (int)$suc, $cod];
    }
    if ($faltan) {
        throw new DomainException('No hay stock suficiente: ' . implode(' · ', $faltan));
    }
    $st = $pdo->prepare('UPDATE stock_art SET stock_actual = stock_actual + ?, fecha_mod = GETDATE(), usuario = ?
        WHERE suc_cod = ? AND art_cod = ?');
    foreach ($upd as $args) {
        $st->execute($args);
    }
}

function litoral_stm_kardex_ins(PDO $pdo, array $cab, array $items)
{
    $st = $pdo->prepare('INSERT INTO mov_stock (suc_cod, art_cod, fecha, tal_Cod, tal_nro, nombre, pro_cod, ingresos, egresos,
            umed, usuario, id_ingreso, id_egreso, cli_cod, ven_cod)
        VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, 0, 0)');
    $usu = litoral_usuario();
    $nom = ($cab['nombre'] ?? '') !== '' ? $cab['nombre'] : litoral_stm_kardex_nom($cab['tipo']);
    foreach ($items as $cod => $cant) {
        $um = litoral_stm_umed($pdo, $cod);
        $base = [$cod, $cab['fechaSql'], $cab['tal'], $cab['nro'], $nom];
        if ($cab['tipo'] === 1) {
            $st->execute(array_merge([$cab['suc1']], $base, [$cant, 0, $um, $usu, $cab['id'], 0]));
        } elseif ($cab['tipo'] === 2) {
            $st->execute(array_merge([$cab['suc1']], $base, [0, $cant, $um, $usu, $cab['id'], 0]));
        } else {
            $st->execute(array_merge([$cab['suc1']], $base, [0, $cant, $um, $usu, 0, $cab['id']]));
            $st->execute(array_merge([$cab['suc2']], $base, [$cant, 0, $um, $usu, $cab['id'], 0]));
        }
    }
}

function litoral_stm_kardex_del(PDO $pdo, array $cab)
{
    $pdo->prepare("DELETE FROM mov_stock WHERE RTRIM(tal_Cod) = ? AND RTRIM(tal_nro) = ?
            AND (id_ingreso = ? OR (id_egreso = ? AND id_ingreso = 0 AND nombre = 'Mov. entre sucursales'))")
        ->execute([$cab['tal'], $cab['nro'], $cab['id'], $cab['id']]);
}

function litoral_stm_det_ins(PDO $pdo, $id, array $items)
{
    $st = $pdo->prepare('INSERT INTO movim_det (id_ingreso, art_cod, cantidad) VALUES (?, ?, ?)');
    foreach ($items as $cod => $cant) {
        $st->execute([$id, $cod, $cant]);
    }
}

function litoral_stm_log(PDO $pdo, $id, $accion, $cte, array $lineas)
{
    $pdo->prepare('INSERT INTO movim_log (id_ingreso, usuario, accion, comprobante, detalle) VALUES (?, ?, ?, ?, ?)')
        ->execute([(int)$id, litoral_usuario(), $accion, substr($cte, 0, 30), implode("\n", $lineas)]);
}

function litoral_stm_cab(PDO $pdo, $id, $lock = false)
{
    $st = $pdo->prepare('SELECT id_ingreso, fecha, RTRIM(ISNULL(tal_Cod,\'\')) AS tal, RTRIM(ISNULL(tal_nro,\'\')) AS nro,
            suc_1, suc_2, tipo FROM movim_cab' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '') . ' WHERE id_ingreso = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    $st = $pdo->prepare('SELECT LTRIM(RTRIM(art_cod)) AS cod, cantidad FROM movim_det WHERE id_ingreso = ? ORDER BY art_cod');
    $st->execute([(int)$id]);
    $items = [];
    foreach ($st->fetchAll() as $d) {
        $items[litoral_tab_str($d['cod'])] = round(($items[litoral_tab_str($d['cod'])] ?? 0) + (float)$d['cantidad'], 2);
    }
    $fecha = $r['fecha'] ? date('Y-m-d', strtotime((string)$r['fecha'])) : '';
    $st = $pdo->prepare('SELECT TOP 1 RTRIM(ISNULL(nombre,\'\')) FROM mov_stock WHERE RTRIM(tal_Cod) = ? AND RTRIM(tal_nro) = ?
        AND (id_ingreso = ? OR id_egreso = ?) ORDER BY id');
    $st->execute([litoral_tab_str($r['tal']), litoral_tab_str($r['nro']), (int)$r['id_ingreso'], (int)$r['id_ingreso']]);
    $nombre = (string)$st->fetchColumn();
    $st->closeCursor();
    return [
        'nombre' => $nombre,
        'id' => (int)$r['id_ingreso'],
        'fecha' => $fecha,
        'fechaSql' => str_replace('-', '', $fecha),
        'tal' => litoral_tab_str($r['tal']),
        'nro' => litoral_tab_str($r['nro']),
        'suc1' => (int)$r['suc_1'],
        'suc2' => (int)$r['suc_2'],
        'tipo' => (int)$r['tipo'],
        'items' => $items,
    ];
}

function litoral_stm_items_txt(array $items)
{
    $out = [];
    foreach ($items as $cod => $cant) {
        $out[] = $cod . ' × ' . litoral_num_corto($cant);
    }
    return implode(', ', $out);
}

// $opt: nombre (kardex), accion (historial), nota (línea extra del historial).
function litoral_stm_alta(PDO $pdo, $tipo, array $v, array $dets, array $opt = [])
{
    $dt = litoral_stm_fecha($v['sFec'] ?? '');
    $suc1 = (int)($v['sSuc'] ?? 0);
    $suc2 = litoral_stm_sucs($pdo, $tipo, $suc1, (int)($v['sSuc2'] ?? 0));
    $tal = trim((string)($v['sTal'] ?? ''));
    if ($tal === '') {
        throw new DomainException('Seleccioná el comprobante.');
    }
    $items = litoral_stm_items($pdo, $dets);
    $series = litoral_stm_series($pdo, $dets, $items);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv, RTRIM(ISNULL(tal_ActualNro,'')) AS nro,
                RTRIM(ISNULL(tal_HastaNro,'')) AS hasta
            FROM Talonarios WITH (UPDLOCK, HOLDLOCK) WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND tal_abrev = 'REM'");
        $st->execute([$suc1, $tal]);
        $t = $st->fetch();
        $st->closeCursor();
        if (!$t || !ctype_digit((string)$t['nro'])) {
            throw new DomainException('Ocurrió un error con el nro de talonario.');
        }
        $actual = (int)$t['nro'];
        if ($t['hasta'] !== '' && ctype_digit((string)$t['hasta']) && $actual > (int)$t['hasta']) {
            throw new DomainException('El talonario ' . $tal . ' llegó a su último número.');
        }
        $nro = $t['letra'] . $t['pv'] . '-' . $t['nro'];
        $pdo->prepare('UPDATE Talonarios SET tal_ActualNro = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?')
            ->execute([str_pad((string)($actual + 1), 8, '0', STR_PAD_LEFT), $suc1, $tal]);

        litoral_stm_aplicar($pdo, litoral_stm_efecto($tipo, $suc1, $suc2, $items));

        $st = $pdo->prepare('INSERT INTO movim_cab (fecha, tal_Cod, tal_nro, suc_1, suc_2, tipo, autorizado)
            OUTPUT INSERTED.id_ingreso VALUES (?, ?, ?, ?, ?, ?, 0)');
        $st->execute([$dt->format('Ymd'), $tal, $nro, $suc1, $suc2, $tipo]);
        $id = (int)$st->fetchColumn();
        $st->closeCursor();

        $cab = ['id' => $id, 'tipo' => $tipo, 'suc1' => $suc1, 'suc2' => $suc2, 'tal' => $tal, 'nro' => $nro,
            'fechaSql' => $dt->format('Ymd'), 'nombre' => (string)($opt['nombre'] ?? '')];
        litoral_stm_det_ins($pdo, $id, $items);
        litoral_stm_kardex_ins($pdo, $cab, $items);
        litoral_stm_series_aplicar($pdo, $cab, $series);
        $lineas = [
            litoral_stm_tipo_nom($tipo) . ' · fecha ' . $dt->format('d/m/Y') . ' · sucursal ' . $suc1 . ($tipo === 3 ? ' → ' . $suc2 : ''),
            litoral_stm_items_txt($items),
        ];
        foreach ($series as $cod => $l) {
            $lineas[] = $cod . ' ' . litoral_serie_txt($l);
        }
        if (($opt['nota'] ?? '') !== '') {
            $lineas[] = $opt['nota'];
        }
        litoral_stm_log($pdo, $id, (string)($opt['accion'] ?? 'Alta'), $tal . ' ' . $nro, $lineas);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $unidades = array_sum($items);
    return litoral_stm_tipo_nom($tipo) . ' ' . $tal . ' ' . $nro . ' grabado en la base: '
        . count($items) . ' artículo(s), ' . litoral_num_corto($unidades) . ' unidad(es).';
}

function litoral_stm_modificar(PDO $pdo, $id, array $v, array $dets)
{
    $pdo->beginTransaction();
    try {
        $old = litoral_stm_cab($pdo, $id, true);
        if (!$old) {
            throw new DomainException('El movimiento ya no existe.');
        }
        $tipo = $old['tipo'];
        if (!in_array($tipo, [1, 2, 3], true)) {
            throw new DomainException('Ese movimiento no es manual: no se modifica desde acá.');
        }
        $dt = litoral_stm_fecha($v['mFec'] ?? '');
        $suc1 = (int)($v['mSuc'] ?? 0);
        $suc2 = litoral_stm_sucs($pdo, $tipo, $suc1, (int)($v['mSuc2'] ?? 0));
        $items = litoral_stm_items($pdo, $dets, $old['items']);
        $conSerie = array_keys(litoral_serie_de_ref($pdo, 'MOV', $old['id']));
        foreach (array_keys($old['items'] + $items) as $cod) {
            if (litoral_serie_usa($pdo, $cod)) {
                $conSerie[] = $cod;
            }
        }
        if ($conSerie) {
            throw new DomainException('Este movimiento tiene artículos con número de serie (' . implode(', ', array_unique($conSerie))
                . '): no se modifica. Eliminalo y cargalo de nuevo.');
        }

        $cambios = [];
        if ($old['fecha'] !== $dt->format('Y-m-d')) {
            $cambios[] = 'Fecha ' . date('d/m/Y', strtotime($old['fecha'])) . ' → ' . $dt->format('d/m/Y');
        }
        if ($old['suc1'] !== $suc1) {
            $cambios[] = ($tipo === 3 ? 'Origen ' : 'Sucursal ') . $old['suc1'] . ' → ' . $suc1;
        }
        if ($tipo === 3 && $old['suc2'] !== $suc2) {
            $cambios[] = 'Destino ' . $old['suc2'] . ' → ' . $suc2;
        }
        foreach ($old['items'] as $cod => $cant) {
            if (!isset($items[$cod])) {
                $cambios[] = $cod . ': quitado (era ' . litoral_num_corto($cant) . ')';
            } elseif (abs($items[$cod] - $cant) > 0.000001) {
                $cambios[] = $cod . ': ' . litoral_num_corto($cant) . ' → ' . litoral_num_corto($items[$cod]);
            }
        }
        foreach ($items as $cod => $cant) {
            if (!isset($old['items'][$cod])) {
                $cambios[] = $cod . ': agregado ' . litoral_num_corto($cant);
            }
        }
        if (!$cambios) {
            throw new DomainException('No hay cambios para grabar.');
        }

        litoral_stm_aplicar($pdo, litoral_stm_sumar_efectos(
            litoral_stm_efecto($tipo, $old['suc1'], $old['suc2'], $old['items'], -1),
            litoral_stm_efecto($tipo, $suc1, $suc2, $items)
        ));

        $pdo->prepare('UPDATE movim_cab SET fecha = ?, suc_1 = ?, suc_2 = ? WHERE id_ingreso = ?')
            ->execute([$dt->format('Ymd'), $suc1, $suc2, $old['id']]);
        $pdo->prepare('DELETE FROM movim_det WHERE id_ingreso = ?')->execute([$old['id']]);
        litoral_stm_kardex_del($pdo, $old);
        $cab = array_merge($old, ['suc1' => $suc1, 'suc2' => $suc2, 'fechaSql' => $dt->format('Ymd')]);
        litoral_stm_det_ins($pdo, $old['id'], $items);
        litoral_stm_kardex_ins($pdo, $cab, $items);
        litoral_stm_log($pdo, $old['id'], 'Modificación', $old['tal'] . ' ' . $old['nro'], $cambios);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Movimiento ' . $old['tal'] . ' ' . $old['nro'] . ' modificado: ' . implode(' · ', $cambios);
}

function litoral_stm_borrar(PDO $pdo, $id)
{
    $pdo->beginTransaction();
    try {
        $old = litoral_stm_cab($pdo, $id, true);
        if (!$old) {
            throw new DomainException('El movimiento ya no existe.');
        }
        if (!in_array($old['tipo'], [1, 2, 3], true)) {
            throw new DomainException('Ese movimiento no es manual: no se elimina desde acá.');
        }
        litoral_stm_aplicar($pdo, litoral_stm_efecto($old['tipo'], $old['suc1'], $old['suc2'], $old['items'], -1));
        litoral_serie_revertir($pdo, 'MOV', $old['id']);
        litoral_stm_kardex_del($pdo, $old);
        $pdo->prepare('DELETE FROM movim_det WHERE id_ingreso = ?')->execute([$old['id']]);
        $pdo->prepare('DELETE FROM movim_cab WHERE id_ingreso = ?')->execute([$old['id']]);
        litoral_stm_log($pdo, $old['id'], 'Eliminación', $old['tal'] . ' ' . $old['nro'], [
            litoral_stm_tipo_nom($old['tipo']) . ' · fecha ' . date('d/m/Y', strtotime($old['fecha'])) . ' · sucursal ' . $old['suc1']
                . ($old['tipo'] === 3 ? ' → ' . $old['suc2'] : ''),
            litoral_stm_items_txt($old['items']),
        ]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'Movimiento ' . $old['tal'] . ' ' . $old['nro'] . ' eliminado: el stock volvió atrás y quedó en el historial.';
}

function litoral_stm_lista(PDO $pdo, array $f)
{
    $sql = 'SELECT TOP 150 c.id_ingreso, c.fecha, c.tipo, RTRIM(ISNULL(c.tal_Cod,\'\')) AS tal, RTRIM(ISNULL(c.tal_nro,\'\')) AS nro,
            c.suc_1, c.suc_2,
            (SELECT COUNT(*) FROM movim_det d WHERE d.id_ingreso = c.id_ingreso) AS items,
            (SELECT SUM(d.cantidad) FROM movim_det d WHERE d.id_ingreso = c.id_ingreso) AS unidades,
            COALESCE((SELECT TOP 1 l.usuario FROM movim_log l WHERE l.id_ingreso = c.id_ingreso ORDER BY l.id),
                (SELECT TOP 1 m.usuario FROM mov_stock m WHERE m.tal_nro = c.tal_nro AND m.tal_Cod = c.tal_Cod)) AS usuario,
            (SELECT COUNT(*) FROM movim_log l WHERE l.id_ingreso = c.id_ingreso AND l.accion = \'Modificación\') AS mods
        FROM movim_cab c WHERE c.tipo IN (1, 2, 3)';
    $args = [];
    $tipo = (int)($f['tipo'] ?? 0);
    if (in_array($tipo, [1, 2, 3], true)) {
        $sql .= ' AND c.tipo = ?';
        $args[] = $tipo;
    }
    foreach (['desde' => '>=', 'hasta' => '<='] as $k => $op) {
        $d = DateTime::createFromFormat('Y-m-d', (string)($f[$k] ?? ''));
        if ($d) {
            $sql .= ' AND CAST(c.fecha AS date) ' . $op . ' ?';
            $args[] = $d->format('Ymd');
        }
    }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $sql .= ' AND (c.tal_nro LIKE ? OR EXISTS (SELECT 1 FROM movim_det d WHERE d.id_ingreso = c.id_ingreso AND d.art_cod LIKE ?))';
        $args[] = '%' . $q . '%';
        $args[] = '%' . $q . '%';
    }
    $sql .= ' ORDER BY c.id_ingreso DESC';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id' => (int)$r['id_ingreso'],
            'fecha' => $r['fecha'] ? date('d/m/Y', strtotime((string)$r['fecha'])) : '',
            'tipo' => (int)$r['tipo'],
            'tipoNom' => litoral_stm_tipo_nom($r['tipo']),
            'cte' => litoral_tab_str($r['tal']) . ' ' . litoral_tab_str($r['nro']),
            'suc1' => (int)$r['suc_1'],
            'suc2' => (int)$r['tipo'] === 3 ? (int)$r['suc_2'] : '',
            'items' => (int)$r['items'],
            'unidades' => litoral_num_corto($r['unidades'] ?? 0),
            'usuario' => litoral_tab_str($r['usuario'] ?? ''),
            'mods' => (int)$r['mods'],
        ];
    }
    return $out;
}

function litoral_stm_log_lista(PDO $pdo, $id)
{
    $st = $pdo->prepare('SELECT fecha, usuario, accion, detalle FROM movim_log WHERE id_ingreso = ? ORDER BY id');
    $st->execute([(int)$id]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'fecha' => date('d/m/Y H:i', strtotime((string)$r['fecha'])),
            'usuario' => litoral_tab_str($r['usuario'] ?? ''),
            'accion' => litoral_tab_str($r['accion']),
            'detalle' => (string)($r['detalle'] ?? ''),
        ];
    }
    return $out;
}

function litoral_stm_ficha(PDO $pdo, $id)
{
    $cab = litoral_stm_cab($pdo, $id);
    if (!$cab) {
        return null;
    }
    $dets = [];
    $series = litoral_serie_de_ref($pdo, 'MOV', $cab['id']);
    foreach ($cab['items'] as $cod => $cant) {
        $a = litoral_kit_art($pdo, $cod);
        $dets[] = [
            'codigo' => $cod,
            'nombre' => $a['nombre'] ?? '(no existe)',
            'umed' => litoral_stm_umed($pdo, $cod),
            'cant' => litoral_num_corto($cant),
            'series' => $series[$cod] ?? [],
        ];
    }
    return [
        'mId' => $cab['id'],
        'mTipo' => $cab['tipo'],
        'mTipoNom' => litoral_stm_tipo_nom($cab['tipo']),
        'mCte' => $cab['tal'] . ' ' . $cab['nro'],
        'mFec' => $cab['fecha'],
        'mSuc' => $cab['suc1'],
        'mSuc2' => $cab['suc2'],
        'dets' => $dets,
        'log' => litoral_stm_log_lista($pdo, $cab['id']),
    ];
}

function litoral_stm_buscar_art(PDO $pdo, $q, $suc)
{
    $sql = 'SELECT TOP 40 LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) AS codigo,
            RTRIM(ISNULL(a.Descripcion, \'\')) AS nombre, s.stock_actual
        FROM Articulos a
        LEFT JOIN stock_art s ON s.suc_cod = ? AND s.art_cod = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))
        WHERE ISNULL(a.Kit, \'N\') <> \'S\' AND ISNULL(a.Activo, \'S\') <> \'N\'
          AND NOT EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))))';
    $args = [(int)$suc];
    if ($q !== '') {
        $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(a.CodigoB, \'\') LIKE ?)';
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like);
    }
    $sql .= ' ORDER BY a.Descripcion';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $items[] = [
            'codigo' => litoral_tab_str($r['codigo']),
            'nombre' => litoral_tab_str($r['nombre']),
            'extra' => 'Stock ' . litoral_num_corto($r['stock_actual'] ?? 0),
        ];
    }
    return $items;
}

function litoral_stm_proveedores(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT ' . litoral_tab_cast('pro_Cod') . ' AS id, RTRIM(ISNULL(pro_RazSoc,\'\')) AS nom FROM proveedor ORDER BY pro_RazSoc')->fetchAll() as $r) {
        $out[litoral_tab_str($r['id'])] = litoral_tab_str($r['nom']);
    }
    return $out;
}

// Opciones del árbol de clasificación en orden jerárquico: [id, nom con sangría].
function litoral_stm_clasif_opciones()
{
    $tree = litoral_clasif_tree();
    $hijos = [];
    foreach ($tree['items'] as $it) {
        $hijos[$it['padre']][] = $it;
    }
    $out = [];
    $walk = static function ($padre, $prof) use (&$walk, &$out, $hijos) {
        $lista = $hijos[$padre] ?? [];
        usort($lista, static function ($a, $b) {
            return strcasecmp($a['nom'], $b['nom']);
        });
        foreach ($lista as $it) {
            $out[] = [$it['id'], str_repeat('— ', $prof) . $it['nom']];
            if ($prof < 3) {
                $walk($it['id'], $prof + 1);
            }
        }
    };
    $walk('', 0);
    return $out;
}

// Códigos de artículo clasificados en el nodo o en cualquiera de sus descendientes.
function litoral_stm_clasif_codigos($nodo)
{
    $data = litoral_clasif_load();
    $hijos = [];
    foreach ($data['items'] as $it) {
        $hijos[(string)($it['padre'] ?? '')][] = (string)$it['id'];
    }
    $set = [(string)$nodo => true];
    $pend = [(string)$nodo];
    while ($pend) {
        foreach ($hijos[array_pop($pend)] ?? [] as $h) {
            if (!isset($set[$h])) {
                $set[$h] = true;
                $pend[] = $h;
            }
        }
    }
    $out = [];
    foreach ($data['articulos'] as $cod => $leaf) {
        if (isset($set[(string)$leaf])) {
            $out[(string)$cod] = true;
        }
    }
    return $out;
}

function litoral_stm_cero_lista(PDO $pdo, $suc, $prv, $nodo)
{
    $sql = 'SELECT s.art_cod, s.stock_actual, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre, a.Kit, a.Activo,
            ' . litoral_tab_cast('a.CodP') . ' AS prv, RTRIM(ISNULL(p.pro_RazSoc,\'\')) AS prv_nom,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = s.art_cod) THEN 1 ELSE 0 END AS en_kit_cab
        FROM stock_art s
        JOIN Articulos a ON ' . litoral_tab_cast('a.Codigo') . ' = s.art_cod
        LEFT JOIN proveedor p ON p.pro_Cod = a.CodP
        WHERE s.suc_cod = ? AND s.stock_actual < 0';
    $args = [(int)$suc];
    if ($prv !== '') {
        $sql .= ' AND ' . litoral_tab_cast('a.CodP') . ' = ?';
        $args[] = $prv;
    }
    $st = $pdo->prepare($sql . ' ORDER BY s.art_cod');
    $st->execute($args);
    $codigos = $nodo !== '' ? litoral_stm_clasif_codigos($nodo) : null;
    $items = [];
    $omitidos = [];
    foreach ($st->fetchAll() as $r) {
        $cod = litoral_tab_str($r['art_cod']);
        if ($codigos !== null && !isset($codigos[$cod])) {
            continue;
        }
        $row = [
            'codigo' => $cod,
            'nombre' => litoral_tab_str($r['nombre']),
            'proveedor' => litoral_tab_str($r['prv_nom']),
            'stock' => round((float)$r['stock_actual'], 2),
            'ajuste' => round(-(float)$r['stock_actual'], 2),
        ];
        if (litoral_art_sn($r['Kit'] ?? '') || !empty($r['en_kit_cab'])) {
            $omitidos[] = $row + ['motivo' => 'Es un kit'];
        } elseif (litoral_serie_usa($pdo, $cod)) {
            $omitidos[] = $row + ['motivo' => 'Usa número de serie: se ajusta con un ingreso cargando las series'];
        } elseif (!litoral_art_sn($r['Activo'] ?? 'S')) {
            $omitidos[] = $row + ['motivo' => 'Artículo dado de baja'];
        } else {
            $items[] = $row;
        }
    }
    return ['items' => $items, 'omitidos' => $omitidos];
}

function litoral_stm_cero_aplicar(PDO $pdo, array $v)
{
    $suc = (int)($v['suc'] ?? 0);
    $prv = litoral_tab_str($v['prv'] ?? '');
    $nodo = litoral_tab_str($v['nodo'] ?? '');
    if (!isset(litoral_stm_sucursales($pdo)[$suc])) {
        throw new DomainException('Seleccioná la sucursal.');
    }
    $lista = litoral_stm_cero_lista($pdo, $suc, $prv, $nodo)['items'];
    if (!$lista) {
        throw new DomainException('No quedan artículos con stock negativo para ese filtro.');
    }
    $esperados = array_map('strval', (array)($v['codigos'] ?? []));
    $actuales = array_column($lista, 'codigo');
    sort($esperados);
    sort($actuales);
    if ($esperados !== $actuales) {
        throw new DomainException('El stock cambió desde la vista previa. Volvé a generarla antes de aplicar.');
    }
    $dets = [];
    foreach ($lista as $r) {
        $dets[] = ['codigo' => $r['codigo'], 'cant' => $r['ajuste']];
    }
    $filtro = [];
    if ($prv !== '') {
        $filtro[] = 'proveedor ' . (litoral_stm_proveedores($pdo)[$prv] ?? $prv);
    }
    if ($nodo !== '') {
        foreach (litoral_stm_clasif_opciones() as $o) {
            if ($o[0] === $nodo) {
                $filtro[] = 'clasificación ' . trim(str_replace('—', '', $o[1]));
            }
        }
    }
    $msg = litoral_stm_alta($pdo, 1, ['sFec' => date('Y-m-d'), 'sSuc' => $suc, 'sTal' => $v['tal'] ?? ''], $dets, [
        'nombre' => 'Ajuste a cero',
        'accion' => 'Dejar en cero',
        'nota' => 'Negativos llevados a 0' . ($filtro ? ' · ' . implode(' · ', $filtro) : ' · sin filtro'),
    ]);
    return 'Dejar en cero aplicado. ' . $msg;
}

function litoral_stm_ajax($itemId)
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    litoral_stm_ensure($pdo);
    $suc = (int)($_GET['suc'] ?? 1);
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    try {
        if ($ajax === 'buscar') {
            litoral_json(['ok' => true, 'items' => litoral_stm_buscar_art($pdo, trim((string)($_GET['q'] ?? '')), $suc)]);
        }
        if ($ajax === 'art') {
            $row = litoral_stm_art($pdo, (string)($_GET['id'] ?? ''), $suc);
            if (!$row) {
                litoral_json(['ok' => false, 'error' => 'El código de artículo ingresado no existe.']);
            }
            if ($row['baja']) {
                litoral_json(['ok' => false, 'error' => 'El código de artículo ingresado no está activo.']);
            }
            if ($row['kit']) {
                litoral_json(['ok' => false, 'error' => 'Los kits no se pueden cargar en esta pantalla.']);
            }
            litoral_json(['ok' => true, 'row' => $row]);
        }
        if ($ajax === 'series-disp') {
            litoral_json(['ok' => true, 'items' => litoral_serie_stock($pdo, (string)($_GET['id'] ?? ''), $suc)]);
        }
        if ($ajax === 'talonarios') {
            litoral_json(['ok' => true, 'items' => litoral_stm_talonarios($pdo, $suc)]);
        }
        if ($ajax === 'ultimos') {
            litoral_json(['ok' => true, 'items' => litoral_stm_lista($pdo, ['tipo' => litoral_stm_tipo($itemId)])]);
        }
        if ($ajax === 'movs') {
            litoral_json(['ok' => true, 'items' => litoral_stm_lista($pdo, $_GET)]);
        }
        if ($ajax === 'mov') {
            $row = litoral_stm_ficha($pdo, (int)($_GET['id'] ?? 0));
            if (!$row) {
                litoral_json(['ok' => false, 'error' => 'No se encontró el movimiento.']);
            }
            litoral_json(['ok' => true, 'row' => $row]);
        }
        if ($ajax === 'grabar' && $post) {
            $body = litoral_body();
            litoral_grabar_ok(litoral_stm_alta($pdo, litoral_stm_tipo($itemId), $body['values'] ?? [], $body['dets'] ?? []));
        }
        if ($ajax === 'modificar' && $post) {
            $body = litoral_body();
            litoral_grabar_ok(litoral_stm_modificar($pdo, (int)($body['id'] ?? 0), $body['values'] ?? [], $body['dets'] ?? []));
        }
        if ($ajax === 'cero-lista') {
            litoral_json(['ok' => true] + litoral_stm_cero_lista($pdo, $suc,
                litoral_tab_str($_GET['prv'] ?? ''), litoral_tab_str($_GET['nodo'] ?? '')));
        }
        if ($ajax === 'cero-aplicar' && $post) {
            litoral_grabar_ok(litoral_stm_cero_aplicar($pdo, litoral_body()));
        }
        if ($ajax === 'borrar' && $post) {
            $body = litoral_body();
            litoral_grabar_ok(litoral_stm_borrar($pdo, (int)($body['id'] ?? 0)));
        }
    } catch (DomainException $e) {
        litoral_grabar_fail($e->getMessage());
    } catch (Throwable $e) {
        litoral_grabar_fail(litoral_err_txt($e, 'No se pudo grabar: '));
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}
