<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_clasif.php';

const LITORAL_PAR_EMP = '0001';
// Combos del Visual (frm_param_grales.Designer): se graba el índice.
const LITORAL_PAR_TIPO_IMP = ['EPSON', 'HASAR'];
const LITORAL_PAR_MOD_IMP = ['T900F', '1000'];
const LITORAL_PAR_MAR_IMP = ['Epson', 'Hasar'];
const LITORAL_PAR_PUERTO = ['0', 'COM1', 'COM2', 'COM3', 'COM4', 'USB01', 'USB02', '192.168.10.55'];

function litoral_par_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'descuentoMax')")->fetchColumn() === null) {
        $pdo->exec('ALTER TABLE configura ADD descuentoMax int NOT NULL CONSTRAINT DF_configura_dmax DEFAULT 0');
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'descuentoUnitMax')")->fetchColumn() === null) {
        $pdo->exec('ALTER TABLE configura ADD descuentoUnitMax int NOT NULL CONSTRAINT DF_configura_dumax DEFAULT 0');
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'lit_ped_imp')")->fetchColumn() === null) {
        $pdo->exec('ALTER TABLE configura ADD lit_ped_imp smallint NOT NULL CONSTRAINT DF_configura_ped_imp DEFAULT 0');
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'lit_cmd_ancho')")->fetchColumn() === null) {
        $pdo->exec('ALTER TABLE configura ADD lit_cmd_ancho smallint NOT NULL CONSTRAINT DF_configura_cmd_ancho DEFAULT 80');
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'tipo_plan')")->fetchColumn() === null) {
        $pdo->exec("ALTER TABLE configura ADD tipo_plan varchar(20) NULL CONSTRAINT DF_configura_tipo_plan DEFAULT 'COMPLETO'");
        $pdo->exec("UPDATE configura SET tipo_plan = 'COMPLETO'");
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'lit_obj_dia')")->fetchColumn() === null) {
        $pdo->exec('ALTER TABLE configura ADD lit_obj_dia decimal(18,2) NOT NULL CONSTRAINT DF_configura_obj_dia DEFAULT 0');
    }
    if ($pdo->query("SELECT COL_LENGTH('configura', 'lit_inicio_act')")->fetchColumn() === null) {
        $pdo->exec('ALTER TABLE configura ADD lit_inicio_act date NULL');
    }
    if (!litoral_tab_exists($pdo, 'configura_usu')) {
        $pdo->exec('CREATE TABLE configura_usu (
            cod_emp varchar(4) NOT NULL,
            usu_nombre varchar(30) NOT NULL,
            descuentoMax int NOT NULL,
            descuentoUnitMax int NOT NULL,
            mod_precio smallint NOT NULL,
            fec_mod datetime NULL,
            usuario varchar(30) NULL,
            CONSTRAINT PK_configura_usu PRIMARY KEY (cod_emp, usu_nombre)
        )');
    }
    $ok = true;
}

