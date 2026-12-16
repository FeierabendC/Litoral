<?php
// Mercado Pago: cuenta del comercio (token cifrado), cajas QR, cobro de prueba, validar una operación y últimos movimientos.
// Sin webhook: el cobro QR se confirma consultando a Mercado Pago por la referencia de la orden, así no hace falta ngrok ni IP fija.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LITORAL_MP_API = 'https://api.mercadopago.com';
const LITORAL_MP_ESTADOS = ['approved' => 'Aprobado', 'pending' => 'Pendiente', 'in_process' => 'En proceso', 'rejected' => 'Rechazado',
    'cancelled' => 'Cancelado', 'refunded' => 'Devuelto', 'charged_back' => 'Contracargo', 'authorized' => 'Autorizado', 'in_mediation' => 'En mediación'];
const LITORAL_MP_TIPOS = ['account_money' => 'Dinero en cuenta', 'credit_card' => 'Tarjeta de crédito', 'debit_card' => 'Tarjeta de débito',
    'prepaid_card' => 'Tarjeta prepaga', 'bank_transfer' => 'Transferencia', 'ticket' => 'Efectivo', 'digital_currency' => 'Mercado Crédito',
    'digital_wallet' => 'Billetera', 'atm' => 'Cajero'];

function litoral_mp_items()
{
    return ['mp-config', 'mp-prueba', 'mp-validar', 'mp-movs'];
}

function litoral_mp_ensure(PDO $pdo)
{
    static $hecho = false;
    if ($hecho) {
        return;
    }
    $pdo->exec("IF OBJECT_ID('dbo.lit_mp_cfg', 'U') IS NULL CREATE TABLE dbo.lit_mp_cfg (
        id int NOT NULL PRIMARY KEY,
        habilitado bit NOT NULL DEFAULT 0,
        modo char(1) NOT NULL DEFAULT 'T',
        tok_p nvarchar(600) NULL, tok_t nvarchar(600) NULL,
        pk_p varchar(120) NULL, pk_t varchar(120) NULL,
        user_p bigint NULL, user_t bigint NULL,
        cuenta_p nvarchar(150) NULL, cuenta_t nvarchar(150) NULL,
        ctb_id int NULL,
        espera int NOT NULL DEFAULT 5,
        fec_mod datetime NULL, usuario varchar(30) NULL)");
    $pdo->exec("IF NOT EXISTS (SELECT 1 FROM dbo.lit_mp_cfg WHERE id = 1) INSERT INTO dbo.lit_mp_cfg (id) VALUES (1)");
    $pdo->exec("IF OBJECT_ID('dbo.lit_mp_caja', 'U') IS NULL CREATE TABLE dbo.lit_mp_caja (
        modo char(1) NOT NULL,
        nom_caja varchar(40) NOT NULL,
        pos_id bigint NOT NULL,
        pos_ext varchar(40) NOT NULL,
        pos_nom nvarchar(80) NULL,
        store_id bigint NULL,
        qr_img varchar(400) NULL,
        qr_pdf varchar(400) NULL,
        CONSTRAINT PK_lit_mp_caja PRIMARY KEY (modo, nom_caja))");
    $pdo->exec("IF OBJECT_ID('dbo.lit_mp_ord', 'U') IS NULL CREATE TABLE dbo.lit_mp_ord (
        id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
        modo char(1) NOT NULL,
        ref varchar(64) NOT NULL CONSTRAINT UQ_lit_mp_ord_ref UNIQUE,
        nom_caja varchar(40) NOT NULL,
        pos_ext varchar(40) NOT NULL,
        importe decimal(18,2) NOT NULL,
        origen varchar(10) NOT NULL,
        estado varchar(12) NOT NULL DEFAULT 'PENDIENTE',
        pago_id bigint NULL,
        pago_det nvarchar(200) NULL,
        creado datetime NOT NULL DEFAULT GETDATE(),
        vence datetime NOT NULL,
        usuario varchar(30) NULL)");
    $hecho = true;
}

function litoral_mp_modo_nom($m)
{
    return $m === 'P' ? 'producción' : 'prueba';
}

function litoral_mp_cfg(PDO $pdo)
{
    litoral_mp_ensure($pdo);
    $r = $pdo->query('SELECT * FROM lit_mp_cfg WHERE id = 1')->fetch();
    $r['modo'] = ($r['modo'] ?? 'T') === 'P' ? 'P' : 'T';
    return $r;
}

function litoral_mp_tok(array $c, $modo = null)
{
    $m = $modo ?: $c['modo'];
    $enc = (string)($m === 'P' ? ($c['tok_p'] ?? '') : ($c['tok_t'] ?? ''));
    return $enc === '' ? '' : litoral_arca_dec($enc);
}

function litoral_mp_mask($tok)
{
    $tok = (string)$tok;
    return $tok === '' ? '' : substr($tok, 0, strpos($tok, '-') !== false ? strpos($tok, '-') + 1 : 4) . '…' . substr($tok, -4);
}

function litoral_mp_user(array $c, $modo = null)
{
    $m = $modo ?: $c['modo'];
    return (int)($m === 'P' ? ($c['user_p'] ?? 0) : ($c['user_t'] ?? 0));
}

/** Llama a la API. Errores de Mercado Pago = DomainException con el código HTTP (404 = no existe). */
function litoral_mp_http(#[\SensitiveParameter] $tok, $method, $path, $body = null, array $q = [])
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Falta la extensión curl de PHP.');
    }
    $ch = curl_init(LITORAL_MP_API . $path . ($q ? '?' . http_build_query($q) : ''));
    $h = ['Authorization: Bearer ' . $tok, 'Accept: application/json'];
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8];
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        $opt[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if ($method === 'POST') {
        $h[] = 'X-Idempotency-Key: ' . bin2hex(random_bytes(16));
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    if (litoral_arca_ca() !== '') {
        $opt[CURLOPT_CAINFO] = litoral_arca_ca();
    }
    curl_setopt_array($ch, $opt);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new RuntimeException('Sin conexión con Mercado Pago: ' . $err);
    }
    $j = json_decode((string)$resp, true);
    if ($code >= 400) {
        throw new DomainException(litoral_mp_err($code, is_array($j) ? $j : []), $code);
    }
    return is_array($j) ? $j : [];
}

function litoral_mp_err($code, array $j)
{
    if ($code === 401) {
        return 'Mercado Pago rechazó el Access Token: no es válido, venció o se regeneró. Copialo de nuevo desde Tus integraciones › Credenciales.';
    }
    if ($code === 403) {
        return 'La cuenta de Mercado Pago no tiene permiso para esta operación.';
    }
    $m = trim((string)($j['message'] ?? $j['error'] ?? ''));
    foreach ((array)($j['cause'] ?? []) as $c) {
        $d = is_array($c) ? trim((string)($c['description'] ?? '')) : '';
        if ($d !== '' && stripos($m, $d) === false) {
            $m .= ($m !== '' ? ' · ' : '') . $d;
        }
    }
    if ($code === 404) {
        return 'No existe en Mercado Pago' . ($m !== '' ? ' (' . $m . ')' : '') . '.';
    }
    return 'Mercado Pago respondió ' . $code . ($m !== '' ? ': ' . $m : '.');
}

function litoral_mp_fecha($iso, $fmt = 'd/m/Y H:i')
{
    if (!$iso) {
        return '';
    }
    try {
        $d = new DateTime((string)$iso);
        $d->setTimezone(new DateTimeZone(date_default_timezone_get()));
        return $d->format($fmt);
    } catch (Throwable $e) {
        return '';
    }
}

