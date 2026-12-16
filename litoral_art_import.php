<?php
// Artículos › Importar: alta y actualización masiva desde Excel (.xlsx) o CSV.
// Paso 1 "revisar": lee la planilla, valida fila por fila y deja el resultado en sesión.
// Paso 2 "importar": graba lo revisado en una sola transacción. El stock no se toca.
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_clasif.php';

const LITORAL_IMP_MAX_FILAS = 5000;
const LITORAL_IMP_MAX_BYTES = 8388608;

function litoral_imp_norm($s)
{
    $s = preg_replace('~\(.*?\)~u', '', (string)$s);
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return preg_replace('~[^a-z0-9]~', '', $s);
}

/** Columnas de la planilla: clave => [encabezado, alias normalizados]. Los niveles de clasificación salen de Parámetros. */
function litoral_imp_cols(array $niveles)
{
    $c = [
        'codigo' => ['Código', ['codigo', 'cod', 'codigoarticulo', 'articulo']],
        'descripcion' => ['Descripción', ['descripcion', 'nombre', 'detalle', 'desc']],
        'barras' => ['Código de barras', ['codigodebarras', 'codigobarras', 'barras', 'ean', 'codbarras']],
        'proveedor' => ['Proveedor', ['proveedor', 'codproveedor', 'codigoproveedor', 'prov']],
    ];
    foreach ($niveles as $nv) {
        $i = (int)$nv['nivel'];
        $c['nivel' . $i] = [(string)$nv['nom'], [litoral_imp_norm($nv['nom']), 'nivel' . $i]];
    }
    $c += [
        'unidad' => ['Unidad de medida', ['unidaddemedida', 'unidad', 'um', 'unidadmedida']],
        'uxb' => ['Unidades x bulto', ['unidadesxbulto', 'unidadesporbulto', 'uxb', 'bulto']],
        'iva' => ['IVA %', ['iva', 'alicuotaiva', 'tasaiva', 'alicuota']],
        'costo' => ['Costo', ['costo', 'preciocosto', 'preciodecosto']],
        'margen' => ['Margen %', ['margen', 'utilidad', 'ganancia']],
        'smin' => ['Stock mínimo', ['stockminimo', 'smin', 'minimo']],
        'dolar' => ['Precio dólar (S/N)', ['preciodolar', 'dolar', 'endolares']],
        'stock' => ['Controla stock (S/N)', ['controlastock', 'controla']],
        'notas' => ['Notas', ['notas', 'nota', 'observaciones']],
    ];
    return $c;
}

function litoral_imp_niveles()
{
    $out = [];
    foreach (litoral_clasif_niveles() as $nv) {
        if (!empty($nv['activo'])) {
            $out[] = $nv;
        }
    }
    return $out;
}

// ---------- Lectura de archivos ----------

function litoral_imp_leer($nombre, $bin)
{
    $ext = strtolower(pathinfo((string)$nombre, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        return litoral_imp_xlsx($bin);
    }
    if ($ext === 'csv' || $ext === 'txt') {
        return litoral_imp_csv($bin);
    }
    if ($ext === 'xls') {
        throw new DomainException('El formato .xls (Excel 97-2003) no se puede leer. En Excel: Archivo › Guardar como › Libro de Excel (.xlsx) o CSV.');
    }
    throw new DomainException('Subí un archivo .xlsx o .csv.');
}

function litoral_imp_csv($bin)
{
    if (strncmp($bin, "\xEF\xBB\xBF", 3) === 0) {
        $bin = substr($bin, 3);
    } elseif (!mb_check_encoding($bin, 'UTF-8')) {
        $bin = mb_convert_encoding($bin, 'UTF-8', 'Windows-1252');
    }
    $prim = strtok($bin, "\n");
    $sep = ';';
    $max = -1;
    foreach ([';', ',', "\t"] as $s) {
        $n = substr_count((string)$prim, $s);
        if ($n > $max) {
            $max = $n;
            $sep = $s;
        }
    }
    $fh = fopen('php://temp', 'w+');
    fwrite($fh, $bin);
    rewind($fh);
    $rows = [];
    while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
        $rows[] = $r;
        if (count($rows) > LITORAL_IMP_MAX_FILAS + 1) {
            break;
        }
    }
    fclose($fh);
    return $rows;
}

function litoral_imp_xlsx_num($v)
{
    if (!is_numeric($v)) {
        return $v;
    }
    if (stripos($v, 'e') !== false || strpos($v, '.') !== false) {
        $f = (float)$v;
        if (abs($f - round($f)) < 1e-9 && abs($f) < 1e15) {
            return sprintf('%.0f', $f);
        }
        return rtrim(rtrim(sprintf('%.6F', $f), '0'), '.');
    }
    return $v;
}