/** Parámetros generales: solo el perfil administrador (perfil 0 del Visual; en la base el perfil "Administrador"). */
function litoral_par_admin(PDO $pdo)
{
    $st = $pdo->prepare('SELECT TOP 1 u.perfil_id, RTRIM(ISNULL(p.perfil_desc, \'\')) AS des
        FROM UsuCab u LEFT JOIN perfil_cab p ON p.perfil_id = u.perfil_id WHERE u.usu_nombre = ?');
    $st->execute([litoral_usuario()]);
    $r = $st->fetch();
    $st->closeCursor();
    if (!$r) {
        return false;
    }
    return (int)$r['perfil_id'] === 0 || stripos((string)$r['des'], 'administrador') === 0;
}

function litoral_par_usuarios(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT RTRIM(ISNULL(usu_nombre,\'\')) AS nom FROM UsuCab ORDER BY usu_nombre')->fetchAll() as $r) {
        $n = litoral_tab_str($r['nom']);
        if ($n !== '') {
            $out[strtolower($n)] = $n;
        }
    }
    foreach ($pdo->query('SELECT usu_nombre FROM configura_usu WHERE cod_emp = ' . $pdo->quote(LITORAL_PAR_EMP))->fetchAll() as $r) {
        $n = litoral_tab_str($r['usu_nombre']);
        $out[strtolower($n)] = $out[strtolower($n)] ?? $n;
    }
    $yo = litoral_usuario();
    if ($yo !== '' && !isset($out[strtolower($yo)])) {
        $out[strtolower($yo)] = $yo;
    }
    ksort($out);
    return array_values($out);
}

function litoral_par_idx($v, array $items, $def = 0)
{
    $i = (int)$v;
    return $i >= 0 && $i < count($items) ? $i : $def;
}

/** Configuración vigente: fila global de `configura` + descuentos / modifica precio propios del usuario (`configura_usu`). */
function litoral_par_get(PDO $pdo, $usu = '')
{
    litoral_par_ensure($pdo);
    $st = $pdo->prepare('SELECT TOP 1 * FROM configura WHERE cod_emp = ?');
    $st->execute([LITORAL_PAR_EMP]);
    $r = $st->fetch() ?: [];
    $st->closeCursor();
    $i = static function ($k, $def = 0) use ($r) {
        return isset($r[$k]) ? (int)$r[$k] : $def;
    };
    $s = static function ($k) use ($r) {
        return litoral_tab_str($r[$k] ?? '');
    };
    $out = [
        'dmax' => $i('descuentoMax'),
        'dumax' => $i('descuentoUnitMax'),
        'mod_precio' => $i('mod_precio') === 1,
        'propio' => false,
        'cont_stock' => $i('cont_stock') === 1,
        'nocaja' => $i('nocaja') === 1,
        'carga' => $i('carga') === 1,
        'desc_extra' => $i('desc_extra') === 1,
        'vendedor' => $i('vendedor', 1) === 1,
        'ganancia' => $s('ganancia'),
        'hab_mun' => $s('hab_mun'),
        'ing_brutos' => $s('ing_brutos'),
        'conv_multi' => $i('conv_multi') === 1,
        'inicio_act' => !empty($r['lit_inicio_act']) ? substr((string)$r['lit_inicio_act'], 0, 10) : '',
        // El Visual graba SelectedIndex de un combo sin ítems (-1): se toma su texto por defecto.
        'art_tipo' => $i('artic_tipo_cod', -1) === 0 ? 0 : 1,
        'art_long' => max(1, min(40, $i('long_cod', 20) ?: 20)),
        'art_aut' => $i('gen_aut_cod') === 1,
        'art_2_um' => $i('art_2_um') === 1,
        'dec_um1' => max(0, min(4, $i('uni_med1', 2))),
        'dec_um2' => max(0, min(4, $i('uni_med2', 2))),
        'cli_tipo' => 0,
        'cli_aut' => $i('cod_autom') === 1,
        'tipo_imp' => litoral_par_idx($i('tipo_imp'), LITORAL_PAR_TIPO_IMP),
        'fiscal' => $i('fiscal') === 1,
        'mod_imp' => litoral_par_idx($i('mod_imp'), LITORAL_PAR_MOD_IMP),
        'mar_imp' => litoral_par_idx($i('mar_imp'), LITORAL_PAR_MAR_IMP),
        'puerto_com' => litoral_par_idx($i('puerto_com'), LITORAL_PAR_PUERTO),
        'emi_presup' => $i('emi_presup') === 1,
        'emi_remito' => $i('emi_remito') === 1,
        'imp_duplicado' => $i('imp_duplicado') === 1,
        'imp_directo' => $i('imp_directo') === 1,
        'ped_imp' => $i('lit_ped_imp') === 1 ? 1 : 0,
        'cmd_ancho' => $i('lit_cmd_ancho', 80) === 58 ? 58 : 80,
        'plan' => strtoupper($s('tipo_plan')) === 'BASICO' ? 'BASICO' : 'COMPLETO',
        'obj_dia' => round((float)($r['lit_obj_dia'] ?? 0), 2),
    ];
    $usu = trim((string)$usu);
    if ($usu !== '') {
        $st = $pdo->prepare('SELECT descuentoMax, descuentoUnitMax, mod_precio FROM configura_usu WHERE cod_emp = ? AND usu_nombre = ?');
        $st->execute([LITORAL_PAR_EMP, $usu]);
        $u = $st->fetch();
        $st->closeCursor();
        if ($u) {
            $out['dmax'] = (int)$u['descuentoMax'];
            $out['dumax'] = (int)$u['descuentoUnitMax'];
            $out['mod_precio'] = (int)$u['mod_precio'] === 1;
            $out['propio'] = true;
        }
    }
    return $out;
}

/** Tipo de plan del Visual (configura.tipo_plan): BASICO = sin cuenta corriente. */
function litoral_plan_completo(PDO $pdo)
{
    static $v = null;
    if ($v === null) {
        try {
            $v = litoral_par_get($pdo)['plan'] !== 'BASICO';
        } catch (Throwable $e) {
            $v = true;
        }
    }
    return $v;
}

function litoral_par_pct($v, $label)
{
    $s = trim(str_replace(',', '.', (string)$v));
    if ($s === '' || !preg_match('/^\d{1,3}$/', $s) || (int)$s > 100) {
        litoral_grabar_fail($label . ' tiene que ser un número entero de 0 a 100.');
    }
    return (int)$s;
}

function litoral_par_entero($v, $min, $max, $label)
{
    $s = trim((string)$v);
    if (!preg_match('/^\d{1,2}$/', $s) || (int)$s < $min || (int)$s > $max) {
        litoral_grabar_fail($label . ' va de ' . $min . ' a ' . $max . '.');
    }
    return (int)$s;
}

/** Importe en pesos: vacío = 0. Acepta 150000, 150000.50 o 150.000,50. */
function litoral_par_importe($v, $label)
{
    $s = str_replace(' ', '', trim((string)$v));
    if ($s === '') {
        return 0;
    }
    if (strpos($s, ',') !== false) {
        $s = str_replace(['.', ','], ['', '.'], $s);
    }
    if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $s)) {
        litoral_grabar_fail($label . ' tiene que ser un importe (ej. 150000).');
    }
    return round((float)$s, 2);
}

function litoral_par_texto($v, $label)
{
    $s = trim((string)$v);
    if (mb_strlen($s) > 20) {
        litoral_grabar_fail($label . ' no puede pasar los 20 caracteres.');
    }
    return $s;
}

/** Fecha AAAA-MM-DD o vacío (NULL). */
function litoral_par_fecha($v, $label)
{
    $s = trim((string)$v);
    if ($s === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s || $s < '1900-01-01' || $s > date('Y-m-d')) {
        litoral_grabar_fail($label . ' no es una fecha válida.');
    }
    return $s;
}

