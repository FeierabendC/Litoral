<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_nc.php';

// Remito (Visual frm_emiteFC btnremito F9 + frm_remitos). Descuenta stock al grabarse; sin caja ni cuenta corriente.
// Al facturarlo no vuelve a descontar: solo marca facturado = 1 y guarda la relación en lit_rel_rem_fac.
const LITORAL_REM_TAL = 'REM';

function litoral_rem_sql()
{
    return "SELECT id, RTRIM(tal_Cod) AS tal, RTRIM(tal_Letra) AS letra, RTRIM(tal_PVta) AS pv, RTRIM(tal_Nro) AS nro, cli_cod, fecha, total
        FROM VentasCab WHERE RTRIM(tal_Cod) = '" . LITORAL_REM_TAL . "' AND ISNULL(facturado, 0) = 0 AND ISNULL(anulado, 0) = 0";
}

function litoral_rem_count(PDO $pdo, $cliCod)
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM (' . litoral_rem_sql() . ' AND cli_cod = ?) x');
    $st->execute([(int)$cliCod]);
    return (int)$st->fetchColumn();
}

/** Renglones de un remito listos para sumar a la factura (precio del remito, alícuotas y componentes). */
function litoral_rem_lineas_de(PDO $pdo, array $o)
{
    $tasas = litoral_fe_tasas($pdo);
    $out = [];
    foreach (litoral_nc_lineas($pdo, $o, ['cant' => []]) as $l) {
        $out[] = [
            'rem' => (int)$o['id'],
            'codigo' => $l['codigo'],
            'nombre' => $l['nombre'],
            'umed' => $l['umed'],
            'cant' => $l['cant'],
            'eq' => $l['eq'],
            'pu' => $l['pu'],
            'total' => $l['total'],
            'tasa' => $l['tasa'],
            'kit' => $l['kit'],
            'comps' => $l['comps'],
            'partes' => litoral_nc_partes($pdo, $l, $tasas),
        ];
    }
    return $out;
}

/** Remitos sin facturar del cliente, con sus renglones (lista del aviso). */
function litoral_rem_pendientes(PDO $pdo, $cliCod)
{
    $st = $pdo->prepare(litoral_rem_sql() . ' AND cli_cod = ? ORDER BY fecha, id');
    $st->execute([(int)$cliCod]);
    $out = [];
    foreach ($st->fetchAll() as $o) {
        $out[] = [
            'id' => (int)$o['id'],
            'fecha' => substr((string)$o['fecha'], 0, 10),
            'nro' => $o['letra'] . ' ' . $o['pv'] . '-' . $o['nro'],
            'total' => round((float)$o['total'], 2),
            'lineas' => litoral_rem_lineas_de($pdo, $o),
        ];
    }
    return $out;
}

/** Valida los remitos elegidos (del cliente y sin facturar) y devuelve sus renglones. */
function litoral_rem_cargar(PDO $pdo, array $ids, $cliCod)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (count($ids) > 50) {
        throw new DomainException('Demasiados remitos en una factura.');
    }
    $lineas = [];
    $st = $pdo->prepare(litoral_rem_sql() . ' AND id = ? AND cli_cod = ?');
    foreach ($ids as $id) {
        $st->execute([$id, (int)$cliCod]);
        $o = $st->fetch();
        $st->closeCursor();
        if (!$o) {
            throw new DomainException('El remito id ' . $id . ' ya fue facturado, está anulado o no es de este cliente.');
        }
        $lineas = array_merge($lineas, litoral_rem_lineas_de($pdo, $o));
    }
    return ['ids' => $ids, 'lineas' => $lineas];
}
