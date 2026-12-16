<?php
// Cajas: ABM, apertura/cierre, detalle y movimientos manuales. Como el Visual (frm_abm_Cajas,
// frm_abrir_cerrar_caja, frm_cerrar_caja, frm_resumen_caja, frm_mov_man_caja).
// la base no tenía caja_rel ni nom_caja/num_caja: se crean acá. Facturación les pone nombre y número al cobro.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

require_once __DIR__ . '/litoral_caja_rend.php';

function litoral_cj_items()
{
    return ['caja-abm', 'caja-turnos', 'caja-apertura', 'caja-cerrar', 'caja-detalle', 'caja-mov', 'caja-conceptos', 'caja-comprobantes'];
}

function litoral_cj_col(PDO $pdo, $tabla, $col, $sql)
{
    $st = $pdo->prepare("SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID(?) AND name = ?");
    $st->execute([$tabla, $col]);
    if (!$st->fetchColumn()) {
        $pdo->exec($sql);
    }
}

function litoral_cj_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    $pdo->exec("IF OBJECT_ID('dbo.caja_rel', 'U') IS NULL CREATE TABLE dbo.caja_rel (
        id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
        cod_caja varchar(10) NOT NULL,
        nom_caja varchar(40) NOT NULL,
        usuario varchar(30) NOT NULL,
        moneda varchar(10) NULL,
        habilitado bit NOT NULL DEFAULT 1
    )");
    $pdo->exec("IF OBJECT_ID('dbo.caja_turnos', 'U') IS NULL CREATE TABLE dbo.caja_turnos (
        nro smallint NOT NULL PRIMARY KEY,
        nombre varchar(30) NOT NULL,
        desde char(5) NOT NULL,
        hasta char(5) NOT NULL,
        activo bit NOT NULL DEFAULT 1,
        fec_mod datetime NULL,
        usuario varchar(30) NULL
    )");
    try {
        $pdo->exec('CREATE UNIQUE INDEX UQ_caja_rel_usu ON dbo.caja_rel (usuario)');
    } catch (Throwable $e) {
    }
    litoral_cj_col($pdo, 'dbo.caja', 'nom_caja', 'ALTER TABLE dbo.caja ADD nom_caja varchar(40) NULL');
    litoral_cj_col($pdo, 'dbo.caja', 'num_caja', 'ALTER TABLE dbo.caja ADD num_caja int NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'nom_caja', 'ALTER TABLE dbo.caja_cab ADD nom_caja varchar(40) NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'num_caja', 'ALTER TABLE dbo.caja_cab ADD num_caja int NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'usuario', 'ALTER TABLE dbo.caja_cab ADD usuario varchar(30) NULL');
    litoral_cj_col($pdo, 'dbo.conce_caja', 'lit_pase', 'ALTER TABLE dbo.conce_caja ADD lit_pase bit NOT NULL CONSTRAINT DF_conce_caja_lit_pase DEFAULT 0');
    $pdo->exec("IF NOT EXISTS (SELECT 1 FROM conce_caja WHERE lit_pase = 1)
        BEGIN
            IF EXISTS (SELECT 1 FROM conce_caja WHERE conc_cod = 7 AND conc_des LIKE '%RENDIC%') UPDATE conce_caja SET lit_pase = 1 WHERE conc_cod = 7;
            ELSE IF NOT EXISTS (SELECT 1 FROM conce_caja WHERE conc_cod = 7) INSERT INTO conce_caja (conc_cod, conc_des, Ing_Egr, lit_pase) VALUES (7, 'RENDICION DE DINERO', 0, 1);
        END");
    $n = (int)$pdo->query('SELECT COUNT(*) FROM caja_rel')->fetchColumn();
    if ($n === 0) {
        $pdo->prepare('INSERT INTO caja_rel (cod_caja, nom_caja, usuario, moneda, habilitado) VALUES (\'1\', \'Caja Ventas\', ?, \'PESOS\', 1)')
            ->execute(['facundo']);
    }
    litoral_cjr_ensure($pdo);
    $ok = true;
}

function litoral_cj_n($v)
{
    return round((float)$v, 2);
}

function litoral_cj_fecha($v)
{
    $s = trim((string)$v);
    if ($s === '') {
        return date('Y-m-d');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return $s;
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m)) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    $t = strtotime($s);
    return $t ? date('Y-m-d', $t) : date('Y-m-d');
}