function litoral_par_grabar(PDO $pdo, array $b)
{
    litoral_par_ensure($pdo);
    $usu = substr(trim((string)($b['usu'] ?? '')), 0, 30);
    $v = $b['values'] ?? [];
    $dmax = litoral_par_pct($v['pDmax'] ?? '', 'El descuento máximo general');
    $dumax = litoral_par_pct($v['pDumax'] ?? '', 'El descuento máximo por renglón');
    $mod = !empty($v['pMod']) ? 1 : 0;
    if ($usu !== '') {
        $pk = ['cod_emp' => LITORAL_PAR_EMP, 'usu_nombre' => $usu];
        $data = $pk + ['descuentoMax' => $dmax, 'descuentoUnitMax' => $dumax, 'mod_precio' => $mod, 'fec_mod' => date('Y-m-d H:i:s'), 'usuario' => litoral_usuario()];
        litoral_sql_upsert($pdo, 'configura_usu', $pk, $data);
        litoral_grabar_ok('Precios de ' . $usu . ' grabados en la base.');
    }
    $bit = static function ($k) use ($v) {
        return !empty($v[$k]) ? 1 : 0;
    };
    $artTipo = (string)($v['pArtTipo'] ?? '1') === '0' ? 0 : 1;
    $artLong = litoral_par_entero($v['pArtLong'] ?? '', 1, 40, 'El largo del código de artículo');
    $set = [
        'descuentoMax' => $dmax,
        'descuentoUnitMax' => $dumax,
        'mod_precio' => $mod,
        'nocaja' => (string)($v['pNocaja'] ?? '0') === '1' ? 1 : 0,
        'carga' => $bit('pCarga'),
        'desc_extra' => $bit('pDescExtra'),
        'ganancia' => litoral_par_texto($v['pGanancia'] ?? '', 'El N° de Ganancias'),
        'hab_mun' => litoral_par_texto($v['pHabMun'] ?? '', 'La habilitación municipal'),
        'ing_brutos' => litoral_par_texto($v['pIngBrutos'] ?? '', 'El N° de Ingresos Brutos'),
        'conv_multi' => $bit('pConvMulti'),
        'lit_inicio_act' => litoral_par_fecha($v['pInicioAct'] ?? '', 'El inicio de actividades'),
        'artic_tipo_cod' => $artTipo,
        'long_cod' => $artLong,
        'gen_aut_cod' => $bit('pArtAut'),
        'art_2_um' => $bit('pArt2um'),
        'uni_med1' => litoral_par_entero($v['pDec1'] ?? '', 0, 4, 'Los decimales de la unidad de medida 1'),
        'uni_med2' => litoral_par_entero($v['pDec2'] ?? '', 0, 4, 'Los decimales de la unidad de medida 2'),
        'cli_tipo_cod' => 0,
        'cod_autom' => $bit('pCliAut'),
        'vendedor' => $bit('pVend'),
        'cont_stock' => $bit('pContStock'),
        'tipo_imp' => litoral_par_idx($v['pTipoImp'] ?? 0, LITORAL_PAR_TIPO_IMP),
        'fiscal' => $bit('pFiscal'),
        'mod_imp' => litoral_par_idx($v['pModImp'] ?? 0, LITORAL_PAR_MOD_IMP),
        'mar_imp' => litoral_par_idx($v['pMarImp'] ?? 0, LITORAL_PAR_MAR_IMP),
        'puerto_com' => litoral_par_idx($v['pPuerto'] ?? 0, LITORAL_PAR_PUERTO),
        'emi_presup' => $bit('pEmiPresup'),
        'emi_remito' => $bit('pEmiRemito'),
        'imp_duplicado' => $bit('pDupli'),
        'imp_directo' => $bit('pDirecto'),
        'lit_ped_imp' => (string)($v['pPedImp'] ?? '0') === '1' ? 1 : 0,
        'lit_cmd_ancho' => (string)($v['pCmdAncho'] ?? '80') === '58' ? 58 : 80,
        'tipo_plan' => (string)($v['pPlan'] ?? '') === 'BASICO' ? 'BASICO' : 'COMPLETO',
        'lit_obj_dia' => litoral_par_importe($v['pObjDia'] ?? '', 'El objetivo de ventas por día'),
    ];
    $niv = is_array($v['niveles'] ?? null) ? $v['niveles'] : [];
    $pdo->beginTransaction();
    try {
        litoral_clasif_niveles_grabar($pdo, $niv);
        // El Visual muestra orden1/orden2 como nombres de los dos primeros niveles.
        $set['orden1'] = mb_substr(trim((string)($niv[0]['nom'] ?? '')), 0, 20);
        $set['orden2'] = mb_substr(trim((string)($niv[1]['nom'] ?? '')), 0, 20);
        $cols = implode(', ', array_map(static function ($k) {
            return $k . ' = ?';
        }, array_keys($set)));
        $args = array_values($set);
        $args[] = LITORAL_PAR_EMP;
        $pdo->prepare('UPDATE configura SET ' . $cols . ' WHERE cod_emp = ?')->execute($args);
        $pdo->commit();
    } catch (DomainException $e) {
        $pdo->rollBack();
        litoral_grabar_fail($e->getMessage());
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    litoral_grabar_ok('Parámetros generales grabados en la base.');
}

/** Prefijo del código automático alfanumérico: 3 primeras letras del Grupo (nivel 1); sin grupo, ART. */
function litoral_par_art_prefijo($grupo)
{
    $nom = '';
    foreach (litoral_clasif_load()['items'] as $it) {
        if ((int)$it['nivel'] === 1 && (string)$it['id'] === trim((string)$grupo)) {
            $nom = (string)$it['nom'];
            break;
        }
    }
    $nom = strtr(mb_strtoupper($nom, 'UTF-8'), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
    $pre = substr(preg_replace('/[^A-Z]/', '', $nom), 0, 3);
    return $pre !== '' ? $pre : 'ART';
}

/**
 * Próximo código para el alta con código automático. Numérico: máximo numérico + 1.
 * Alfanumérico: PRE-0001 por Grupo. $lock dentro de una transacción reserva el número hasta el commit.
 */
function litoral_par_next_art(PDO $pdo, $grupo = '', $lock = false)
{
    $conf = litoral_par_get($pdo);
    $hint = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    $c = 'LTRIM(RTRIM(CAST(Codigo AS varchar(40))))';
    if ($conf['art_tipo'] === 0) {
        $mx = (int)$pdo->query("SELECT ISNULL(MAX(TRY_CAST($c AS bigint)), 0) FROM articulos$hint
            WHERE $c NOT LIKE '%[^0-9]%' AND $c <> ''")->fetchColumn();
        $cod = (string)($mx + 1);
    } else {
        $pre = litoral_par_art_prefijo($grupo);
        $suf = "SUBSTRING($c, " . (strlen($pre) + 2) . ', 40)';
        $st = $pdo->prepare("SELECT ISNULL(MAX(TRY_CAST($suf AS bigint)), 0) FROM articulos$hint
            WHERE $c LIKE ? AND $suf <> '' AND $suf NOT LIKE '%[^0-9]%'");
        $st->execute([$pre . '-%']);
        $mx = (int)$st->fetchColumn();
        $st->closeCursor();
        $dig = max(1, min(4, $conf['art_long'] - strlen($pre) - 1));
        $cod = $pre . '-' . str_pad((string)($mx + 1), $dig, '0', STR_PAD_LEFT);
    }
    if (strlen($cod) > $conf['art_long']) {
        throw new DomainException('El próximo código (' . $cod . ') pasa el largo de ' . $conf['art_long'] . ' de Parámetros generales.');
    }
    return $cod;
}

function litoral_par_next_cli(PDO $pdo, $lock = false)
{
    return (string)((int)$pdo->query('SELECT ISNULL(MAX(cli_cod), 0) FROM clientes' . ($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : ''))->fetchColumn() + 1);
}

/** Validación del código en el alta según Parámetros generales (los registros viejos no se tocan). */
function litoral_par_check_art_cod(PDO $pdo, $cod)
{
    $conf = litoral_par_get($pdo);
    if (mb_strlen($cod) > $conf['art_long']) {
        litoral_grabar_fail('El código de artículo no puede pasar los ' . $conf['art_long'] . ' caracteres (Parámetros generales).');
    }
    if ($conf['art_tipo'] === 0 && !preg_match('/^\d+$/', $cod)) {
        litoral_grabar_fail('El código de artículo tiene que ser numérico (Parámetros generales).');
    }
    if (!preg_match('/^[A-Za-z0-9\-_.\/]+$/', $cod)) {
        litoral_grabar_fail('El código de artículo solo admite letras, números y - _ . /');
    }
}

function litoral_par_check_cli_cod($cod)
{
    if (!preg_match('/^\d{1,15}$/', $cod) || (int)$cod <= 0) {
        litoral_grabar_fail('El código de cliente tiene que ser numérico (hasta 15 dígitos).');
    }
}

function litoral_par_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    if (!litoral_par_admin($pdo)) {
        litoral_json(['ok' => false, 'error' => 'Parámetros generales es solo para el perfil Administrador.']);
    }
    if ($ajax === 'ficha') {
        $usu = (string)($_GET['usu'] ?? '');
        litoral_json(['ok' => true, 'row' => litoral_par_get($pdo, $usu), 'niveles' => litoral_clasif_niveles($pdo)]);
    }
    if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_par_grabar($pdo, $body);
        });
    }
    if ($ajax === 'quitar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = litoral_body();
        litoral_grabar_try(static function () use ($pdo, $body) {
            litoral_par_ensure($pdo);
            $usu = trim((string)($body['usu'] ?? ''));
            if ($usu === '') {
                litoral_grabar_fail('Elegí un usuario.');
            }
            $pdo->prepare('DELETE FROM configura_usu WHERE cod_emp = ? AND usu_nombre = ?')->execute([LITORAL_PAR_EMP, $usu]);
            litoral_grabar_ok($usu . ' vuelve a usar los valores por defecto.');
        });
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_par_chk($id, $label, $w = 'w6')
{
    echo '<div class="' . $w . ' chk-end"><label class="check"><input type="checkbox" id="' . $id . '" class="par-g"> ' . coscal_h($label) . '</label></div>';
}

function litoral_par_sel($id, $label, array $items, $w = 'w3')
{
    echo '<div class="' . $w . '"><label for="' . $id . '">' . coscal_h($label) . '</label><select id="' . $id . '" class="par-g">';
    foreach ($items as $k => $txt) {
        echo '<option value="' . (int)$k . '">' . coscal_h($txt) . '</option>';
    }
    echo '</select></div>';
}

function litoral_par_txt($id, $label, $w = 'w4', $max = 20, $num = false)
{
    echo '<div class="' . $w . '"><label for="' . $id . '">' . coscal_h($label) . '</label><input id="' . $id . '" type="text" class="par-g' . ($num ? ' fe-num' : '') . '"'
        . ($num ? ' inputmode="numeric"' : '') . ' maxlength="' . (int)$max . '" autocomplete="off"></div>';
}

function litoral_sim_parametros()
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    if (!litoral_par_admin($pdo)) {
        echo '<div class="dash-empty"><strong>Solo para el perfil Administrador</strong><span>El usuario ' . coscal_h(litoral_usuario())
            . ' no tiene perfil Administrador (Tablas Generales › Usuarios).</span></div>';
        return;
    }
    litoral_par_ensure($pdo);
    $usuarios = litoral_par_usuarios($pdo);

    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Valores de toda la empresa; Precios también se puede fijar por usuario.</p>';
    echo '<section class="abm-ficha" id="fichaPar">';
    litoral_cli_sec_open('Configuración de');
    echo '<div class="w5"><label for="pUsu">Usuario</label><select id="pUsu"><option value="">Todos los usuarios (empresa)</option>';
    foreach ($usuarios as $u) {
        echo '<option value="' . coscal_h($u) . '">' . coscal_h($u) . ' (solo Precios)</option>';
    }
    echo '</select></div>';
    echo '<div class="w7 chk-end"><span class="abm-hint" id="pEstado"></span></div>';
    litoral_cli_sec_close();

    $tabs = ['emp' => 'Empresa', 'art' => 'Artículos', 'cli' => 'Clientes', 'ven' => 'Vendedores', 'stk' => 'Stock', 'imp' => 'Impresoras', 'pre' => 'Precios'];
    echo '<div class="est-tabs par-tabs" role="tablist">';
    foreach ($tabs as $k => $t) {
        echo '<button type="button" class="est-tab' . ($k === 'emp' ? ' active' : '') . '" role="tab" data-tab="' . $k . '">' . coscal_h($t) . '</button>';
    }
    echo '</div>';

    echo '<div class="par-pane" data-pane="emp">';
    litoral_cli_sec_open('Plan');
    echo '<div class="w4"><label for="pPlan">Tipo de plan</label><select id="pPlan" class="par-g">'
        . '<option value="COMPLETO">Completo (con cuenta corriente)</option><option value="BASICO">Básico (sin cuenta corriente)</option></select></div>';
    echo '<p class="abm-hint w12">Igual que el Visual: con <strong>Básico</strong> no se ve la cuenta corriente (saldo del cliente, cobro a cuenta corriente al facturar, '
        . 'compras a cuenta corriente). Todo se cobra y se paga de contado. Lo ya grabado en cuenta corriente no se borra.</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Facturación');
    litoral_par_chk('pCarga', 'Carga rápida (Enter en el código suma el artículo con cantidad 1)');
    litoral_par_chk('pDescExtra', 'Descripción extra por renglón (F2)');
    litoral_par_sel('pNocaja', 'Cierre de caja', [0 => 'Por día', 1 => 'Por turno'], 'w4');
    echo '<p class="abm-hint w12">Carga rápida: solo en Emitir. F2 abre un texto adicional para el renglón (Emitir y Registrar). '
        . 'Cierre de caja: <strong>Por día</strong> = al cerrar la jornada se abre sola la del día siguiente con el efectivo que quedó (la caja del usuario en ABM Cajas). '
        . '<strong>Por turno</strong> = los horarios se cargan en Cajas › Turnos (ese menú y Cerrar caja (turno) aparecen solo con Por turno grabado); para facturar hay que tener abierta la caja del turno actual (la pantalla de facturación la pide) y fuera de horario no se vende. '
        . 'En los dos modos cada caja tiene número correlativo y el Detalle filtra por número.</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Balanza (pendiente)');
    echo '<p class="abm-hint w12">Todavía no está activo. Cuando se agregue, <strong>acá</strong> (Parámetros generales › Empresa) van a vivir: '
        . 'habilitar lectura de códigos de balanza, prefijos (ej. 20–29), si el código trae <strong>peso</strong> o <strong>importe</strong>, '
        . 'y el layout (dónde está el PLU y cuántos dígitos). '
        . 'Circuito previsto: la balanza pesa, calcula e imprime la etiqueta; al escanearla en Emitir factura Litoral interpreta el código, busca el artículo por PLU '
        . 'y suma el renglón (cantidad = peso, o total = importe). No hace falta conectar la balanza a la PC en la primera versión. '
        . 'Falta una etiqueta de muestra del local para fijar el formato exacto.</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Tablero de inicio');
    echo '<div class="w4"><label for="pObjDia">Objetivo de ventas por día ($)</label><input id="pObjDia" type="text" inputmode="decimal" maxlength="16" class="fe-num par-g" autocomplete="off"></div>';
    echo '<p class="abm-hint w12">Cuánto se espera vender en promedio por día. El Inicio compara contra este valor las ventas de hoy y el promedio diario del mes. '
        . 'En 0 o vacío no se muestra objetivo.</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Datos fiscales (salen en el PDF del comprobante)');
    litoral_par_txt('pIngBrutos', 'N° Ingresos Brutos', 'w3');
    litoral_par_chk('pConvMulti', 'Convenio Multilateral', 'w2');
    litoral_par_txt('pGanancia', 'N° Ganancias', 'w2');
    litoral_par_txt('pHabMun', 'Habilitación municipal', 'w2');
    echo '<div class="w3"><label for="pInicioAct">Inicio de actividades</label><input id="pInicioAct" type="date" class="par-g" max="' . date('Y-m-d') . '"></div>';
    echo '<p class="abm-hint w12">Ingresos Brutos vacío = se imprime el de Datos empresa (o el CUIT). El inicio de actividades sale en el PDF y en el ticket del POS. CUIT y condición IVA se cambian en Tablas Generales › Datos empresa.</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div class="par-pane" data-pane="art" hidden>';
    litoral_cli_sec_open('Codificación');
    litoral_par_sel('pArtTipo', 'Tipo de código', [0 => 'Numérico', 1 => 'Alfanumérico']);
    litoral_par_txt('pArtLong', 'Largo máximo', 'w2', 2, true);
    litoral_par_chk('pArtAut', 'Genera el código automáticamente', 'w7');
    echo '<p class="abm-hint w12">En el alta de artículos: automático = propone el próximo número (se puede cambiar). Tipo y largo se validan al grabar un artículo nuevo; los existentes no se tocan.</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Clasificación (niveles en cascada)');
    for ($i = 1; $i <= 4; $i++) {
        echo '<div class="w8"><label for="nNom' . $i . '">Nivel ' . $i . '</label><input id="nNom' . $i . '" type="text" class="par-g" maxlength="40" autocomplete="off"></div>';
        echo '<div class="w4 chk-end"><label class="check"><input type="checkbox" id="nAct' . $i . '" class="par-g"> Habilitado</label></div>';
    }
    echo '<p class="abm-hint w12">Los habilitados van seguidos desde el 1. El contenido de cada nivel se carga en Artículos › Clasificación.</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Unidades de medida');
    litoral_par_chk('pArt2um', 'Trabaja con 2 unidades de medida', 'w4');
    litoral_par_txt('pDec1', 'Decimales cantidad UM 1', 'w3', 1, true);
    litoral_par_txt('pDec2', 'Decimales cantidad UM 2', 'w3', 1, true);
    echo '<p class="abm-hint w12">Sin 2 unidades se ocultan los campos de 2da unidad en el ABM de artículos (lo cargado no se borra). '
        . 'UM 1 y UM 2 limitan los decimales de la cantidad en Emitir y Registrar, según la unidad en que se venda el renglón (con 2 unidades, cada artículo define su equivalencia; el stock queda en la unidad 1). Los decimales de precio van en cada lista de precios.</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div class="par-pane" data-pane="cli" hidden>';
    litoral_cli_sec_open('Codificación');
    echo '<div class="w3"><label for="pCliTipo">Tipo de código</label><select id="pCliTipo" class="par-g"><option value="0">Numérico</option>'
        . '<option value="1" disabled>Alfanumérico (no: cli_cod es numérico)</option></select></div>';
    litoral_par_chk('pCliAut', 'Genera el código automáticamente', 'w6');
    echo '<p class="abm-hint w12">En el alta de clientes: automático = propone el próximo número (se puede cambiar). Al grabar uno nuevo se valida que sea numérico y que no exista.</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div class="par-pane" data-pane="ven" hidden>';
    litoral_cli_sec_open('Vendedores');
    litoral_par_chk('pVend', 'Trabaja con vendedores', 'w6');
    echo '<p class="abm-hint w12">Tildado: para facturar el usuario tiene que tener vendedor asignado (Tablas Generales › Usuarios). '
        . 'Sin tildar: se factura igual; si el usuario no tiene vendedor se graba el del cliente (o 0).</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div class="par-pane" data-pane="stk" hidden>';
    litoral_cli_sec_open('Stock');
    litoral_par_chk('pContStock', 'Controla stock (no deja vender sin stock)', 'w6');
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div class="par-pane" data-pane="imp" hidden>';
    litoral_cli_sec_open('Impresora fiscal');
    litoral_par_sel('pTipoImp', 'Tipo', LITORAL_PAR_TIPO_IMP);
    litoral_par_sel('pModImp', 'Modelo', LITORAL_PAR_MOD_IMP);
    litoral_par_sel('pMarImp', 'Marca', LITORAL_PAR_MAR_IMP);
    litoral_par_sel('pPuerto', 'Puerto', LITORAL_PAR_PUERTO);
    litoral_par_chk('pFiscal', 'Impresora fiscal', 'w3');
    litoral_cli_sec_close();
    litoral_cli_sec_open('Emisión');
    litoral_par_chk('pEmiPresup', 'Emite presupuesto', 'w3');
    litoral_par_chk('pEmiRemito', 'Emite remito', 'w3');
    litoral_par_chk('pDupli', 'Imprime duplicado', 'w3');
    litoral_par_chk('pDirecto', 'Impresión directa', 'w3');
    echo '<p class="abm-hint w12">Igual que el Visual: se guardan pero la web todavía no los usa (factura electrónica en PDF, sin impresora fiscal).</p>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Comandera (pedidos)');
    echo '<div class="w4"><label for="pPedImp">Al grabar un pedido (F1)</label><select id="pPedImp" class="par-g">'
        . '<option value="0">No se imprime</option><option value="1">Sale por la comandera</option></select></div>';
    echo '<div class="w3"><label for="pCmdAncho">Ancho del papel</label><select id="pCmdAncho" class="par-g">'
        . '<option value="80">80 mm</option><option value="58">58 mm</option></select></div>';
    echo '<div class="w5 chk-end"><button type="button" class="btn ghost" id="btnCmdPrueba">Imprimir prueba</button></div>';
    echo '<p class="abm-hint w12">El ticket es texto puro y sale por el cuadro de impresión del navegador: sirve con cualquier marca de comandera instalada en Windows (hoy la 3nStar). '
        . 'Primera vez en cada PC: instalá el driver de la comandera (3nStar: modelo <strong>POS-80C</strong>), tocá <strong>Imprimir prueba</strong>, elegí la comandera y en <strong>Más opciones</strong> poné márgenes <strong>Ninguno</strong> y destildá <strong>Encabezados y pies de página</strong>. '
        . 'El navegador recuerda la última impresora usada. Para que salga directo sin el cuadro: comandera como impresora predeterminada y Chrome/Edge abierto con <strong>--kiosk-printing</strong> (ojo: así todo lo que se imprima va a la predeterminada). '
        . 'Los pedidos ya grabados se reimprimen desde Facturación › Comprobantes.</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div class="par-pane" data-pane="pre" hidden>';
    litoral_cli_sec_open('Precios');
    echo '<div class="w3"><label for="pDmax">Descuento máx. general %</label><input id="pDmax" type="text" inputmode="numeric" maxlength="3" class="fe-num par-u" autocomplete="off"></div>';
    echo '<div class="w3"><label for="pDumax">Descuento máx. por renglón %</label><input id="pDumax" type="text" inputmode="numeric" maxlength="3" class="fe-num par-u" autocomplete="off"></div>';
    echo '<div class="w6 chk-end"><label class="check"><input type="checkbox" id="pMod" class="par-u"> Cambia precios, solo aumentos</label></div>';
    echo '<p class="abm-hint w12">En Emitir factura: el Dto. general no puede pasar el máximo general y la bonificación de cada renglón no puede pasar el máximo por renglón. '
        . 'En 0 no permite ese descuento. "Solo aumentos" deja cambiar el precio pero no bajarlo del de lista; sin tildar, el precio se cambia libre. '
        . 'Con un usuario elegido arriba, estos tres valores son solo de ese usuario.</p>';
    litoral_cli_sec_close();
    echo '</div>';

    echo '<div id="parErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar">Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '<button type="button" class="btn ghost" id="btnDefecto" hidden>Usar valores de la empresa</button>';
    echo '</div></section></div>';

    echo '<script src="litoral_cmd.js?v=1"></script>';
    echo <<<'JS'