function litoral_mp_pago_row(array $p)
{
    $fee = 0.0;
    foreach ((array)($p['fee_details'] ?? []) as $f) {
        $fee += (float)($f['amount'] ?? 0);
    }
    $payer = (array)($p['payer'] ?? []);
    $nom = trim((string)($payer['first_name'] ?? '') . ' ' . (string)($payer['last_name'] ?? ''));
    $doc = (array)($payer['identification'] ?? []);
    $tipo = (string)($p['payment_type_id'] ?? '');
    $met = (string)($p['payment_method_id'] ?? '');
    $st = (string)($p['status'] ?? '');
    return [
        'id' => (string)($p['id'] ?? ''),
        'fecha' => litoral_mp_fecha($p['date_created'] ?? ''),
        'aprobado' => litoral_mp_fecha($p['date_approved'] ?? ''),
        'estado' => $st,
        'estadoTxt' => LITORAL_MP_ESTADOS[$st] ?? $st,
        'detalle' => (string)($p['status_detail'] ?? ''),
        'importe' => round((float)($p['transaction_amount'] ?? 0), 2),
        'neto' => round((float)($p['transaction_details']['net_received_amount'] ?? 0), 2),
        'comision' => round($fee, 2),
        'devuelto' => round((float)($p['transaction_amount_refunded'] ?? 0), 2),
        'medio' => trim((LITORAL_MP_TIPOS[$tipo] ?? $tipo) . ($met !== '' && $met !== $tipo ? ' · ' . $met : '')),
        'cuotas' => (int)($p['installments'] ?? 0),
        'pagador' => trim($nom !== '' ? $nom : (string)($payer['email'] ?? '')),
        'pagDoc' => trim((string)($doc['type'] ?? '') . ' ' . (string)($doc['number'] ?? '')),
        'ref' => (string)($p['external_reference'] ?? ''),
        'desc' => (string)($p['description'] ?? ''),
        'cobrador' => (string)($p['collector_id'] ?? ''),
    ];
}

/** Para cada id de pago, dónde se usó en el Litoral (transferencia de una venta o recibo, o cobro de prueba). */
function litoral_mp_vinculos(PDO $pdo, array $ids)
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static function ($x) {
        return preg_match('/^\d{1,20}$/', $x);
    })));
    $out = [];
    if (!$ids) {
        return $out;
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT RTRIM(nro_tt) AS nro, fecha, RTRIM(ISNULL(cli_razsoc,'')) AS cli, ISNULL(id_fact,0) AS f, ISNULL(id_rec,0) AS r
        FROM transferencias WHERE RTRIM(nro_tt) IN ($ph)");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) {
        $out[trim((string)$r['nro'])] = ((int)$r['r'] > 0 ? 'Recibo' : 'Venta') . ' a ' . trim((string)$r['cli']) . ' del ' . date('d/m/Y', strtotime((string)$r['fecha']));
    }
    $st = $pdo->prepare("SELECT CAST(pago_id AS varchar(20)) AS nro, origen, creado FROM lit_mp_ord WHERE CAST(pago_id AS varchar(20)) IN ($ph)");
    $st->execute($ids);
    foreach ($st->fetchAll() as $r) {
        $k = (string)$r['nro'];
        if (!isset($out[$k]) && $r['origen'] === 'PRUEBA') {
            $out[$k] = 'Cobro de prueba del ' . date('d/m/Y', strtotime((string)$r['creado']));
        }
    }
    return $out;
}

function litoral_mp_cajas_lit(PDO $pdo)
{
    return array_values(array_filter(litoral_cj_listas($pdo)['cajas'], static function ($c) {
        return $c['hab'];
    }));
}

function litoral_mp_mapeo(PDO $pdo, $modo)
{
    $st = $pdo->prepare('SELECT RTRIM(nom_caja) AS nom, pos_id, RTRIM(pos_ext) AS ext, pos_nom, store_id, qr_img, qr_pdf FROM lit_mp_caja WHERE modo = ?');
    $st->execute([$modo]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[trim((string)$r['nom'])] = ['pos' => (string)$r['pos_id'], 'ext' => trim((string)$r['ext']), 'nom' => (string)$r['pos_nom'],
            'store' => (string)$r['store_id'], 'img' => (string)$r['qr_img'], 'pdf' => (string)$r['qr_pdf']];
    }
    return $out;
}

function litoral_mp_estado(PDO $pdo)
{
    $c = litoral_mp_cfg($pdo);
    $m = $c['modo'];
    $cuentas = [];
    foreach (litoral_pago_cuentas($pdo, true, 'trf') as $id => $x) {
        $cuentas[] = ['id' => $id, 'nom' => $x['des'] . ($x['bnom'] !== '' ? ' · ' . $x['bnom'] : '')];
    }
    $cajas = litoral_mp_cajas_lit($pdo);
    $map = litoral_mp_mapeo($pdo, $m);
    $conQr = count(array_filter($cajas, static function ($x) use ($map) {
        return isset($map[$x['nom']]);
    }));
    $st = $pdo->prepare("SELECT COUNT(*) FROM lit_mp_ord WHERE modo = ? AND origen = 'PRUEBA' AND estado IN ('APROBADO','DEVUELTO')");
    $st->execute([$m]);
    $pruebas = (int)$st->fetchColumn();
    $cred = [];
    foreach (['P', 'T'] as $k) {
        $tok = litoral_mp_tok($c, $k);
        $l = strtolower($k);
        $cred[$k] = ['tiene' => $tok !== '', 'mask' => litoral_mp_mask($tok), 'pk' => (string)($c['pk_' . $l] ?? ''),
            'user' => (int)($c['user_' . $l] ?? 0), 'cuenta' => (string)($c['cuenta_' . $l] ?? '')];
    }
    $ctb = (int)($c['ctb_id'] ?? 0);
    $ctbOk = false;
    foreach ($cuentas as $x) {
        $ctbOk = $ctbOk || $x['id'] === $ctb;
    }
    return [
        'habilitado' => (int)$c['habilitado'] === 1,
        'modo' => $m,
        'ctb' => $ctb,
        'espera' => (int)$c['espera'],
        'cred' => $cred,
        'cuentas' => $cuentas,
        'cajas' => array_map(static function ($x) use ($map) {
            return ['nom' => $x['nom'], 'qr' => $map[$x['nom']] ?? null];
        }, $cajas),
        'check' => [
            ['k' => 'tok', 'ok' => $cred[$m]['user'] > 0 && strpos($cred[$m]['mask'], 'TEST-') !== 0,
                'txt' => 'Access Token de ' . litoral_mp_modo_nom($m) . ' (APP_USR-) cargado y probado'],
            ['k' => 'ctb', 'ok' => $ctbOk, 'txt' => 'Cuenta bancaria donde se acredita (Bancos › Cuentas bancarias)'],
            ['k' => 'caja', 'ok' => $conQr > 0, 'txt' => 'Cajas con QR: ' . $conQr . ' de ' . count($cajas)],
            ['k' => 'prueba', 'ok' => $pruebas > 0, 'txt' => 'Un cobro de prueba aprobado en ' . litoral_mp_modo_nom($m) . ' (recomendado)'],
        ],
        'fecMod' => $c['fec_mod'] ? date('d/m/Y H:i', strtotime((string)$c['fec_mod'])) . ($c['usuario'] ? ' · ' . trim((string)$c['usuario']) : '') : '',
    ];
}

function litoral_mp_tok_ok($t)
{
    return preg_match('/^(APP_USR|TEST)-[A-Za-z0-9_\-]{20,300}$/', $t) === 1;
}

