<?php
// Facturación fiscal: tiques en impresora fiscal. La impresora da el número; no hay CAE ni ARCA.
// Dos impresoras fijas, cada una con su juego de talonarios: Hasar por red (HFx/HNx, la comparten los puestos que la usan)
// y Epson por USB (EFx/ENx, vía puente_epson.exe en la PC del puesto, que traduce el mismo JSON a la DLL de Epson). El puesto es del usuario (un usuario = una PC) y su impresora se asigna en
// Configuración › Impresoras fiscales; Emitir solo verifica que la detecta. Cada impresión queda en lit_fis_job:
// PEND = se mandó a imprimir y no se confirmó · IMP = impresa y sin grabar en la base · OK · ANUL = no se imprimió · ERR = revisar a mano.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_fac_emitir.php';
require_once __DIR__ . '/litoral_fac_grabar.php';
require_once __DIR__ . '/litoral_nc.php';

const LITORAL_FIS_PUESTO = 'Caja Ventas';
const LITORAL_FIS_PUENTE_PUERTO = 2060;
const LITORAL_FIS_HASAR = [81 => 'TiqueFacturaA', 82 => 'TiqueFacturaB', 111 => 'TiqueFacturaC',
    112 => 'TiqueNotaCreditoA', 113 => 'TiqueNotaCreditoB', 114 => 'TiqueNotaCreditoC'];
// Una impresora por marca: la marca fija la conexión y la serie de talonarios (letra inicial del código).
const LITORAL_FIS_MARCAS = [
    'HASAR' => ['serie' => 'H', 'conexion' => 'RED', 'nombre' => 'Hasar (red)', 'modelo' => 'SMH/PT-250F', 'direccion' => '192.168.10.55', 'pv' => 8, 'activa' => 1],
    'EPSON' => ['serie' => 'E', 'conexion' => 'USB', 'nombre' => 'Epson (USB)', 'modelo' => 'TM-T900FA', 'direccion' => 'USB', 'pv' => 9, 'activa' => 0],
];
// Talonarios de cada serie: se copian del electrónico de la misma letra; F = factura (tique), N = nota de crédito.
const LITORAL_FIS_TALS = [
    'FA' => ['FCA', 'FC A', 81], 'FB' => ['FCB', 'FC B', 82], 'FC' => ['FCC', 'FC C', 111],
    'NA' => ['NCA', 'NC A', 112], 'NB' => ['NCB', 'NC B', 113], 'NC' => ['NCC', 'NC C', 114],
];
const LITORAL_FIS_DOC = [80 => 'TipoCUIT', 86 => 'TipoCUIL', 96 => 'TipoDNI'];

/** La impresora no contestó (red, timeout): no se sabe si ejecutó el comando. */
class LitoralFisSinRespuesta extends RuntimeException
{
}

/** La impresora contestó con error: el comando no se ejecutó. */
class LitoralFisRechazo extends DomainException
{
}

function litoral_fis_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if (!litoral_tab_exists($pdo, 'lit_fis_impresora')) {
        $pdo->exec('CREATE TABLE lit_fis_impresora (
            id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
            nombre varchar(40) NOT NULL,
            marca varchar(10) NOT NULL,
            modelo varchar(40) NULL,
            conexion varchar(5) NOT NULL,
            direccion varchar(80) NOT NULL,
            pv int NOT NULL,
            activa bit NOT NULL DEFAULT 1,
            fec_mod datetime NULL,
            usuario varchar(30) NULL,
            serie char(1) NULL
        )');
    }
    $hay = array_flip(array_map('trim', $pdo->query('SELECT UPPER(RTRIM(marca)) FROM lit_fis_impresora')->fetchAll(PDO::FETCH_COLUMN)));
    $ins = $pdo->prepare("INSERT INTO lit_fis_impresora (nombre, marca, modelo, conexion, direccion, pv, activa, fec_mod, usuario, serie)
        VALUES (?, ?, ?, ?, ?, ?, ?, GETDATE(), 'sistema', ?)");
    foreach (LITORAL_FIS_MARCAS as $marca => $m) {
        if (!isset($hay[$marca])) {
            $ins->execute([$m['nombre'], $marca, $m['modelo'], $m['conexion'], $m['direccion'], $m['pv'], $m['activa'], $m['serie']]);
        }
    }
    if (!litoral_tab_exists($pdo, 'lit_fis_puesto')) {
        $pdo->exec('CREATE TABLE lit_fis_puesto (
            id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
            usuario varchar(30) NOT NULL CONSTRAINT UQ_lit_fis_puesto_usu UNIQUE,
            nombre varchar(40) NOT NULL,
            imp_principal int NULL,
            imp_alternativa int NULL,
            activo bit NOT NULL DEFAULT 1,
            alta datetime NOT NULL DEFAULT GETDATE(),
            ultimo_uso datetime NULL,
            ultimo_usuario varchar(30) NULL
        )');
    } elseif ($pdo->query("SELECT COL_LENGTH('lit_fis_puesto', 'usuario')")->fetchColumn() === null) {
        // Antes el puesto era la PC (cookie): pasa a ser del usuario que lo usó.
        $pdo->exec('ALTER TABLE lit_fis_puesto ADD usuario varchar(30) NULL');
        $pdo->exec('UPDATE lit_fis_puesto SET usuario = ultimo_usuario');
        $pdo->exec("DELETE FROM lit_fis_puesto WHERE usuario IS NULL OR id NOT IN (SELECT MAX(id) FROM lit_fis_puesto GROUP BY usuario)");
        $pdo->exec('ALTER TABLE lit_fis_puesto ALTER COLUMN usuario varchar(30) NOT NULL');
        $pdo->exec('ALTER TABLE lit_fis_puesto ADD CONSTRAINT UQ_lit_fis_puesto_usu UNIQUE (usuario)');
        $pdo->exec("UPDATE lit_fis_puesto SET nombre = '" . LITORAL_FIS_PUESTO . "'");
        if ($pdo->query("SELECT COL_LENGTH('lit_fis_puesto', 'token')")->fetchColumn() !== null) {
            $pdo->exec("IF OBJECT_ID('UQ_lit_fis_puesto_token', 'UQ') IS NOT NULL ALTER TABLE lit_fis_puesto DROP CONSTRAINT UQ_lit_fis_puesto_token");
            $pdo->exec('ALTER TABLE lit_fis_puesto DROP COLUMN token');
        }
    }
    if (!litoral_tab_exists($pdo, 'lit_fis_job')) {
        $pdo->exec('CREATE TABLE lit_fis_job (
            id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
            fecha datetime NOT NULL DEFAULT GETDATE(),
            puesto_id int NULL,
            imp_id int NOT NULL,
            usuario varchar(30) NULL,
            tal_cod varchar(5) NULL,
            tipo varchar(30) NOT NULL,
            estado varchar(5) NOT NULL,
            nro_antes int NULL,
            nro int NULL,
            total float NULL,
            cli_cod int NULL,
            payload nvarchar(max) NULL,
            id_pedido int NULL,
            error nvarchar(1000) NULL,
            entrenamiento bit NOT NULL DEFAULT 0,
            fec_fin datetime NULL
        )');
        $pdo->exec('CREATE INDEX IX_lit_fis_job_imp_estado ON lit_fis_job (imp_id, estado)');
    }
    litoral_fis_tals_ensure($pdo);
    $ok = true;
}

/** Códigos de talonario de una serie: ['FA' => 'HFA', ..., 'NC' => 'HNC']. */
function litoral_fis_tal_cods($serie)
{
    $out = [];
    foreach (array_keys(LITORAL_FIS_TALS) as $k) {
        $out[$k] = $serie . $k;
    }
    return $out;
}