<script>
(function () {
  var BASE = 'dashboardLitoral.php?menu=config&item=parametros&ajax=';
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2600);
  }
  function el(id) { return document.getElementById(id); }
  function val(id) { return String(el(id).value || '').trim(); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  var row = null, niveles = [];
  var CHK = { pCarga: 'carga', pDescExtra: 'desc_extra', pConvMulti: 'conv_multi', pArtAut: 'art_aut', pArt2um: 'art_2_um',
    pCliAut: 'cli_aut', pVend: 'vendedor', pContStock: 'cont_stock', pFiscal: 'fiscal', pEmiPresup: 'emi_presup', pEmiRemito: 'emi_remito',
    pDupli: 'imp_duplicado', pDirecto: 'imp_directo', pMod: 'mod_precio' };
  var TXT = { pIngBrutos: 'ing_brutos', pGanancia: 'ganancia', pHabMun: 'hab_mun', pArtTipo: 'art_tipo', pArtLong: 'art_long', pDec1: 'dec_um1', pDec2: 'dec_um2',
    pCliTipo: 'cli_tipo', pTipoImp: 'tipo_imp', pModImp: 'mod_imp', pMarImp: 'mar_imp', pPuerto: 'puerto_com', pDmax: 'dmax', pDumax: 'dumax',
    pPedImp: 'ped_imp', pCmdAncho: 'cmd_ancho', pPlan: 'plan', pObjDia: 'obj_dia', pInicioAct: 'inicio_act' };
  function porUsuario() { return val('pUsu') !== ''; }

  function tab(k) {
    document.querySelectorAll('.par-tabs .est-tab').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-tab') === k); });
    document.querySelectorAll('.par-pane').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== k; });
  }
  document.querySelector('.par-tabs').addEventListener('click', function (e) {
    var b = e.target.closest('.est-tab');
    if (b && !b.disabled) tab(b.getAttribute('data-tab'));
  });

  function setModo(m) {
    var edit = m === 'edicion';
    document.querySelectorAll('#fichaPar .par-g').forEach(function (n) { n.disabled = !edit || porUsuario(); });
    document.querySelectorAll('#fichaPar .par-u').forEach(function (n) { n.disabled = !edit; });
    el('pCliTipo').disabled = true;
    el('pUsu').disabled = edit;
    el('btnGrabar').disabled = !edit;
    el('btnModificar').disabled = edit || !row;
    el('btnCancelar').disabled = !edit;
    el('btnDefecto').hidden = edit || !row || !row.propio || !porUsuario();
    document.querySelectorAll('.par-tabs .est-tab').forEach(function (b) {
      b.disabled = porUsuario() && b.getAttribute('data-tab') !== 'pre';
    });
  }

  function pintar() {
    Object.keys(CHK).forEach(function (id) { el(id).checked = !!(row && row[CHK[id]]); });
    Object.keys(TXT).forEach(function (id) { el(id).value = row ? String(row[TXT[id]]) : ''; });
    el('pNocaja').value = row && row.nocaja ? '1' : '0';
    [1, 2, 3, 4].forEach(function (i) {
      var n = niveles[i - 1] || { nom: '', activo: false };
      el('nNom' + i).value = n.nom || '';
      el('nAct' + i).checked = !!n.activo;
    });
    var u = val('pUsu');
    el('pEstado').textContent = !row ? '' : (u === '' ? 'Valores de toda la empresa. Precios se aplica a todo usuario que no tenga valores propios.'
      : (row.propio ? u + ' tiene precios propios.' : u + ' usa los precios de la empresa. Modificar le crea valores propios.'));
  }

  function cargar() {
    el('parErr').hidden = true;
    fetch(BASE + 'ficha&usu=' + encodeURIComponent(val('pUsu')), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'No se pudo leer.'); row = null; pintar(); setModo('consulta'); return; }
        row = d.row; niveles = d.niveles || [];
        if (porUsuario()) tab('pre');
        pintar(); setModo('consulta');
      })
      .catch(function () { say('No se pudo leer la configuración.'); });
  }

  function post(accion, body) {
    return fetch(BASE + accion, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json(); });
  }

  function validar() {
    var msgs = [], bad = [];
    document.querySelectorAll('#fichaPar .is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
    function fail(id, m, t) { msgs.push(m); el(id).classList.add('is-bad'); bad.push([id, t]); }
    ['pDmax', 'pDumax'].forEach(function (id) {
      var v = val(id);
      if (!/^\d{1,3}$/.test(v) || Number(v) > 100) fail(id, (id === 'pDmax' ? 'Descuento máx. general' : 'Descuento máx. por renglón') + ': entero de 0 a 100.', 'pre');
    });
    if (!porUsuario()) {
      if (!/^\d{1,2}$/.test(val('pArtLong')) || Number(val('pArtLong')) < 1 || Number(val('pArtLong')) > 40) fail('pArtLong', 'Largo del código de artículo: de 1 a 40.', 'art');
      ['pDec1', 'pDec2'].forEach(function (id, i) {
        if (!/^[0-4]$/.test(val(id))) fail(id, 'Decimales de cantidad UM ' + (i + 1) + ': de 0 a 4.', 'art');
      });
      var corte = false;
      [1, 2, 3, 4].forEach(function (i) {
        if (!val('nNom' + i)) fail('nNom' + i, 'El nombre del nivel ' + i + ' es obligatorio.', 'art');
        var act = el('nAct' + i).checked;
        if (act && corte) fail('nAct' + i, 'El nivel ' + i + ' no se puede habilitar con el nivel ' + (i - 1) + ' deshabilitado.', 'art');
        corte = corte || !act;
      });
    }
    var box = el('parErr');
    if (!msgs.length) { box.hidden = true; return true; }
    box.innerHTML = '<strong>Revisá estos datos</strong><ul>' + msgs.map(function (m) { return '<li>' + esc(m) + '</li>'; }).join('') + '</ul>';
    box.hidden = false;
    tab(bad[0][1]);
    el(bad[0][0]).focus();
    return false;
  }

  function collect() {
    var v = {};
    Object.keys(CHK).forEach(function (id) { v[id] = el(id).checked; });
    Object.keys(TXT).forEach(function (id) { v[id] = val(id); });
    v.pNocaja = val('pNocaja');
    v.niveles = [1, 2, 3, 4].map(function (i) { return { nom: val('nNom' + i), activo: el('nAct' + i).checked }; });
    return v;
  }

  ['pDmax', 'pDumax', 'pArtLong', 'pDec1', 'pDec2'].forEach(function (id) {
    el(id).addEventListener('input', function () {
      var v = this.value.replace(/\D+/g, '');
      if (this.value !== v) this.value = v;
    });
  });
  el('pUsu').addEventListener('change', function () { if (!porUsuario()) tab('emp'); cargar(); });
  el('btnCmdPrueba').addEventListener('click', function () { LitCmd.imprimir('prueba', val('pCmdAncho') || 80); });
  el('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    var first = document.querySelector('.par-pane:not([hidden]) input:not(:disabled), .par-pane:not([hidden]) select:not(:disabled)');
    if (first) first.focus();
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    el('parErr').hidden = true;
    document.querySelectorAll('#fichaPar .is-bad').forEach(function (n) { n.classList.remove('is-bad'); });
    pintar(); setModo('consulta');
  });
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled || !validar()) return;
    var box = el('parErr');
    this.disabled = true;
    post('grabar', { usu: val('pUsu'), values: collect() }).then(function (d) {
      if (!d.ok) { box.innerHTML = '<strong>No se grabó</strong><ul><li>' + esc(d.error || 'Error.') + '</li></ul>'; box.hidden = false; el('btnGrabar').disabled = false; return; }
      say(d.msg || 'Grabado.');
      cargar();
    }).catch(function () { say('No se pudo grabar.'); el('btnGrabar').disabled = false; });
  });
  el('btnDefecto').addEventListener('click', function () {
    if (this.hidden || !window.confirm('¿Quitar los precios propios de ' + val('pUsu') + '?')) return;
    post('quitar', { usu: val('pUsu') }).then(function (d) {
      say(d.ok ? d.msg : (d.error || 'No se pudo.'));
      cargar();
    });
  });

  setModo('idle');
  cargar();
})();
</script>
JS;
}