function litoral_cj_rel(PDO $pdo, $usuario = null)
{
    $usu = $usuario !== null ? substr((string)$usuario, 0, 30) : litoral_usuario();
    $st = $pdo->prepare('SELECT TOP 1 id, RTRIM(cod_caja) AS cod, RTRIM(nom_caja) AS nom, RTRIM(usuario) AS usuario,
            RTRIM(ISNULL(moneda,\'\')) AS moneda, CAST(habilitado AS int) AS hab
        FROM caja_rel WHERE usuario = ?');
    $st->execute([$usu]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    return ['id' => (int)$r['id'], 'cod' => trim((string)$r['cod']), 'nom' => trim((string)$r['nom']),
        'usuario' => trim((string)$r['usuario']), 'moneda' => trim((string)$r['moneda']), 'hab' => (int)$r['hab'] === 1];
}

function litoral_cj_abierta(PDO $pdo, $nom, $usuario = null)
{
    $nocaja = litoral_par_get($pdo)['nocaja'];
    $sql = 'SELECT TOP 1 id, fecha, sucu, estado, efe_apert, efe_cierre, egresos, num_caja, nom_caja, usuario, ISNULL(turno,0) AS turno
        FROM caja_cab WHERE estado = 0 AND RTRIM(ISNULL(nom_caja,\'\')) = ? AND sucu = ?';
    $args = [$nom, LITORAL_FE_SUC];
    if ($nocaja && $usuario) {
        $sql .= ' AND RTRIM(ISNULL(usuario,\'\')) = ?';
        $args[] = $usuario;
    }
    $sql .= ' ORDER BY id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    return ['id' => (int)$r['id'], 'fecha' => date('Y-m-d', strtotime((string)$r['fecha'])),
        'num' => (int)($r['num_caja'] ?? 0), 'nom' => trim((string)$r['nom_caja']),
        'usuario' => trim((string)($r['usuario'] ?? '')), 'apert' => litoral_cj_n($r['efe_apert']),
        'cierre' => litoral_cj_n($r['efe_cierre']), 'egresos' => litoral_cj_n($r['egresos']), 'turno' => (int)$r['turno']];
}

function litoral_cj_min($hhmm)
{
    $p = explode(':', (string)$hhmm);
    return (int)($p[0] ?? 0) * 60 + (int)($p[1] ?? 0);
}

function litoral_cj_turnos(PDO $pdo, $soloActivos = true)
{
    $out = [];
    $sql = 'SELECT nro, RTRIM(nombre) AS nombre, RTRIM(desde) AS desde, RTRIM(hasta) AS hasta, CAST(activo AS int) AS activo
        FROM caja_turnos' . ($soloActivos ? ' WHERE activo = 1' : '') . ' ORDER BY nro';
    foreach ($pdo->query($sql)->fetchAll() as $r) {
        $out[] = ['nro' => (int)$r['nro'], 'nombre' => trim((string)$r['nombre']), 'desde' => trim((string)$r['desde']),
            'hasta' => trim((string)$r['hasta']), 'activo' => (int)$r['activo'] === 1];
    }
    return $out;
}

/** Un turno que cruza la medianoche (22:00 a 06:00) tiene desde > hasta. */
function litoral_cj_en_turno(array $t, $min)
{
    $d = litoral_cj_min($t['desde']);
    $h = litoral_cj_min($t['hasta']);
    return $d < $h ? ($min >= $d && $min < $h) : ($min >= $d || $min < $h);
}

function litoral_cj_turno_actual(array $turnos, $hora = null)
{
    $min = litoral_cj_min($hora ?? date('H:i'));
    foreach ($turnos as $t) {
        if (litoral_cj_en_turno($t, $min)) {
            return $t;
        }
    }
    return null;
}

function litoral_cj_turno_lbl($t)
{
    return $t ? $t['nombre'] . ' (' . $t['desde'] . ' a ' . $t['hasta'] . ')' : '';
}

function litoral_cj_turno_de(array $turnos, $nro)
{
    foreach ($turnos as $t) {
        if ($t['nro'] === (int)$nro) {
            return $t;
        }
    }
    return null;
}

/** Por turno: ¿puede vender ahora? accion = abrir | cambiar | '' (bloqueo sin salida desde facturación). */
function litoral_cj_control(PDO $pdo, ?array $info = null)
{
    $info = $info ?? litoral_cj_info($pdo);
    $ok = ['ok' => true, 'accion' => '', 'msg' => '', 'info' => $info];
    if (!$info['nocaja']) {
        return $ok;
    }
    $mal = static function ($msg, $accion = '') use ($info) {
        return ['ok' => false, 'accion' => $accion, 'msg' => $msg, 'info' => $info];
    };
    if ($info['falta']) {
        return $mal($info['falta']);
    }
    $act = $info['turnoAct'];
    $hay = !empty($info['turnos']);
    $cab = $info['cab'];
    if ($hay && !$act) {
        return $mal('Son las ' . date('H:i') . ' y no corresponde a ningún turno: no se puede facturar. Revisá los horarios en Cajas › Turnos.');
    }
    if (!$cab) {
        return $mal('Abrí tu caja para poder facturar' . ($act ? ' (turno ' . litoral_cj_turno_lbl($act) . ').' : '.'), 'abrir');
    }
    $wrap = $act && litoral_cj_min($act['desde']) > litoral_cj_min($act['hasta']);
    $fechaOk = $cab['fecha'] === date('Y-m-d') || ($wrap && $cab['fecha'] === date('Y-m-d', strtotime('-1 day')));
    if ($hay && (!$fechaOk || $cab['turno'] !== $act['nro'])) {
        $de = litoral_cj_turno_de($info['turnos'], $cab['turno']);
        return $mal('Tu caja Nº ' . $cab['num'] . ' es del ' . date('d/m/Y', strtotime($cab['fecha']))
            . ($de ? ', turno ' . litoral_cj_turno_lbl($de) : '') . '. Ahora corresponde el turno ' . litoral_cj_turno_lbl($act)
            . ': cerrala y abrí la nueva.', 'cambiar');
    }
    return $ok;
}

/** Antes de pedir CAE o imprimir en la fiscal: si el talonario mueve caja y el cierre es por turno, tiene que haber caja del turno. */
function litoral_cj_exigir_venta(PDO $pdo, array $tal)
{
    if ((int)($tal['caja'] ?? 0) !== 1 && (int)($tal['caja'] ?? 0) !== 2) {
        return;
    }
    litoral_cj_ensure($pdo);
    $c = litoral_cj_control($pdo);
    if (!$c['ok']) {
        throw new DomainException($c['msg']);
    }
}

function litoral_cj_num_dia(PDO $pdo, $nom, $fecha)
{
    $st = $pdo->prepare('SELECT TOP 1 num_caja FROM caja_cab WHERE RTRIM(ISNULL(nom_caja,\'\')) = ? AND sucu = ? AND CAST(fecha AS date) = ? ORDER BY id DESC');
    $st->execute([$nom, LITORAL_FE_SUC, $fecha]);
    return (int)$st->fetchColumn();
}

/** Caja, número y turno para el cobro. No corta: el control estricto se hace antes (litoral_cj_exigir_venta), acá el comprobante ya salió. */
function litoral_caja_para_venta(PDO $pdo, $fecha = null)
{
    litoral_cj_ensure($pdo);
    $rel = litoral_cj_rel($pdo);
    if (!$rel) {
        return ['nom' => '', 'num' => 0, 'turno' => 0];
    }
    if (!litoral_par_get($pdo)['nocaja']) {
        return ['nom' => $rel['nom'], 'num' => litoral_cj_num_dia($pdo, $rel['nom'], litoral_cj_fecha($fecha)), 'turno' => 0];
    }
    $cab = litoral_cj_abierta($pdo, $rel['nom'], litoral_usuario());
    return ['nom' => $rel['nom'], 'num' => $cab ? $cab['num'] : 0, 'turno' => $cab ? $cab['turno'] : 0];
}

/**
 * Totales de una caja. Con $numAbierta (caja por día abierta) suma también lo que se vendió o movió después de su fecha
 * sin caja asignada (Nº 0) y hasta hoy: mientras la caja esté abierta, todo eso es suyo hasta que se cierre.
 */
function litoral_cj_totales(PDO $pdo, $nom, $fecha, $num = null, $numAbierta = 0)
{
    $sql = 'SELECT
            ISNULL(SUM(ingresos),0) AS ing, ISNULL(SUM(egresos),0) AS egr,
            ISNULL(SUM(efectivo),0) AS efe, ISNULL(SUM(tarjeta),0) AS tarj,
            ISNULL(SUM(cheques),0) AS cheq, ISNULL(SUM(otros),0) AS otros,
            ISNULL(SUM(ncredito),0) AS nc, ISNULL(SUM(ctacte),0) AS cc,
            COUNT(*) AS n
        FROM caja WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,\'\')) = ?';
    $args = [LITORAL_FE_SUC, $nom];
    if ($num !== null && $num !== '') {
        $sql .= ' AND ISNULL(num_caja,0) = ?';
        $args[] = (int)$num;
    } elseif ((int)$numAbierta > 0) {
        // Filas con Nº de caja: solo las de esta caja. Sin Nº (0 o NULL): las de su fecha, y las de días posteriores hasta hoy.
        $sql .= ' AND (ISNULL(num_caja,0) = ? OR (ISNULL(num_caja,0) = 0 AND (CAST(fecha AS date) = ? OR (CAST(fecha AS date) > ? AND CAST(fecha AS date) <= ?))))';
        array_push($args, (int)$numAbierta, $fecha, $fecha, date('Y-m-d'));
    } else {
        $sql .= ' AND CAST(fecha AS date) = ?';
        $args[] = $fecha;
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $r = $st->fetch() ?: [];
    // El saldo inicial de la caja: el de su Nº (o el de su fecha si no hay Nº).
    $iniArgs = [LITORAL_FE_SUC, $nom, ($num !== null && $num !== '') || (int)$numAbierta > 0 ? ((int)$numAbierta > 0 ? (int)$numAbierta : (int)$num) : $fecha];
    $iniSt = $pdo->prepare("SELECT TOP 1 ISNULL(ingresos,0) FROM caja
        WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,'')) = ? AND RTRIM(tal_Cod) = 'INI'"
        . (($num !== null && $num !== '') || (int)$numAbierta > 0 ? ' AND ISNULL(num_caja,0) = ?' : ' AND CAST(fecha AS date) = ?')
        . ' ORDER BY id');
    $iniSt->execute($iniArgs);
    $ini = litoral_cj_n($iniSt->fetchColumn());
    return [
        'ing' => litoral_cj_n($r['ing'] ?? 0), 'egr' => litoral_cj_n($r['egr'] ?? 0),
        'efe' => litoral_cj_n($r['efe'] ?? 0), 'tarj' => litoral_cj_n($r['tarj'] ?? 0),
        'cheq' => litoral_cj_n($r['cheq'] ?? 0), 'otros' => litoral_cj_n($r['otros'] ?? 0),
        'nc' => litoral_cj_n($r['nc'] ?? 0), 'cc' => litoral_cj_n($r['cc'] ?? 0),
        'n' => (int)($r['n'] ?? 0), 'ini' => $ini,
    ];
}

function litoral_cj_info(PDO $pdo, $fecha = null)
{
    $fecha = litoral_cj_fecha($fecha);
    $usu = litoral_usuario();
    $rel = litoral_cj_rel($pdo);
    $nocaja = litoral_par_get($pdo)['nocaja'];
    $out = ['usuario' => $usu, 'nocaja' => $nocaja, 'modo' => $nocaja ? 'turno' : 'dia',
        'modoLbl' => $nocaja ? 'Por turno' : 'Por día', 'fecha' => $fecha, 'rel' => $rel,
        'cab' => null, 'tot' => null, 'falta' => '', 'hora' => date('H:i'), 'turnos' => [], 'turnoAct' => null];
    if ($nocaja) {
        $out['turnos'] = litoral_cj_turnos($pdo);
        $out['turnoAct'] = litoral_cj_turno_actual($out['turnos']);
    }
    if (!$rel) {
        $out['falta'] = 'Tu usuario no tiene caja asignada: asignala en Cajas › ABM Cajas.';
        return $out;
    }
    if (!$rel['hab']) {
        $out['falta'] = 'La caja ' . $rel['nom'] . ' está inhabilitada.';
        return $out;
    }
    $out['cab'] = litoral_cj_abierta($pdo, $rel['nom'], $usu);
    $num = $nocaja && $out['cab'] ? $out['cab']['num'] : null;
    // Por día con la caja abierta (aunque sea de un día anterior): suma sus importes y las ventas de hoy sin caja. Es lo que toma el cierre.
    $porDiaAbierta = !$nocaja && $out['cab'] ? (int)$out['cab']['num'] : 0;
    $out['tot'] = litoral_cj_totales($pdo, $rel['nom'], !$nocaja && $out['cab'] ? $out['cab']['fecha'] : $fecha, $num, $porDiaAbierta);
    return $out;
}

function litoral_cj_prox_num(PDO $pdo, $nom)
{
    $st = $pdo->prepare('SELECT ISNULL(MAX(num_caja), 0) FROM caja_cab WHERE RTRIM(ISNULL(nom_caja,\'\')) = ?');
    $st->execute([$nom]);
    return (int)$st->fetchColumn() + 1;
}

function litoral_cj_insert_ini(PDO $pdo, $fecha, $nom, $num, $monto, $usu, $turno = 0)
{
    // Por día se puede vender sin la caja del día abierta (quedó abierta la anterior): esos movimientos entran con Nº 0 y pasan a esta caja.
    if (!$turno && !litoral_par_get($pdo)['nocaja']) {
        $pdo->prepare("UPDATE caja SET num_caja = ? WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,'')) = ? AND CAST(fecha AS date) = ? AND ISNULL(num_caja, 0) = 0")
            ->execute([$num, LITORAL_FE_SUC, $nom, $fecha]);
    }
    $pv = str_pad((string)LITORAL_FE_SUC, 4, '0', STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO caja (fecha, sucu, conc_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle,
            num_caja, nom_caja, ingresos, egresos, efectivo, cheques, otros, ncredito, ctacte, tarjeta, total, usuario, hora, descto, turno)
        VALUES (?, ?, 1, 'INI', '', ?, '00000000', 'Saldo inicial de caja',
            ?, ?, ?, 0, ?, 0, 0, 0, 0, 0, ?, ?, GETDATE(), 0, ?)")
        ->execute([$fecha, LITORAL_FE_SUC, $pv, $num, $nom, $monto, $monto, $monto, $usu, (int)$turno]);
}

function litoral_cj_abrir(PDO $pdo, $fecha, $monto, $silencio = false)
{
    $info = litoral_cj_info($pdo, $fecha);
    if ($info['falta']) {
        throw new DomainException($info['falta']);
    }
    $rel = $info['rel'];
    $usu = litoral_usuario();
    $monto = litoral_cj_n($monto);
    if ($monto < 0) {
        throw new DomainException('El saldo inicial no puede ser negativo.');
    }
    if ($info['cab']) {
        throw new DomainException('La caja ' . $rel['nom'] . ' ya está abierta'
            . ($info['cab']['num'] ? ' (Nº ' . $info['cab']['num'] . ')' : '') . '.');
    }
    $turno = 0;
    if ($info['nocaja']) {
        $st = $pdo->prepare('SELECT TOP 1 fecha FROM caja_cab WHERE estado = 0 AND RTRIM(ISNULL(nom_caja,\'\')) = ? AND sucu = ? AND CAST(fecha AS date) < ?');
        $st->execute([$rel['nom'], LITORAL_FE_SUC, $fecha]);
        if ($f = $st->fetchColumn()) {
            throw new DomainException('Hay una caja abierta desde el ' . date('d/m/Y', strtotime((string)$f) ) . ': cerrala antes de abrir la de hoy.');
        }
        if ($info['turnos']) {
            if (!$info['turnoAct']) {
                throw new DomainException('Son las ' . $info['hora'] . ' y no corresponde a ningún turno: no se puede abrir caja. Revisá Cajas › Turnos.');
            }
            $turno = $info['turnoAct']['nro'];
        }
    } else {
        $dup = $pdo->prepare('SELECT COUNT(*) FROM caja_cab WHERE RTRIM(ISNULL(nom_caja,\'\')) = ? AND sucu = ? AND CAST(fecha AS date) = ?');
        $dup->execute([$rel['nom'], LITORAL_FE_SUC, $fecha]);
        if ((int)$dup->fetchColumn() > 0) {
            throw new DomainException('La caja del ' . date('d/m/Y', strtotime($fecha)) . ' ya se abrió y se cerró: en cierre por día hay una sola por fecha.');
        }
    }
    $num = litoral_cj_prox_num($pdo, $rel['nom']);
    $pdo->prepare('INSERT INTO caja_cab (fecha, sucu, num_caja, nom_caja, estado, efe_apert, efe_cierre, egresos, usuario, turno)
        VALUES (?, ?, ?, ?, 0, ?, 0, 0, ?, ?)')
        ->execute([$fecha, LITORAL_FE_SUC, $num, $rel['nom'], $monto, $usu, $turno]);
    $id = (int)$pdo->lastInsertId();
    litoral_cj_insert_ini($pdo, $fecha, $rel['nom'], $num, $monto, $usu, $turno);
    return ['id' => $id, 'num' => $num, 'nom' => $rel['nom'], 'apert' => $monto, 'turno' => $turno];
}

/**
 * Cierra la caja abierta. Con $rend (efectivo a rendir, arqueo y observación) compara contra el efectivo del sistema, guarda el faltante / sobrante
 * y emite el comprobante de cierre; la caja siguiente abre con lo rendido (lo que de verdad quedó). Sin $rend cierra como antes (efectivo del sistema).
 */
function litoral_cj_cerrar(PDO $pdo, $fecha, ?array $rend = null)
{
    $info = litoral_cj_info($pdo, $fecha);
    if ($info['falta']) {
        throw new DomainException($info['falta']);
    }
    if (!$info['cab']) {
        throw new DomainException('No hay una caja abierta para cerrar.');
    }
    $cab = $info['cab'];
    $nom = $info['rel']['nom'];
    $tot = $info['nocaja'] ? $info['tot'] : litoral_cj_totales($pdo, $nom, $cab['fecha'], null, (int)$cab['num']);
    $sistema = litoral_cj_n($tot['efe']);
    $ar = $rend !== null ? litoral_cjr_normalizar($rend) : null;
    $rendido = $ar ? $ar['rendido'] : $sistema;
    $dif = $ar ? litoral_cj_n($rendido - $sistema) : 0.0;
    $pdo->beginTransaction();
    try {
        if ($ar) {
            $st = $pdo->prepare('UPDATE caja_cab SET efe_cierre = ?, egresos = ?, estado = 1, efe_sistema = ?, efe_rendido = ?, dif_efe = ?,
                    rend_billetes = ?, rend_obs = ?, rend_fecha = GETDATE(), rend_usuario = ? WHERE id = ? AND estado = 0');
            $st->execute([$rendido, $tot['egr'], $sistema, $rendido, $dif, json_encode(['b' => $ar['b'], 'm' => $ar['m']]), $ar['obs'], litoral_usuario(), $cab['id']]);
        } else {
            $st = $pdo->prepare('UPDATE caja_cab SET efe_cierre = ?, egresos = ?, estado = 1 WHERE id = ? AND estado = 0');
            $st->execute([$rendido, $tot['egr'], $cab['id']]);
        }
        if ($st->rowCount() < 1) {
            throw new DomainException('No se pudo cerrar la caja: otro puesto la cerró.');
        }
        // Lo vendido o movido después de la fecha de esta caja (sin caja) queda en ella, ya contado en el efectivo del arqueo.
        // La caja siguiente arranca con lo rendido: así no se cuenta dos veces.
        if (!$info['nocaja'] && (int)$cab['num'] > 0) {
            $pdo->prepare("UPDATE caja SET num_caja = ? WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,'')) = ? AND ISNULL(num_caja,0) = 0
                AND CAST(fecha AS date) > ? AND CAST(fecha AS date) <= ?")
                ->execute([(int)$cab['num'], LITORAL_FE_SUC, $nom, $cab['fecha'], date('Y-m-d')]);
        }
        $sig = null;
        if (!$info['nocaja']) {
            $sig = litoral_cj_abrir_siguiente($pdo, $nom, $cab['fecha'], $rendido);
        }
        $comp = null;
        if ($ar) {
            $comp = litoral_cjr_comp_guardar($pdo, 'CIE', ['caja' => $nom, 'num' => $cab['num'], 'efe' => $rendido, 'cheq' => $tot['cheq'], 'otros' => $tot['otros'],
                'dif' => $dif, 'id_cab' => $cab['id']], litoral_cjr_datos_cierre($pdo, $info, $cab, $tot, $ar, $sistema, $dif, $sig));
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['nom' => $nom, 'num' => $cab['num'], 'fecha' => $cab['fecha'], 'cierre' => $rendido, 'siguiente' => $sig,
        'sistema' => $sistema, 'rendido' => $rendido, 'dif' => $dif, 'comp' => $comp];
}

/** Texto del resultado del cierre: efectivo, diferencia y caja siguiente. */
function litoral_cj_cierre_msg(array $r)
{
    $m = static function ($n) {
        return number_format((float)$n, 2, ',', '.');
    };
    $msg = 'Caja Nº ' . $r['num'] . ' cerrada. Efectivo rendido $' . $m($r['cierre']) . '.';
    if (abs($r['dif']) >= 0.005) {
        $msg .= ($r['dif'] < 0 ? ' FALTANTE de $' : ' SOBRANTE de $') . $m(abs($r['dif'])) . ' (el sistema calculó $' . $m($r['sistema']) . '): quedó registrado en el cierre.';
    } elseif ($r['comp']) {
        $msg .= ' Sin diferencia.';
    }
    if ($r['siguiente']) {
        $fs = date('d/m/Y', strtotime($r['siguiente']['fecha']));
        $msg .= $r['siguiente']['existia']
            ? ' La caja del ' . $fs . ' ya existía: no se abrió otra.'
            : ' Quedó abierta la Nº ' . $r['siguiente']['num'] . ' del ' . $fs . ' con $' . $m($r['siguiente']['apert']) . '.';
    }
    return $msg;
}

/** Cierre por día: la caja del día siguiente queda abierta con el efectivo del cierre. Si ya existe esa fecha, no la duplica.
 *  Si se cierra un día que ya pasó, no abre cajas vacías para los días sin movimientos: salta al primer día con ventas sin caja (Nº 0) o a hoy. */
function litoral_cj_abrir_siguiente(PDO $pdo, $nom, $fecha, $monto)
{
    $sig = date('Y-m-d', strtotime($fecha . ' +1 day'));
    $hoy = date('Y-m-d');
    if ($sig < $hoy) {
        $st = $pdo->prepare("SELECT MIN(CAST(fecha AS date)) FROM caja WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,'')) = ? AND ISNULL(num_caja, 0) = 0
            AND CAST(fecha AS date) > ? AND CAST(fecha AS date) <= ?");
        $st->execute([LITORAL_FE_SUC, $nom, $fecha, $hoy]);
        $pend = $st->fetchColumn();
        $sig = $pend ? substr((string)$pend, 0, 10) : $hoy;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM caja_cab WHERE RTRIM(ISNULL(nom_caja,\'\')) = ? AND sucu = ? AND CAST(fecha AS date) = ?');
    $st->execute([$nom, LITORAL_FE_SUC, $sig]);
    if ((int)$st->fetchColumn() > 0) {
        return ['fecha' => $sig, 'apert' => null, 'existia' => true];
    }
    $monto = max(0, litoral_cj_n($monto));
    $usu = litoral_usuario();
    $num = litoral_cj_prox_num($pdo, $nom);
    $pdo->prepare('INSERT INTO caja_cab (fecha, sucu, num_caja, nom_caja, estado, efe_apert, efe_cierre, egresos, usuario, turno)
        VALUES (?, ?, ?, ?, 0, ?, 0, 0, ?, 0)')
        ->execute([$sig, LITORAL_FE_SUC, $num, $nom, $monto, $usu]);
    litoral_cj_insert_ini($pdo, $sig, $nom, $num, $monto, $usu);
    return ['fecha' => $sig, 'apert' => $monto, 'existia' => false, 'num' => $num];
}

/** Cierra la abierta y abre otra con el efectivo que quedó (cambio de turno, Visual frm_cerrar_caja). */
function litoral_cj_turno(PDO $pdo, $fecha, ?array $rend = null)
{
    if (!litoral_par_get($pdo)['nocaja']) {
        throw new DomainException('El cierre está en Por día: usá Apertura / Cierre. El cambio de turno solo aplica con cierre Por turno.');
    }
    $turnos = litoral_cj_turnos($pdo);
    if ($turnos && !litoral_cj_turno_actual($turnos)) {
        throw new DomainException('Son las ' . date('H:i') . ' y no corresponde a ningún turno: no se puede abrir la nueva caja. Si querés solo cerrar, usá Apertura / Cierre.');
    }
    $cerr = litoral_cj_cerrar($pdo, $fecha, $rend);
    $nueva = litoral_cj_abrir($pdo, $fecha, $cerr['cierre']);
    return ['cerrada' => $cerr, 'nueva' => $nueva];
}

function litoral_cj_listas(PDO $pdo)
{
    $cajas = [];
    foreach ($pdo->query('SELECT RTRIM(cod_caja) AS cod, RTRIM(nom_caja) AS nom, RTRIM(ISNULL(moneda,\'\')) AS moneda,
            CAST(MAX(CAST(habilitado AS int)) AS int) AS hab, COUNT(*) AS n
        FROM caja_rel GROUP BY RTRIM(cod_caja), RTRIM(nom_caja), RTRIM(ISNULL(moneda,\'\'))
        ORDER BY RTRIM(cod_caja)')->fetchAll() as $r) {
        $cajas[] = ['cod' => trim((string)$r['cod']), 'nom' => trim((string)$r['nom']),
            'moneda' => trim((string)$r['moneda']), 'hab' => (int)$r['hab'] === 1, 'n' => (int)$r['n']];
    }
    $usos = [];
    foreach ($pdo->query('SELECT RTRIM(cod_caja) AS cod, RTRIM(usuario) AS usuario FROM caja_rel ORDER BY usuario')->fetchAll() as $r) {
        $usos[trim((string)$r['cod'])][] = trim((string)$r['usuario']);
    }
    foreach ($cajas as &$c) {
        $c['usuarios'] = $usos[$c['cod']] ?? [];
    }
    unset($c);
    return [
        'cajas' => $cajas,
        'usuarios' => array_map('trim', $pdo->query('SELECT RTRIM(usu_nombre) FROM UsuCab ORDER BY usu_nombre')->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

function litoral_cj_abm_grabar(PDO $pdo, array $v, $nuevo)
{
    $cod = strtoupper(litoral_tab_str($v['cod'] ?? ''));
    $nom = litoral_tab_str($v['nom'] ?? '');
    $mon = litoral_tab_str($v['moneda'] ?? 'PESOS');
    $hab = !empty($v['hab']);
    $usos = $v['usuarios'] ?? [];
    if (!is_array($usos)) {
        $usos = [];
    }
    $usos = array_values(array_unique(array_filter(array_map(static function ($u) {
        return substr(litoral_tab_str($u), 0, 30);
    }, $usos))));
    if ($cod === '' || !preg_match('/^[A-Z0-9]{1,10}$/', $cod)) {
        throw new DomainException('El código de caja es obligatorio (hasta 10 letras o números).');
    }
    if ($nom === '') {
        throw new DomainException('Poné el nombre de la caja.');
    }
    if (!$usos) {
        throw new DomainException('Agregá al menos un usuario.');
    }
    $hay = $pdo->prepare('SELECT COUNT(*) FROM caja_rel WHERE RTRIM(cod_caja) = ?');
    $hay->execute([$cod]);
    if ($nuevo && (int)$hay->fetchColumn() > 0) {
        throw new DomainException('Ya existe la caja ' . $cod . '.');
    }
    if (!$nuevo && (int)$hay->fetchColumn() === 0) {
        throw new DomainException('No está la caja ' . $cod . '.');
    }
    $otro = $pdo->prepare('SELECT TOP 1 RTRIM(cod_caja) FROM caja_rel WHERE usuario = ? AND RTRIM(cod_caja) <> ?');
    foreach ($usos as $u) {
        $otro->execute([$u, $cod]);
        if ($c = $otro->fetchColumn()) {
            throw new DomainException('El usuario ' . $u . ' ya pertenece a la caja ' . $c . '.');
        }
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM caja_rel WHERE RTRIM(cod_caja) = ?')->execute([$cod]);
        $ins = $pdo->prepare('INSERT INTO caja_rel (cod_caja, nom_caja, usuario, moneda, habilitado) VALUES (?, ?, ?, ?, ?)');
        foreach ($usos as $u) {
            $ins->execute([$cod, mb_substr($nom, 0, 40), $u, mb_substr($mon, 0, 10), $hab ? 1 : 0]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function litoral_cj_conceptos(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT conc_cod, RTRIM(conc_des) AS nom, Ing_Egr, CAST(ISNULL(lit_pase, 0) AS int) AS pase FROM conce_caja ORDER BY conc_cod')->fetchAll() as $r) {
        $out[] = ['cod' => (int)$r['conc_cod'], 'nom' => trim((string)$r['nom']), 'tipo' => (int)$r['Ing_Egr'], 'pase' => (int)$r['pase'] === 1];
    }
    return $out;
}

/** Cajas habilitadas a las que se puede rendir (todas menos la propia). */
function litoral_cj_destinos(PDO $pdo, $propia)
{
    $st = $pdo->prepare('SELECT DISTINCT RTRIM(nom_caja) AS nom FROM caja_rel WHERE habilitado = 1 AND RTRIM(nom_caja) <> ? ORDER BY 1');
    $st->execute([(string)$propia]);
    return array_map('trim', $st->fetchAll(PDO::FETCH_COLUMN));
}

function litoral_cj_mov_grabar(PDO $pdo, array $v)
{
    $info = litoral_cj_info($pdo, $v['fecha'] ?? '');
    if ($info['falta']) {
        throw new DomainException($info['falta']);
    }
    if ($info['nocaja'] && !$info['cab']) {
        throw new DomainException('Abrí la caja antes de cargar un movimiento manual.');
    }
    $cod = (int)($v['concepto'] ?? 0);
    if ($cod === 1) {
        throw new DomainException('El concepto 1 es el saldo inicial: se carga al abrir la caja.');
    }
    $con = null;
    foreach (litoral_cj_conceptos($pdo) as $c) {
        if ($c['cod'] === $cod) {
            $con = $c;
            break;
        }
    }
    if (!$con) {
        throw new DomainException('El concepto de caja no existe.');
    }
    $tipo = (int)($v['tipo'] ?? 0);
    if ($tipo !== 1 && $tipo !== 2) {
        $tipo = $con['tipo'] === 1 ? 1 : 2;
    }
    $efe = litoral_cj_n($v['efectivo'] ?? 0);
    $cheq = litoral_cj_n($v['cheques'] ?? 0);
    $otros = litoral_cj_n($v['otros'] ?? 0);
    $imp = litoral_cj_n($efe + $cheq + $otros);
    if ($imp <= 0) {
        throw new DomainException('El importe tiene que ser mayor a cero.');
    }
    $det = litoral_tab_str($v['detalle'] ?? '');
    $num = $info['nocaja'] ? $info['cab']['num'] : litoral_cj_num_dia($pdo, $info['rel']['nom'], $info['fecha']);
    $turno = $info['nocaja'] ? $info['cab']['turno'] : 0;
    $ins = $pdo->prepare('INSERT INTO caja (fecha, sucu, conc_cod, tal_Cod, tal_Letra, tal_PVta, tal_Nro, detalle,
            num_caja, nom_caja, ingresos, egresos, efectivo, cheques, otros, ncredito, ctacte, tarjeta, total, usuario, hora, descto, turno)
        VALUES (?, ?, ?, \'MAN\', \'\', \'\', \'\', ?,
            ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, GETDATE(), 0, ?)');

    if ($con['pase']) {
        $orig = $info['rel']['nom'];
        $dest = litoral_tab_str($v['destino'] ?? '');
        if ($dest === '') {
            throw new DomainException('Elegí la caja a la que va el dinero.');
        }
        if (!in_array($dest, litoral_cj_destinos($pdo, $orig), true)) {
            throw new DomainException('La caja destino no existe, está inhabilitada o es la misma caja.');
        }
        if ($efe > $info['tot']['efe'] + 0.005) {
            throw new DomainException('No hay tanto efectivo en la caja: disponible $' . number_format($info['tot']['efe'], 2, ',', '.') . '.');
        }
        if ($cheq > $info['tot']['cheq'] + 0.005) {
            throw new DomainException('No hay tantos cheques en la caja: disponible $' . number_format($info['tot']['cheq'], 2, ',', '.') . '.');
        }
        if ($otros > $info['tot']['otros'] + 0.005) {
            throw new DomainException('No hay tantas transferencias en la caja: disponible $' . number_format($info['tot']['otros'], 2, ',', '.') . '.');
        }
        if ($info['nocaja']) {
            $cabD = litoral_cj_abierta($pdo, $dest);
            if (!$cabD) {
                throw new DomainException('La ' . $dest . ' está cerrada: tiene que abrirla su usuario antes de recibir el dinero.');
            }
            $numD = $cabD['num'];
            $turnoD = $cabD['turno'];
        } else {
            $numD = litoral_cj_num_dia($pdo, $dest, $info['fecha']);
            $turnoD = 0;
        }
        $extra = $det !== '' ? ' · ' . $det : '';
        $propia = !$pdo->inTransaction();
        if ($propia) {
            $pdo->beginTransaction();
        }
        try {
            $ins->execute([$info['fecha'], LITORAL_FE_SUC, $cod, mb_substr($con['nom'] . ' a ' . $dest . $extra, 0, 250), $num, $orig,
                0, $imp, -$efe, -$cheq, -$otros, -$imp, litoral_usuario(), $turno]);
            $ins->execute([$info['fecha'], LITORAL_FE_SUC, $cod, mb_substr($con['nom'] . ' de ' . $orig . $extra, 0, 250), $numD, $dest,
                $imp, 0, $efe, $cheq, $otros, $imp, litoral_usuario(), $turnoD]);
            $comp = litoral_cj_mov_comp($pdo, $info, $con, $v['fecha'] ?? '', 'Egreso', true, $dest, $det, $efe, $cheq, $otros, $imp);
            if ($propia) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($propia && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $partes = [];
        foreach ([['efectivo', $efe], ['cheques', $cheq], ['transferencias', $otros]] as [$t, $n]) {
            if ($n > 0) {
                $partes[] = $t . ' $' . number_format($n, 2, ',', '.');
            }
        }
        return ['ok' => true, 'comp' => $comp, 'msg' => 'Pasaste $' . number_format($imp, 2, ',', '.') . ' (' . implode(' · ', $partes) . ') de ' . $orig . ' a ' . $dest
            . ': salió de esta caja y entró en la otra. Se emitió el comprobante.'];
    }

    if ($det === '') {
        $det = $con['nom'];
    }
    $sg = $tipo === 1 ? 1 : -1;
    $propia = !$pdo->inTransaction();
    if ($propia) {
        $pdo->beginTransaction();
    }
    try {
        $ins->execute([$info['fecha'], LITORAL_FE_SUC, $cod, mb_substr($det, 0, 250), $num, $info['rel']['nom'],
            $tipo === 1 ? $imp : 0, $tipo === 2 ? $imp : 0,
            $sg * $efe, $sg * $cheq, $sg * $otros, $sg * $imp, litoral_usuario(), $turno]);
        $comp = litoral_cj_mov_comp($pdo, $info, $con, $v['fecha'] ?? '', $tipo === 1 ? 'Ingreso' : 'Egreso', false, '', $det, $efe, $cheq, $otros, $imp);
        if ($propia) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($propia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['ok' => true, 'comp' => $comp, 'msg' => 'Movimiento grabado. Se emitió el comprobante.'];
}

/** Comprobante del movimiento (queda guardado y se reimprime). Se llama dentro de la transacción del movimiento, con las filas ya grabadas. */
function litoral_cj_mov_comp(PDO $pdo, array $info, array $con, $fecha, $sentido, $pase, $destino, $detalle, $efe, $cheq, $otros, $total)
{
    $despues = litoral_cj_info($pdo, $fecha)['tot'];
    $datos = [
        'v' => 1, 'tipo' => 'MOV', 'caja' => $info['rel']['nom'], 'num' => (int)($info['cab']['num'] ?? 0), 'pase' => (bool)$pase, 'destino' => $destino,
        'concepto' => ['cod' => $con['cod'], 'nom' => $con['nom']], 'sentido' => $sentido, 'detalle' => $detalle, 'usuario' => litoral_usuario(),
        'fecha_mov' => $info['fecha'], 'hora' => date('H:i'), 'efe' => $efe, 'cheq' => $cheq, 'otros' => $otros, 'total' => $total,
        'despues' => ['efe' => $despues['efe'], 'cheq' => $despues['cheq'], 'otros' => $despues['otros']],
    ];
    return litoral_cjr_comp_guardar($pdo, 'MOV', ['caja' => $info['rel']['nom'], 'num' => (int)($info['cab']['num'] ?? 0), 'destino' => $destino,
        'efe' => $efe, 'cheq' => $cheq, 'otros' => $otros], $datos);
}

function litoral_cj_detalle(PDO $pdo, array $f)
{
    $info = litoral_cj_info($pdo, $f['desde'] ?? '');
    $nom = litoral_tab_str($f['caja'] ?? '');
    if ($nom === '' && $info['rel']) {
        $nom = $info['rel']['nom'];
    }
    if ($nom === '') {
        throw new DomainException('Elegí una caja.');
    }
    $usu = litoral_tab_str($f['usuario'] ?? '');
    $sql = 'SELECT id, fecha, conc_cod, RTRIM(tal_Cod) AS tal, RTRIM(tal_Nro) AS nro, detalle,
            efectivo, ncredito, cheques, otros, ctacte, tarjeta, total, usuario, ingresos, egresos, hora
        FROM caja WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,\'\')) = ?';
    $args = [LITORAL_FE_SUC, $nom];
    $por = (string)($f['por'] ?? '') !== '' ? (string)$f['por'] : ($info['nocaja'] ? 'num' : 'fecha');
    $cab = null;
    if ($por === 'num') {
        $num = (int)($f['num'] ?? 0);
        if ($num <= 0 && $info['cab']) {
            $num = $info['cab']['num'];
        }
        if ($num <= 0) {
            throw new DomainException('Elegí el número de caja.');
        }
        foreach (litoral_cj_numeros($pdo, $nom) as $c) {
            if ($c['num'] === $num) {
                $cab = $c;
            }
        }
        // Caja por día abierta: también están sus ventas y movimientos de hoy (o de días sin caja) que aún no tienen Nº, igual que en el saldo.
        if ($cab && $cab['abierta'] && !$info['nocaja']) {
            $sql .= ' AND (ISNULL(num_caja,0) = ? OR (ISNULL(num_caja,0) = 0 AND CAST(fecha AS date) >= ? AND CAST(fecha AS date) <= ?))';
            array_push($args, $num, $cab['fecha'], date('Y-m-d'));
        } else {
            $sql .= ' AND ISNULL(num_caja,0) = ?';
            $args[] = $num;
        }
    } else {
        $desde = litoral_cj_fecha($f['desde'] ?? '');
        $hasta = litoral_cj_fecha($f['hasta'] ?? $f['desde'] ?? '');
        $sql .= ' AND CAST(fecha AS date) >= ? AND CAST(fecha AS date) <= ?';
        $args[] = $desde;
        $args[] = $hasta;
    }
    if ($usu !== '' && strtoupper($usu) !== 'TODOS') {
        $sql .= ' AND RTRIM(ISNULL(usuario,\'\')) = ?';
        $args[] = $usu;
    }
    $sql .= ' ORDER BY CAST(fecha AS date), id';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $rows = [];
    $sum = ['efe' => 0, 'nc' => 0, 'cheq' => 0, 'otros' => 0, 'cc' => 0, 'tarj' => 0, 'total' => 0];
    foreach ($st->fetchAll() as $r) {
        $row = [
            'fecha' => date('d/m/Y', strtotime((string)$r['fecha'])) . ($r['hora'] ? ' ' . date('H:i', strtotime((string)$r['hora'])) : ''),
            'tal' => trim((string)$r['tal']), 'nro' => trim((string)$r['nro']),
            'detalle' => trim((string)$r['detalle']),
            'efe' => litoral_cj_n($r['efectivo']), 'nc' => litoral_cj_n($r['ncredito']),
            'cheq' => litoral_cj_n($r['cheques']), 'otros' => litoral_cj_n($r['otros']),
            'cc' => litoral_cj_n($r['ctacte']), 'tarj' => litoral_cj_n($r['tarjeta']),
            'total' => litoral_cj_n($r['total']), 'usuario' => trim((string)$r['usuario']),
        ];
        foreach (['efe', 'nc', 'cheq', 'otros', 'cc', 'tarj', 'total'] as $k) {
            $sum[$k] += $row[$k];
        }
        $rows[] = $row;
    }
    foreach ($sum as $k => $n) {
        $sum[$k] = litoral_cj_n($n);
    }
    return ['rows' => $rows, 'tot' => $sum, 'nom' => $nom, 'desde' => $f['desde'] ?? '', 'hasta' => $f['hasta'] ?? '',
        'num' => (int)($f['num'] ?? 0), 'usuario' => $usu, 'por' => $por, 'cab' => $cab];
}

/** Cajas abiertas y cerradas de una caja, para elegir por número (las más nuevas primero). */
function litoral_cj_numeros(PDO $pdo, $nom)
{
    $turnos = litoral_cj_turnos($pdo, false);
    $st = $pdo->prepare('SELECT TOP 200 num_caja, fecha, estado, efe_apert, efe_cierre, dif_efe, RTRIM(ISNULL(usuario,\'\')) AS usuario, ISNULL(turno,0) AS turno
        FROM caja_cab WHERE RTRIM(ISNULL(nom_caja,\'\')) = ? AND sucu = ? AND ISNULL(num_caja,0) > 0 ORDER BY num_caja DESC, id DESC');
    $st->execute([$nom, LITORAL_FE_SUC]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $t = litoral_cj_turno_de($turnos, (int)$r['turno']);
        $out[] = ['num' => (int)$r['num_caja'], 'fecha' => date('Y-m-d', strtotime((string)$r['fecha'])),
            'abierta' => (int)$r['estado'] === 0, 'apert' => litoral_cj_n($r['efe_apert']), 'cierre' => litoral_cj_n($r['efe_cierre']),
            'dif' => $r['dif_efe'] === null ? null : litoral_cj_n($r['dif_efe']),
            'usuario' => trim((string)$r['usuario']), 'turno' => (int)$r['turno'], 'turnoNom' => $t ? litoral_cj_turno_lbl($t) : ''];
    }
    return $out;
}

function litoral_cj_turno_grabar(PDO $pdo, array $v, $nuevo)
{
    $nro = (int)($v['nro'] ?? 0);
    $nom = litoral_tab_str($v['nombre'] ?? '');
    $desde = trim((string)($v['desde'] ?? ''));
    $hasta = trim((string)($v['hasta'] ?? ''));
    $act = !empty($v['activo']);
    if ($nro < 1 || $nro > 99) {
        throw new DomainException('El número de turno va de 1 a 99.');
    }
    if ($nom === '') {
        throw new DomainException('Poné el nombre del turno (por ejemplo Mañana).');
    }
    foreach (['desde' => $desde, 'hasta' => $hasta] as $k => $h) {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h)) {
            throw new DomainException('La hora ' . $k . ' tiene que ser HH:MM (de 00:00 a 23:59).');
        }
    }
    if ($desde === $hasta) {
        throw new DomainException('Desde y hasta no pueden ser la misma hora.');
    }
    $ex = $pdo->prepare('SELECT COUNT(*) FROM caja_turnos WHERE nro = ?');
    $ex->execute([$nro]);
    $hay = (int)$ex->fetchColumn() > 0;
    if ($nuevo && $hay) {
        throw new DomainException('Ya existe el turno ' . $nro . '.');
    }
    if (!$nuevo && !$hay) {
        throw new DomainException('No está el turno ' . $nro . '.');
    }
    if ($act) {
        $yo = ['nro' => $nro, 'desde' => $desde, 'hasta' => $hasta];
        foreach (litoral_cj_turnos($pdo) as $t) {
            if ($t['nro'] !== $nro && litoral_cj_se_pisan($yo, $t)) {
                throw new DomainException('Se superpone con el turno ' . litoral_cj_turno_lbl($t) . '.');
            }
        }
    }
    $data = [mb_substr($nom, 0, 30), $desde, $hasta, $act ? 1 : 0, litoral_usuario()];
    if ($nuevo) {
        $pdo->prepare('INSERT INTO caja_turnos (nombre, desde, hasta, activo, usuario, fec_mod, nro) VALUES (?, ?, ?, ?, ?, GETDATE(), ?)')
            ->execute(array_merge($data, [$nro]));
    } else {
        $pdo->prepare('UPDATE caja_turnos SET nombre = ?, desde = ?, hasta = ?, activo = ?, usuario = ?, fec_mod = GETDATE() WHERE nro = ?')
            ->execute(array_merge($data, [$nro]));
    }
}

/** Dos turnos se pisan si algún minuto del día cae en los dos. */
function litoral_cj_se_pisan(array $a, array $b)
{
    $tramos = static function ($t) {
        $d = litoral_cj_min($t['desde']);
        $h = litoral_cj_min($t['hasta']);
        return $d < $h ? [[$d, $h]] : [[$d, 1440], [0, $h]];
    };
    foreach ($tramos($a) as [$a1, $a2]) {
        foreach ($tramos($b) as [$b1, $b2]) {
            if ($a1 < $b2 && $b1 < $a2) {
                return true;
            }
        }
    }
    return false;
}

function litoral_cj_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $body = $post ? litoral_body() : [];
    try {
        litoral_cj_ensure($pdo);
        // PDF de un comprobante de caja (se abre en otra pestaña). reimp=1 lo marca como reimpresión.
        if ($ajax === 'pdf' && !$post) {
            litoral_cjr_comp_enviar($pdo, (int)($_GET['id'] ?? 0), (string)($_GET['reimp'] ?? '') === '1');
        }
        if ($itemId === 'caja-comprobantes') {
            if ($ajax === 'datos') {
                $rel = litoral_cj_rel($pdo);
                $nombres = array_map(static function ($c) {
                    return $c['nom'];
                }, litoral_cj_listas($pdo)['cajas']);
                litoral_json(['ok' => true, 'cajas' => array_values(array_unique($nombres)), 'propia' => $rel ? $rel['nom'] : '']);
            }
            if ($ajax === 'listar') {
                litoral_json(['ok' => true, 'rows' => litoral_cjr_comp_listar($pdo, $_GET)]);
            }
        }
        if ($itemId === 'caja-abm') {
            if ($ajax === 'datos') {
                litoral_json(['ok' => true, 'datos' => litoral_cj_listas($pdo)]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_cj_abm_grabar($pdo, $body['values'] ?? [], ($body['modo'] ?? '') === 'agregar');
                litoral_json(['ok' => true, 'msg' => 'Caja grabada.', 'datos' => litoral_cj_listas($pdo)]);
            }
        }
        if (in_array($itemId, ['caja-apertura', 'caja-cerrar', 'caja-mov'], true) && $ajax === 'estado') {
            $info = litoral_cj_info($pdo, $_GET['fecha'] ?? $body['fecha'] ?? '');
            litoral_json(['ok' => true, 'info' => $info,
                'conceptos' => $itemId === 'caja-mov' ? litoral_cj_conceptos($pdo) : [],
                'destinos' => $itemId === 'caja-mov' && $info['rel'] ? litoral_cj_destinos($pdo, $info['rel']['nom']) : []]);
        }
        if ($itemId === 'caja-apertura' && $ajax === 'abrir' && $post) {
            $r = litoral_cj_abrir($pdo, $body['fecha'] ?? '', $body['ini'] ?? 0);
            $t = litoral_cj_turno_de(litoral_cj_turnos($pdo, false), $r['turno']);
            litoral_json(['ok' => true, 'msg' => 'Caja Nº ' . $r['num'] . ' abierta' . ($t ? ' · turno ' . litoral_cj_turno_lbl($t) : '') . '.',
                'info' => litoral_cj_info($pdo, $body['fecha'] ?? '')]);
        }
        if ($itemId === 'caja-apertura' && $ajax === 'cerrar' && $post) {
            $r = litoral_cj_cerrar($pdo, $body['fecha'] ?? '', $body);
            litoral_json(['ok' => true, 'msg' => litoral_cj_cierre_msg($r), 'comp' => $r['comp'], 'dif' => $r['dif'], 'info' => litoral_cj_info($pdo, $body['fecha'] ?? '')]);
        }
        if ($itemId === 'caja-cerrar' && $ajax === 'turno' && $post) {
            $r = litoral_cj_turno($pdo, $body['fecha'] ?? '', $body);
            $t = litoral_cj_turno_de(litoral_cj_turnos($pdo, false), $r['nueva']['turno']);
            $msg = 'Se cerró la caja Nº ' . $r['cerrada']['num'] . ' con $' . number_format($r['cerrada']['rendido'], 2, ',', '.') . ' rendidos';
            if (abs($r['cerrada']['dif']) >= 0.005) {
                $msg .= ' (' . ($r['cerrada']['dif'] < 0 ? 'FALTANTE' : 'SOBRANTE') . ' de $' . number_format(abs($r['cerrada']['dif']), 2, ',', '.') . ', registrado)';
            }
            litoral_json(['ok' => true, 'msg' => $msg . ' y se abrió la Nº ' . $r['nueva']['num']
                . ($t ? ' (turno ' . litoral_cj_turno_lbl($t) . ')' : '') . ' con $'
                . number_format($r['nueva']['apert'], 2, ',', '.') . '.', 'comp' => $r['cerrada']['comp'], 'info' => litoral_cj_info($pdo, $body['fecha'] ?? '')]);
        }
        if ($itemId === 'caja-turnos') {
            if ($ajax === 'datos') {
                litoral_json(['ok' => true, 'turnos' => litoral_cj_turnos($pdo, false), 'nocaja' => litoral_par_get($pdo)['nocaja']]);
            }
            if ($ajax === 'grabar' && $post) {
                litoral_cj_turno_grabar($pdo, $body['values'] ?? [], ($body['modo'] ?? '') === 'agregar');
                litoral_json(['ok' => true, 'msg' => 'Turno grabado.', 'turnos' => litoral_cj_turnos($pdo, false)]);
            }
            if ($ajax === 'eliminar' && $post) {
                $nro = (int)($body['nro'] ?? 0);
                $us = $pdo->prepare('SELECT COUNT(*) FROM caja_cab WHERE ISNULL(turno,0) = ?');
                $us->execute([$nro]);
                if ((int)$us->fetchColumn() > 0) {
                    throw new DomainException('El turno ' . $nro . ' ya tiene cajas: desactivalo en vez de eliminarlo.');
                }
                $pdo->prepare('DELETE FROM caja_turnos WHERE nro = ?')->execute([$nro]);
                litoral_json(['ok' => true, 'msg' => 'Turno eliminado.', 'turnos' => litoral_cj_turnos($pdo, false)]);
            }
        }
        if ($itemId === 'caja-detalle' && $ajax === 'numeros') {
            litoral_json(['ok' => true, 'numeros' => litoral_cj_numeros($pdo, litoral_tab_str($_GET['caja'] ?? ''))]);
        }
        if ($itemId === 'caja-mov' && $ajax === 'grabar' && $post) {
            $r = litoral_cj_mov_grabar($pdo, $body);
            litoral_json(['ok' => true, 'msg' => $r['msg'], 'comp' => $r['comp'] ?? null, 'info' => litoral_cj_info($pdo, $body['fecha'] ?? '')]);
        }
        if ($itemId === 'caja-detalle' && $ajax === 'datos') {
            $info = litoral_cj_info($pdo);
            $list = litoral_cj_listas($pdo);
            $nom = $info['rel'] ? $info['rel']['nom'] : ($list['cajas'][0]['nom'] ?? '');
            litoral_json(['ok' => true, 'info' => $info, 'datos' => $list, 'numeros' => $nom !== '' ? litoral_cj_numeros($pdo, $nom) : []]);
        }
        if ($itemId === 'caja-detalle' && $ajax === 'listar') {
            $list = litoral_cj_listas($pdo);
            litoral_json(['ok' => true, 'info' => litoral_cj_info($pdo), 'datos' => $list, 'det' => litoral_cj_detalle($pdo, $_GET + $body)]);
        }
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_cj_js_head($item)
{
    $cfg = ['item' => $item, 'base' => 'dashboardLitoral.php?menu=cajas&item=' . $item . '&ajax='];
    echo '<script>window.LIT_CJ = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
}

function litoral_sim_caja($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    litoral_cj_ensure($pdo);
    if ($itemId === 'caja-abm') {
        litoral_sim_caja_abm($pdo);
        return;
    }
    if ($itemId === 'caja-turnos') {
        litoral_sim_caja_turnos();
        return;
    }
    if ($itemId === 'caja-apertura') {
        litoral_sim_caja_apertura();
        return;
    }
    if ($itemId === 'caja-cerrar') {
        litoral_sim_caja_turno();
        return;
    }
    if ($itemId === 'caja-detalle') {
        litoral_sim_caja_detalle();
        return;
    }
    if ($itemId === 'caja-mov') {
        litoral_sim_caja_mov();
        return;
    }
    if ($itemId === 'caja-comprobantes') {
        litoral_sim_caja_comprobantes();
        return;
    }
    litoral_sim_tab('conceptos');
}

function litoral_sim_caja_abm(PDO $pdo)
{
    $d = litoral_cj_listas($pdo);
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Cada usuario pertenece a una sola caja. Al facturar, el cobro entra en la caja del usuario.</p>';
    echo '<section class="abm-ficha" id="fichaCj">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Cajas');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblCj"><thead><tr><th>Código</th><th>Nombre</th><th>Moneda</th><th>Usuarios</th><th>Habilitada</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w2"><label for="cCod">Código <span class="req">*</span></label><input id="cCod" type="text" maxlength="10" autocomplete="off"></div>';
    echo '<div class="w4"><label for="cNom">Nombre <span class="req">*</span></label><input id="cNom" type="text" maxlength="40" autocomplete="off"></div>';
    echo '<div class="w3"><label for="cMon">Moneda</label><select id="cMon"><option value="PESOS">PESOS</option><option value="DOLAR">DÓLAR</option></select></div>';
    echo '<div class="w3 chk-end"><label class="check"><input type="checkbox" id="cHab" checked> Habilitada</label></div>';
    echo '<div class="w4"><label for="cUsu">Usuario</label><select id="cUsu"></select></div>';
    echo '<div class="w8 form-actions" style="align-items:end"><button type="button" class="btn secondary" id="btnUsuAdd" disabled>Agregar usuario</button>';
    echo '<button type="button" class="btn ghost" id="btnUsuDel" disabled>Quitar</button></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblUsu"><thead><tr><th>Usuario</th></tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_CJ_ABM = ' . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
    litoral_cj_js_head('caja-abm');
    echo <<<'JS'
<script>
(function () {
  var D = window.LIT_CJ_ABM, C = window.LIT_CJ, modo = '', sel = null, usos = [];
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 3500); }
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function setFicha(on) {
    ['cNom','cMon','cHab','cUsu'].forEach(function (id) { $(id).disabled = !on; });
    $('cCod').disabled = modo !== 'agregar';
    $('btnUsuAdd').disabled = !on; $('btnUsuDel').disabled = !on;
  }
  function setModo(m) {
    modo = m;
    var ed = m === 'agregar' || m === 'edicion';
    $('lblModo').textContent = 'Modo: ' + (m === 'agregar' ? 'Agregar' : m === 'edicion' ? 'Modificar' : m === 'consulta' ? 'Consulta' : 'Consulta');
    $('btnAgregar').disabled = ed; $('btnGrabar').disabled = !ed; $('btnCancelar').disabled = !ed;
    $('btnModificar').disabled = ed || !sel;
    setFicha(ed);
  }
  function limpiar() {
    sel = null; usos = []; $('cCod').value = ''; $('cNom').value = ''; $('cMon').value = 'PESOS'; $('cHab').checked = true;
    pintarUsu(); setModo('idle');
  }
  function pintarUsu() {
    $('tblUsu').querySelector('tbody').innerHTML = usos.length
      ? usos.map(function (u) { return '<tr><td>' + esc(u) + '</td></tr>'; }).join('')
      : '<tr><td>Sin usuarios.</td></tr>';
  }
  function pintar() {
    $('tblCj').querySelector('tbody').innerHTML = (D.cajas.length ? D.cajas.map(function (c) {
      return '<tr><td>' + esc(c.cod) + '</td><td>' + esc(c.nom) + '</td><td>' + esc(c.moneda) + '</td><td>' + esc((c.usuarios || []).join(', '))
        + '</td><td>' + (c.hab ? 'Sí' : 'No') + '</td><td><button type="button" class="btn ghost btnSel" data-cod="' + esc(c.cod) + '"' + (modo === 'agregar' || modo === 'edicion' ? ' disabled' : '') + '>Ver</button></td></tr>';
    }).join('') : '<tr><td colspan="6">No hay cajas. Agregá la primera.</td></tr>');
    var selUsu = $('cUsu'); selUsu.innerHTML = '<option value="">Elegí…</option>' + D.usuarios.map(function (u) {
      return '<option value="' + esc(u) + '">' + esc(u) + '</option>';
    }).join('');
  }
  function cargar(c) {
    sel = c; usos = (c.usuarios || []).slice();
    $('cCod').value = c.cod; $('cNom').value = c.nom; $('cMon').value = c.moneda || 'PESOS'; $('cHab').checked = !!c.hab;
    pintarUsu(); setModo('consulta');
  }
  function de(cod) { return D.cajas.filter(function (x) { return x.cod === cod; })[0] || null; }
  $('tblCj').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSel'); if (!b || modo === 'agregar' || modo === 'edicion') return;
    cargar(de(b.getAttribute('data-cod')));
  });
  $('btnAgregar').addEventListener('click', function () { limpiar(); setModo('agregar'); $('cCod').focus(); });
  $('btnModificar').addEventListener('click', function () { if (!sel) return; setModo('edicion'); $('cNom').focus(); });
  $('btnCancelar').addEventListener('click', function () { limpiar(); pintar(); });
  $('btnUsuAdd').addEventListener('click', function () {
    var u = $('cUsu').value; if (!u) return;
    if (usos.indexOf(u) >= 0) { say('Ese usuario ya está en la caja.'); return; }
    usos.push(u); pintarUsu();
  });
  $('btnUsuDel').addEventListener('click', function () {
    var u = $('cUsu').value; usos = usos.filter(function (x) { return x !== u; }); pintarUsu();
  });
  $('tblUsu').addEventListener('click', function (e) {
    var td = e.target.closest('td'); if (!td || (modo !== 'agregar' && modo !== 'edicion')) return;
    $('cUsu').value = td.textContent;
  });
  $('btnGrabar').addEventListener('click', function () {
    fetch(C.base + 'grabar', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ modo: modo === 'agregar' ? 'agregar' : 'modificar', values: { cod: $('cCod').value, nom: $('cNom').value, moneda: $('cMon').value, hab: $('cHab').checked, usuarios: usos } }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { window.alert(d.error); return; }
        D = d.datos; say(d.msg); limpiar(); pintar();
      });
  });
  pintar(); setModo('idle');
})();
</script>
JS;
}

function litoral_sim_caja_apertura()
{
    echo '<div class="cli-abm cj-op">';
    echo '<p class="abm-hint">El modo lo fija Configuración › Parámetros generales › Cierre de caja. '
        . '<strong>Por día</strong>: al cerrar la jornada se abre sola la caja del día siguiente con el efectivo que quedó (solo la primera vez se abre a mano). '
        . '<strong>Por turno</strong>: cada usuario abre la caja del turno que corresponde a la hora (Cajas › Turnos) y la cierra al terminar. '
        . 'Cada apertura lleva un número de caja correlativo. El saldo inicial queda como movimiento INI. '
        . 'Al cerrar se <strong>rinde el efectivo</strong>: contás los billetes abajo, el sistema compara con lo que calculó, guarda el faltante o sobrante y emite el comprobante en PDF. La caja siguiente abre con lo que rendiste.</p>';
    echo '<div class="fe-fis"><div class="fe-fis-cab"><span>Caja <strong id="cjNom">…</strong></span><span>Modo <strong id="cjModo">…</strong></span><span>Usuario <strong id="cjUsu">…</strong></span>'
        . '<span>Turno ahora <strong id="cjTurAct">…</strong></span><span class="fe-fis-est" id="cjEst">Consultando…</span></div></div>';
    echo '<section class="abm-ficha">';
    litoral_cli_sec_open('Jornada');
    echo '<div class="w3"><label for="cFec">Fecha</label><input id="cFec" type="date"></div>';
    echo '<div class="w3"><label for="cNum">Nº caja</label><input id="cNum" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cTur">Turno</label><input id="cTur" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cIni">Saldo inicial</label><input id="cIni" type="text" inputmode="decimal" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w3"><label for="cEfe">Efectivo (sistema)</label><input id="cEfe" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cTarj">Tarjeta</label><input id="cTarj" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cCheq">Cheques</label><input id="cCheq" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cOtr">Transferencias</label><input id="cOtr" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cNc">Otros medios</label><input id="cNc" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cCc">Cuenta corriente</label><input id="cCc" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cEgr">Egresos</label><input id="cEgr" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cTot">Total efectivo</label><input id="cTot" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w12 form-actions fis-cie-acc">';
    echo '<button type="button" class="btn" id="btnAbrir" disabled>Abrir caja</button>';
    echo '<button type="button" class="btn secondary" id="btnCerrar" disabled>Cerrar caja</button>';
    echo '<button type="button" class="btn ghost" id="btnAct">Actualizar</button>';
    echo '</div>';
    litoral_cli_sec_close();
    echo '</section>';
    litoral_cjr_panel();
    echo '</div>';
    litoral_cj_js_head('caja-apertura');
    litoral_cjr_js_pdf();
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CJ, info = null;
  function $(id) { return document.getElementById(id); }
  function money(n) { return (Number(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function pintar(d, err) {
    info = d ? d.info : null;
    $('cjUsu').textContent = info ? info.usuario : '—';
    $('cjNom').textContent = info && info.rel ? info.rel.nom : '—';
    $('cjModo').textContent = info && info.modoLbl ? info.modoLbl : '—';
    var est = $('cjEst'); est.className = 'fe-fis-est is-bad';
    ['cNum','cTur','cEfe','cTarj','cCheq','cOtr','cNc','cCc','cEgr','cTot'].forEach(function (id) { $(id).value = ''; });
    $('btnAbrir').disabled = true; $('btnCerrar').disabled = true;
    $('cjTurAct').textContent = !info || !info.nocaja ? 'no aplica' : (info.turnoAct ? turLbl(info.turnoAct) : (info.turnos.length ? 'ninguno (' + info.hora + ')' : 'sin turnos'));
    window.LitArqueo.set(0, false, null, true);
    if (!info) { est.textContent = err || 'No se pudo consultar.'; return; }
    if (info.falta) { est.textContent = info.falta; return; }
    var t = info.tot || {}, cab = info.cab;
    $('cNum').value = cab ? cab.num : 'se asigna al abrir';
    $('cTur').value = !info.nocaja ? 'no aplica' : cab ? turLbl(turnoDe(cab.turno)) || '—' : (info.turnoAct ? turLbl(info.turnoAct) : '—');
    if (!cab) $('cIni').value = $('cIni').value || '0,00';
    else $('cIni').value = money(cab.apert);
    $('cEfe').value = money(t.efe); $('cTarj').value = money(t.tarj); $('cCheq').value = money(t.cheq);
    $('cOtr').value = money(t.otros); $('cNc').value = money(t.nc); $('cCc').value = money(t.cc);
    $('cEgr').value = money(t.egr); $('cTot').value = money(t.efe);
    if (cab) {
      var vieja = !info.nocaja && cab.fecha < info.fecha;
      est.className = 'fe-fis-est ' + (vieja ? 'is-bad' : 'is-ok');
      est.textContent = 'Abierta · Nº ' + cab.num + ' · desde ' + cab.fecha.split('-').reverse().join('/')
        + (vieja ? ' · no se cerró: los importes incluyen las ventas de hoy y de los días sin caja. Al cerrarla se abre sola la siguiente con el efectivo rendido.' : '');
      $('btnCerrar').disabled = false; $('cIni').disabled = true;
      window.LitArqueo.set(t.efe, true, t);
    }
    else if (info.nocaja && info.turnos.length && !info.turnoAct) { est.textContent = 'Son las ' + info.hora + ': fuera de los horarios de turno, no se puede abrir.'; $('cIni').disabled = true; }
    else { est.textContent = 'Cerrada · se puede abrir'; $('btnAbrir').disabled = false; $('cIni').disabled = false; }
  }
  function turLbl(t) { return t ? t.nombre + ' (' + t.desde + ' a ' + t.hasta + ')' : ''; }
  function turnoDe(n) { return (info && info.turnos || []).filter(function (t) { return t.nro === n; })[0] || null; }
  function cargar() {
    $('cjEst').className = 'fe-fis-est'; $('cjEst').textContent = 'Consultando…';
    return fetch(C.base + 'estado&fecha=' + encodeURIComponent($('cFec').value), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { pintar(d.ok ? d : null, d.error); });
  }
  function num(s) {
    s = String(s || '').trim().replace(/[\s$]/g, '');
    if (s.indexOf(',') >= 0 || /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    return Number(s) || 0;
  }
  $('cFec').value = new Date().toISOString().slice(0, 10);
  $('btnAct').addEventListener('click', cargar);
  $('cFec').addEventListener('change', cargar);
  $('btnAbrir').addEventListener('click', function () {
    if (num($('cIni').value) < 0) { window.alert('El efectivo inicial no puede ser negativo.'); $('cIni').focus(); return; }
    if (!window.confirm('¿Abrir la caja del ' + $('cFec').value.split('-').reverse().join('/') + ' con $' + money(num($('cIni').value)) + '?')) return;
    $('btnAbrir').disabled = true;
    fetch(C.base + 'abrir', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ fecha: $('cFec').value, ini: num($('cIni').value) }) })
      .then(function (r) { return r.json(); })
      .then(function (d) { window.alert(d.ok ? d.msg : d.error); cargar(); }, function () { window.alert('No hay conexión con el servidor.'); cargar(); });
  });
  $('btnCerrar').addEventListener('click', function () {
    var efe = info.tot ? money(info.tot.efe) : '0,00';
    var v = window.LitArqueo.valores();
    if (!v.ok) { window.alert(v.error); $('arqRend').focus(); return; }
    var sis = info.tot ? info.tot.efe : 0;
    var dif = v.dif === 0 ? 'Sin diferencia.' : (v.dif < 0 ? 'FALTANTE de $' : 'SOBRANTE de $') + money(Math.abs(v.dif)) + ' (queda registrado en el cierre).';
    var otros = [];
    if (info.tot && info.tot.cheq > 0.004) otros.push('cheques $' + money(info.tot.cheq));
    if (info.tot && info.tot.otros > 0.004) otros.push('transferencias $' + money(info.tot.otros));
    if (!window.confirm('¿Cerrar la caja Nº ' + info.cab.num + ' del ' + info.cab.fecha.split('-').reverse().join('/') + '?\n\n'
      + 'Efectivo según el sistema: $' + money(sis) + '\nEfectivo a rendir: $' + money(v.rendido) + '\n' + dif
      + (otros.length ? '\n\nOjo: quedan ' + otros.join(' y ') + ' en la caja (no se rinden en el cierre; se envían con un movimiento de caja).' : '')
      + '\n\nSe abre sola la ' + (info.cab.fecha < info.fecha ? 'siguiente (el primer día con ventas sin caja, o hoy)' : 'del día siguiente') + ' con $' + money(v.rendido) + ' y se genera el comprobante en PDF. No se puede deshacer.')) return;
    $('btnCerrar').disabled = true;
    var w = window.LitPdf.reservar();
    fetch(C.base + 'cerrar', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ fecha: $('cFec').value, rendido: v.rendido, billetes: v.billetes, monedas: v.monedas, obs: v.obs }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) { window.LitArqueo.limpiar(); window.LitPdf.mostrar(w, d.comp ? window.LitPdf.url(C.base, d.comp.id, false) : null); }
        else window.LitPdf.mostrar(w, null);
        window.alert(d.ok ? d.msg : d.error); cargar();
      }, function () { window.LitPdf.mostrar(w, null); window.alert('No hay conexión con el servidor. Revisá si la caja quedó cerrada antes de repetir.'); cargar(); });
  });
  cargar();
})();
</script>
JS;
}

function litoral_sim_caja_turno()
{
    echo '<div class="cli-abm cj-op">';
    echo '<p class="abm-hint">Cierra el turno abierto y abre otro con el efectivo que quedó. Solo tiene sentido si en Parámetros el cierre es <strong>Por turno</strong>. Si el cierre es por día, usá Apertura / Cierre.</p>';
    echo '<div class="fe-fis"><div class="fe-fis-cab"><span>Caja <strong id="cjNom">…</strong></span><span>Modo <strong id="cjModo">…</strong></span><span>Usuario <strong id="cjUsu">…</strong></span>'
        . '<span class="fe-fis-est" id="cjEst">Consultando…</span></div></div>';
    echo '<section class="abm-ficha">';
    litoral_cli_sec_open('Cambio de turno');
    echo '<div class="w3"><label for="cNum">Caja abierta Nº</label><input id="cNum" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cTur">Turno de la caja abierta</label><input id="cTur" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cIni">Apertura</label><input id="cIni" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cEfe">Efectivo ahora</label><input id="cEfe" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cProx">Nueva caja Nº</label><input id="cProx" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w3"><label for="cTurN">Turno de la nueva</label><input id="cTurN" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w12 form-actions fis-cie-acc">';
    echo '<button type="button" class="btn" id="btnTurno" disabled>Cerrar y abrir nueva</button>';
    echo '<button type="button" class="btn ghost" id="btnAct">Actualizar</button>';
    echo '</div>';
    litoral_cli_sec_close();
    echo '</section>';
    litoral_cjr_panel();
    echo '</div>';
    litoral_cj_js_head('caja-cerrar');
    litoral_cjr_js_pdf();
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CJ, info = null;
  function $(id) { return document.getElementById(id); }
  function money(n) { return (Number(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function pintar(d, err) {
    info = d ? d.info : null;
    $('cjUsu').textContent = info ? info.usuario : '—';
    $('cjNom').textContent = info && info.rel ? info.rel.nom : '—';
    $('cjModo').textContent = info && info.modoLbl ? info.modoLbl : '—';
    var est = $('cjEst'); est.className = 'fe-fis-est is-bad';
    $('btnTurno').disabled = true;
    if (!info) { est.textContent = err || 'No se pudo consultar.'; return; }
    window.LitArqueo.set(0, false, null, true);
    if (info.falta) { est.textContent = info.falta; return; }
    if (!info.nocaja) { est.textContent = 'El cierre está en Por día: usá Apertura / Cierre. Esta pantalla es para cambiar de turno.'; return; }
    var cab = info.cab, t = info.tot || {};
    function lbl(x) { return x ? x.nombre + ' (' + x.desde + ' a ' + x.hasta + ')' : ''; }
    var deCab = cab ? info.turnos.filter(function (x) { return x.nro === cab.turno; })[0] : null;
    $('cNum').value = cab ? cab.num : '—';
    $('cTur').value = cab ? (lbl(deCab) || '—') : '—';
    $('cIni').value = cab ? money(cab.apert) : '';
    $('cEfe').value = money(t.efe);
    $('cProx').value = cab ? 'la próxima libre' : '—';
    $('cTurN').value = info.turnoAct ? lbl(info.turnoAct) : (info.turnos.length ? 'fuera de horario' : 'sin turnos');
    if (!cab) { est.textContent = 'No hay caja abierta: abrila en Apertura / Cierre.'; return; }
    if (info.turnos.length && !info.turnoAct) { est.textContent = 'Son las ' + info.hora + ': fuera de los horarios, no se puede abrir la nueva. Cerrala en Apertura / Cierre.'; return; }
    est.className = 'fe-fis-est is-ok'; est.textContent = 'Abierta · Nº ' + cab.num;
    $('btnTurno').disabled = false;
    window.LitArqueo.set(t.efe, true, t);
  }
  function cargar() {
    fetch(C.base + 'estado', { credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .then(function (d) { pintar(d.ok ? d : null, d.error); });
  }
  $('btnAct').addEventListener('click', cargar);
  $('btnTurno').addEventListener('click', function () {
    if (!info || !info.cab) return;
    var v = window.LitArqueo.valores();
    if (!v.ok) { window.alert(v.error); $('arqRend').focus(); return; }
    var dif = v.dif === 0 ? 'Sin diferencia.' : (v.dif < 0 ? 'FALTANTE de $' : 'SOBRANTE de $') + money(Math.abs(v.dif)) + ' (queda registrado en el cierre).';
    if (!window.confirm('¿Cerrar la caja Nº ' + info.cab.num + ' y abrir otra con $' + money(v.rendido) + '?\n\nEfectivo según el sistema: $' + money(info.tot.efe)
      + '\nEfectivo a rendir: $' + money(v.rendido) + '\n' + dif + '\n\nSe genera el comprobante en PDF. No se puede deshacer.')) return;
    $('btnTurno').disabled = true;
    var w = window.LitPdf.reservar();
    fetch(C.base + 'turno', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ rendido: v.rendido, billetes: v.billetes, monedas: v.monedas, obs: v.obs }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) { window.LitArqueo.limpiar(); window.LitPdf.mostrar(w, d.comp ? window.LitPdf.url(C.base, d.comp.id, false) : null); }
        else window.LitPdf.mostrar(w, null);
        window.alert(d.ok ? d.msg : d.error); cargar();
      }, function () { window.LitPdf.mostrar(w, null); window.alert('No hay conexión con el servidor. Revisá si la caja quedó cerrada antes de repetir.'); cargar(); });
  });
  cargar();
})();
</script>
JS;
}

function litoral_sim_caja_detalle()
{
    $pdo = litoral_db();
    $hoy = date('Y-m-d');
    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">Informe de movimientos de caja, por número de caja (cada apertura tiene el suyo) o por rango de fechas. '
        . 'Por defecto: <strong>Por turno</strong> propone el número de la caja abierta; <strong>Por día</strong>, las fechas.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w3"><label for="fCaja">Caja</label><select id="fCaja"></select></div>';
    echo '<div class="w3"><label for="fUsu">Usuario</label><select id="fUsu"></select></div>';
    echo '<div class="w2"><label for="fPor">Filtrar por</label><select id="fPor"><option value="num">Nº de caja</option><option value="fecha">Fechas</option></select></div>';
    echo '<div class="w4" id="wNum"><label for="fNum">Nº de caja</label><select id="fNum"></select></div>';
    echo '<div class="w2" id="wDes"><label for="fDes">Desde</label><input id="fDes" type="date" value="' . $hoy . '"></div>';
    echo '<div class="w2" id="wHas"><label for="fHas">Hasta</label><input id="fHas" type="date" value="' . $hoy . '"></div>';
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnVer">Ver informe</button>';
    echo '<button type="button" class="btn secondary" id="btnPrint">Imprimir</button>';
    echo '</div></section>';
    echo '<article class="coscal-rpt lit-rpt" id="rptDoc" hidden>';
    echo litoral_rpt_head($pdo, 'Informe de caja', 'Detalle de caja', '<p id="rptEmitido"></p>');
    echo '<style>@page{size:A4 landscape;margin:8mm 8mm 10mm}</style>';
    echo litoral_rpt_chips();
    echo '<div class="coscal-rpt-body" id="rptCuerpo"></div>';
    echo '</article></div>';
    litoral_cj_js_head('caja-detalle');
    echo '<script>window.LIT_CJ_USU = ' . json_encode(litoral_usuario(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CJ, ini = false, ocupado = false, nocaja = false;
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return (Number(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fechaEs(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso; }
  function num(v) { return '<td class="num">' + money(v) + '</td>'; }
  function opts(sel, items, extra) {
    sel.innerHTML = (extra || '') + items.map(function (it) {
      var v = typeof it === 'string' ? it : it.nom; var t = typeof it === 'string' ? it : (it.cod + ' · ' + it.nom);
      return '<option value="' + esc(v) + '">' + esc(t) + '</option>';
    }).join('');
  }
  var NUMS = [];
  function porNum() { return $('fPor').value === 'num'; }
  function verPor() { $('wNum').hidden = !porNum(); $('wDes').hidden = porNum(); $('wHas').hidden = porNum(); }
  function numLbl(c) {
    return 'Nº ' + c.num + ' · ' + fechaEs(c.fecha) + (c.turnoNom ? ' · ' + c.turnoNom : '') + (c.usuario ? ' · ' + c.usuario : '') + (c.abierta ? ' · abierta' : '');
  }
  function pintarNums(lista, elegir) {
    NUMS = lista || [];
    $('fNum').innerHTML = NUMS.length ? NUMS.map(function (c) { return '<option value="' + c.num + '">' + esc(numLbl(c)) + '</option>'; }).join('')
      : '<option value="">Sin cajas con número</option>';
    if (elegir) $('fNum').value = String(elegir);
  }
  function filtros(d) {
    nocaja = !!(d.info && d.info.nocaja);
    if (!ini && d.datos) {
      opts($('fCaja'), d.datos.cajas);
      opts($('fUsu'), d.datos.usuarios, '<option value="TODOS">TODOS</option>');
      if (d.info && d.info.rel) $('fCaja').value = d.info.rel.nom;
      pintarNums(d.numeros, d.info && d.info.cab ? d.info.cab.num : '');
      $('fPor').value = nocaja ? 'num' : 'fecha';
      verPor();
      ini = true;
    }
  }
  $('fPor').addEventListener('change', verPor);
  $('fCaja').addEventListener('change', function () {
    fetch(C.base + 'numeros&caja=' + encodeURIComponent($('fCaja').value), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (d) { if (d.ok) pintarNums(d.numeros); });
  });
  function pintar(d) {
    filtros(d);
    if (!d.det) return;
    var rows = d.det.rows || [];
    var tot = d.det.tot || {};
    var h = '<table class="coscal-rpt-table"><thead><tr><th>Fecha</th><th>Tal.</th><th>Número</th><th>Detalle</th>'
      + '<th class="num">Efectivo</th><th class="num">Otros</th><th class="num">Cheques</th><th class="num">Transf.</th>'
      + '<th class="num">Cta cte</th><th class="num">Tarjeta</th><th class="num">Total</th><th>Usuario</th></tr></thead><tbody>';
    if (!rows.length) h += '<tr><td colspan="12">No hay movimientos para ese filtro.</td></tr>';
    else rows.forEach(function (r) {
      h += '<tr><td>' + esc(r.fecha) + '</td><td>' + esc(r.tal) + '</td><td>' + esc(r.nro) + '</td><td class="rpt-nom">' + esc(r.detalle) + '</td>'
        + num(r.efe) + num(r.nc) + num(r.cheq) + num(r.otros) + num(r.cc) + num(r.tarj) + num(r.total)
        + '<td>' + esc(r.usuario) + '</td></tr>';
    });
    if (rows.length) h += '<tr class="rpt-sum"><td colspan="4">Totales · ' + rows.length + ' movimiento(s)</td>'
      + num(tot.efe) + num(tot.nc) + num(tot.cheq) + num(tot.otros) + num(tot.cc) + num(tot.tarj) + num(tot.total) + '<td></td></tr>';
    $('rptCuerpo').innerHTML = h + '</tbody></table>';
    var chips = [d.info && d.info.modoLbl ? 'Cierre ' + d.info.modoLbl.toLowerCase() : ''];
    var caja = $('fCaja'); chips.push(caja && caja.selectedOptions[0] ? caja.selectedOptions[0].textContent : '');
    var usu = $('fUsu').value; chips.push(usu && usu !== 'TODOS' ? 'Usuario ' + usu : 'Todos los usuarios');
    if (d.det.por === 'num') {
      var c = d.det.cab;
      chips.push(c ? 'Caja Nº ' + c.num + ' · ' + fechaEs(c.fecha) : 'Caja Nº ' + d.det.num);
      if (c && c.turnoNom) chips.push('Turno ' + c.turnoNom);
      if (c) chips.push(c.abierta ? 'Abierta · apertura $' + money(c.apert) : 'Cerrada · apertura $' + money(c.apert) + ' · cierre $' + money(c.cierre));
      if (c && !c.abierta && c.dif !== null && c.dif !== undefined) chips.push(Math.abs(c.dif) < 0.005 ? 'Sin diferencia en la rendición' : (c.dif < 0 ? 'Faltante $' : 'Sobrante $') + money(Math.abs(c.dif)));
    } else {
      chips.push(fechaEs($('fDes').value) + ' al ' + fechaEs($('fHas').value));
    }
    $('rptFiltro').innerHTML = chips.filter(Boolean).map(function (x) { return '<span>' + esc(x) + '</span>'; }).join('');
    var now = new Date();
    $('rptEmitido').textContent = 'Emitido ' + now.toLocaleDateString('es-AR') + ' ' + now.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit' })
      + (window.LIT_CJ_USU ? ' · ' + window.LIT_CJ_USU : '');
    $('rptDoc').hidden = false;
  }
  function cargar(alListo) {
    if (ocupado) return;
    var box = $('infErr'); if (box) box.hidden = true;
    var falta = porNum() ? (!$('fNum').value ? 'Elegí el número de caja.' : '') : (!$('fDes').value || !$('fHas').value ? 'Ingresá las dos fechas.' : '');
    if (falta) {
      if (box) { box.innerHTML = '<strong>Revisá el filtro</strong><ul><li>' + falta + '</li></ul>'; box.hidden = false; }
      return;
    }
    ocupado = true;
    $('btnVer').disabled = $('btnPrint').disabled = true;
    $('btnVer').textContent = 'Armando…';
    var q = 'listar&por=' + $('fPor').value + '&caja=' + encodeURIComponent($('fCaja').value) + '&usuario=' + encodeURIComponent($('fUsu').value)
      + '&num=' + encodeURIComponent($('fNum').value) + '&desde=' + encodeURIComponent($('fDes').value) + '&hasta=' + encodeURIComponent($('fHas').value);
    fetch(C.base + q, { credentials: 'same-origin' }).then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { if (box) { box.innerHTML = '<strong>No se pudo armar</strong><ul><li>' + esc(d.error) + '</li></ul>'; box.hidden = false; } return; }
        pintar(d);
        if (alListo) alListo();
        else $('rptDoc').scrollIntoView({ behavior: 'smooth', block: 'start' });
      }).catch(function () {
        if (box) { box.innerHTML = '<strong>No se pudo armar</strong><ul><li>Error de conexión.</li></ul>'; box.hidden = false; }
      }).finally(function () {
        ocupado = false; $('btnVer').disabled = $('btnPrint').disabled = false; $('btnVer').textContent = 'Ver informe';
      });
  }
  $('btnVer').addEventListener('click', function () { cargar(); });
  $('btnPrint').addEventListener('click', function () { cargar(function () { setTimeout(function () { window.print(); }, 150); }); });
  document.querySelectorAll('#infFiltro input, #infFiltro select').forEach(function (n) {
    n.addEventListener('change', function () { if ($('rptDoc')) $('rptDoc').hidden = true; });
  });
  fetch(C.base + 'datos', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
    if (d.ok) filtros(d);
  });
})();
</script>
JS;
}

function litoral_sim_caja_mov()
{
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Ingreso o egreso manual (gastos, retiro, ingreso de efectivo) y rendiciones a otra caja: con un concepto de pase (ej. 7 · Rendición de dinero) pide la caja destino y el dinero sale de esta y entra en aquella. '
        . 'Se pueden pasar <strong>efectivo, cheques y transferencias</strong> (así se envía a la caja central lo que no se rinde en el cierre). '
        . 'Cada movimiento emite un <strong>comprobante en PDF</strong> de respaldo, que se reimprime desde Comprobantes de caja. El concepto 1 es el saldo inicial y no se usa acá.</p>';
    echo '<div class="fe-fis"><div class="fe-fis-cab"><span>Caja <strong id="cjNom">…</strong></span><span class="fe-fis-est" id="cjEst">Consultando…</span></div></div>';
    echo '<section class="abm-ficha" id="fichaMov">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Movimiento');
    echo '<div class="w3"><label for="mFec">Fecha</label><input id="mFec" type="date"></div>';
    echo '<div class="w5"><label for="mCon">Concepto <span class="req">*</span></label><select id="mCon"></select></div>';
    echo '<div class="w4"><label for="mTip">Tipo</label><select id="mTip"><option value="1">Ingreso</option><option value="2">Egreso</option></select></div>';
    echo '<div class="w3" id="wDest" hidden><label for="mDest">Caja destino <span class="req">*</span></label><select id="mDest"></select></div>';
    echo '<p class="abm-hint w9 cj-pase-txt" id="mPaseTxt" hidden></p>';
    echo '<div class="w12"><label for="mDet">Detalle</label><input id="mDet" type="text" maxlength="250" autocomplete="off"></div>';
    echo '<div class="w3"><label for="mEfe">Efectivo</label><input id="mEfe" type="text" inputmode="decimal" class="fe-num" autocomplete="off"><small class="cj-disp" id="dEfe" hidden></small></div>';
    echo '<div class="w3"><label for="mChe">Cheques</label><input id="mChe" type="text" inputmode="decimal" class="fe-num" autocomplete="off"><small class="cj-disp" id="dChe" hidden></small></div>';
    echo '<div class="w3"><label for="mOtr">Transferencia</label><input id="mOtr" type="text" inputmode="decimal" class="fe-num" autocomplete="off"><small class="cj-disp" id="dOtr" hidden></small></div>';
    echo '<div class="w3"><label for="mTot">Total</label><input id="mTot" type="text" readonly tabindex="-1"></div>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    litoral_cj_js_head('caja-mov');
    litoral_cjr_js_pdf();
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CJ, info = null, cons = [], destinos = [], modo = '';
  function $(id) { return document.getElementById(id); }
  function money(n) { return (Number(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(s) {
    s = String(s || '').trim().replace(/[\s$]/g, '');
    if (s.indexOf(',') >= 0 || /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    return Number(s) || 0;
  }
  function esPase() { var o = $('mCon').options[$('mCon').selectedIndex]; return !!(o && o.dataset.pase === '1'); }
  var REF = [['mEfe', 'dEfe', 'efe'], ['mChe', 'dChe', 'cheq'], ['mOtr', 'dOtr', 'otros']];
  /* Disponible de cada medio en la caja: referencia para no errar el monto. "Usar todo" lo copia al campo, que se puede editar. */
  function refDisp(prefill) {
    var t = info && info.tot, ver = !!t && modo === 'agregar' && $('mTip').value === '2' && !!$('mCon').value;
    REF.forEach(function (r) {
      var s = $(r[1]);
      s.hidden = !ver;
      if (!ver) { s.innerHTML = ''; return; }
      var v = Number(t[r[2]]) || 0;
      s.innerHTML = 'Disponible <strong>$' + money(v) + '</strong>' + (v > 0 ? ' · <button type="button" class="cj-todo" data-i="' + r[0] + '" data-v="' + v + '">Usar todo</button>' : '');
      if (prefill && r[2] !== 'efe' && v > 0 && !$(r[0]).value) $(r[0]).value = money(v);
    });
    sumar();
  }
  REF.forEach(function (r) {
    $(r[1]).addEventListener('click', function (e) {
      var b = e.target.closest('.cj-todo'); if (!b) return;
      $(b.getAttribute('data-i')).value = money(Number(b.getAttribute('data-v')));
      sumar(); $(b.getAttribute('data-i')).focus();
    });
  });
  function setFicha(on) {
    ['mFec','mCon','mTip','mDet','mEfe','mChe','mOtr','mDest'].forEach(function (id) { $(id).disabled = !on; });
    if (on && esPase()) { $('mTip').disabled = true; }
  }
  function pintarPase() {
    var p = esPase();
    $('wDest').hidden = !p; $('mPaseTxt').hidden = !p;
    if (p) {
      $('mTip').value = '2'; refDisp(true);
      var t = info && info.tot;
      $('mPaseTxt').textContent = destinos.length ? 'Pase a otra caja: sale de esta y entra en la elegida' + (t ? ' (disponible: efectivo $' + money(t.efe) + ' · cheques $' + money(t.cheq) + ' · transferencias $' + money(t.otros) + ').' : '.')
        : 'No hay otra caja habilitada a la que pasar el dinero (Cajas › ABM Cajas).';
    } else { $('mDest').value = ''; refDisp(false); }
    setFicha(modo === 'agregar');
  }
  function setModo(m) {
    modo = m; var ed = m === 'agregar';
    $('lblModo').textContent = 'Modo: ' + (ed ? 'Agregar' : 'Consulta');
    $('btnAgregar').disabled = ed; $('btnGrabar').disabled = !ed; $('btnCancelar').disabled = !ed;
    setFicha(ed); refDisp(false);
  }
  function limpiar() {
    $('mDet').value = ''; $('mEfe').value = ''; $('mChe').value = ''; $('mOtr').value = ''; $('mTot').value = ''; $('mCon').value = ''; $('mDest').value = '';
    $('wDest').hidden = true; $('mPaseTxt').hidden = true;
    setModo('idle');
  }
  function sumar() { $('mTot').value = money(num($('mEfe').value) + num($('mChe').value) + num($('mOtr').value)); }
  ['mEfe','mChe','mOtr'].forEach(function (id) { $(id).addEventListener('input', sumar); });
  function pintar(d, err) {
    info = d ? d.info : null; cons = (d && d.conceptos) || cons; destinos = (d && d.destinos) || destinos;
    $('cjNom').textContent = info && info.rel ? info.rel.nom + ' · ' + info.usuario : '—';
    var est = $('cjEst'); est.className = 'fe-fis-est is-bad';
    $('mCon').innerHTML = '<option value="">Elegí…</option>' + cons.filter(function (c) { return c.cod !== 1; }).map(function (c) {
      return '<option value="' + c.cod + '" data-tipo="' + c.tipo + '" data-pase="' + (c.pase ? 1 : 0) + '">' + c.cod + ' · ' + c.nom + (c.pase ? ' (a otra caja)' : '') + '</option>';
    }).join('');
    $('mDest').innerHTML = '<option value="">Elegí…</option>' + destinos.map(function (n) { return '<option>' + n.replace(/</g, '&lt;') + '</option>'; }).join('');
    if (!info) { est.textContent = err || 'No se pudo consultar.'; return; }
    if (info.falta) { est.textContent = info.falta; return; }
    if (info.nocaja && !info.cab) { est.textContent = 'La caja está cerrada: abrila en Apertura / Cierre.'; return; }
    est.className = 'fe-fis-est is-ok';
    est.textContent = info.cab ? ('Abierta' + (info.cab.num ? ' · Nº ' + info.cab.num : '') + ' · efectivo $' + money(info.tot.efe)) : 'Caja del día · efectivo $' + money(info.tot.efe);
    refDisp(false);
  }
  function cargar() {
    fetch(C.base + 'estado&fecha=' + encodeURIComponent($('mFec').value), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { pintar(d.ok ? d : null, d.error); });
  }
  $('mFec').value = new Date().toISOString().slice(0, 10);
  $('mCon').addEventListener('change', function () {
    var o = this.options[this.selectedIndex];
    if (o && o.dataset.tipo === '1') $('mTip').value = '1';
    else if (o && o.dataset.tipo === '0') $('mTip').value = '2';
    pintarPase();
    if (esPase()) $('mDest').focus();
  });
  $('mFec').addEventListener('change', cargar);
  $('btnAgregar').addEventListener('click', function () { if (info && info.falta) { window.alert(info.falta); return; } setModo('agregar'); $('mCon').focus(); });
  $('mTip').addEventListener('change', function () { refDisp(false); });
  $('btnCancelar').addEventListener('click', function () { limpiar(); });
  $('btnGrabar').addEventListener('click', function () {
    var tot = num($('mEfe').value) + num($('mChe').value) + num($('mOtr').value), falta = null;
    if (!$('mCon').value) falta = ['mCon', 'Elegí el concepto.'];
    else if (esPase() && !$('mDest').value) falta = ['mDest', 'Elegí la caja a la que pasa el dinero.'];
    else if (tot <= 0) falta = ['mEfe', 'Cargá un importe mayor a cero.'];
    if (falta) { window.alert(falta[1]); $(falta[0]).focus(); return; }
    var sale = esPase() || $('mTip').value === '2';
    if (!window.confirm('¿Grabar ' + (sale ? 'una salida' : 'un ingreso') + ' de $' + money(tot) + (esPase() ? ' a ' + $('mDest').value : '') + '?')) return;
    var b = $('btnGrabar'); b.disabled = true;
    var w = window.LitPdf.reservar();
    fetch(C.base + 'grabar', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ fecha: $('mFec').value, concepto: $('mCon').value, tipo: $('mTip').value, detalle: $('mDet').value, destino: esPase() ? $('mDest').value : '',
        efectivo: num($('mEfe').value), cheques: num($('mChe').value), otros: num($('mOtr').value) }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        b.disabled = false;
        if (!d.ok) { window.LitPdf.mostrar(w, null); window.alert(d.error); return; }
        window.LitPdf.mostrar(w, d.comp ? window.LitPdf.url(C.base, d.comp.id, false) : null);
        window.alert(d.msg); limpiar(); pintar(d);
      }, function () { b.disabled = false; window.LitPdf.mostrar(w, null); window.alert('No hay conexión con el servidor. Revisá si el movimiento quedó grabado antes de repetir.'); });
  });
  setModo('idle'); cargar();
})();
</script>
JS;
}

function litoral_sim_caja_turnos()
{
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Horarios de cada turno. Solo se usan si Parámetros › Cierre de caja está en <strong>Por turno</strong>: '
        . 'al abrir, la caja toma el turno de la hora; fuera de esos horarios no se abre caja ni se factura, y si el turno de la caja abierta terminó hay que cerrarla y abrir la del turno nuevo. '
        . 'Un turno puede cruzar la medianoche (22:00 a 06:00). Sin turnos cargados no se controla el horario.</p>';
    echo '<div class="fe-fis"><div class="fe-fis-cab"><span>Cierre de caja <strong id="tModo">…</strong></span><span class="fe-fis-est" id="tEst"></span></div></div>';
    echo '<section class="abm-ficha" id="fichaTur">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Turnos');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblTur"><thead><tr><th>Nº</th><th>Nombre</th><th>Desde</th><th>Hasta</th><th>Activo</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w2"><label for="tNro">Nº <span class="req">*</span></label><input id="tNro" type="text" inputmode="numeric" maxlength="2" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w4"><label for="tNom">Nombre <span class="req">*</span></label><input id="tNom" type="text" maxlength="30" autocomplete="off" placeholder="Mañana"></div>';
    echo '<div class="w2"><label for="tDes">Desde <span class="req">*</span></label><input id="tDes" type="time"></div>';
    echo '<div class="w2"><label for="tHas">Hasta <span class="req">*</span></label><input id="tHas" type="time"></div>';
    echo '<div class="w2 chk-end"><label class="check"><input type="checkbox" id="tAct" checked> Activo</label></div>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnEliminar" disabled>Eliminar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    litoral_cj_js_head('caja-turnos');
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CJ, T = [], modo = '', sel = null;
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function ed() { return modo === 'agregar' || modo === 'edicion'; }
  function setModo(m) {
    modo = m;
    $('lblModo').textContent = 'Modo: ' + (m === 'agregar' ? 'Agregar' : m === 'edicion' ? 'Modificar' : 'Consulta');
    ['tNom', 'tDes', 'tHas', 'tAct'].forEach(function (id) { $(id).disabled = !ed(); });
    $('tNro').disabled = m !== 'agregar';
    $('btnAgregar').disabled = ed(); $('btnGrabar').disabled = !ed(); $('btnCancelar').disabled = !ed();
    $('btnModificar').disabled = ed() || !sel; $('btnEliminar').disabled = ed() || !sel;
    pintar();
  }
  function limpiar() {
    sel = null; $('tNro').value = ''; $('tNom').value = ''; $('tDes').value = ''; $('tHas').value = ''; $('tAct').checked = true;
    setModo('idle');
  }
  function pintar() {
    $('tblTur').querySelector('tbody').innerHTML = T.length ? T.map(function (t) {
      return '<tr><td>' + t.nro + '</td><td>' + esc(t.nombre) + '</td><td>' + esc(t.desde) + '</td><td>' + esc(t.hasta) + '</td><td>' + (t.activo ? 'Sí' : 'No')
        + '</td><td><button type="button" class="btn ghost btnSel" data-nro="' + t.nro + '"' + (ed() ? ' disabled' : '') + '>Ver</button></td></tr>';
    }).join('') : '<tr><td colspan="6">No hay turnos. Sin turnos no se controla el horario.</td></tr>';
  }
  function cargarTurno(t) {
    sel = t; $('tNro').value = t.nro; $('tNom').value = t.nombre; $('tDes').value = t.desde; $('tHas').value = t.hasta; $('tAct').checked = !!t.activo;
    setModo('consulta');
  }
  function post(acc, body) {
    return fetch(C.base + acc, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  $('tblTur').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSel'); if (!b || ed()) return;
    var n = Number(b.getAttribute('data-nro'));
    cargarTurno(T.filter(function (t) { return t.nro === n; })[0]);
  });
  $('btnAgregar').addEventListener('click', function () {
    limpiar();
    $('tNro').value = T.reduce(function (m, t) { return Math.max(m, t.nro); }, 0) + 1;
    setModo('agregar'); $('tNom').focus();
  });
  $('btnModificar').addEventListener('click', function () { if (sel) { setModo('edicion'); $('tNom').focus(); } });
  $('btnCancelar').addEventListener('click', limpiar);
  $('btnGrabar').addEventListener('click', function () {
    post('grabar', { modo: modo, values: { nro: $('tNro').value, nombre: $('tNom').value, desde: $('tDes').value, hasta: $('tHas').value, activo: $('tAct').checked } })
      .then(function (d) { if (!d.ok) { window.alert(d.error); return; } T = d.turnos; window.alert(d.msg); limpiar(); });
  });
  $('btnEliminar').addEventListener('click', function () {
    if (!sel || !window.confirm('¿Eliminar el turno ' + sel.nro + ' · ' + sel.nombre + '?')) return;
    post('eliminar', { nro: sel.nro }).then(function (d) { if (!d.ok) { window.alert(d.error); return; } T = d.turnos; window.alert(d.msg); limpiar(); });
  });
  fetch(C.base + 'datos', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
    if (!d.ok) { window.alert(d.error); return; }
    T = d.turnos;
    $('tModo').textContent = d.nocaja ? 'Por turno' : 'Por día';
    var est = $('tEst');
    est.className = 'fe-fis-est ' + (d.nocaja ? 'is-ok' : 'is-bad');
    est.textContent = d.nocaja ? 'Los horarios se controlan al abrir caja y al facturar.' : 'Con cierre Por día los turnos no se usan.';
    limpiar();
  });
})();
</script>
JS;
}

/** Al entrar a facturar con cierre por turno: si no hay caja del turno, se pide abrirla (o cambiar de turno) antes de mostrar el formulario. */
function litoral_cj_gate_fac()
{
    $pdo = litoral_db();
    if (!$pdo) {
        return true;
    }
    litoral_cj_ensure($pdo);
    $c = litoral_cj_control($pdo);
    if ($c['ok']) {
        return true;
    }
    $info = $c['info'];
    $act = $info['turnoAct'];
    echo '<div class="cli-abm cj-op">';
    echo '<p class="abm-hint">El cierre de caja es Por turno: para facturar tenés que tener tu caja abierta en el turno que corresponde a la hora.</p>';
    echo '<div class="fe-fis"><div class="fe-fis-cab"><span>Caja <strong>' . coscal_h($info['rel']['nom'] ?? '—') . '</strong></span>'
        . '<span>Usuario <strong>' . coscal_h($info['usuario']) . '</strong></span>'
        . '<span>Turno ahora <strong>' . coscal_h($act ? litoral_cj_turno_lbl($act) : ($info['turnos'] ? 'ninguno' : 'sin turnos')) . '</strong></span>'
        . '<span class="fe-fis-est is-bad">' . coscal_h($c['msg']) . '</span></div></div>';
    if ($c['accion'] !== '') {
        echo '<section class="abm-ficha">';
        litoral_cli_sec_open($c['accion'] === 'abrir' ? 'Abrir caja' : 'Cambiar de turno');
        if ($c['accion'] === 'abrir') {
            echo '<div class="w3"><label for="gIni">Saldo inicial (efectivo)</label><input id="gIni" type="text" inputmode="decimal" class="fe-num" autocomplete="off" value="0,00"></div>';
            echo '<div class="w9 form-actions" style="align-items:end"><button type="button" class="btn" id="gBtn">Abrir caja y facturar</button></div>';
        } else {
            echo '<div class="w12"><p class="abm-hint">Se cierra la caja abierta y se abre una nueva para el turno actual con el efectivo que quedó.</p></div>';
            echo '<div class="w12 form-actions"><button type="button" class="btn" id="gBtn">Cerrar y abrir la del turno actual</button>'
                . '<a class="btn ghost" href="dashboardLitoral.php?menu=cajas&amp;item=caja-detalle">Ver detalle de caja</a></div>';
        }
        litoral_cli_sec_close();
        echo '</section>';
    } else {
        echo '<p class="abm-hint"><a href="dashboardLitoral.php?menu=cajas&amp;item=caja-turnos">Cajas › Turnos</a> · <a href="dashboardLitoral.php?menu=cajas&amp;item=caja-abm">ABM Cajas</a></p>';
    }
    echo '</div>';
    if ($c['accion'] === '') {
        return false;
    }
    $cfg = ['accion' => $c['accion'], 'abrir' => 'dashboardLitoral.php?menu=cajas&item=caja-apertura&ajax=abrir',
        'turno' => 'dashboardLitoral.php?menu=cajas&item=caja-cerrar&ajax=turno', 'hoy' => date('Y-m-d')];
    echo '<script>window.LIT_CJ_GATE = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var G = window.LIT_CJ_GATE, b = document.getElementById('gBtn');
  function num(s) {
    s = String(s || '').trim().replace(/[\s$]/g, '');
    if (s.indexOf(',') >= 0 || /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    return Number(s) || 0;
  }
  b.addEventListener('click', function () {
    var abrir = G.accion === 'abrir';
    if (!abrir && !window.confirm('¿Cerrar la caja abierta y abrir la del turno actual?')) return;
    b.disabled = true;
    fetch(abrir ? G.abrir : G.turno, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(abrir ? { fecha: G.hoy, ini: num(document.getElementById('gIni').value) } : {}) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { window.alert(d.error); b.disabled = false; return; }
        window.alert(d.msg); window.location.reload();
      }).catch(function () { window.alert('Error de conexión.'); b.disabled = false; });
  });
})();
</script>
JS;
    return false;
}