function litoral_mp_grabar(PDO $pdo, #[\SensitiveParameter] array $v)
{
    $c = litoral_mp_cfg($pdo);
    $modo = ($v['modo'] ?? 'T') === 'P' ? 'P' : 'T';
    $espera = (int)($v['espera'] ?? 5);
    $ctb = (int)($v['ctb'] ?? 0);
    $err = [];
    if ($espera < 1 || $espera > 30) {
        $err[] = 'La espera del pago va de 1 a 30 minutos.';
    }
    if ($ctb > 0 && !isset(litoral_pago_cuentas($pdo, true, 'trf')[$ctb])) {
        $err[] = 'La cuenta bancaria no existe, está inactiva o no acredita transferencias de clientes.';
    }
    $set = ['modo' => $modo, 'espera' => $espera, 'ctb_id' => $ctb > 0 ? $ctb : null];
    $nuevos = [];
    foreach (['P', 'T'] as $k) {
        $l = strtolower($k);
        $nom = litoral_mp_modo_nom($k);
        $tok = trim((string)($v['tok' . $k] ?? ''));
        if (!empty($v['quitar' . $k])) {
            $set += ['tok_' . $l => null, 'pk_' . $l => null, 'user_' . $l => null, 'cuenta_' . $l => null];
            $c['tok_' . $l] = null;
            $c['user_' . $l] = null;
            continue;
        }
        if ($tok !== '') {
            if (!litoral_mp_tok_ok($tok)) {
                $err[] = 'El Access Token de ' . $nom . ' no tiene el formato de Mercado Pago (empieza con APP_USR- o TEST-).';
            } elseif ($k === 'P' && strpos($tok, 'TEST-') === 0) {
                $err[] = 'En producción va el Access Token APP_USR- de la cuenta real; los TEST- no cobran de verdad.';
            } else {
                $set += ['tok_' . $l => litoral_arca_enc($tok), 'user_' . $l => null, 'cuenta_' . $l => null];
                $c['tok_' . $l] = 'x';
                $c['user_' . $l] = null;
                $nuevos[] = $k;
            }
        }
        $pk = trim((string)($v['pk' . $k] ?? ''));
        if ($pk !== '' && !preg_match('/^(APP_USR|TEST)-[A-Za-z0-9_\-]{8,110}$/', $pk)) {
            $err[] = 'La Public Key de ' . $nom . ' no tiene el formato de Mercado Pago.';
        }
        $set['pk_' . $l] = $pk !== '' ? $pk : null;
    }
    $hab = !empty($v['habilitado']);
    if ($hab && !$err) {
        $l = strtolower($modo);
        if (empty($c['tok_' . $l])) {
            $err[] = 'Para habilitarlo falta el Access Token de ' . litoral_mp_modo_nom($modo) . '.';
        }
        if ($ctb <= 0) {
            $err[] = 'Para habilitarlo elegí la cuenta bancaria donde se acredita.';
        }
        $map = litoral_mp_mapeo($pdo, $modo);
        if (!$map) {
            $err[] = 'Para habilitarlo asigná al menos una caja con QR (en ' . litoral_mp_modo_nom($modo) . ').';
        }
    }
    if ($err) {
        throw new DomainException(implode(' ', $err));
    }
    $set['habilitado'] = $hab ? 1 : 0;
    $set['fec_mod'] = date('Y-m-d H:i:s');
    $set['usuario'] = mb_substr((string)($_SESSION['coscal_user'] ?? ''), 0, 30);
    $cols = [];
    foreach ($set as $k => $x) {
        $cols[] = $k . ' = ?';
    }
    $pdo->prepare('UPDATE lit_mp_cfg SET ' . implode(', ', $cols) . ' WHERE id = 1')->execute(array_values($set));
    $msg = 'Configuración de Mercado Pago grabada.';
    foreach ($nuevos as $k) {
        try {
            $r = litoral_mp_probar($pdo, $k);
            $msg .= ' Token de ' . litoral_mp_modo_nom($k) . ' correcto: ' . $r['cuenta'] . '.';
        } catch (Throwable $e) {
            $msg .= ' Token de ' . litoral_mp_modo_nom($k) . ': ' . $e->getMessage();
        }
    }
    if ($hab && empty($c['user_' . strtolower($modo)]) && !in_array($modo, $nuevos, true)) {
        $msg .= ' Falta tocar "Probar conexión".';
    }
    return $msg;
}

function litoral_mp_probar(PDO $pdo, $modo)
{
    $c = litoral_mp_cfg($pdo);
    $modo = $modo === 'P' ? 'P' : 'T';
    $tok = litoral_mp_tok($c, $modo);
    if ($tok === '') {
        throw new DomainException('Falta el Access Token de ' . litoral_mp_modo_nom($modo) . '.');
    }
    $u = litoral_mp_http($tok, 'GET', '/users/me');
    $id = (int)($u['id'] ?? 0);
    if ($id <= 0) {
        throw new DomainException('Mercado Pago no devolvió el usuario de la cuenta.');
    }
    $nom = trim((string)($u['first_name'] ?? '') . ' ' . (string)($u['last_name'] ?? ''));
    $nick = (string)($u['nickname'] ?? '');
    $test = in_array('test_user', (array)($u['tags'] ?? []), true) || stripos($nick, 'TEST') === 0;
    $cuenta = mb_substr(trim(($nick !== '' ? $nick : $nom) . ((string)($u['email'] ?? '') !== '' ? ' · ' . $u['email'] : '')), 0, 150);
    $l = strtolower($modo);
    $pdo->prepare("UPDATE lit_mp_cfg SET user_$l = ?, cuenta_$l = ? WHERE id = 1")->execute([$id, $cuenta]);
    $avisos = [];
    if ($modo === 'P' && $test) {
        $avisos[] = 'El token de producción es de un usuario de prueba: no va a cobrar de verdad.';
    }
    if (strpos($tok, 'TEST-') === 0) {
        $avisos[] = 'Credenciales TEST-: sirven para Validar operación y Últimos movimientos, pero Mercado Pago no deja cobrar con QR con ellas.';
    }
    if ($modo === 'T' && !$test && strpos($tok, 'TEST-') !== 0) {
        $avisos[] = 'El token de prueba es de una cuenta real: los cobros de prueba van a ser de verdad.';
    }
    if (($u['site_id'] ?? 'MLA') !== 'MLA') {
        $avisos[] = 'La cuenta no es de Argentina (' . $u['site_id'] . ').';
    }
    return ['modo' => $modo, 'id' => (string)$id, 'cuenta' => $cuenta, 'nombre' => $nom, 'prueba' => $test, 'avisos' => $avisos];
}

function litoral_mp_ctx(PDO $pdo, $modo = null)
{
    $c = litoral_mp_cfg($pdo);
    $m = $modo === 'P' || $modo === 'T' ? $modo : $c['modo'];
    $tok = litoral_mp_tok($c, $m);
    if ($tok === '') {
        throw new DomainException('Falta el Access Token de ' . litoral_mp_modo_nom($m) . ' (Mercado Pago › Cuenta y cajas).');
    }
    $user = litoral_mp_user($c, $m);
    if ($user <= 0) {
        $user = (int)litoral_mp_probar($pdo, $m)['id'];
        $c = litoral_mp_cfg($pdo);
    }
    return ['cfg' => $c, 'modo' => $m, 'tok' => $tok, 'user' => $user];
}

function litoral_mp_pos_row(array $p)
{
    $qr = (array)($p['qr'] ?? []);
    return ['id' => (string)($p['id'] ?? ''), 'nom' => (string)($p['name'] ?? ''), 'ext' => (string)($p['external_id'] ?? ''),
        'store' => (string)($p['store_id'] ?? ''), 'img' => (string)($qr['image'] ?? ''), 'pdf' => (string)($qr['template_document'] ?? '')];
}

/** Sucursales y cajas que la cuenta tiene creadas en Mercado Pago. */
function litoral_mp_remotas(PDO $pdo)
{
    $x = litoral_mp_ctx($pdo);
    if (strpos($x['tok'], 'TEST-') === 0) {
        throw new DomainException('Con credenciales TEST- Mercado Pago no permite sucursales ni cajas QR. Para el QR va un Access Token APP_USR-: '
            . 'el de producción de tu cuenta (cobrando un importe chico y devolviéndolo) o el de un Vendedor de prueba.');
    }
    $s = litoral_mp_http($x['tok'], 'GET', '/users/' . $x['user'] . '/stores/search', null, ['limit' => 50]);
    $stores = [];
    foreach ((array)($s['results'] ?? []) as $r) {
        $loc = (array)($r['location'] ?? []);
        $stores[] = ['id' => (string)($r['id'] ?? ''), 'nom' => (string)($r['name'] ?? ''), 'ext' => (string)($r['external_id'] ?? ''),
            'dir' => trim((string)($loc['address_line'] ?? ''))];
    }
    $p = litoral_mp_http($x['tok'], 'GET', '/pos', null, ['limit' => 100]);
    $pos = [];
    foreach ((array)($p['results'] ?? []) as $r) {
        $pos[] = litoral_mp_pos_row($r);
    }
    return ['modo' => $x['modo'], 'stores' => $stores, 'pos' => $pos];
}

function litoral_mp_caja_asignar(PDO $pdo, $nom, $posId)
{
    $x = litoral_mp_ctx($pdo);
    $nom = trim((string)$nom);
    $ok = false;
    foreach (litoral_mp_cajas_lit($pdo) as $c) {
        $ok = $ok || $c['nom'] === $nom;
    }
    if (!$ok) {
        throw new DomainException('La caja ' . $nom . ' no existe o está inhabilitada (Cajas › ABM Cajas).');
    }
    $posId = preg_replace('/\D/', '', (string)$posId);
    if ($posId === '') {
        $pdo->prepare('DELETE FROM lit_mp_caja WHERE modo = ? AND RTRIM(nom_caja) = ?')->execute([$x['modo'], $nom]);
        return 'La caja ' . $nom . ' quedó sin QR de Mercado Pago.';
    }
    $p = litoral_mp_pos_row(litoral_mp_http($x['tok'], 'GET', '/pos/' . $posId));
    if ($p['ext'] === '') {
        throw new DomainException('Esa caja de Mercado Pago no tiene "ID externo" y no se le pueden mandar cobros. Creá una nueva desde acá.');
    }
    $st = $pdo->prepare('SELECT RTRIM(nom_caja) FROM lit_mp_caja WHERE modo = ? AND pos_id = ? AND RTRIM(nom_caja) <> ?');
    $st->execute([$x['modo'], $posId, $nom]);
    if ($otra = $st->fetchColumn()) {
        throw new DomainException('Esa caja de Mercado Pago ya está asignada a ' . trim((string)$otra) . '. Cada caja del Litoral necesita su propio QR.');
    }
    $pdo->prepare('DELETE FROM lit_mp_caja WHERE modo = ? AND RTRIM(nom_caja) = ?')->execute([$x['modo'], $nom]);
    $pdo->prepare('INSERT INTO lit_mp_caja (modo, nom_caja, pos_id, pos_ext, pos_nom, store_id, qr_img, qr_pdf) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$x['modo'], $nom, $posId, $p['ext'], mb_substr($p['nom'], 0, 80), $p['store'] !== '' ? $p['store'] : null,
            $p['img'] !== '' ? $p['img'] : null, $p['pdf'] !== '' ? $p['pdf'] : null]);
    return 'La caja ' . $nom . ' cobra con el QR "' . $p['nom'] . '".';
}