function litoral_imp_xlsx($bin)
{
    if (!class_exists('ZipArchive')) {
        throw new DomainException('Falta la extensión zip de PHP para leer Excel. Guardá la planilla como CSV.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'limp');
    file_put_contents($tmp, $bin);
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        throw new DomainException('El archivo no es un Excel .xlsx válido.');
    }
    try {
        $strings = [];
        $ss = $zip->getFromName('xl/sharedStrings.xml');
        if ($ss !== false) {
            $x = @simplexml_load_string($ss);
            if ($x) {
                foreach ($x->si as $si) {
                    $t = '';
                    if (isset($si->t)) {
                        $t = (string)$si->t;
                    }
                    foreach ($si->r as $r) {
                        $t .= (string)$r->t;
                    }
                    $strings[] = $t;
                }
            }
        }
        $hoja = 'xl/worksheets/sheet1.xml';
        $wb = @simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'));
        $rels = @simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
        if ($wb && $rels && isset($wb->sheets->sheet[0])) {
            $rid = (string)$wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rels->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $t = ltrim((string)$rel['Target'], '/');
                    $hoja = strpos($t, 'xl/') === 0 ? $t : 'xl/' . $t;
                }
            }
        }
        $xml = $zip->getFromName($hoja);
        if ($xml === false) {
            throw new DomainException('No se encontró la primera hoja del Excel.');
        }
        $sh = @simplexml_load_string($xml);
        if (!$sh) {
            throw new DomainException('No se pudo leer la hoja del Excel.');
        }
        $rows = [];
        foreach ($sh->sheetData->row as $row) {
            $vals = [];
            foreach ($row->c as $c) {
                $ref = preg_replace('~\d+~', '', (string)$c['r']);
                $col = 0;
                foreach (str_split($ref) as $ch) {
                    $col = $col * 26 + (ord($ch) - 64);
                }
                $t = (string)$c['t'];
                if ($t === 's') {
                    $v = $strings[(int)$c->v] ?? '';
                } elseif ($t === 'inlineStr') {
                    $v = (string)$c->is->t;
                    foreach ($c->is->r as $r) {
                        $v .= (string)$r->t;
                    }
                } elseif ($t === 'b') {
                    $v = (string)$c->v === '1' ? 'S' : 'N';
                } else {
                    $v = litoral_imp_xlsx_num((string)$c->v);
                }
                $vals[max(0, $col - 1)] = $v;
            }
            $fila = [];
            $hasta = $vals ? max(array_keys($vals)) : -1;
            for ($i = 0; $i <= $hasta; $i++) {
                $fila[] = $vals[$i] ?? '';
            }
            $rows[(int)$row['r'] - 1] = $fila;
            if (count($rows) > LITORAL_IMP_MAX_FILAS + 1) {
                break;
            }
        }
        if (!$rows) {
            return [];
        }
        $out = [];
        for ($i = 0, $n = max(array_keys($rows)); $i <= $n; $i++) {
            $out[] = $rows[$i] ?? [];
        }
        return $out;
    } finally {
        $zip->close();
        @unlink($tmp);
    }
}

// ---------- Interpretación de valores ----------

function litoral_imp_num($s, &$ok)
{
    $s = str_replace([' ', '$', '%'], '', trim((string)$s));
    $ok = true;
    if ($s === '') {
        return null;
    }
    $c = strrpos($s, ',');
    $p = strrpos($s, '.');
    if ($c !== false && $p !== false) {
        $s = $c > $p ? str_replace(',', '.', str_replace('.', '', $s)) : str_replace(',', '', $s);
    } elseif ($c !== false) {
        $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
    } elseif (substr_count($s, '.') > 1) {
        $s = str_replace('.', '', $s);
    }
    if (!is_numeric($s)) {
        $ok = false;
        return null;
    }
    return (float)$s;
}

function litoral_imp_sn($s, &$ok)
{
    $ok = true;
    $v = litoral_imp_norm($s);
    if ($v === '') {
        return null;
    }
    if (in_array($v, ['s', 'si', '1', 'x', 'true', 'verdadero'], true)) {
        return 'S';
    }
    if (in_array($v, ['n', 'no', '0', 'false', 'falso'], true)) {
        return 'N';
    }
    $ok = false;
    return null;
}

function litoral_imp_fmt($v)
{
    return rtrim(rtrim(number_format((float)$v, 4, ',', ''), '0'), ',');
}