/** Crea los talonarios de cada impresora que falten, con el PV de la impresora. Separados de los electrónicos. */
function litoral_fis_tals_ensure(PDO $pdo)
{
    $hay = array_flip(array_map('trim', $pdo->query("SELECT RTRIM(tal_Cod) FROM Talonarios WHERE suc_cod = " . (int)LITORAL_FE_SUC
        . " AND RTRIM(tal_Cod) LIKE '[A-Z][FN][ABC]'")->fetchAll(PDO::FETCH_COLUMN)));
    $ins = $pdo->prepare("INSERT INTO Talonarios (suc_cod, tal_Cod, tal_Desc, tal_Letra, tal_PVta, tal_DesdeNro, tal_HastaNro, tal_ActualNro, tal_DatosEmpresa,
            tal_Fiscal, tal_ImpLetras, tal_Signo, tal_Concentra, tal_codctefiscal, tal_discrimina, tal_caja, tal_abrev, cod_tipo_afip, pvta_fe)
        SELECT suc_cod, ?, ?, tal_Letra, ?, '00000000', '99999999', '00000000', tal_DatosEmpresa, 1, tal_ImpLetras, tal_Signo, tal_Concentra, ?,
            tal_discrimina, tal_caja, ?, ?, ?
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?");
    foreach (LITORAL_FIS_MARCAS as $marca => $m) {
        $st = $pdo->prepare('SELECT TOP 1 pv FROM lit_fis_impresora WHERE UPPER(RTRIM(marca)) = ?');
        $st->execute([$marca]);
        $pv = str_pad((string)(int)($st->fetchColumn() ?: $m['pv']), 4, '0', STR_PAD_LEFT);
        foreach (LITORAL_FIS_TALS as $k => [$base, $des, $tipo]) {
            $cod = $m['serie'] . $k;
            if (!isset($hay[$cod])) {
                $ins->execute([$cod, $des . ' ' . $marca, $pv, $tipo, $cod, str_pad((string)$tipo, 3, '0', STR_PAD_LEFT), $pv, LITORAL_FE_SUC, $base]);
            }
        }
    }
}

// ---------- Impresora (Hasar 2G: POST JSON a /fiscal.json; contesta HTTP/1.0 "200 Output Follows") ----------

/**
 * host[:puerto] al que se le manda el JSON. La Hasar en red atiende sola; la Epson USB la atiende el puente
 * (puente_epson.exe, puerto 2060) en la PC del puesto: si la dirección es "USB" o vacía, es la PC que está facturando.
 */
function litoral_fis_destino(array $imp)
{
    $dir = trim((string)$imp['direccion']);
    if (strtoupper((string)$imp['marca']) !== 'EPSON') {
        return $dir;
    }
    if ($dir === '' || strtoupper($dir) === 'USB' || stripos($dir, 'USB') !== false) {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ip = preg_replace('/^::ffff:/i', '', $ip);
        $dir = ($ip === '' || $ip === '::1') ? '127.0.0.1' : $ip;
        // Por ngrok el pedido llega desde el propio servidor y no se sabe qué PC de la red es la de la impresora.
        if ($dir === '127.0.0.1' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            throw new LitoralFisSinRespuesta('Entraste por internet (' . ($_SERVER['HTTP_HOST'] ?? 'ngrok') . ') y así el servidor no llega a la Epson USB de esta PC.'
                . ' Para imprimir en la Epson entrá por la red local: http://' . gethostname() . ':' . (int)($_SERVER['SERVER_PORT'] ?? 80) . '/');
        }
    }
    return strpos($dir, ':') === false ? $dir . ':' . LITORAL_FIS_PUENTE_PUERTO : $dir;
}

function litoral_fis_cmd(array $imp, $cmd, array $args = [], $timeout = 30)
{
    $marca = strtoupper((string)$imp['marca']);
    $puente = $marca === 'EPSON';
    if (!$puente && ($marca !== 'HASAR' || strtoupper((string)$imp['conexion']) !== 'RED')) {
        throw new DomainException('La ' . $imp['nombre'] . ' no tiene una conexión que el sistema web sepa usar.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Falta la extensión curl de PHP para hablar con la impresora.');
    }
    $dest = litoral_fis_destino($imp);
    $ch = curl_init('http://' . $dest . '/fiscal.json');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([$cmd => $args ?: new stdClass()], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => $timeout,
    ]);
    if (defined('CURLOPT_HTTP09_ALLOWED')) {
        curl_setopt($ch, CURLOPT_HTTP09_ALLOWED, true);
    }
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false || $raw === '') {
        if ($puente && $http === 0 && ($errno === 7 || ($errno === 28 && !curl_getinfo($ch, CURLINFO_CONNECT_TIME)))) {
            throw new LitoralFisSinRespuesta('No responde el puente Epson de esta PC (' . $dest . '). Abrí "Puente Epson" en la PC de la impresora'
                . ' (icono junto al reloj) o instalalo con instalar.bat.');
        }
        throw new LitoralFisSinRespuesta('La impresora ' . $imp['nombre'] . ' (' . $dest . ') no respondió: ' . ($err ?: 'sin respuesta') . '.');
    }
    if ($puente && $http === 403) {
        throw new LitoralFisRechazo('El puente Epson (' . $dest . ') no acepta pedidos de este servidor: agregá su IP en "permitir" de puente_epson.ini.');
    }
    if ($http === 401) {
        throw new LitoralFisRechazo('La impresora pide usuario y clave para ese pedido.');
    }
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) {
        throw new LitoralFisSinRespuesta('La impresora devolvió una respuesta que no se entiende (HTTP ' . $http . ').');
    }
    if (isset($j['Error'])) {
        $e = $j['Error'];
        throw new LitoralFisRechazo('La impresora rechazó ' . $cmd . ': ' . trim(($e['Descripcion'] ?? 'error') . ' (' . ($e['Identificador'] ?? '?') . ')'
            . (!empty($e['Contexto']) ? ' · ' . $e['Contexto'] : '')));
    }
    $r = $j[$cmd] ?? null;
    if (!is_array($r)) {
        throw new LitoralFisSinRespuesta('La impresora no devolvió la respuesta de ' . $cmd . '.');
    }
    return $r;
}

/** Banderas de Estado que impiden facturar (sin papel, tapa abierta, memoria fiscal llena, errores). */
function litoral_fis_bloqueante($flag)
{
    $f = (string)$flag;
    if (preg_match('/Casi|Poco|Cajon/i', $f)) {
        return false;
    }
    return (bool)preg_match('/Falta|Error|Tapa|Llena|Bloque|Desconect|Offline|Fuera/i', $f);
}

function litoral_fis_estado(array $imp, $codigo = '0')
{
    $e = litoral_fis_cmd($imp, 'ConsultarEstado', ['CodigoComprobante' => (string)$codigo], 8);
    $d = litoral_fis_cmd($imp, 'ConsultarDatosInicializacion', [], 8);
    $z = litoral_fis_cmd($imp, 'ConsultarCapacidadZetas', [], 8);
    $flags = array_merge((array)($e['Estado']['Impresora'] ?? []), (array)($e['Estado']['Fiscal'] ?? []));
    $bloq = array_values(array_filter($flags, 'litoral_fis_bloqueante'));
    $aux = (array)($e['EstadoAuxiliar'] ?? []);
    $pos = (int)preg_replace('/\D+/', '', (string)($d['NumeroPos'] ?? '0'));
    // FechaJornadaActual viene AAMMDD: día en que empezó la jornada fiscal abierta (se cierra con el Z).
    $fj = preg_replace('/\D+/', '', (string)($z['FechaJornadaActual'] ?? ''));
    $out = [
        'ok' => true,
        'entrenamiento' => in_array('ModoEntrenamiento', $aux, true),
        'jornada' => (string)($e['EstadoInterno'] ?? ''),
        'jornadaFecha' => strlen($fj) === 6 ? '20' . substr($fj, 0, 2) . '-' . substr($fj, 2, 2) . '-' . substr($fj, 4, 2) : '',
        'ultimaZ' => (int)($z['UltimaZeta'] ?? 0),
        'zRestantes' => (int)($z['CantidadDeZetasRemanentes'] ?? 0),
        'enCurso' => (string)($e['ComprobanteEnCurso'] ?? ''),
        'ultimo' => (int)($e['NumeroUltimoComprobante'] ?? 0),
        'alertas' => array_values(array_diff($flags, $bloq)),
        'errores' => $bloq,
        'cuit' => trim((string)($d['CUIT'] ?? '')),
        'razon' => trim((string)($d['RazonSocial'] ?? '')),
        'registro' => trim((string)($d['Registro'] ?? '')),
        'pos' => $pos,
        'bloqueo' => null,
    ];
    if ($bloq) {
        $out['bloqueo'] = 'La impresora informa: ' . implode(', ', $bloq) . '.';
    } elseif ($pos > 0 && $pos !== (int)$imp['pv']) {
        $out['bloqueo'] = 'La impresora es el punto de venta ' . $pos . ' y en Configuración › Impresoras fiscales figura el ' . (int)$imp['pv'] . '.';
    }
    return $out;
}