function litoral_mp_ext($prefijo, $txt)
{
    $s = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$txt));
    return substr($prefijo . ($s !== '' ? $s : '1'), 0, 36);
}

function litoral_mp_caja_crear(PDO $pdo, $nom, $storeId)
{
    $x = litoral_mp_ctx($pdo);
    $storeId = preg_replace('/\D/', '', (string)$storeId);
    if ($storeId === '') {
        throw new DomainException('Elegí la sucursal de Mercado Pago donde crear la caja.');
    }
    $s = litoral_mp_http($x['tok'], 'GET', '/stores/' . $storeId);
    $body = ['name' => mb_substr('Litoral ' . trim((string)$nom), 0, 40), 'fixed_amount' => true, 'store_id' => (int)$storeId,
        'external_id' => litoral_mp_ext('LIT', $nom)];
    if ((string)($s['external_id'] ?? '') !== '') {
        $body['external_store_id'] = (string)$s['external_id'];
    }
    $p = litoral_mp_http($x['tok'], 'POST', '/pos', $body);
    return litoral_mp_caja_asignar($pdo, $nom, (string)($p['id'] ?? ''));
}

function litoral_mp_suc_sugerida(PDO $pdo)
{
    $r = $pdo->query('SELECT TOP 1 RTRIM(e.emp_nomres) AS fan, RTRIM(e.emp_razsoc) AS raz, RTRIM(e.emp_calle) AS calle, RTRIM(e.emp_numero) AS nro,
            RTRIM(ISNULL(l.Nombre, \'\')) AS loc, RTRIM(ISNULL(p.prv_descrip, \'\')) AS prv
        FROM Empresa e LEFT JOIN Localidad l ON CAST(l.Cod AS varchar(20)) = RTRIM(e.emp_locali)
        LEFT JOIN Provincias p ON RTRIM(p.prv_codigo) = RTRIM(e.prv_codigo)')->fetch();
    if (!$r) {
        return [];
    }
    return ['nom' => trim((string)($r['fan'] !== '' ? $r['fan'] : $r['raz'])), 'calle' => trim((string)$r['calle']), 'nro' => trim((string)$r['nro']),
        'ciudad' => trim((string)$r['loc']), 'prov' => trim((string)$r['prv'])];
}

function litoral_mp_suc_crear(PDO $pdo, array $v)
{
    $x = litoral_mp_ctx($pdo);
    $f = [];
    foreach (['nom' => 'el nombre', 'calle' => 'la calle', 'nro' => 'el número', 'ciudad' => 'la ciudad', 'prov' => 'la provincia'] as $k => $t) {
        $f[$k] = trim((string)($v[$k] ?? ''));
        if ($f[$k] === '') {
            throw new DomainException('Para crear la sucursal falta ' . $t . '.');
        }
    }
    $lat = str_replace(',', '.', trim((string)($v['lat'] ?? '')));
    $lng = str_replace(',', '.', trim((string)($v['lng'] ?? '')));
    if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
        throw new DomainException('Latitud y longitud son números (en Google Maps, clic derecho sobre el local; ej. -27.3671, -55.8961).');
    }
    $n = count((array)(litoral_mp_http($x['tok'], 'GET', '/users/' . $x['user'] . '/stores/search')['results'] ?? [])) + 1;
    $body = ['name' => mb_substr($f['nom'], 0, 40), 'external_id' => 'LITSUC' . $n, 'location' => [
        'street_number' => $f['nro'], 'street_name' => $f['calle'], 'city_name' => $f['ciudad'], 'state_name' => $f['prov'],
        'latitude' => (float)$lat, 'longitude' => (float)$lng, 'reference' => mb_substr(trim((string)($v['ref'] ?? '')), 0, 60)]];
    $s = litoral_mp_http($x['tok'], 'POST', '/users/' . $x['user'] . '/stores', $body);
    return ['msg' => 'Sucursal "' . $f['nom'] . '" creada en Mercado Pago.', 'id' => (string)($s['id'] ?? '')];
}

/** Asistente, paso 2: graba el token en el modo que corresponde, lo deja activo y lo prueba. */
function litoral_mp_conectar(PDO $pdo, #[\SensitiveParameter] $tok, $pk, $real)
{
    $tok = trim((string)$tok);
    $pk = trim((string)$pk);
    if (strpos($tok, 'TEST-') === 0) {
        throw new DomainException($real
            ? 'Ese es el token de "Credenciales de prueba" y con él Mercado Pago no deja cobrar con QR. Copiá el de "Credenciales de producción" (empieza con APP_USR-).'
            : 'Los tokens TEST- ("Credenciales de prueba" de tu aplicación) no sirven para QR, aunque sea para probar. Para probar sin plata real va el token APP_USR- '
                . 'de un usuario vendedor de prueba (el de "Credenciales de producción" de esa cuenta de prueba).');
    }
    if (!litoral_mp_tok_ok($tok)) {
        throw new DomainException('Eso no parece un Access Token de Mercado Pago: empieza con APP_USR- y es largo. Usá el botón de copiar de Mercado Pago.');
    }
    if ($pk !== '' && !preg_match('/^APP_USR-[A-Za-z0-9_\-]{8,110}$/', $pk)) {
        throw new DomainException('La Public Key de producción empieza con APP_USR- (o dejala vacía, no es obligatoria).');
    }
    $m = $real ? 'P' : 'T';
    $l = strtolower($m);
    // Otra cuenta u otro modo: queda deshabilitado hasta que se armen sus cajas y se vuelva a habilitar.
    $pdo->prepare("UPDATE lit_mp_cfg SET tok_$l = ?, pk_$l = ?, user_$l = NULL, cuenta_$l = NULL, modo = ?, habilitado = 0, fec_mod = GETDATE(), usuario = ? WHERE id = 1")
        ->execute([litoral_arca_enc($tok), $pk !== '' ? $pk : null, $m, mb_substr((string)($_SESSION['coscal_user'] ?? ''), 0, 30)]);
    $r = litoral_mp_probar($pdo, $m);
    if ($real && $r['prueba']) {
        $r['avisos'][] = 'Marcaste cuenta real pero el token es de un usuario de prueba: los cobros no van a ser de verdad.';
    }
    if (!$real && !$r['prueba']) {
        $r['avisos'][] = 'Marcaste cuenta de prueba pero el token es de una cuenta real: los cobros de prueba van a ser de verdad.';
    }
    return $r;
}

/** Asistente, paso 3: la cuenta bancaria "Mercado Pago" (banco 817) donde se anotan los cobros. La crea si no hay. */
function litoral_mp_cuenta_auto(PDO $pdo)
{
    $c = litoral_mp_cfg($pdo);
    $ctas = litoral_pago_cuentas($pdo, true, 'trf');
    if ((int)$c['ctb_id'] > 0 && isset($ctas[(int)$c['ctb_id']])) {
        return '';
    }
    $id = 0;
    foreach ($ctas as $k => $x) {
        if ($x['bco'] === '817' && !$id) {
            $id = $k;
        }
    }
    $msg = '';
    if (!$id) {
        $b = $pdo->query("SELECT bco_habili FROM Bancos WHERE RTRIM(bco_codigo) = '817'")->fetch();
        if (!$b) {
            $pdo->exec("INSERT INTO Bancos (bco_codigo, bco_descrip, bco_habili) VALUES ('817', 'MERCADO PAGO', 1)");
        } elseif (!(int)$b['bco_habili']) {
            $pdo->exec("UPDATE Bancos SET bco_habili = 1 WHERE RTRIM(bco_codigo) = '817'");
        }
        $u = litoral_mp_user($c) ?: 1;
        litoral_ctb_grabar($pdo, ['banco' => '817', 'cuenta' => substr((string)$u, 0, 15), 'desc' => 'Mercado Pago', 'moneda' => '$', 'saldoI' => 0,
            'fecha' => date('Y-m-d'), 'activo' => 1, 'trf' => 1]);
        $id = (int)$pdo->query("SELECT MAX(ctb_Id) FROM CtaBan WHERE RTRIM(ctbbco_Cod) = '817'")->fetchColumn();
        $msg = 'Se creó la cuenta "Mercado Pago" en Bancos › Cuentas bancarias.';
    }
    $pdo->prepare('UPDATE lit_mp_cfg SET ctb_id = ? WHERE id = 1')->execute([$id]);
    return $msg;
}

/** Latitud y longitud de una dirección con OpenStreetMap (sin clave). Null si no la encuentra. */
function litoral_mp_geo(array $s)
{
    if (!function_exists('curl_init') || $s['ciudad'] === '') {
        return null;
    }
    $base = ['format' => 'json', 'limit' => 1, 'countrycodes' => 'ar', 'city' => $s['ciudad'], 'state' => $s['prov'], 'country' => 'Argentina'];
    $intentos = (int)$s['nro'] > 0 && $s['calle'] !== '' ? [$base + ['street' => $s['nro'] . ' ' . $s['calle']], $base] : [$base];
    foreach ($intentos as $q) {
        $ch = curl_init('https://nominatim.openstreetmap.org/search?' . http_build_query($q));
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => ['User-Agent: LitoralWeb/1.0 (alta de sucursal Mercado Pago)']];
        if (litoral_arca_ca() !== '') {
            $opt[CURLOPT_CAINFO] = litoral_arca_ca();
        }
        curl_setopt_array($ch, $opt);
        $r = json_decode((string)curl_exec($ch), true);
        curl_close($ch);
        if (is_array($r) && isset($r[0]['lat'], $r[0]['lon'])) {
            return ['lat' => (string)$r[0]['lat'], 'lng' => (string)$r[0]['lon']];
        }
    }
    return null;
}

function litoral_mp_titulo($s)
{
    return mb_convert_case(mb_strtolower(trim((string)$s)), MB_CASE_TITLE);
}

/**
 * Asistente, paso 3: cuenta bancaria + sucursal en Mercado Pago (con la dirección de la empresa) + una caja QR por cada caja del Litoral.
 * Si no puede ubicar el local devuelve falta = 'ubicacion' con la dirección sugerida para que la completen.
 */
function litoral_mp_armar(PDO $pdo, array $suc = [])
{
    $x = litoral_mp_ctx($pdo);
    if (strpos($x['tok'], 'TEST-') === 0) {
        throw new DomainException('Con credenciales TEST- Mercado Pago no permite cajas QR. Volvé al paso 2 y pegá el Access Token de producción (APP_USR-).');
    }
    $msgs = [];
    if ($m = litoral_mp_cuenta_auto($pdo)) {
        $msgs[] = $m;
    }
    $stores = (array)(litoral_mp_http($x['tok'], 'GET', '/users/' . $x['user'] . '/stores/search', null, ['limit' => 50])['results'] ?? []);
    $storeId = '';
    foreach ($stores as $s) {
        if (strpos((string)($s['external_id'] ?? ''), 'LITSUC') === 0 && $storeId === '') {
            $storeId = (string)$s['id'];
        }
    }
    if ($storeId === '' && $stores) {
        $storeId = (string)$stores[0]['id'];
    }
    if ($storeId === '') {
        $sug = litoral_mp_suc_sugerida($pdo);
        $v = [];
        foreach (['nom', 'calle', 'nro', 'ciudad', 'prov', 'ref', 'lat', 'lng'] as $k) {
            $v[$k] = trim((string)($suc[$k] ?? ($sug[$k] ?? '')));
        }
        $v['ciudad'] = litoral_mp_titulo($v['ciudad']);
        $v['prov'] = litoral_mp_titulo($v['prov']);
        if ($v['lat'] === '' || $v['lng'] === '') {
            $g = litoral_mp_geo($v);
            if ($g) {
                $v['lat'] = $g['lat'];
                $v['lng'] = $g['lng'];
            }
        }
        if ($v['nom'] === '' || $v['calle'] === '' || $v['nro'] === '' || $v['ciudad'] === '' || $v['prov'] === '' || $v['lat'] === '' || $v['lng'] === '') {
            return ['falta' => 'ubicacion', 'suc' => $v, 'msg' => implode(' ', $msgs)];
        }
        $storeId = litoral_mp_suc_crear($pdo, $v)['id'];
        $msgs[] = 'Sucursal "' . $v['nom'] . '" creada en Mercado Pago.';
    }
    $pos = [];
    foreach ((array)(litoral_mp_http($x['tok'], 'GET', '/pos', null, ['limit' => 100])['results'] ?? []) as $p) {
        $pos[(string)($p['external_id'] ?? '')] = (string)$p['id'];
    }
    $map = litoral_mp_mapeo($pdo, $x['modo']);
    foreach (litoral_mp_cajas_lit($pdo) as $c) {
        if (isset($map[$c['nom']])) {
            continue;
        }
        $ext = litoral_mp_ext('LIT', $c['nom']);
        $msgs[] = isset($pos[$ext]) ? litoral_mp_caja_asignar($pdo, $c['nom'], $pos[$ext]) : litoral_mp_caja_crear($pdo, $c['nom'], $storeId);
    }
    return ['falta' => '', 'msg' => $msgs ? implode(' ', $msgs) : 'La cuenta y las cajas ya estaban listas.'];
}

function litoral_mp_habilitar(PDO $pdo, $on)
{
    if ($on) {
        $st = litoral_mp_estado($pdo);
        $faltan = [];
        foreach ($st['check'] as $c) {
            if (!$c['ok'] && $c['k'] !== 'prueba') {
                $faltan[] = $c['txt'];
            }
        }
        if ($faltan) {
            throw new DomainException('Para habilitarlo falta: ' . implode(' · ', $faltan) . '.');
        }
    }
    $pdo->prepare('UPDATE lit_mp_cfg SET habilitado = ?, fec_mod = GETDATE(), usuario = ? WHERE id = 1')
        ->execute([$on ? 1 : 0, mb_substr((string)($_SESSION['coscal_user'] ?? ''), 0, 30)]);
    return $on ? 'Mercado Pago habilitado: ya aparece para cobrar.' : 'Mercado Pago deshabilitado.';
}

function litoral_mp_ord(PDO $pdo, $ref)
{
    $st = $pdo->prepare('SELECT * FROM lit_mp_ord WHERE ref = ?');
    $st->execute([(string)$ref]);
    $r = $st->fetch();
    if (!$r) {
        throw new DomainException('No existe ese cobro QR.');
    }
    return $r;
}

/** Carga una orden con monto en la caja QR (el cliente escanea el QR de pantalla o el impreso de esa caja). */
function litoral_mp_qr_crear(PDO $pdo, $nomCaja, $importe, $origen = 'PRUEBA', $desc = 'Venta')
{
    $x = litoral_mp_ctx($pdo);
    if (strpos($x['tok'], 'TEST-') === 0) {
        throw new DomainException('Con credenciales TEST- Mercado Pago no permite cobrar con QR (Mercado Pago › Cuenta y cajas).');
    }
    $nomCaja = trim((string)$nomCaja);
    $map = litoral_mp_mapeo($pdo, $x['modo']);
    if (!isset($map[$nomCaja])) {
        throw new DomainException('La caja ' . $nomCaja . ' no tiene QR de Mercado Pago en ' . litoral_mp_modo_nom($x['modo']) . ' (Mercado Pago › Cuenta y cajas).');
    }
    $q = $map[$nomCaja];
    $imp = round((float)$importe, 2);
    if ($imp <= 0 || $imp > 99999999) {
        throw new DomainException('El importe a cobrar tiene que ser mayor a cero.');
    }
    $viejas = $pdo->prepare("SELECT ref FROM lit_mp_ord WHERE modo = ? AND RTRIM(nom_caja) = ? AND estado = 'PENDIENTE'");
    $viejas->execute([$x['modo'], $nomCaja]);
    foreach ($viejas->fetchAll(PDO::FETCH_COLUMN) as $r) {
        $ant = litoral_mp_qr_estado($pdo, $r);
        if ($ant['estado'] === 'APROBADO') {
            throw new DomainException('En esta caja quedó un cobro QR anterior de $ ' . number_format($ant['importe'], 2, ',', '.') . ' que se pagó (operación '
                . ($ant['pago']['id'] ?? '?') . '). Si es de esta venta cargá ese número de operación; si no, revisalo en Mercado Pago › Últimos movimientos. Después generá el QR de nuevo.');
        }
        litoral_mp_qr_cancelar($pdo, $r);
    }
    $ref = 'LIT' . $x['modo'] . date('ymdHis') . bin2hex(random_bytes(3));
    $vence = time() + 60 * max(1, (int)$x['cfg']['espera']);
    $titulo = mb_substr(trim((string)$desc) !== '' ? trim((string)$desc) : 'Venta', 0, 60);
    $body = [
        'external_reference' => $ref,
        'title' => $titulo,
        'description' => $titulo,
        'total_amount' => $imp,
        'expiration_date' => date('Y-m-d\TH:i:s.000P', $vence),
        'items' => [['sku_number' => $ref, 'category' => 'Venta', 'title' => $titulo, 'description' => $titulo, 'unit_price' => $imp,
            'quantity' => 1, 'unit_measure' => 'unit', 'total_amount' => $imp]],
        'cash_out' => ['amount' => 0],
    ];
    litoral_mp_http($x['tok'], 'PUT', '/instore/orders/qr/seller/collectors/' . $x['user'] . '/pos/' . rawurlencode($q['ext']) . '/qrs', $body);
    $pdo->prepare('INSERT INTO lit_mp_ord (modo, ref, nom_caja, pos_ext, importe, origen, vence, usuario) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$x['modo'], $ref, $nomCaja, $q['ext'], $imp, mb_substr((string)$origen, 0, 10), date('Y-m-d H:i:s', $vence),
            mb_substr((string)($_SESSION['coscal_user'] ?? ''), 0, 30)]);
    return ['ref' => $ref, 'importe' => $imp, 'caja' => $nomCaja, 'qr' => $q['img'], 'pdf' => $q['pdf'], 'restan' => $vence - time(), 'modo' => $x['modo']];
}

function litoral_mp_ord_fin(PDO $pdo, $ref, $estado, $pagoId = null, $det = null)
{
    $pdo->prepare('UPDATE lit_mp_ord SET estado = ?, pago_id = ISNULL(?, pago_id), pago_det = ISNULL(?, pago_det) WHERE ref = ?')
        ->execute([$estado, $pagoId, $det !== null ? mb_substr($det, 0, 200) : null, $ref]);
}

/** Consulta a Mercado Pago si la orden ya se pagó. Estados: PENDIENTE, EN_PROCESO, RECHAZADO (puede reintentar), APROBADO, VENCIDO, CANCELADO, DEVUELTO. */
function litoral_mp_qr_estado(PDO $pdo, $ref)
{
    $o = litoral_mp_ord($pdo, $ref);
    $restan = strtotime((string)$o['vence']) - time();
    $out = ['ref' => $o['ref'], 'importe' => (float)$o['importe'], 'caja' => trim((string)$o['nom_caja']), 'restan' => max(0, $restan), 'pago' => null];
    if (!in_array($o['estado'], ['PENDIENTE'], true)) {
        $out['estado'] = $o['estado'];
        if ($o['pago_id']) {
            $out['pago'] = ['id' => (string)$o['pago_id'], 'det' => (string)$o['pago_det']];
        }
        return $out;
    }
    $x = litoral_mp_ctx($pdo, $o['modo']);
    $r = litoral_mp_http($x['tok'], 'GET', '/v1/payments/search', null,
        ['external_reference' => $o['ref'], 'sort' => 'date_created', 'criteria' => 'desc', 'limit' => 20]);
    $pagos = array_map('litoral_mp_pago_row', (array)($r['results'] ?? []));
    $apr = null;
    foreach ($pagos as $p) {
        if ($p['estado'] === 'approved' && !$apr) {
            $apr = $p;
        }
    }
    if ($apr) {
        if (abs($apr['importe'] - (float)$o['importe']) > 0.009) {
            $out['estado'] = 'RECHAZADO';
            $out['aviso'] = 'Mercado Pago tiene un pago aprobado de $ ' . number_format($apr['importe'], 2, ',', '.') . ' con esta referencia, distinto del importe pedido. Revisalo.';
            return $out;
        }
        $det = $apr['medio'] . ($apr['pagador'] !== '' ? ' · ' . $apr['pagador'] : '');
        litoral_mp_ord_fin($pdo, $o['ref'], 'APROBADO', $apr['id'], $det);
        $out['estado'] = 'APROBADO';
        $out['pago'] = $apr + ['det' => $det];
        return $out;
    }
    $ult = $pagos[0] ?? null;
    if ($restan <= 0) {
        litoral_mp_qr_borrar($x, $o['pos_ext']);
        litoral_mp_ord_fin($pdo, $o['ref'], 'VENCIDO');
        $out['estado'] = 'VENCIDO';
        return $out;
    }
    $out['estado'] = !$ult ? 'PENDIENTE' : (in_array($ult['estado'], ['rejected', 'cancelled'], true) ? 'RECHAZADO' : 'EN_PROCESO');
    if ($ult) {
        $out['ultimo'] = ['estado' => $ult['estadoTxt'], 'detalle' => $ult['detalle'], 'medio' => $ult['medio']];
    }
    return $out;
}

function litoral_mp_qr_borrar(array $x, $posExt)
{
    try {
        litoral_mp_http($x['tok'], 'DELETE', '/instore/qr/seller/collectors/' . $x['user'] . '/pos/' . rawurlencode($posExt) . '/orders');
    } catch (Throwable $e) {
        // Si ya no estaba (pagada o vencida) Mercado Pago responde error; no importa.
    }
}

function litoral_mp_qr_cancelar(PDO $pdo, $ref)
{
    $e = litoral_mp_qr_estado($pdo, $ref);
    if ($e['estado'] !== 'PENDIENTE' && $e['estado'] !== 'EN_PROCESO' && $e['estado'] !== 'RECHAZADO') {
        return $e;
    }
    $o = litoral_mp_ord($pdo, $ref);
    litoral_mp_qr_borrar(litoral_mp_ctx($pdo, $o['modo']), $o['pos_ext']);
    litoral_mp_ord_fin($pdo, $ref, 'CANCELADO');
    $e['estado'] = 'CANCELADO';
    return $e;
}

function litoral_mp_devolver(PDO $pdo, $ref)
{
    $o = litoral_mp_ord($pdo, $ref);
    if ($o['origen'] !== 'PRUEBA' || $o['estado'] !== 'APROBADO' || !$o['pago_id']) {
        throw new DomainException('Desde acá solo se devuelven cobros de prueba aprobados.');
    }
    $x = litoral_mp_ctx($pdo, $o['modo']);
    litoral_mp_http($x['tok'], 'POST', '/v1/payments/' . $o['pago_id'] . '/refunds', new stdClass());
    litoral_mp_ord_fin($pdo, $ref, 'DEVUELTO');
    return 'Se devolvieron $ ' . number_format((float)$o['importe'], 2, ',', '.') . ' al que pagó (operación ' . $o['pago_id'] . ').';
}

function litoral_mp_pruebas(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query("SELECT TOP 20 ref, modo, RTRIM(nom_caja) AS caja, importe, estado, pago_id, pago_det, creado, usuario FROM lit_mp_ord
        WHERE origen = 'PRUEBA' ORDER BY id DESC")->fetchAll() as $r) {
        $out[] = ['ref' => $r['ref'], 'modo' => $r['modo'], 'caja' => trim((string)$r['caja']), 'importe' => (float)$r['importe'], 'estado' => $r['estado'],
            'pago' => $r['pago_id'] ? (string)$r['pago_id'] : '', 'det' => (string)$r['pago_det'], 'fecha' => date('d/m/Y H:i', strtotime((string)$r['creado'])),
            'usuario' => trim((string)$r['usuario'])];
    }
    return $out;
}

/** Busca una operación por su número y dice si sirve para cobrar: aprobada, de esta cuenta, importe y que no se haya usado antes en el Litoral. */
function litoral_mp_validar(PDO $pdo, $nro, $importe = null)
{
    $nro = preg_replace('/\D/', '', (string)$nro);
    if (strlen($nro) < 6 || strlen($nro) > 20) {
        throw new DomainException('El número de operación son solo dígitos (en el comprobante de Mercado Pago figura como "Número de operación").');
    }
    $x = litoral_mp_ctx($pdo);
    try {
        $p = litoral_mp_pago_row(litoral_mp_http($x['tok'], 'GET', '/v1/payments/' . $nro));
    } catch (DomainException $e) {
        if ($e->getCode() !== 404) {
            throw $e;
        }
        return ['encontrado' => false, 'modo' => $x['modo'], 'msg' => 'La operación ' . $nro . ' no existe en esta cuenta de Mercado Pago (' . litoral_mp_modo_nom($x['modo'])
            . '). Puede ser de otra cuenta o de un banco: en las transferencias bancarias el número del comprobante no es el de Mercado Pago.'];
    }
    $vinc = litoral_mp_vinculos($pdo, [$p['id']]);
    $checks = [
        ['txt' => 'Aprobada' . ($p['estado'] !== 'approved' ? ' (está ' . mb_strtolower($p['estadoTxt']) . ')' : ''), 'ok' => $p['estado'] === 'approved'],
        ['txt' => 'Cobrada por esta cuenta', 'ok' => $p['cobrador'] === (string)$x['user']],
        ['txt' => isset($vinc[$p['id']]) ? 'Ya usada en el Litoral: ' . $vinc[$p['id']] : 'No se usó antes en el Litoral', 'ok' => !isset($vinc[$p['id']])],
    ];
    if ($p['devuelto'] > 0) {
        $checks[] = ['txt' => 'Tiene devoluciones por $ ' . number_format($p['devuelto'], 2, ',', '.'), 'ok' => false];
    }
    $imp = $importe !== null && $importe !== '' ? round((float)$importe, 2) : null;
    if ($imp !== null && $imp > 0) {
        $checks[] = ['txt' => 'Importe $ ' . number_format($p['importe'], 2, ',', '.') . ($p['importe'] == $imp ? ' igual al esperado' : ' (esperado $ ' . number_format($imp, 2, ',', '.') . ')'),
            'ok' => abs($p['importe'] - $imp) < 0.01];
    }
    $valido = !in_array(false, array_column($checks, 'ok'), true);
    return ['encontrado' => true, 'modo' => $x['modo'], 'pago' => $p, 'checks' => $checks, 'valido' => $valido];
}

/** Para cobrar desde factura o recibo: null si Mercado Pago no está habilitado o no está armado; si no, el modo y la caja QR de este usuario. */
function litoral_mp_cobro_cfg(PDO $pdo)
{
    try {
        $c = litoral_mp_cfg($pdo);
        if ((int)$c['habilitado'] !== 1 || (int)($c['ctb_id'] ?? 0) <= 0 || (string)($c[$c['modo'] === 'P' ? 'tok_p' : 'tok_t'] ?? '') === '') {
            return null;
        }
        $map = litoral_mp_mapeo($pdo, $c['modo']);
        if (!$map) {
            return null;
        }
        $rel = function_exists('litoral_cj_rel') ? litoral_cj_rel($pdo) : null;
        $caja = $rel && isset($map[$rel['nom']]) ? $rel['nom'] : (string)array_keys($map)[0];
    } catch (Throwable $e) {
        return null;
    }
    return ['modo' => $c['modo'], 'modoNom' => litoral_mp_modo_nom($c['modo']), 'caja' => $caja, 'ctb' => (int)$c['ctb_id']];
}

/** Operación de Mercado Pago que entra como transferencia: aprobada, de esta cuenta, por ese importe y sin usar antes en el Litoral. */
function litoral_mp_cobro_ok(PDO $pdo, $nro, $importe)
{
    $mp = litoral_mp_cobro_cfg($pdo);
    if (!$mp) {
        throw new DomainException('Mercado Pago no está habilitado (Mercado Pago › Cuenta y cajas QR).');
    }
    $v = litoral_mp_validar($pdo, $nro, $importe);
    if (!$v['encontrado']) {
        throw new DomainException($v['msg']);
    }
    if (!$v['valido']) {
        $mal = array_column(array_filter($v['checks'], static function ($c) {
            return !$c['ok'];
        }), 'txt');
        throw new DomainException('La operación ' . $v['pago']['id'] . ' de Mercado Pago no sirve: ' . implode(' · ', $mal) . '.');
    }
    return ['id' => $v['pago']['id'], 'ctb' => $mp['ctb']];
}

/** Ajax del cobro con Mercado Pago dentro de factura o recibo (origen FAC / REC). */
function litoral_mp_cobro_ajax(PDO $pdo, $ajax, $origen)
{
    $mp = litoral_mp_cobro_cfg($pdo);
    if (!$mp) {
        throw new DomainException('Mercado Pago no está habilitado (Mercado Pago › Cuenta y cajas QR).');
    }
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $body = $post ? litoral_body() : [];
    if ($ajax === 'mp-qr' && $post) {
        litoral_json(['ok' => true, 'r' => litoral_mp_qr_crear($pdo, $mp['caja'], litoral_pago_num($body['importe'] ?? 0), $origen, (string)($body['desc'] ?? 'Venta'))]);
    }
    if ($ajax === 'mp-estado') {
        litoral_json(['ok' => true, 'r' => litoral_mp_qr_estado($pdo, (string)($_GET['ref'] ?? ''))]);
    }
    if ($ajax === 'mp-cancelar' && $post) {
        litoral_json(['ok' => true, 'r' => litoral_mp_qr_cancelar($pdo, (string)($body['ref'] ?? ''))]);
    }
    if ($ajax === 'mp-validar') {
        litoral_json(['ok' => true, 'r' => litoral_mp_validar($pdo, (string)($_GET['nro'] ?? ''), litoral_pago_num($_GET['importe'] ?? 0))]);
    }
    throw new DomainException('Pedido no válido.');
}

function litoral_mp_movs(PDO $pdo, array $f)
{
    $x = litoral_mp_ctx($pdo);
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['desde'] ?? '')) ? $f['desde'] : date('Y-m-d', strtotime('-6 days'));
    $h = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['hasta'] ?? '')) ? $f['hasta'] : date('Y-m-d');
    if ($d > $h) {
        throw new DomainException('La fecha desde no puede ser posterior a la hasta.');
    }
    $tz = date('P');
    $q = ['sort' => 'date_created', 'criteria' => 'desc', 'range' => 'date_created', 'begin_date' => $d . 'T00:00:00.000' . $tz,
        'end_date' => $h . 'T23:59:59.999' . $tz, 'limit' => 50, 'offset' => max(0, (int)($f['offset'] ?? 0))];
    $est = (string)($f['estado'] ?? '');
    if (isset(LITORAL_MP_ESTADOS[$est])) {
        $q['status'] = $est;
    }
    $r = litoral_mp_http($x['tok'], 'GET', '/v1/payments/search', null, $q);
    $rows = array_map('litoral_mp_pago_row', (array)($r['results'] ?? []));
    $vinc = litoral_mp_vinculos($pdo, array_column($rows, 'id'));
    foreach ($rows as &$p) {
        $p['vinculo'] = $vinc[$p['id']] ?? '';
        $p['ajeno'] = $p['cobrador'] !== (string)$x['user'];
    }
    unset($p);
    return ['modo' => $x['modo'], 'rows' => $rows, 'total' => (int)($r['paging']['total'] ?? count($rows)), 'offset' => $q['offset'], 'limit' => 50,
        'desde' => $d, 'hasta' => $h];
}