/** Catálogos para validar: proveedores, unidades, IVA, clasificación y artículos existentes. */
function litoral_imp_catalogos(PDO $pdo)
{
    $cat = ['prov' => [], 'provNom' => [], 'um' => [], 'umNom' => [], 'iva' => [], 'ivaTasa' => [], 'arts' => [], 'barras' => [], 'clasif' => []];
    foreach ($pdo->query('SELECT pro_Cod, RTRIM(ISNULL(pro_RazSoc, \'\')) AS nom FROM proveedor') as $r) {
        $cod = (string)(int)$r['pro_Cod'];
        $cat['prov'][$cod] = $r['nom'];
        $cat['provNom'][litoral_imp_norm($r['nom'])][] = $cod;
    }
    foreach ($pdo->query('SELECT RTRIM(ume_Cod) AS c, RTRIM(ISNULL(ume_Desc, \'\')) AS d FROM UniMed') as $r) {
        $cat['um'][(string)$r['c']] = $r['d'];
        $cat['umNom'][litoral_imp_norm($r['d'])] = (string)$r['c'];
    }
    foreach ($pdo->query('SELECT tiv_Cod, tiv_Insc FROM TIva') as $r) {
        $cod = str_pad((string)(int)$r['tiv_Cod'], 2, '0', STR_PAD_LEFT);
        $cat['iva'][$cod] = (float)$r['tiv_Insc'];
        $cat['ivaTasa'][number_format((float)$r['tiv_Insc'], 2, '.', '')] = $cod;
    }
    $q = $pdo->query('SELECT LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) AS cod, RTRIM(ISNULL(Descripcion, \'\')) AS des, RTRIM(ISNULL(CodigoB, \'\')) AS bar,
        CodP, RTRIM(ISNULL(UnidadMedida, \'\')) AS um, UxB, TaIva, Costo, PLi1, SMin, RTRIM(ISNULL(PDolar, \'N\')) AS dolar,
        RTRIM(ISNULL(ContStock, \'S\')) AS stock, RTRIM(ISNULL(nota, \'\')) AS nota, RTRIM(ISNULL(Kit, \'N\')) AS kit FROM articulos');
    foreach ($q as $r) {
        $cat['arts'][$r['cod']] = $r;
        if ($r['bar'] !== '') {
            $cat['barras'][$r['bar']] = $r['cod'];
        }
    }
    $data = litoral_clasif_load();
    foreach ($data['items'] as $it) {
        if (!empty($it['activo'])) {
            $cat['clasif'][(int)$it['nivel']][(string)($it['padre'] ?? '')][litoral_imp_norm($it['nom'])] = (string)$it['id'];
        }
    }
    $cat['clasifArt'] = $data['articulos'] ?? [];
    return $cat;
}

// ---------- Revisión ----------

function litoral_imp_revisar(PDO $pdo, array $rows, $modo)
{
    $par = litoral_par_get($pdo);
    $niveles = litoral_imp_niveles();
    $cols = litoral_imp_cols($niveles);
    while ($rows && !array_filter(array_map('trim', array_map('strval', $rows[0])), 'strlen')) {
        array_shift($rows);
    }
    if (!$rows) {
        throw new DomainException('La planilla está vacía.');
    }
    $head = array_shift($rows);
    $map = [];
    $ignoradas = [];
    foreach ($head as $i => $h) {
        $n = litoral_imp_norm($h);
        if ($n === '') {
            continue;
        }
        $clave = null;
        foreach ($cols as $k => $def) {
            if (in_array($n, $def[1], true)) {
                $clave = $k;
                break;
            }
        }
        if ($clave === null || isset($map[$clave])) {
            $ignoradas[] = trim((string)$h);
            continue;
        }
        $map[$clave] = $i;
    }
    if (!isset($map['codigo']) && !$par['art_aut']) {
        throw new DomainException('Falta la columna "Código" en la primera fila. Bajá la planilla modelo para ver los encabezados.');
    }
    if (!isset($map['descripcion']) && !isset($map['codigo'])) {
        throw new DomainException('No se reconocieron los encabezados de la primera fila. Bajá la planilla modelo para ver cómo tienen que llamarse.');
    }
    if (count($rows) > LITORAL_IMP_MAX_FILAS) {
        throw new DomainException('La planilla tiene más de ' . LITORAL_IMP_MAX_FILAS . ' filas. Partila en varios archivos.');
    }

    $cat = litoral_imp_catalogos($pdo);
    $out = [];
    $vistos = [];
    $barrasFile = [];
    foreach ($rows as $idx => $r) {
        $g = static function ($k) use ($map, $r) {
            return isset($map[$k]) ? trim((string)($r[$map[$k]] ?? '')) : '';
        };
        $vals = [];
        foreach (array_keys($cols) as $k) {
            $vals[$k] = $g($k);
        }
        if (!array_filter($vals, 'strlen')) {
            continue;
        }
        $fila = $idx + 2;
        $err = [];
        $aviso = [];
        $cod = $vals['codigo'];
        $existe = $cod !== '' && isset($cat['arts'][$cod]);
        $ant = $existe ? $cat['arts'][$cod] : null;
        $data = [];
        $leaf = null;

        if ($cod === '') {
            if (!$par['art_aut']) {
                $err[] = 'Falta el código.';
            }
        } else {
            if (mb_strlen($cod) > $par['art_long']) {
                $err[] = 'El código pasa los ' . $par['art_long'] . ' caracteres de Parámetros generales.';
            } elseif ($par['art_tipo'] === 0 && !preg_match('/^\d+$/', $cod) && !$existe) {
                $err[] = 'El código tiene que ser numérico (Parámetros generales).';
            } elseif (!preg_match('/^[A-Za-z0-9\-_.\/]+$/', $cod)) {
                $err[] = 'El código solo admite letras, números y - _ . /';
            }
            if (isset($vistos[$cod])) {
                $err[] = 'Código repetido en la planilla (también en la fila ' . $vistos[$cod] . ').';
            } else {
                $vistos[$cod] = $fila;
            }
        }
        if ($existe && $modo !== 'actualizar') {
            $out[] = ['fila' => $fila, 'codigo' => $cod, 'descripcion' => $ant['des'], 'estado' => 'saltea', 'msgs' => ['Ya existe: se saltea (modo solo altas).'], 'cambios' => []];
            continue;
        }
        $nuevo = !$existe;

        if ($vals['descripcion'] !== '') {
            if (mb_strlen($vals['descripcion']) > 80) {
                $err[] = 'La descripción pasa los 80 caracteres.';
            }
            $data['Descripcion'] = mb_substr($vals['descripcion'], 0, 80);
        } elseif ($nuevo) {
            $err[] = 'Falta la descripción.';
        }

        if ($vals['barras'] !== '') {
            if (mb_strlen($vals['barras']) > 40) {
                $err[] = 'El código de barras pasa los 40 caracteres.';
            }
            $data['CodigoB'] = $vals['barras'];
            $otro = $cat['barras'][$vals['barras']] ?? null;
            if ($otro !== null && $otro !== $cod) {
                $aviso[] = 'El código de barras ya lo tiene el artículo ' . $otro . '.';
            }
            if (isset($barrasFile[$vals['barras']])) {
                $aviso[] = 'Código de barras repetido en la planilla (fila ' . $barrasFile[$vals['barras']] . ').';
            } else {
                $barrasFile[$vals['barras']] = $fila;
            }
        }

        if ($vals['proveedor'] !== '') {
            $p = $vals['proveedor'];
            $pc = preg_match('/^\d+$/', $p) ? (string)(int)$p : null;
            if ($pc !== null && isset($cat['prov'][$pc])) {
                $data['CodP'] = $pc;
            } else {
                $m = $cat['provNom'][litoral_imp_norm($p)] ?? [];
                if (count($m) === 1) {
                    $data['CodP'] = $m[0];
                } elseif (count($m) > 1) {
                    $err[] = 'Hay más de un proveedor llamado "' . $p . '": poné el código.';
                } else {
                    $err[] = 'El proveedor "' . $p . '" no existe. Dalo de alta en Tablas generales › Proveedores.';
                }
            }
        } elseif ($nuevo) {
            $err[] = 'Falta el proveedor.';
        }

        $algunNivel = false;
        foreach ($niveles as $nv) {
            if ($vals['nivel' . $nv['nivel']] !== '') {
                $algunNivel = true;
            }
        }
        if ($niveles && ($nuevo || $algunNivel)) {
            $padre = '';
            foreach ($niveles as $nv) {
                $i = (int)$nv['nivel'];
                $nom = $vals['nivel' . $i];
                if ($nom === '') {
                    $err[] = $nuevo ? 'Falta ' . $nv['nom'] . '.' : 'Para cambiar la clasificación completá todos los niveles (falta ' . $nv['nom'] . ').';
                    break;
                }
                $id = $cat['clasif'][$i][$padre][litoral_imp_norm($nom)] ?? null;
                if ($id === null) {
                    $err[] = $nv['nom'] . ' "' . $nom . '" no existe' . ($padre !== '' ? ' dentro del nivel anterior' : '')
                        . '. Cargalo en Artículos › Clasificación.';
                    break;
                }
                $padre = $id;
                $leaf = $id;
            }
        }

        if ($vals['unidad'] !== '') {
            $u = $vals['unidad'];
            if (isset($cat['um'][$u])) {
                $data['UnidadMedida'] = $u;
            } elseif (isset($cat['umNom'][litoral_imp_norm($u)])) {
                $data['UnidadMedida'] = $cat['umNom'][litoral_imp_norm($u)];
            } else {
                $err[] = 'La unidad de medida "' . $u . '" no existe. Cargala en Artículos › Unidades de medida.';
            }
        } elseif ($nuevo) {
            $err[] = 'Falta la unidad de medida.';
        }

        if ($vals['iva'] !== '') {
            $num = litoral_imp_num($vals['iva'], $ok);
            $tasa = $ok && $num !== null ? number_format($num, 2, '.', '') : '';
            if ($tasa !== '' && isset($cat['ivaTasa'][$tasa])) {
                $data['TaIva'] = $cat['ivaTasa'][$tasa];
            } else {
                $err[] = 'IVA "' . $vals['iva'] . '" no coincide con ninguna tasa cargada (' . implode(', ', array_map('litoral_imp_fmt', $cat['iva'])) . ').';
            }
        } elseif ($nuevo) {
            $err[] = 'Falta el IVA %.';
        }

        foreach (['uxb' => ['UxB', 'Unidades x bulto', false], 'costo' => ['Costo', 'Costo', true], 'margen' => ['PLi1', 'Margen %', true], 'smin' => ['SMin', 'Stock mínimo', false]] as $k => $d) {
            if ($vals[$k] === '') {
                if ($nuevo && $d[2]) {
                    $err[] = 'Falta ' . $d[1] . '.';
                }
                continue;
            }
            $num = litoral_imp_num($vals[$k], $ok);
            if (!$ok || $num < 0 || $num > 999999999) {
                $err[] = $d[1] . ': "' . $vals[$k] . '" no es un número válido.';
                continue;
            }
            $data[$d[0]] = $num;
        }

        foreach (['dolar' => ['PDolar', 'Precio dólar'], 'stock' => ['ContStock', 'Controla stock']] as $k => $d) {
            if ($vals[$k] === '') {
                continue;
            }
            $v = litoral_imp_sn($vals[$k], $ok);
            if (!$ok) {
                $err[] = $d[1] . ': poné S o N (vino "' . $vals[$k] . '").';
                continue;
            }
            $data[$d[0]] = $v;
        }
        if ($existe && ($data['ContStock'] ?? '') === 'N' && function_exists('litoral_serie_usa') && litoral_serie_usa($pdo, $cod)) {
            $err[] = 'Usa número de serie: tiene que controlar stock.';
        }

        if ($vals['notas'] !== '') {
            if (mb_strlen($vals['notas']) > 150) {
                $aviso[] = 'Las notas se cortan a 150 caracteres.';
            }
            $data['nota'] = mb_substr($vals['notas'], 0, 150);
        }

        $cambios = [];
        $estado = $nuevo ? 'nuevo' : 'actualiza';
        if ($existe && !$err) {
            $antVal = ['Descripcion' => $ant['des'], 'CodigoB' => $ant['bar'], 'CodP' => (string)(int)$ant['CodP'], 'UnidadMedida' => $ant['um'],
                'TaIva' => str_pad((string)(int)$ant['TaIva'], 2, '0', STR_PAD_LEFT), 'UxB' => (float)$ant['UxB'], 'Costo' => (float)$ant['Costo'],
                'PLi1' => (float)$ant['PLi1'], 'SMin' => (float)$ant['SMin'], 'PDolar' => strtoupper($ant['dolar']) === 'S' ? 'S' : 'N',
                'ContStock' => strtoupper($ant['stock']) === 'N' ? 'N' : 'S', 'nota' => $ant['nota']];
            $nom = ['Descripcion' => 'Descripción', 'CodigoB' => 'Barras', 'CodP' => 'Proveedor', 'UnidadMedida' => 'Unidad', 'TaIva' => 'IVA',
                'UxB' => 'UxB', 'Costo' => 'Costo', 'PLi1' => 'Margen', 'SMin' => 'Stock mín.', 'PDolar' => 'Dólar', 'ContStock' => 'Controla stock', 'nota' => 'Notas'];
            foreach ($data as $col => $v) {
                $a = $antVal[$col];
                $igual = is_float($v) ? abs($v - (float)$a) < 0.00005 : (string)$v === (string)$a;
                if ($igual) {
                    unset($data[$col]);
                    continue;
                }
                $ver = static function ($x) use ($col, $cat) {
                    if ($col === 'TaIva') {
                        return isset($cat['iva'][$x]) ? litoral_imp_fmt($cat['iva'][$x]) . '%' : $x;
                    }
                    if ($col === 'CodP') {
                        return $cat['prov'][$x] ?? $x;
                    }
                    return is_float($x) ? litoral_imp_fmt($x) : ($x === '' ? '(vacío)' : $x);
                };
                $cambios[] = $nom[$col] . ': ' . $ver($a) . ' → ' . $ver($v);
            }
            if ($leaf !== null && (string)($cat['clasifArt'][$cod] ?? '') !== $leaf) {
                $cambios[] = 'Clasificación';
            } elseif ($leaf !== null) {
                $leaf = null;
            }
            if (!$data && $leaf === null) {
                $estado = 'igual';
            }
        }
        if ($err) {
            $estado = 'error';
        }
        $desc = $vals['descripcion'] !== '' ? $vals['descripcion'] : ($ant['des'] ?? '');
        $item = ['fila' => $fila, 'codigo' => $cod !== '' ? $cod : '(automático)', 'descripcion' => $desc, 'estado' => $estado,
            'msgs' => array_merge($err, $aviso), 'cambios' => $cambios];
        if ($estado === 'nuevo' || $estado === 'actualiza') {
            $item['_g'] = ['cod' => $cod, 'nuevo' => $nuevo, 'data' => $data, 'leaf' => $leaf, 'cl1' => $vals['nivel1'] !== '' ? ($cat['clasif'][1][''][litoral_imp_norm($vals['nivel1'])] ?? '') : ''];
        }
        $out[] = $item;
    }
    if (!$out) {
        throw new DomainException('La planilla no tiene filas con datos debajo de los encabezados.');
    }
    $cuenta = ['nuevo' => 0, 'actualiza' => 0, 'igual' => 0, 'saltea' => 0, 'error' => 0];
    foreach ($out as $o) {
        $cuenta[$o['estado']]++;
    }
    return ['filas' => $out, 'cuenta' => $cuenta, 'ignoradas' => $ignoradas];
}

// ---------- Importación ----------

function litoral_imp_grabar(PDO $pdo, array $filas)
{
    $altas = 0;
    $mods = 0;
    $clasif = [];
    $usu = litoral_usuario();
    $pdo->beginTransaction();
    try {
        $existe = $pdo->prepare('SELECT COUNT(*) FROM articulos WITH (UPDLOCK, HOLDLOCK) WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?');
        foreach ($filas as $f) {
            if (empty($f['_g'])) {
                continue;
            }
            $g = $f['_g'];
            $cod = $g['cod'];
            if ($g['nuevo']) {
                if ($cod === '') {
                    $cod = litoral_par_next_art($pdo, $g['cl1'], true);
                } else {
                    $existe->execute([$cod]);
                    $hay = (int)$existe->fetchColumn() > 0;
                    $existe->closeCursor();
                    if ($hay) {
                        throw new DomainException('Fila ' . $f['fila'] . ': el código ' . $cod . ' se dio de alta mientras revisabas. Volvé a revisar la planilla.');
                    }
                }
                $d = $g['data'] + ['CodigoB' => '', 'UxB' => 0, 'SMin' => 0, 'nota' => '', 'PDolar' => 'N', 'ContStock' => 'S'];
                $d += ['Codigo' => $cod, 'Coef' => 0, 'Kit' => 'N', 'Activo' => 'S', 'usuario' => $usu];
                $d['Codigo'] = $cod;
                $colsSql = array_map('litoral_ident', array_keys($d));
                $pdo->prepare('INSERT INTO articulos (' . implode(', ', $colsSql) . ', FechaMod) VALUES (' . implode(', ', array_fill(0, count($d), '?')) . ', GETDATE())')
                    ->execute(array_values($d));
                $altas++;
            } else {
                if ($g['data']) {
                    $sets = [];
                    foreach (array_keys($g['data']) as $c) {
                        $sets[] = litoral_ident($c) . ' = ?';
                    }
                    $args = array_values($g['data']);
                    $args[] = $usu;
                    $args[] = $cod;
                    $pdo->prepare('UPDATE articulos SET ' . implode(', ', $sets) . ', usuario = ?, FechaMod = GETDATE() WHERE LTRIM(RTRIM(CAST(Codigo AS varchar(40)))) = ?')
                        ->execute($args);
                }
                $mods++;
            }
            if ($g['leaf'] !== null && $g['leaf'] !== '') {
                $clasif[$cod] = $g['leaf'];
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if ($clasif) {
        $data = litoral_clasif_load();
        foreach ($clasif as $cod => $leaf) {
            $data['articulos'][$cod] = $leaf;
        }
        litoral_clasif_save($data);
    }
    return [$altas, $mods];
}

/** Dos filas de ejemplo armadas con proveedor, unidad, IVA y clasificación que existen, para que la planilla modelo se importe sin errores. */
function litoral_imp_ejemplos(PDO $pdo, array $niveles)
{
    $cat = litoral_imp_catalogos($pdo);
    $par = litoral_par_get($pdo);

    $prov = '';
    if ($cat['prov']) {
        $cods = array_keys($cat['prov']);
        sort($cods, SORT_NUMERIC);
        foreach ($cods as $c) {
            $c = (string)$c;
            if ($c !== '0' && trim($cat['prov'][$c]) !== '') {
                $prov = count($cat['provNom'][litoral_imp_norm($cat['prov'][$c])] ?? []) === 1 ? $cat['prov'][$c] : $c;
                break;
            }
        }
        if ($prov === '') {
            $prov = (string)$cods[0];
        }
    }

    $um = '';
    foreach (['UN', 'U', 'UNI', 'UNID'] as $u) {
        if (isset($cat['um'][$u])) {
            $um = $u;
            break;
        }
    }
    if ($um === '' && $cat['um']) {
        $um = (string)array_key_first($cat['um']);
    }
    if ($um !== '' && trim($cat['um'][$um]) !== '' && ($cat['umNom'][litoral_imp_norm($cat['um'][$um])] ?? '') === $um) {
        $um = $cat['um'][$um];
    }

    $tasas = array_values(array_unique(array_map('floatval', $cat['iva'])));
    $iva1 = in_array(21.0, $tasas, true) ? 21.0 : ($tasas[0] ?? null);
    $iva2 = in_array(10.5, $tasas, true) ? 10.5 : $iva1;

    $ruta = [];
    if ($niveles) {
        $hijos = [];
        foreach (litoral_clasif_load()['items'] as $it) {
            if (!empty($it['activo'])) {
                $hijos[(int)$it['nivel']][(string)($it['padre'] ?? '')][] = $it;
            }
        }
        $ult = (int)end($niveles)['nivel'];
        $buscar = static function ($nivel, $padre, array $camino) use (&$buscar, $hijos, $ult) {
            foreach ($hijos[$nivel][$padre] ?? [] as $it) {
                $c = array_merge($camino, [(string)$it['nom']]);
                if ($nivel === $ult) {
                    return $c;
                }
                $r = $buscar($nivel + 1, (string)$it['id'], $c);
                if ($r) {
                    return $r;
                }
            }
            return null;
        };
        $ruta = $buscar((int)reset($niveles)['nivel'], '', []) ?: [];
    }

    $codigo = static function ($base) use ($cat, $par) {
        if (!empty($par['art_aut'])) {
            return '';
        }
        $c = $base;
        for ($i = 2; isset($cat['arts'][$c]); $i++) {
            $c = $base . '-' . $i;
        }
        return $c;
    };
    $barras = '7790000000017';
    for ($n = 1; isset($cat['barras'][$barras]); $n++) {
        $barras = '77900000' . str_pad((string)(1700 + $n * 10), 5, '0', STR_PAD_LEFT);
    }

    $ej = [
        [$codigo('EJEMPLO-1'), 'Artículo de ejemplo 1', $barras, $iva1, '4500', '35', '1', '2', 'Fila de ejemplo: reemplazala por tus artículos'],
        [$codigo('EJEMPLO-2'), 'Artículo de ejemplo 2', '', $iva2, '2350,50', '40', '10', '0', 'Fila de ejemplo: reemplazala por tus artículos'],
    ];
    $out = [];
    foreach ($ej as $e) {
        $fila = [$e[0], $e[1], $e[2], $prov];
        foreach (array_values($niveles) as $i => $nv) {
            $fila[] = $ruta[$i] ?? '';
        }
        $out[] = array_merge($fila, [$um, $e[6], $e[3] !== null ? litoral_imp_fmt($e[3]) : '', $e[4], $e[5], $e[7], 'N', 'S', $e[8]]);
    }
    return $out;
}

function litoral_imp_modelo(PDO $pdo, $conArticulos)
{
    $niveles = litoral_imp_niveles();
    $cols = litoral_imp_cols($niveles);
    $filas = [];
    if ($conArticulos) {
        $cat = litoral_imp_catalogos($pdo);
        $nomItem = [];
        foreach (litoral_clasif_load()['items'] as $it) {
            $nomItem[(string)$it['id']] = (string)$it['nom'];
        }
        $dec = static function ($v) {
            return rtrim(rtrim(number_format((float)$v, 4, ',', ''), '0'), ',');
        };
        foreach ($cat['arts'] as $cod => $a) {
            if (strtoupper($a['kit']) === 'S') {
                continue;
            }
            $path = litoral_clasif_art_path($cod);
            $fila = [$cod, $a['des'], $a['bar'], (string)(int)$a['CodP']];
            foreach ($niveles as $nv) {
                $fila[] = $nomItem[$path[(int)$nv['nivel'] - 1]] ?? '';
            }
            $iva = $cat['iva'][str_pad((string)(int)$a['TaIva'], 2, '0', STR_PAD_LEFT)] ?? null;
            $fila = array_merge($fila, [$cat['um'][$a['um']] ?? $a['um'], $dec($a['UxB']), $iva !== null ? $dec($iva) : '', $dec($a['Costo']), $dec($a['PLi1']),
                $dec($a['SMin']), strtoupper($a['dolar']) === 'S' ? 'S' : 'N', strtoupper($a['stock']) === 'N' ? 'N' : 'S', $a['nota']]);
            $filas[] = $fila;
        }
    } else {
        $filas = litoral_imp_ejemplos($pdo, $niveles);
    }
    $bin = litoral_imp_xlsx_armar($cols, $filas);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . ($conArticulos ? 'articulos_' . date('Ymd') : 'planilla_articulos') . '.xlsx"');
    header('Content-Length: ' . strlen($bin));
    echo $bin;
    exit;
}

/** Arma un .xlsx de una hoja: encabezados resaltados y fijos, código y barras como texto, números como números y listas S/N. */
function litoral_imp_xlsx_armar(array $cols, array $filas)
{
    $keys = array_keys($cols);
    $letra = static function ($i) {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    };
    $x = static function ($s) {
        return htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };
    $numericas = ['uxb', 'iva', 'costo', 'margen', 'smin'];
    $texto = ['codigo', 'barras', 'proveedor'];
    $ancho = ['codigo' => 14, 'descripcion' => 40, 'barras' => 17, 'proveedor' => 30, 'unidad' => 16, 'uxb' => 10, 'iva' => 8, 'costo' => 12,
        'margen' => 10, 'smin' => 12, 'dolar' => 12, 'stock' => 14, 'notas' => 45];
    $ultFila = max(500, count($filas) + 200);

    $colsXml = '';
    foreach ($keys as $i => $k) {
        $n = $i + 1;
        $colsXml .= '<col min="' . $n . '" max="' . $n . '" width="' . ($ancho[$k] ?? 18) . '" customWidth="1"' . (in_array($k, $texto, true) ? ' style="2"' : '') . '/>';
    }
    $rows = '<row r="1">';
    foreach ($keys as $i => $k) {
        $rows .= '<c r="' . $letra($i) . '1" t="inlineStr" s="1"><is><t>' . $x($cols[$k][0]) . '</t></is></c>';
    }
    $rows .= '</row>';
    foreach ($filas as $ri => $fila) {
        $r = $ri + 2;
        $rows .= '<row r="' . $r . '">';
        foreach (array_values($fila) as $i => $v) {
            $v = (string)$v;
            if ($v === '' || !isset($keys[$i])) {
                continue;
            }
            $ref = $letra($i) . $r;
            if (in_array($keys[$i], $numericas, true)) {
                $num = litoral_imp_num($v, $ok);
                if ($ok && $num !== null) {
                    $rows .= '<c r="' . $ref . '"><v>' . $x(rtrim(rtrim(sprintf('%.4F', $num), '0'), '.')) . '</v></c>';
                    continue;
                }
            }
            $rows .= '<c r="' . $ref . '" t="inlineStr"' . (in_array($keys[$i], $texto, true) ? ' s="2"' : '') . '><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
        }
        $rows .= '</row>';
    }
    $valid = '';
    $sn = [];
    foreach (['dolar', 'stock'] as $k) {
        $i = array_search($k, $keys, true);
        if ($i !== false) {
            $sn[] = $letra($i) . '2:' . $letra($i) . $ultFila;
        }
    }
    if ($sn) {
        $valid = '<dataValidations count="1"><dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="S o N" error="Poné S o N."'
            . ' sqref="' . implode(' ', $sn) . '"><formula1>"S,N"</formula1></dataValidation></dataValidations>';
    }
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/><cols>' . $colsXml . '</cols><sheetData>' . $rows . '</sheetData>'
        . '<autoFilter ref="A1:' . $letra(count($keys) - 1) . '1"/>' . $valid . '</worksheet>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0B3D7A"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1"/>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Articulos" sheetId="1" r:id="rId1"/></sheets>'
            . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">Articulos!$A$1:$' . $letra(count($keys) - 1) . '$1</definedName></definedNames></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => $styles,
        'xl/worksheets/sheet1.xml' => $sheet,
    ];
    $tmp = tempnam(sys_get_temp_dir(), 'limp');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('No se pudo armar el Excel.');
    }
    foreach ($files as $n => $c) {
        $zip->addFromString($n, $c);
    }
    $zip->close();
    $bin = (string)file_get_contents($tmp);
    @unlink($tmp);
    return $bin;
}

function litoral_imp_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if ($ajax === 'modelo') {
        litoral_imp_modelo($pdo, !empty($_GET['con']));
    }
    if ($ajax === 'revisar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        $bin = base64_decode((string)($body['b64'] ?? ''), true);
        if ($bin === false || $bin === '') {
            litoral_json(['ok' => false, 'error' => 'No llegó el archivo. Elegilo de nuevo.']);
        }
        if (strlen($bin) > LITORAL_IMP_MAX_BYTES) {
            litoral_json(['ok' => false, 'error' => 'El archivo pasa los 8 MB. Partilo en varios.']);
        }
        try {
            $res = litoral_imp_revisar($pdo, litoral_imp_leer((string)($body['nombre'] ?? ''), $bin), ($body['modo'] ?? '') === 'actualizar' ? 'actualizar' : 'altas');
        } catch (DomainException $e) {
            litoral_json(['ok' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            litoral_json(['ok' => false, 'error' => litoral_err_txt($e, 'No se pudo leer la planilla: ')]);
        }
        $token = bin2hex(random_bytes(8));
        $_SESSION['lit_imp'] = ['token' => $token, 'filas' => $res['filas']];
        $vista = array_map(static function ($f) {
            unset($f['_g']);
            return $f;
        }, $res['filas']);
        litoral_json(['ok' => true, 'token' => $token, 'filas' => $vista, 'cuenta' => $res['cuenta'], 'ignoradas' => $res['ignoradas']]);
    }
    if ($ajax === 'importar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        $ses = $_SESSION['lit_imp'] ?? null;
        if (!$ses || !hash_equals((string)$ses['token'], (string)($body['token'] ?? ''))) {
            litoral_json(['ok' => false, 'error' => 'La revisión venció. Volvé a revisar la planilla.']);
        }
        try {
            [$altas, $mods] = litoral_imp_grabar($pdo, $ses['filas']);
        } catch (DomainException $e) {
            litoral_json(['ok' => false, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            litoral_json(['ok' => false, 'error' => litoral_err_txt($e, 'No se pudo importar (no se grabó nada): ')]);
        }
        unset($_SESSION['lit_imp']);
        litoral_json(['ok' => true, 'altas' => $altas, 'mods' => $mods]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_art_import()
{
    $pdo = litoral_db();
    $par = $pdo ? litoral_par_get($pdo) : ['art_aut' => false];
    $niveles = litoral_imp_niveles();
    $cols = litoral_imp_cols($niveles);
    echo '<div class="cli-abm imp-art">';
    echo '<p class="abm-hint">Alta o actualización de muchos artículos juntos desde Excel o CSV. Primero se revisa y recién al confirmar se graba.</p>';

    litoral_cli_sec_open('1 · Planilla');
    echo '<p class="abm-hint w12">Usá la <strong>planilla modelo</strong> (botón verde, a la derecha): trae los encabezados y 2 artículos de ejemplo cargados con datos de este sistema. '
        . 'Reemplazá los ejemplos por tus artículos (si los dejás, se importan como artículos nuevos). '
        . 'Para modificar lo que ya está cargado, bajá los artículos actuales, editalos y subilos en modo "actualizar".</p>';
    echo '<div class="w12 imp-links">'
        . '<a class="btn ghost" href="dashboardLitoral.php?item=articulos-importar&amp;ajax=modelo&amp;con=1">Bajar artículos actuales (para modificar)</a></div>';
    echo '<p class="abm-hint w12">Columnas: <strong>' . coscal_h(implode(' · ', array_map(static function ($d) { return $d[0]; }, $cols))) . '</strong>. '
        . 'La primera fila son los encabezados; el orden de las columnas no importa y las que no uses se pueden borrar. '
        . 'Proveedor: código o razón social. ' . ($niveles ? 'Clasificación y u' : 'U') . 'nidad: el nombre, tal como está cargado. IVA: la tasa (21, 10,5…). '
        . ($par['art_aut'] ? 'Código vacío = lo asigna el sistema. ' : '')
        . 'Lo que no exista (proveedor, ' . ($niveles ? 'clasificación, ' : '') . 'unidad) marca la fila con error: primero hay que darlo de alta. '
        . 'El stock no se importa: se carga después con Compras o Movimientos de stock.</p>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('2 · Archivo');
    echo '<div class="w5"><label for="impArch">Archivo Excel (.xlsx) o CSV</label><input id="impArch" type="file" accept=".xlsx,.csv,.txt"></div>';
    echo '<div class="w4"><span class="mini-lbl">Si el código ya existe</span>'
        . '<label class="check"><input type="radio" name="impModo" value="altas" checked> Solo altas nuevas: los existentes se saltean</label>'
        . '<label class="check"><input type="radio" name="impModo" value="actualizar"> Altas y actualizar existentes (las celdas vacías no cambian nada)</label></div>';
    echo '<div class="w3 imp-modelo"><a class="btn imp-btn-modelo" href="dashboardLitoral.php?item=articulos-importar&amp;ajax=modelo" download>Descargar planilla modelo</a></div>';
    echo '<div class="w12"><button type="button" class="btn" id="btnRevisar" disabled>Revisar planilla</button></div>';
    litoral_cli_sec_close();

    echo '<div id="impErr" class="cli-err" hidden></div>';
    echo '<section id="impRes" hidden>';
    litoral_cli_sec_open('3 · Revisión');
    echo '<div class="w12 imp-cuenta" id="impCuenta"></div>';
    echo '<p class="abm-hint w12" id="impIgn" hidden></p>';
    echo '<div class="w12 imp-filtro" id="impFiltro"></div>';
    echo '<div class="w12"><div class="cat-scroll imp-scroll"><table class="cat-det" id="impTbl"><thead><tr>'
        . '<th>Fila</th><th>Código</th><th>Descripción</th><th>Estado</th><th>Detalle</th></tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '<div class="form-actions"><button type="button" class="btn" id="btnImportar" disabled>Importar</button>'
        . '<button type="button" class="btn ghost" id="btnOtra">Revisar otra planilla</button></div>';
    echo '</section>';
    echo '<div class="imp-ok" id="impOk" hidden></div>';
    echo '</div>';
    echo <<<'JS'
<script>
(function () {
  var B = 'dashboardLitoral.php?item=articulos-importar&ajax=';
  var EST = { nuevo: 'Nuevo', actualiza: 'Actualiza', igual: 'Sin cambios', saltea: 'Se saltea', error: 'Error' };
  var arch = document.getElementById('impArch'), btnRev = document.getElementById('btnRevisar'), btnImp = document.getElementById('btnImportar');
  var err = document.getElementById('impErr'), res = document.getElementById('impRes'), okBox = document.getElementById('impOk');
  var datos = null, filtro = 'todos';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fallo(t) { err.textContent = t; err.hidden = !t; }
  function post(acc, body) {
    return fetch(B + acc, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  function modo() { var r = document.querySelector('input[name="impModo"]:checked'); return r ? r.value : 'altas'; }
  arch.addEventListener('change', function () { btnRev.disabled = !arch.files.length; fallo(''); });
  document.querySelectorAll('input[name="impModo"]').forEach(function (r) {
    r.addEventListener('change', function () { if (datos) { res.hidden = true; datos = null; } });
  });
  btnRev.addEventListener('click', function () {
    var f = arch.files[0];
    if (!f) return;
    if (f.size > 8 * 1024 * 1024) { fallo('El archivo pasa los 8 MB. Partilo en varios.'); return; }
    fallo('');
    okBox.hidden = true;
    btnRev.disabled = true;
    btnRev.textContent = 'Revisando…';
    var rd = new FileReader();
    rd.onload = function () {
      var b64 = String(rd.result).split(',')[1] || '';
      post('revisar', { nombre: f.name, b64: b64, modo: modo() }).then(function (j) {
        if (!j.ok) { fallo(j.error || 'No se pudo revisar.'); res.hidden = true; return; }
        datos = j;
        filtro = j.cuenta.error ? 'error' : 'todos';
        pintar();
        res.hidden = false;
        res.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }).catch(function () { fallo('No se pudo revisar: se cortó la conexión o la sesión venció.'); })
        .then(function () { btnRev.disabled = false; btnRev.textContent = 'Revisar planilla'; });
    };
    rd.readAsDataURL(f);
  });
  function pintar() {
    var c = datos.cuenta, n = c.nuevo + c.actualiza;
    document.getElementById('impCuenta').innerHTML = ['nuevo', 'actualiza', 'igual', 'saltea', 'error'].map(function (k) {
      return '<span class="imp-chip imp-' + k + '"><strong>' + c[k] + '</strong> ' + EST[k] + '</span>';
    }).join('');
    var ign = document.getElementById('impIgn');
    ign.hidden = !datos.ignoradas.length;
    ign.textContent = datos.ignoradas.length ? 'Columnas que no se usan: ' + datos.ignoradas.join(', ') + '.' : '';
    document.getElementById('impFiltro').innerHTML = [['todos', 'Todas'], ['error', 'Con error'], ['nuevo', 'Nuevos'], ['actualiza', 'Actualizan']].map(function (o) {
      return '<button type="button" class="btn ' + (filtro === o[0] ? '' : 'ghost') + '" data-f="' + o[0] + '">' + o[1] + '</button>';
    }).join('');
    var tb = document.querySelector('#impTbl tbody'), html = '';
    datos.filas.forEach(function (f) {
      if (filtro !== 'todos' && f.estado !== filtro) return;
      var det = f.msgs.concat(f.cambios).map(esc).join('<br>');
      html += '<tr class="imp-r-' + f.estado + '"><td>' + f.fila + '</td><td>' + esc(f.codigo) + '</td><td>' + esc(f.descripcion) + '</td><td><span class="imp-est imp-' + f.estado + '">'
        + EST[f.estado] + '</span></td><td class="imp-det">' + det + '</td></tr>';
    });
    tb.innerHTML = html || '<tr><td colspan="5" class="imp-vacio">No hay filas con ese filtro.</td></tr>';
    btnImp.disabled = n === 0;
    btnImp.textContent = n ? 'Importar ' + n + ' artículo' + (n === 1 ? '' : 's') : 'Nada para importar';
  }
  document.getElementById('impFiltro').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-f]');
    if (!b) return;
    filtro = b.getAttribute('data-f');
    pintar();
  });
  btnImp.addEventListener('click', function () {
    var c = datos.cuenta;
    var txt = 'Se van a grabar ' + c.nuevo + ' alta(s) y ' + c.actualiza + ' actualización(es).';
    if (c.error) txt += '\n\nLas ' + c.error + ' fila(s) con error NO se importan: corregilas y volvé a importar después.';
    if (!confirm(txt + '\n\n¿Confirmás?')) return;
    btnImp.disabled = true;
    btnImp.textContent = 'Importando…';
    post('importar', { token: datos.token }).then(function (j) {
      if (!j.ok) { fallo(j.error || 'No se pudo importar.'); pintar(); return; }
      res.hidden = true;
      datos = null;
      arch.value = '';
      btnRev.disabled = true;
      okBox.innerHTML = '<strong>Listo: ' + j.altas + ' alta(s) y ' + j.mods + ' actualización(es).</strong> '
        + 'Para que los artículos tengan precio de venta, corré <a href="dashboardLitoral.php?menu=articulos&item=listas-precios">Actualizar lista de precios</a>.';
      okBox.hidden = false;
    }).catch(function () { fallo('Se cortó la conexión. Revisá en Artículos si se grabó antes de reintentar.'); pintar(); });
  });
  document.getElementById('btnOtra').addEventListener('click', function () {
    res.hidden = true;
    datos = null;
    arch.value = '';
    btnRev.disabled = true;
    fallo('');
    arch.click();
  });
})();
</script>
JS;
}