// ---------- Puesto (PC) e impresoras ----------

function litoral_fis_impresoras(PDO $pdo, $soloActivas = false)
{
    litoral_fis_ensure($pdo);
    $out = [];
    $pvTal = $pdo->prepare('SELECT TOP 1 tal_PVta FROM Talonarios WHERE suc_cod = ? AND RTRIM(tal_Cod) = ?');
    foreach ($pdo->query('SELECT * FROM lit_fis_impresora' . ($soloActivas ? ' WHERE activa = 1' : '') . ' ORDER BY id')->fetchAll() as $r) {
        $marca = strtoupper(trim((string)$r['marca']));
        $serie = trim((string)$r['serie']) ?: (LITORAL_FIS_MARCAS[$marca]['serie'] ?? '');
        $tals = litoral_fis_tal_cods($serie);
        // El punto de venta es el de sus talonarios (un solo lugar para cambiarlo).
        $pvTal->execute([LITORAL_FE_SUC, $tals['FB']]);
        $pv = (int)preg_replace('/\D+/', '', (string)$pvTal->fetchColumn());
        $pvTal->closeCursor();
        $out[(int)$r['id']] = [
            'id' => (int)$r['id'], 'nombre' => trim((string)$r['nombre']), 'marca' => $marca, 'modelo' => trim((string)$r['modelo']),
            'conexion' => trim((string)$r['conexion']), 'direccion' => trim((string)$r['direccion']), 'pv' => $pv ?: (int)$r['pv'],
            'activa' => (int)$r['activa'] === 1, 'serie' => $serie, 'tals' => array_values($tals),
        ];
    }
    return $out;
}