function litoral_mp_ajax($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $body = $post ? litoral_body() : [];
    try {
        litoral_mp_ensure($pdo);
        if ($ajax === 'estado') {
            litoral_json(['ok' => true, 'st' => litoral_mp_estado($pdo)]);
        }
        if ($itemId === 'mp-config') {
            if ($ajax === 'grabar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_mp_grabar($pdo, (array)($body['values'] ?? [])), 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'probar' && $post) {
                litoral_json(['ok' => true, 'r' => litoral_mp_probar($pdo, (string)($body['modo'] ?? 'T')), 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'conectar' && $post) {
                $r = litoral_mp_conectar($pdo, (string)($body['tok'] ?? ''), (string)($body['pk'] ?? ''), !empty($body['real']));
                litoral_json(['ok' => true, 'r' => $r, 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'armar' && $post) {
                litoral_json(['ok' => true, 'r' => litoral_mp_armar($pdo, (array)($body['suc'] ?? [])), 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'habilitar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_mp_habilitar($pdo, !empty($body['on'])), 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'remotas') {
                litoral_json(['ok' => true, 'r' => litoral_mp_remotas($pdo), 'suc' => litoral_mp_suc_sugerida($pdo)]);
            }
            if ($ajax === 'asignar' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_mp_caja_asignar($pdo, (string)($body['caja'] ?? ''), (string)($body['pos'] ?? '')), 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'crear-caja' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_mp_caja_crear($pdo, (string)($body['caja'] ?? ''), (string)($body['store'] ?? '')), 'st' => litoral_mp_estado($pdo)]);
            }
            if ($ajax === 'crear-suc' && $post) {
                litoral_json(['ok' => true] + litoral_mp_suc_crear($pdo, (array)($body['values'] ?? [])));
            }
        }
        if ($itemId === 'mp-prueba') {
            if ($ajax === 'pruebas') {
                litoral_json(['ok' => true, 'rows' => litoral_mp_pruebas($pdo)]);
            }
            if ($ajax === 'qr-crear' && $post) {
                litoral_json(['ok' => true, 'r' => litoral_mp_qr_crear($pdo, (string)($body['caja'] ?? ''), litoral_pago_num($body['importe'] ?? 0), 'PRUEBA', 'Cobro de prueba')]);
            }
            if ($ajax === 'qr-estado') {
                litoral_json(['ok' => true, 'r' => litoral_mp_qr_estado($pdo, (string)($_GET['ref'] ?? ''))]);
            }
            if ($ajax === 'qr-cancelar' && $post) {
                litoral_json(['ok' => true, 'r' => litoral_mp_qr_cancelar($pdo, (string)($body['ref'] ?? ''))]);
            }
            if ($ajax === 'devolver' && $post) {
                litoral_json(['ok' => true, 'msg' => litoral_mp_devolver($pdo, (string)($body['ref'] ?? ''))]);
            }
        }
        if ($itemId === 'mp-validar' && $ajax === 'validar') {
            litoral_json(['ok' => true, 'r' => litoral_mp_validar($pdo, (string)($_GET['nro'] ?? ''), ($_GET['importe'] ?? '') !== '' ? litoral_pago_num($_GET['importe']) : null)]);
        }
        if ($itemId === 'mp-movs' && $ajax === 'movs') {
            litoral_json(['ok' => true] + litoral_mp_movs($pdo, $_GET));
        }
        litoral_json(['ok' => false, 'error' => 'Acción desconocida.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}
