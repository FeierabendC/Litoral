<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_arca.php';

// Registrar comprobante (Visual frm_emiFC_regis): carga un comprobante ya emitido por fuera del sistema con su número.
// No pide CAE: graba igual que Emitir (stock, caja, cuenta corriente, remitos) con el número y el CAE que se informan.
// Talonarios de venta: los que tienen signo (+ resta, - suma); REI es un remito de ingreso.
const LITORAL_REG_EXCLUIR = ['REI'];

/** Talonarios que se pueden registrar, con el punto de venta que se muestra (electrónico si lo tiene). */
function litoral_reg_tals(PDO $pdo)
{
    static $out = null;
    if ($out !== null) {
        return $out;
    }
    $st = $pdo->prepare("SELECT RTRIM(tal_Cod) AS cod, RTRIM(ISNULL(tal_Desc, '')) AS des, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv,
            RTRIM(ISNULL(pvta_fe, '')) AS pv_fe, ISNULL(TRY_CAST(cod_tipo_afip AS int), 0) AS afip, RTRIM(tal_Signo) AS signo
        FROM Talonarios WHERE suc_cod = ? AND RTRIM(ISNULL(tal_Signo, '')) IN ('+', '-') ORDER BY tal_Cod");
    $st->execute([LITORAL_FE_SUC]);
    $out = [];
    foreach ($st->fetchAll() as $t) {
        $cod = litoral_tab_str($t['cod']);
        if (in_array($cod, LITORAL_REG_EXCLUIR, true)) {
            continue;
        }
        $afip = (int)$t['afip'];
        $pvFe = litoral_tab_str($t['pv_fe']);
        $out[$cod] = [
            'cod' => $cod,
            'des' => litoral_tab_str($t['des']),
            'letra' => litoral_tab_str($t['letra']),
            'pv' => $afip > 0 && $pvFe !== '' && (int)$pvFe > 0 ? $pvFe : litoral_tab_str($t['pv']),
            'afip' => $afip,
            'interno' => $afip <= 0,
            'remito' => $cod === LITORAL_REM_TAL,
            'credito' => litoral_tab_str($t['signo']) === '+',
        ];
    }
    return $out;
}

function litoral_reg_nro($v)
{
    $n = (int)preg_replace('/\D+/', '', (string)$v);
    if ($n < 1 || $n > 99999999) {
        throw new DomainException('Ingresá el número del comprobante (1 a 99999999).');
    }
    return $n;
}

/** Corta si ese talonario ya tiene ese número grabado. */
function litoral_reg_libre(PDO $pdo, $talCod, $nro)
{
    $st = $pdo->prepare('SELECT TOP 1 id, fecha, RTRIM(cli_razsoc) AS cli FROM VentasCab WHERE suc_cod = ? AND RTRIM(tal_Cod) = ? AND TRY_CAST(tal_Nro AS bigint) = ?');
    $st->execute([LITORAL_FE_SUC, (string)$talCod, (int)$nro]);
    $r = $st->fetch();
    $st->closeCursor();
    if ($r) {
        throw new DomainException('El ' . $talCod . ' número ' . (int)$nro . ' ya está grabado (' . litoral_tab_str($r['cli']) . ', '
            . date('d/m/Y', strtotime((string)$r['fecha'])) . '). Buscalo en Ver facturas emitidas.');
    }
}

/** Número, CAE y vencimiento informados; valida formato y que el número no esté usado. */
function litoral_reg_datos(PDO $pdo, array $rt, array $reg)
{
    $nro = litoral_reg_nro($reg['nro'] ?? '');
    $cae = preg_replace('/\D+/', '', (string)($reg['cae'] ?? ''));
    $vto = trim((string)($reg['caeVto'] ?? ''));
    if ($rt['interno'] && ($cae !== '' || $vto !== '')) {
        throw new DomainException('El ' . $rt['cod'] . ' es interno: no lleva CAE.');
    }
    if ($cae !== '' && strlen($cae) !== 14) {
        throw new DomainException('El CAE tiene 14 dígitos.');
    }
    if ($cae !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $vto)) {
        throw new DomainException('Falta el vencimiento del CAE.');
    }
    if ($cae === '') {
        $vto = '';
    }
    litoral_reg_libre($pdo, $rt['cod'], $nro);
    return ['nro' => $nro, 'cae' => $cae, 'vto' => $vto];
}

/** Lo que ARCA tiene de ese comprobante, para comparar con lo cargado antes de registrarlo. */
function litoral_reg_consultar(PDO $pdo, $talCod, $nro)
{
    $rt = litoral_reg_tals($pdo)[(string)$talCod] ?? null;
    if (!$rt) {
        throw new DomainException('Ese talonario no se puede registrar.');
    }
    if ($rt['interno']) {
        throw new DomainException('El ' . $rt['cod'] . ' es interno: no está en ARCA.');
    }
    $nro = litoral_reg_nro($nro);
    $r = litoral_arca_consultar($pdo, (int)$rt['pv'], $rt['afip'], $nro);
    if (!$r) {
        throw new DomainException('ARCA no tiene el ' . $rt['cod'] . ' ' . str_pad($rt['pv'], 5, '0', STR_PAD_LEFT) . '-' . str_pad((string)$nro, 8, '0', STR_PAD_LEFT)
            . ' (punto de venta ' . (int)$rt['pv'] . ', tipo ' . $rt['afip'] . ', ' . ((litoral_arca_cfg($pdo)['modo'] ?? 'H') === 'P' ? 'producción' : 'homologación') . ').');
    }
    return $r;
}