/** Puesto del usuario (por ahora cada usuario factura siempre desde la misma PC). */
function litoral_fis_puesto(PDO $pdo, $usuario = null)
{
    litoral_fis_ensure($pdo);
    $u = trim((string)($usuario ?? litoral_usuario()));
    if ($u === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM lit_fis_puesto WHERE usuario = ?');
    $st->execute([$u]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return null;
    }
    return ['id' => (int)$r['id'], 'usuario' => trim((string)$r['usuario']), 'nombre' => trim((string)$r['nombre']),
        'imp' => (int)$r['imp_principal'], 'activo' => (int)$r['activo'] === 1];
}

/** Alta ($nuevo) o modificación del puesto de un usuario de UsuCab, con una sola impresora. */
function litoral_fis_puesto_grabar(PDO $pdo, $usuario, $impId, $activo, $nuevo)
{
    $usuario = trim((string)$usuario);
    $st = $pdo->prepare('SELECT RTRIM(usu_nombre) FROM UsuCab WHERE RTRIM(usu_nombre) = ?');
    $st->execute([$usuario]);
    if ($usuario === '' || $st->fetchColumn() === false) {
        throw new DomainException('Elegí un usuario.');
    }
    $imp = litoral_fis_impresoras($pdo)[(int)$impId] ?? null;
    if (!$imp || !$imp['activa']) {
        throw new DomainException('Elegí una impresora activa.');
    }
    $p = litoral_fis_puesto($pdo, $usuario);
    if ($nuevo) {
        if ($p) {
            throw new DomainException('El usuario ' . $usuario . ' ya tiene puesto: usá Modificar.');
        }
        $pdo->prepare('INSERT INTO lit_fis_puesto (usuario, nombre, imp_principal, activo) VALUES (?, ?, ?, ?)')
            ->execute([$usuario, LITORAL_FIS_PUESTO, $imp['id'], $activo ? 1 : 0]);
        return;
    }
    if (!$p) {
        throw new DomainException('El usuario ' . $usuario . ' no tiene puesto: usá Agregar.');
    }
    if ($imp['id'] !== $p['imp'] && array_filter(litoral_fis_pendientes($pdo, $p['imp']), static function ($j) {
        return $j['estado'] !== 'ERR';
    })) {
        throw new DomainException('La impresora actual tiene comprobantes sin resolver: resolvelos antes de cambiar de impresora.');
    }
    $pdo->prepare('UPDATE lit_fis_puesto SET nombre = ?, imp_principal = ?, imp_alternativa = NULL, activo = ? WHERE id = ?')
        ->execute([LITORAL_FIS_PUESTO, $imp['id'], $activo ? 1 : 0, $p['id']]);
}

/** Serie de talonarios de la impresora del puesto ('H', 'E') o '' si el usuario no tiene impresora asignada. */
function litoral_fis_serie_actual(PDO $pdo)
{
    try {
        return litoral_fis_contexto($pdo, false)['imp']['serie'];
    } catch (DomainException $e) {
        return '';
    }
}

/** Puesto e impresora que usa (una sola por puesto). */
function litoral_fis_contexto(PDO $pdo, $tocar = true)
{
    $p = litoral_fis_puesto($pdo);
    if (!$p) {
        throw new DomainException('El usuario ' . litoral_usuario() . ' no tiene impresora fiscal asignada: asignala en Configuración › Impresoras fiscales.');
    }
    if (!$p['activo']) {
        throw new DomainException('El puesto ' . $p['nombre'] . ' de ' . $p['usuario'] . ' está dado de baja (Configuración › Impresoras fiscales).');
    }
    $imp = litoral_fis_impresoras($pdo, true)[$p['imp']] ?? null;
    if (!$imp) {
        throw new DomainException('La impresora asignada a ' . $p['usuario'] . ' no existe o está inactiva: cambiala en Configuración › Impresoras fiscales.');
    }
    if ($tocar) {
        $pdo->prepare('UPDATE lit_fis_puesto SET ultimo_uso = GETDATE(), ultimo_usuario = ? WHERE id = ?')->execute([litoral_usuario(), $p['id']]);
    }
    return ['puesto' => $p, 'imp' => $imp];
}

// ---------- Bloqueo por impresora (una impresión a la vez por equipo, aunque la compartan varias PC) ----------

function litoral_fis_lock(PDO $pdo, array $imp)
{
    $st = $pdo->prepare("DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 15000; SELECT @r");
    $st->execute(['litoral_fis_imp_' . (int)$imp['id']]);
    $r = (int)$st->fetchColumn();
    $st->closeCursor();
    if ($r < 0) {
        throw new DomainException('La impresora ' . $imp['nombre'] . ' está imprimiendo otro comprobante. Probá de nuevo en unos segundos.');
    }
}

function litoral_fis_unlock(PDO $pdo, array $imp)
{
    try {
        $st = $pdo->prepare("EXEC sp_releaseapplock @Resource = ?, @LockOwner = 'Session'");
        $st->execute(['litoral_fis_imp_' . (int)$imp['id']]);
        $st->closeCursor();
    } catch (Throwable $e) {
    }
}

// ---------- Cola de impresión ----------

function litoral_fis_job_upd(PDO $pdo, $id, $estado, array $extra = [])
{
    $sets = ['estado = ?'];
    $args = [$estado];
    foreach (['nro', 'id_pedido', 'error'] as $k) {
        if (array_key_exists($k, $extra)) {
            $sets[] = $k . ' = ?';
            $args[] = $k === 'error' && $extra[$k] !== null ? mb_substr((string)$extra[$k], 0, 1000) : $extra[$k];
        }
    }
    if (in_array($estado, ['OK', 'ANUL'], true)) {
        $sets[] = 'fec_fin = GETDATE()';
    }
    $args[] = (int)$id;
    $pdo->prepare('UPDATE lit_fis_job SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
}

function litoral_fis_pendientes(PDO $pdo, $impId = null)
{
    litoral_fis_ensure($pdo);
    $sql = "SELECT j.id, j.fecha, j.imp_id, j.usuario, j.tal_cod, j.tipo, j.estado, j.nro_antes, j.nro, j.total, j.cli_cod, j.error, j.entrenamiento, i.nombre AS imp
        FROM lit_fis_job j LEFT JOIN lit_fis_impresora i ON i.id = j.imp_id
        WHERE j.estado IN ('PEND', 'IMP', 'ERR')" . ($impId ? ' AND j.imp_id = ' . (int)$impId : '') . ' ORDER BY j.id';
    $out = [];
    foreach ($pdo->query($sql)->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['id'], 'fecha' => date('d/m/Y H:i', strtotime((string)$r['fecha'])), 'imp' => trim((string)$r['imp']),
            'usuario' => trim((string)$r['usuario']), 'tal' => trim((string)$r['tal_cod']), 'tipo' => trim((string)$r['tipo']), 'estado' => trim((string)$r['estado']),
            'nro' => $r['nro'] !== null ? (int)$r['nro'] : null, 'total' => (float)$r['total'], 'cli' => (int)$r['cli_cod'],
            'error' => trim((string)$r['error']), 'entrenamiento' => (int)$r['entrenamiento'] === 1];
    }
    return $out;
}

// ---------- Armado del tique ----------

function litoral_fis_n($n, $dec = 2)
{
    return number_format((float)$n, $dec, '.', '');
}

function litoral_fis_resp_iva($condIva)
{
    switch ((int)$condIva) {
        case 1:
            return 'ResponsableInscripto';
        case 4:
            return 'ResponsableExento';
        case 6:
        case 16:
            return 'Monotributo';
        case 13:
            return 'MonotributoSocial';
        default:
            return 'ConsumidorFinal';
    }
}

/** Secuencia de comandos del tique (sin CerrarDocumento). Precios finales con IVA incluido, como los graba la base. */
function litoral_fis_comandos(array $f, $codigo)
{
    $cmds = [];
    $nc = $f['nc'] ?? null;
    [$docTipo, $docNro] = $f['doc'];
    $cli = $f['cli'];
    if ($docTipo !== 99 || $nc) {
        $tipoDoc = $docTipo === 99 ? 'TipoNinguno' : (LITORAL_FIS_DOC[$docTipo] ?? null);
        if ($tipoDoc === null) {
            throw new DomainException('La fiscal solo acepta CUIT, CUIL o DNI: corregí el tipo de documento del cliente.');
        }
        $cmds[] = ['CargarDatosCliente', [
            'RazonSocial' => mb_substr(litoral_tab_str($cli['cli_RazSoc']), 0, 50),
            'NumeroDocumento' => $docTipo === 99 ? '0' : (string)$docNro,
            'ResponsabilidadIVA' => litoral_fis_resp_iva($f['condIva']),
            'TipoDocumento' => $tipoDoc,
            'Domicilio' => mb_substr(litoral_tab_str($cli['cli_direc'] ?? '') ?: '-', 0, 50),
            'DatosAdicionales1' => '', 'DatosAdicionales2' => '', 'DatosAdicionales3' => '',
        ]];
    }
    if ($nc) {
        $orig = LITORAL_FIS_HASAR[(int)$nc['asoc']['tipo']] ?? null;
        if (!$orig) {
            throw new DomainException('El comprobante de origen no es un tique fiscal.');
        }
        $cmds[] = ['CargarDocumentoAsociado', ['NumeroLinea' => '1', 'CodigoComprobante' => $orig,
            'NumeroPos' => (string)(int)$nc['asoc']['pvOrig'], 'NumeroComprobante' => (string)(int)$nc['asoc']['nro']]];
    }
    $cmds[] = ['AbrirDocumento', ['CodigoComprobante' => $codigo]];
    foreach ($f['lineas'] as $i => $l) {
        if (!empty($l['mixta'])) {
            throw new DomainException('Renglón ' . ($i + 1) . ' (' . $l['codigo'] . '): el kit tiene componentes con distinta alícuota de IVA y la fiscal no lo puede imprimir en un solo renglón.');
        }
        $grav = (float)$l['tasa'] > 0;
        $cmds[] = ['ImprimirItem', [
            'Descripcion' => mb_substr($l['nombre'], 0, 40),
            'Cantidad' => litoral_fis_n($l['cant'], 4),
            'PrecioUnitario' => litoral_fis_n($l['pu'], 4),
            'CondicionIVA' => $grav ? 'Gravado' : 'Exento',
            'AlicuotaIVA' => litoral_fis_n($grav ? $l['tasa'] : 0),
            'OperacionMonto' => 'ModoSumaMonto',
            'TipoImpuestoInterno' => 'IIVariableKIVA',
            'MagnitudImpuestoInterno' => '0.00',
            'ModoDisplay' => 'DisplayNo',
            'ModoBaseTotal' => 'ModoPrecioTotal',
            'UnidadReferencia' => '1',
            'CodigoProducto' => '',
            'CodigoInterno' => mb_substr((string)$l['codigo'], 0, 20),
            'UnidadMedida' => 'Unidad',
        ]];
    }
    if (!$nc) {
        foreach (litoral_pago_fis($f) as [$des, $monto, $cod, $cuotas]) {
            $cmds[] = ['ImprimirPago', ['Descripcion' => $des, 'Monto' => litoral_fis_n($monto), 'Operacion' => 'Pagar', 'ModoDisplay' => 'DisplayNo',
                'DescripcionAdicional' => '', 'CodigoFormaPago' => $cod, 'Cuotas' => (string)(int)$cuotas, 'Cupones' => '', 'Referencia' => '']];
        }
    }
    return $cmds;
}

function litoral_fis_cancelar_silencioso(array $imp)
{
    try {
        litoral_fis_cmd($imp, 'Cancelar', [], 15);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Entrada del navegador: solo lo que arma la pantalla (las claves internas nunca vienen de afuera). */
function litoral_fis_in(array $in)
{
    return array_intersect_key($in, array_flip(['fecha', 'cli', 'lista', 'tal', 'dto', 'dets', 'rems', 'pago', 'nc']));
}

/**
 * Emite el tique: calcula, imprime y recién con el número que da la impresora graba en la base.
 * Comprobantes internos (PED, remito, devolución) no pasan por la fiscal.
 */
function litoral_fis_grabar(PDO $pdo, array $body)
{
    $in = litoral_fis_in($body);
    $ctx = litoral_fis_contexto($pdo);
    $imp = $ctx['imp'];
    litoral_fe_fiscal($imp['serie']);
    $f = !empty($in['nc']) ? litoral_nc_calc($pdo, $in) : litoral_fg_calc($pdo, $in);
    if ($f['interno']) {
        return litoral_fg_grabar($pdo, $in);
    }
    $tal = $f['tal'];
    $codigo = LITORAL_FIS_HASAR[(int)$tal['afip']] ?? null;
    if (!$codigo || !in_array($tal['cod'], $imp['tals'], true)) {
        throw new DomainException('El talonario ' . $tal['cod'] . ' no es de la ' . $imp['nombre'] . '.');
    }
    if ($f['percDgr'] + $f['percMun'] > 0.004) {
        throw new DomainException('Este cliente lleva percepciones y todavía no se imprimen en la fiscal. Emitilo por factura electrónica.');
    }
    if (function_exists('litoral_cj_exigir_venta')) {
        litoral_cj_exigir_venta($pdo, $tal);
    }
    $cmds = litoral_fis_comandos($f, $codigo);

    litoral_fis_lock($pdo, $imp);
    try {
        $pend = array_filter(litoral_fis_pendientes($pdo, $imp['id']), static function ($j) {
            return $j['estado'] !== 'ERR';
        });
        if ($pend) {
            throw new DomainException('La impresora ' . $imp['nombre'] . ' tiene ' . count($pend) . ' comprobante(s) sin resolver. Tocá "Resolver pendientes" antes de seguir.');
        }
        $est = litoral_fis_estado($imp, $codigo);
        if ($est['bloqueo']) {
            throw new DomainException($est['bloqueo']);
        }
        if ($est['enCurso'] !== '' && $est['enCurso'] !== 'NoDocumento') {
            throw new DomainException('La impresora tiene un comprobante abierto (' . $est['enCurso'] . ') que no es de esta factura. Usá "Cancelar comprobante abierto".');
        }
        $pv = $est['pos'] > 0 ? $est['pos'] : (int)$imp['pv'];
        $st = $pdo->prepare("INSERT INTO lit_fis_job (puesto_id, imp_id, usuario, tal_cod, tipo, estado, nro_antes, total, cli_cod, payload, entrenamiento)
            OUTPUT INSERTED.id VALUES (?, ?, ?, ?, ?, 'PEND', ?, ?, ?, ?, ?)");
        $st->execute([$ctx['puesto']['id'], $imp['id'], litoral_usuario(), $tal['cod'], $codigo, $est['ultimo'], $f['total'], $f['cliCod'],
            json_encode($in, JSON_UNESCAPED_UNICODE), $est['entrenamiento'] ? 1 : 0]);
        $jobId = (int)$st->fetchColumn();
        $st->closeCursor();

        try {
            foreach ($cmds as [$c, $a]) {
                litoral_fis_cmd($imp, $c, $a);
            }
        } catch (Throwable $e) {
            $cancel = litoral_fis_cancelar_silencioso($imp);
            litoral_fis_job_upd($pdo, $jobId, $cancel || $e instanceof LitoralFisRechazo ? 'ANUL' : 'PEND', ['error' => $e->getMessage()]);
            throw new DomainException($e->getMessage() . ($cancel ? ' Se canceló el tique en la impresora; no se grabó nada.' : ' No se pudo cancelar el tique: revisá la impresora y tocá "Resolver pendientes".'));
        }
        try {
            $r = litoral_fis_cmd($imp, 'CerrarDocumento', ['Copias' => '0', 'DireccionEMail' => ''], 60);
        } catch (LitoralFisRechazo $e) {
            $cancel = litoral_fis_cancelar_silencioso($imp);
            litoral_fis_job_upd($pdo, $jobId, $cancel ? 'ANUL' : 'PEND', ['error' => $e->getMessage()]);
            throw new DomainException($e->getMessage() . ($cancel ? ' Se canceló el tique; no se grabó nada.' : ' Tocá "Resolver pendientes".'));
        } catch (Throwable $e) {
            litoral_fis_job_upd($pdo, $jobId, 'PEND', ['error' => $e->getMessage()]);
            throw new RuntimeException('No se pudo confirmar si el tique se terminó de imprimir: ' . $e->getMessage() . ' Tocá "Resolver pendientes" antes de volver a facturar.');
        }
        $nro = (int)preg_replace('/\D+/', '', (string)($r['NumeroComprobante'] ?? ''));
        if ($nro <= 0) {
            // Sin número en la respuesta: vale el contador de la impresora. Si no avanzó, el tique no se emitió.
            $nro = litoral_fis_estado($imp, $codigo)['ultimo'];
            if ($nro <= (int)$est['ultimo']) {
                litoral_fis_job_upd($pdo, $jobId, 'ANUL', ['error' => 'La impresora no devolvió número y su contador no avanzó: no lo emitió.']);
                throw new DomainException('La impresora no emitió el tique (no devolvió número y su contador sigue en ' . (int)$est['ultimo'] . '). No se grabó nada en la base.');
            }
        }
        litoral_fis_job_upd($pdo, $jobId, 'IMP', ['nro' => $nro, 'error' => null]);
        try {
            $fac = litoral_fg_grabar($pdo, $in, ['nro' => $nro, 'pv' => $pv]);
        } catch (Throwable $e) {
            litoral_fis_job_upd($pdo, $jobId, 'IMP', ['error' => 'No se grabó: ' . $e->getMessage()]);
            throw new RuntimeException('El tique ' . $tal['cod'] . ' ' . str_pad((string)$pv, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string)$nro, 8, '0', STR_PAD_LEFT)
                . ' se imprimió pero no se grabó en la base: ' . $e->getMessage() . ' Quedó pendiente: tocá "Resolver pendientes".');
        }
        litoral_fis_job_upd($pdo, $jobId, 'OK', ['id_pedido' => $fac['id']]);
        return $fac + ['impresora' => $imp['nombre'], 'entrenamiento' => $est['entrenamiento']];
    } finally {
        litoral_fis_unlock($pdo, $imp);
    }
}

/**
 * Pendientes de la impresora: IMP se graba con el número impreso; PEND se compara con el último número de la impresora
 * (si avanzó uno, se imprimió; si no, se anula; si quedó abierto, se cancela).
 */
function litoral_fis_resolver(PDO $pdo, array $imp)
{
    litoral_fe_fiscal($imp['serie']);
    $out = [];
    litoral_fis_lock($pdo, $imp);
    try {
        $st = $pdo->prepare("SELECT * FROM lit_fis_job WHERE imp_id = ? AND estado IN ('PEND', 'IMP') ORDER BY id");
        $st->execute([$imp['id']]);
        $jobs = $st->fetchAll();
        foreach ($jobs as $j) {
            $id = (int)$j['id'];
            $tipo = trim((string)$j['tipo']);
            $estado = trim((string)$j['estado']);
            $nro = $j['nro'] !== null ? (int)$j['nro'] : 0;
            try {
                if ($estado === 'PEND') {
                    $est = litoral_fis_estado($imp, $tipo);
                    if ($est['enCurso'] !== '' && $est['enCurso'] !== 'NoDocumento') {
                        litoral_fis_cmd($imp, 'Cancelar', [], 15);
                        litoral_fis_job_upd($pdo, $id, 'ANUL', ['error' => 'Quedó abierto en la impresora: se canceló.']);
                        $out[] = ['id' => $id, 'msg' => $tipo . ' quedó abierto y se canceló. No se grabó.'];
                        continue;
                    }
                    $antes = (int)$j['nro_antes'];
                    if ($est['ultimo'] === $antes) {
                        litoral_fis_job_upd($pdo, $id, 'ANUL', ['error' => 'La impresora no lo emitió.']);
                        $out[] = ['id' => $id, 'msg' => $tipo . ': la impresora no lo emitió. Se puede volver a facturar.'];
                        continue;
                    }
                    if ($est['ultimo'] !== $antes + 1) {
                        litoral_fis_job_upd($pdo, $id, 'ERR', ['error' => 'La impresora avanzó del ' . $antes . ' al ' . $est['ultimo'] . ': no se sabe cuál es este.']);
                        $out[] = ['id' => $id, 'msg' => $tipo . ': la impresora avanzó más de un número. Revisalo y cargalo con Registrar comprobante.', 'error' => true];
                        continue;
                    }
                    $nro = $est['ultimo'];
                    litoral_fis_job_upd($pdo, $id, 'IMP', ['nro' => $nro]);
                }
                if ($nro <= 0) {
                    throw new RuntimeException('Falta el número del tique: revisalo en la impresora y cargalo con Registrar comprobante.');
                }
                $in = json_decode((string)$j['payload'], true);
                if (!is_array($in)) {
                    throw new RuntimeException('No se guardaron los datos del comprobante.');
                }
                $pv = $imp['pv'];
                try {
                    $pv = litoral_fis_estado($imp, $tipo)['pos'] ?: $imp['pv'];
                } catch (Throwable $e) {
                }
                litoral_fg_forzar(true);
                try {
                    $fac = litoral_fg_grabar($pdo, $in, ['nro' => $nro, 'pv' => $pv]);
                } finally {
                    litoral_fg_forzar(false);
                }
                litoral_fis_job_upd($pdo, $id, 'OK', ['id_pedido' => $fac['id'], 'error' => null]);
                $out[] = ['id' => $id, 'msg' => $fac['nro'] . (empty($fac['existia']) ? ' grabado en la base.' : ' ya estaba grabado.'), 'fac' => $fac['id']];
            } catch (Throwable $e) {
                litoral_fis_job_upd($pdo, $id, $estado === 'PEND' && $nro === 0 ? 'PEND' : 'IMP', ['error' => $e->getMessage()]);
                $out[] = ['id' => $id, 'msg' => $tipo . ($nro ? ' ' . $nro : '') . ': ' . $e->getMessage(), 'error' => true];
            }
        }
    } finally {
        litoral_fis_unlock($pdo, $imp);
    }
    return $out;
}

/** Informe X (sin cierre) o cierre Z de la jornada fiscal. */
function litoral_fis_cierre(PDO $pdo, array $ctx, $tipo)
{
    $imp = $ctx['imp'];
    $tipo = $tipo === 'Z' ? 'Z' : 'X';
    litoral_fis_lock($pdo, $imp);
    try {
        $pend = array_filter(litoral_fis_pendientes($pdo, $imp['id']), static function ($j) {
            return $j['estado'] !== 'ERR';
        });
        if ($pend) {
            throw new DomainException('Hay comprobantes sin resolver en ' . $imp['nombre'] . '. Resolvelos antes del ' . ($tipo === 'Z' ? 'cierre Z.' : 'informe X.'));
        }
        $est = litoral_fis_estado($imp);
        if ($est['enCurso'] !== '' && $est['enCurso'] !== 'NoDocumento') {
            throw new DomainException('La impresora tiene un comprobante abierto. Cancelalo antes del cierre.');
        }
        $r = litoral_fis_cmd($imp, 'CerrarJornadaFiscal', ['Reporte' => 'Reporte' . $tipo], 90);
        $nro = (int)preg_replace('/\D+/', '', (string)($r['Numero'] ?? $r['NumeroReporte'] ?? ''));
        unset($r['Estado']);
        $pdo->prepare("INSERT INTO lit_fis_job (puesto_id, imp_id, usuario, tipo, estado, nro, payload, entrenamiento, fec_fin)
            VALUES (?, ?, ?, ?, 'OK', ?, ?, ?, GETDATE())")
            ->execute([$ctx['puesto']['id'], $imp['id'], litoral_usuario(), 'Cierre' . $tipo, $nro ?: null, json_encode($r, JSON_UNESCAPED_UNICODE), $est['entrenamiento'] ? 1 : 0]);
        return ['tipo' => $tipo, 'nro' => $nro, 'datos' => $r];
    } finally {
        litoral_fis_unlock($pdo, $imp);
    }
}

// ---------- Logo del emisor (sale arriba de cada comprobante una vez cargado) ----------

/**
 * Logo de Datos de la empresa pasado al formato de la Hasar: BMP monocromo de 576 puntos de ancho (todo el papel, centrado)
 * y hasta 128 de alto. Recorta el margen vacío, aplana la transparencia sobre blanco y lo pasa a blanco y negro por umbral.
 */
function litoral_fis_logo(PDO $pdo, $umbral = 170)
{
    if (!function_exists('imagecreatefromstring')) {
        throw new RuntimeException('Falta la extensión gd de PHP para convertir el logo.');
    }
    $bytes = litoral_emp_logo_bytes($pdo) ?? @file_get_contents(__DIR__ . '/litoral-logo.png');
    $src = $bytes ? @imagecreatefromstring($bytes) : false;
    if (!$src) {
        throw new DomainException('No hay logo en Configuración › Datos de la empresa.');
    }
    $sw = imagesx($src);
    $sh = imagesy($src);
    $plano = imagecreatetruecolor($sw, $sh);
    imagefill($plano, 0, 0, imagecolorallocate($plano, 255, 255, 255));
    imagealphablending($plano, true);
    imagecopy($plano, $src, 0, 0, 0, 0, $sw, $sh);
    imagedestroy($src);
    $oscuro = static function ($img, $x, $y) use ($umbral) {
        $c = imagecolorat($img, $x, $y);
        return (($c >> 16 & 255) * 299 + ($c >> 8 & 255) * 587 + ($c & 255) * 114) / 1000 < $umbral;
    };
    $x0 = $sw;
    $y0 = $sh;
    $x1 = $y1 = -1;
    for ($y = 0; $y < $sh; $y++) {
        for ($x = 0; $x < $sw; $x++) {
            if ($oscuro($plano, $x, $y)) {
                $x0 = min($x0, $x);
                $x1 = max($x1, $x);
                $y0 = min($y0, $y);
                $y1 = max($y1, $y);
            }
        }
    }
    if ($x1 < 0) {
        imagedestroy($plano);
        throw new DomainException('El logo de la empresa es demasiado claro: en blanco y negro queda vacío.');
    }
    $cw = $x1 - $x0 + 1;
    $ch = $y1 - $y0 + 1;
    $esc = min(576 / $cw, 128 / $ch);
    $dw = max(1, (int)floor($cw * $esc));
    $dh = max(1, (int)floor($ch * $esc));
    $dst = imagecreatetruecolor(576, $dh);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $plano, intdiv(576 - $dw, 2), 0, $x0, $y0, $dw, $dh, $cw, $ch);
    imagedestroy($plano);
    // BMP 1 bit, filas de abajo hacia arriba; paleta 0 = negro (imprime), 1 = blanco. 576 / 8 = 72 bytes por fila, ya múltiplo de 4.
    $filas = '';
    for ($y = $dh - 1; $y >= 0; $y--) {
        for ($x = 0; $x < 576; $x += 8) {
            $b = 0;
            for ($k = 0; $k < 8; $k++) {
                $b = ($b << 1) | ($oscuro($dst, $x + $k, $y) ? 0 : 1);
            }
            $filas .= chr($b);
        }
    }
    imagedestroy($dst);
    $off = 14 + 40 + 8;
    $bmp = 'BM' . pack('VvvV', $off + strlen($filas), 0, 0, $off)
        . pack('VVVvvVVVVVV', 40, 576, $dh, 1, 1, 0, strlen($filas), 2835, 2835, 2, 2)
        . pack('C8', 0, 0, 0, 0, 255, 255, 255, 0) . $filas;
    return ['bmp' => $bmp, 'ancho' => 576, 'alto' => $dh];
}

/**
 * Carga el logo de la empresa en la impresora (CargarLogoEmisor: ComienzoCargaLogo → CargaLogoEnCurso… → FinCargaLogo, BMP en hex).
 * La Hasar solo lo acepta recién hecho el cierre Z, antes del primer comprobante de la jornada nueva. Queda grabado en la impresora.
 */
function litoral_fis_logo_cargar(PDO $pdo, array $ctx)
{
    $imp = $ctx['imp'];
    $logo = litoral_fis_logo($pdo);
    $partes = str_split(strtoupper(bin2hex($logo['bmp'])), 400);
    litoral_fis_lock($pdo, $imp);
    try {
        $n = count($partes);
        foreach ($partes as $i => $hex) {
            $op = $i === 0 ? 'ComienzoCargaLogo' : ($i === $n - 1 ? 'FinCargaLogo' : 'CargaLogoEnCurso');
            try {
                litoral_fis_cmd($imp, 'CargarLogoEmisor', ['Operacion' => $op, 'Informacion' => $hex], 20);
            } catch (LitoralFisRechazo $e) {
                if ($i === 0 && stripos($e->getMessage(), 'Jornada') !== false) {
                    throw new DomainException('La impresora solo acepta el logo recién hecho el cierre Z (antes del primer comprobante de la jornada). Hacé el Z y cargalo enseguida.');
                }
                throw new DomainException('La impresora rechazó el logo en la parte ' . ($i + 1) . ' de ' . $n . ': ' . $e->getMessage());
            }
        }
        $pdo->prepare("INSERT INTO lit_fis_job (puesto_id, imp_id, usuario, tipo, estado, payload, fec_fin) VALUES (?, ?, ?, 'Logo', 'OK', ?, GETDATE())")
            ->execute([$ctx['puesto']['id'], $imp['id'], litoral_usuario(), json_encode(['ancho' => $logo['ancho'], 'alto' => $logo['alto'], 'bytes' => strlen($logo['bmp'])])]);
        return ['ancho' => $logo['ancho'], 'alto' => $logo['alto'], 'partes' => $n];
    } finally {
        litoral_fis_unlock($pdo, $imp);
    }
}

/** Fecha y usuario de la última carga de logo en esa impresora (null si nunca se cargó desde el sistema). */
function litoral_fis_logo_ultimo(PDO $pdo, $impId)
{
    $st = $pdo->prepare("SELECT TOP 1 fecha, usuario FROM lit_fis_job WHERE imp_id = ? AND tipo = 'Logo' AND estado = 'OK' ORDER BY id DESC");
    $st->execute([(int)$impId]);
    $r = $st->fetch();
    return $r ? ['fecha' => date('d/m/Y H:i', strtotime((string)$r['fecha'])), 'usuario' => trim((string)$r['usuario'])] : null;
}

function litoral_fis_cancelar_abierto(PDO $pdo, array $imp)
{
    litoral_fis_lock($pdo, $imp);
    try {
        $pend = array_filter(litoral_fis_pendientes($pdo, $imp['id']), static function ($j) {
            return $j['estado'] === 'PEND';
        });
        if ($pend) {
            throw new DomainException('Hay un comprobante del sistema mandándose a imprimir: usá "Resolver pendientes".');
        }
        $est = litoral_fis_estado($imp);
        if ($est['enCurso'] === '' || $est['enCurso'] === 'NoDocumento') {
            return 'La impresora no tiene comprobantes abiertos.';
        }
        litoral_fis_cmd($imp, 'Cancelar', [], 15);
        return 'Se canceló el comprobante abierto (' . $est['enCurso'] . ').';
    } finally {
        litoral_fis_unlock($pdo, $imp);
    }
}

/** Lo que muestra la cabecera de la pantalla: puesto, impresora, si la detecta (estado) y pendientes. */
function litoral_fis_info(PDO $pdo)
{
    $p = litoral_fis_puesto($pdo);
    $out = ['usuario' => litoral_usuario(), 'puesto' => $p ? $p['nombre'] : '', 'imp' => null, 'estado' => null, 'error' => '', 'pend' => [], 'falta' => ''];
    try {
        $ctx = litoral_fis_contexto($pdo);
    } catch (DomainException $e) {
        $out['falta'] = $e->getMessage();
        return $out;
    }
    $imp = $ctx['imp'];
    $out['imp'] = $imp;
    $out['pend'] = litoral_fis_pendientes($pdo, $imp['id']);
    try {
        $out['estado'] = litoral_fis_estado($imp);
        $out['estado']['zAviso'] = litoral_fis_z_aviso($pdo, $imp, $out['estado']);
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}

/**
 * Aviso de Cierre Z: la jornada fiscal abierta empezó otro día (el Z es diario y la impresora puede no dejar facturar).
 * Si ya se hizo un Z hoy desde el sistema no avisa (la impresora puede seguir informando la fecha vieja hasta el próximo tique).
 */
function litoral_fis_z_aviso(PDO $pdo, array $imp, array $est)
{
    $hoy = date('Y-m-d');
    if ($est['jornadaFecha'] === '' || $est['jornadaFecha'] >= $hoy) {
        return '';
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM lit_fis_job WHERE imp_id = ? AND tipo = 'CierreZ' AND estado = 'OK' AND fecha >= CAST(GETDATE() AS date)");
    $st->execute([$imp['id']]);
    if ((int)$st->fetchColumn() > 0) {
        return '';
    }
    return 'La jornada fiscal de ' . $imp['nombre'] . ' está abierta desde el ' . date('d/m/Y', strtotime($est['jornadaFecha']))
        . ' sin Cierre Z. Hacé el Cierre fiscal Z (Facturación) antes de facturar.';
}

/** Últimos informes X / cierres Z hechos desde el sistema en esa impresora. */
function litoral_fis_cierres_hist(PDO $pdo, $impId, $top = 15)
{
    $st = $pdo->prepare('SELECT TOP ' . (int)$top . " fecha, tipo, nro, usuario, entrenamiento FROM lit_fis_job
        WHERE imp_id = ? AND tipo IN ('CierreX', 'CierreZ') AND estado = 'OK' ORDER BY id DESC");
    $st->execute([(int)$impId]);
    return array_map(static function ($r) {
        return ['fecha' => date('d/m/Y H:i', strtotime((string)$r['fecha'])), 'tipo' => substr((string)$r['tipo'], -1),
            'nro' => $r['nro'] !== null ? (int)$r['nro'] : null, 'usuario' => trim((string)$r['usuario']), 'entr' => (int)$r['entrenamiento'] === 1];
    }, $st->fetchAll());
}

/** Pantallas Facturación › Cierre fiscal X / Z (item fis-cierre-x / fis-cierre-z). El tipo lo fija el item, no el navegador. */
function litoral_fis_cierre_ajax($tipo)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    try {
        litoral_fis_ensure($pdo);
        if ($ajax === 'estado') {
            $info = litoral_fis_info($pdo);
            litoral_json(['ok' => true, 'info' => $info, 'hist' => $info['imp'] ? litoral_fis_cierres_hist($pdo, $info['imp']['id']) : [],
                'logo' => $info['imp'] ? litoral_fis_logo_ultimo($pdo, $info['imp']['id']) : null]);
        }
        if ($ajax === 'cierre' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            litoral_json(['ok' => true, 'cierre' => litoral_fis_cierre($pdo, litoral_fis_contexto($pdo), $tipo)]);
        }
        if ($tipo === 'Z' && $ajax === 'logo-vista') {
            $png = imagecreatefromstring(litoral_fis_logo($pdo)['bmp']);
            header('Content-Type: image/png');
            header('Cache-Control: no-store');
            imagepng($png);
            exit;
        }
        if ($tipo === 'Z' && $ajax === 'logo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            litoral_json(['ok' => true, 'logo' => litoral_fis_logo_cargar($pdo, litoral_fis_contexto($pdo))]);
        }
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_fis_ajax(PDO $pdo, $ajax)
{
    try {
        litoral_fis_ensure($pdo);
        $post = $_SERVER['REQUEST_METHOD'] === 'POST';
        $body = $post ? litoral_body() : [];
        if ($ajax === 'grabar' && $post) {
            litoral_json(['ok' => true, 'fac' => litoral_fis_grabar($pdo, $body)]);
        }
        if ($ajax === 'fis-estado') {
            litoral_json(['ok' => true, 'info' => litoral_fis_info($pdo)]);
        }
        if ($ajax === 'fis-resolver' && $post) {
            litoral_json(['ok' => true, 'items' => litoral_fis_resolver($pdo, litoral_fis_contexto($pdo)['imp'])]);
        }
        if ($ajax === 'fis-cancelar' && $post) {
            litoral_json(['ok' => true, 'msg' => litoral_fis_cancelar_abierto($pdo, litoral_fis_contexto($pdo)['imp'])]);
        }
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_fis_cierre($tipo)
{
    $z = $tipo === 'Z';
    $cfg = ['tipo' => $z ? 'Z' : 'X', 'base' => 'dashboardLitoral.php?menu=facturacion&item=fis-cierre-' . ($z ? 'z' : 'x') . '&ajax='];
    echo '<div class="cli-abm fis-cie">';
    echo '<p class="abm-hint">' . ($z
        ? 'Cierra la jornada fiscal de la impresora del puesto e imprime el reporte Z. Es obligatorio una vez por día y no se puede deshacer; si la jornada quedó abierta de otro día, hacelo antes de facturar.'
        : 'Imprime el informe X: muestra lo acumulado en la jornada fiscal sin cerrarla. Se puede hacer las veces que haga falta.') . '</p>';
    echo '<div class="fe-fis"><div class="fe-fis-cab"><span>Puesto <strong id="fisPuesto">…</strong></span><span>Impresora <strong id="fisImp">…</strong></span>'
        . '<span class="fe-fis-est" id="fisEstado">Buscando la impresora…</span></div>'
        . '<p class="fe-fis-entr" id="fisEntr" hidden>MODO ENTRENAMIENTO · los reportes no tienen validez fiscal</p>'
        . '<p class="fe-fis-z" id="fisZ" hidden></p>'
        . '<div class="fe-fis-pend" id="fisPend" hidden></div></div>';
    echo '<section class="abm-ficha">';
    litoral_cli_sec_open('Jornada fiscal');
    foreach ([['cJor', 'Abierta desde'], ['cEst', 'Estado'], ['cUltZ', 'Último Z'], ['cRest', 'Z disponibles en memoria']] as [$id, $lbl]) {
        echo '<div class="w3"><label for="' . $id . '">' . $lbl . '</label><input id="' . $id . '" type="text" readonly tabindex="-1"></div>';
    }
    echo '<div class="w12 form-actions fis-cie-acc">';
    echo '<button type="button" class="btn" id="btnCierre" disabled>' . ($z ? 'Hacer cierre Z' : 'Imprimir informe X') . '</button>';
    echo '<button type="button" class="btn ghost" id="btnDetectar">Detectar impresora</button>';
    echo '</div>';
    litoral_cli_sec_close();
    echo '</section>';
    if ($z) {
        echo '<section class="abm-ficha">';
        litoral_cli_sec_open('Logo en los comprobantes');
        echo '<div class="w12"><p class="abm-hint">Es el logo de Datos de la empresa pasado a blanco y negro (576 × 128 puntos, el formato de la impresora). '
            . 'Queda grabado en la impresora y sale en todos los comprobantes. La impresora solo lo acepta recién hecho el Z, antes del primer comprobante.</p>'
            . '<div class="fis-logo"><img id="logoVista" alt="Vista del logo en la impresora"></div></div>';
        echo '<div class="w6"><label for="cLogo">Último logo cargado desde el sistema</label><input id="cLogo" type="text" readonly tabindex="-1"></div>';
        echo '<div class="w12 form-actions fis-cie-acc">';
        echo '<label class="check"><input type="checkbox" id="chkLogo"> Cargar el logo después del cierre Z</label>';
        echo '<button type="button" class="btn secondary" id="btnLogo" disabled>Cargar logo ahora</button>';
        echo '</div>';
        litoral_cli_sec_close();
        echo '</section>';
    }
    echo '<section class="abm-ficha">';
    litoral_cli_sec_open('Últimos informes X y cierres Z (hechos desde el sistema)');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblCie"><thead><tr><th>Fecha</th><th>Tipo</th><th>Número</th><th>Usuario</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '</section></div>';
    echo '<script>window.LIT_FIS_CIE = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_FIS_CIE, info = null, listo = false, enCurso = false;
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function fdma(f) { return f ? f.split('-').reverse().join('/') : '—'; }
  function pintar(d, err) {
    var est = $('fisEstado');
    info = d ? d.info : null; listo = false;
    $('fisEntr').hidden = true; $('fisZ').hidden = true; $('fisPend').hidden = true;
    ['cJor', 'cEst', 'cUltZ', 'cRest'].forEach(function (id) { $(id).value = ''; });
    $('fisPuesto').textContent = info && info.puesto ? info.puesto + ' · ' + info.usuario : '—';
    $('fisImp').textContent = info && info.imp ? info.imp.nombre + ' · ' + (info.imp.conexion === 'RED' ? info.imp.direccion : 'USB') + ' · PV ' + String(info.imp.pv).padStart(5, '0') : '—';
    $('tblCie').querySelector('tbody').innerHTML = (d && d.hist.length ? d.hist.map(function (h) {
      return '<tr><td>' + esc(h.fecha) + '</td><td>' + (h.tipo === 'Z' ? 'Cierre Z' : 'Informe X') + '</td><td>' + (h.nro || '—') + '</td><td>' + esc(h.usuario)
        + '</td><td>' + (h.entr ? 'entrenamiento' : '') + '</td></tr>';
    }).join('') : '<tr><td colspan="5">Sin cierres registrados desde el sistema.</td></tr>');
    est.className = 'fe-fis-est is-bad';
    if (!info) { est.textContent = err || 'No se pudo consultar.'; $('btnCierre').disabled = true; return; }
    if (!info.imp) { est.textContent = info.falta; $('btnCierre').disabled = true; return; }
    var e = info.estado, pend = (info.pend || []).filter(function (j) { return j.estado !== 'ERR'; });
    if (info.error) est.textContent = 'No se detecta la impresora · ' + info.error;
    else if (e.enCurso && e.enCurso !== 'NoDocumento') est.textContent = 'Detectada · tiene un comprobante abierto (' + e.enCurso + '): cancelalo desde Emitir factura fiscal.';
    else if (pend.length) est.textContent = 'Detectada · hay comprobantes sin resolver: resolvelos desde Emitir factura fiscal.';
    else if (e.bloqueo) est.textContent = 'Detectada, pero no lista · ' + e.bloqueo;
    else { listo = true; est.className = 'fe-fis-est is-ok'; est.textContent = 'Detectada · lista'; }
    if (e) {
      $('fisEntr').hidden = !e.entrenamiento;
      $('cJor').value = fdma(e.jornadaFecha); $('cEst').value = e.jornada; $('cUltZ').value = e.ultimaZ ? 'Nº ' + e.ultimaZ : '—';
      $('cRest').value = e.zRestantes;
      if (e.zAviso) { $('fisZ').hidden = false; $('fisZ').textContent = e.zAviso; }
    }
    $('btnCierre').disabled = !listo || enCurso;
    if ($('btnLogo')) {
      $('cLogo').value = d && d.logo ? d.logo.fecha + ' · ' + d.logo.usuario : 'Nunca';
      if (!logoIni && d) { logoIni = true; $('chkLogo').checked = !d.logo; }
      $('btnLogo').disabled = !listo || enCurso || !e || e.jornada === 'EnJornadaFiscal';
      $('btnLogo').title = e && e.jornada === 'EnJornadaFiscal' ? 'La jornada ya tiene comprobantes: se carga recién hecho el Z.' : '';
    }
  }
  var logoIni = false;
  function cargarLogo() {
    return fetch(C.base + 'logo', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: '{}' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok) $('chkLogo').checked = false; return d.ok ? 'Logo cargado en la impresora: sale desde el próximo comprobante.' : 'No se cargó el logo: ' + d.error; })
      .catch(function () { return 'Error de conexión al cargar el logo: revisá la impresora y probá de nuevo con "Cargar logo ahora".'; });
  }
  if ($('btnLogo')) {
    $('logoVista').src = C.base + 'logo-vista';
    $('btnLogo').addEventListener('click', function () {
      if (enCurso || !window.confirm('¿Cargar el logo de la empresa en ' + info.imp.nombre + '? Reemplaza el que tenga.')) return;
      var b = this; enCurso = true; b.disabled = true; b.textContent = 'Cargando…';
      cargarLogo().then(function (m) { window.alert(m); enCurso = false; b.textContent = 'Cargar logo ahora'; cargar(); });
    });
  }
  function cargar() {
    $('fisEstado').className = 'fe-fis-est'; $('fisEstado').textContent = 'Buscando la impresora…'; $('btnCierre').disabled = true;
    return fetch(C.base + 'estado', { credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .then(function (d) { pintar(d.ok ? d : null, d.error); })
      .catch(function () { pintar(null, 'Error de conexión con el servidor.'); });
  }
  $('btnDetectar').addEventListener('click', cargar);
  $('btnCierre').addEventListener('click', function () {
    if (!listo || enCurso) return;
    var nom = info.imp.nombre;
    if (!window.confirm(C.tipo === 'Z'
      ? '¿Hacer el CIERRE Z en ' + nom + '?\nCierra la jornada fiscal e imprime el reporte. No se puede deshacer.'
      : '¿Imprimir el informe X en ' + nom + '? No cierra la jornada.')) return;
    var b = this; enCurso = true; b.disabled = true; b.textContent = 'Imprimiendo…';
    fetch(C.base + 'cierre', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: '{}' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var m = d.ok ? (C.tipo === 'Z' ? 'Cierre Z' : 'Informe X') + (d.cierre.nro ? ' Nº ' + d.cierre.nro : '') + ' impreso.' : d.error;
        if (!d.ok || !$('chkLogo') || !$('chkLogo').checked) { window.alert(m); return; }
        b.textContent = 'Cargando logo…';
        return cargarLogo().then(function (ml) { window.alert(m + '\n' + ml); });
      })
      .catch(function () { window.alert('Error de conexión: revisá la impresora antes de repetirlo.'); })
      .then(function () { enCurso = false; b.textContent = C.tipo === 'Z' ? 'Hacer cierre Z' : 'Imprimir informe X'; cargar(); });
  });
  cargar();
})();
</script>
JS;
}
