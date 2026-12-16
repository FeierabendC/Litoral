<?php
// Cajas · rendición del efectivo al cierre (arqueo de billetes, faltante / sobrante) y comprobantes de caja (cierre y movimientos).
// Solo el efectivo se rinde en el cierre: cheques y transferencias salen de la caja con un movimiento (pase a otra caja).
// Todo se guarda en caja_cab (arqueo y diferencia) y caja_comp (foto del comprobante, para reimprimirlo igual).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LITORAL_CJR_DENOM = [100, 200, 500, 1000, 2000, 10000, 20000];

function litoral_cjr_ensure(PDO $pdo)
{
    static $ok = false;
    if ($ok) {
        return;
    }
    litoral_cj_col($pdo, 'dbo.caja_cab', 'efe_sistema', 'ALTER TABLE dbo.caja_cab ADD efe_sistema decimal(18,2) NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'efe_rendido', 'ALTER TABLE dbo.caja_cab ADD efe_rendido decimal(18,2) NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'dif_efe', 'ALTER TABLE dbo.caja_cab ADD dif_efe decimal(18,2) NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'rend_billetes', 'ALTER TABLE dbo.caja_cab ADD rend_billetes varchar(500) NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'rend_obs', 'ALTER TABLE dbo.caja_cab ADD rend_obs varchar(250) NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'rend_fecha', 'ALTER TABLE dbo.caja_cab ADD rend_fecha datetime NULL');
    litoral_cj_col($pdo, 'dbo.caja_cab', 'rend_usuario', 'ALTER TABLE dbo.caja_cab ADD rend_usuario varchar(30) NULL');
    $pdo->exec("IF OBJECT_ID('dbo.caja_comp', 'U') IS NULL
        BEGIN
            CREATE TABLE dbo.caja_comp (
                id int IDENTITY(1,1) NOT NULL PRIMARY KEY,
                tipo char(3) NOT NULL,
                nro int NOT NULL,
                fecha datetime NOT NULL CONSTRAINT DF_caja_comp_fecha DEFAULT GETDATE(),
                nom_caja varchar(40) NOT NULL,
                num_caja int NULL,
                destino varchar(40) NULL,
                usuario varchar(30) NULL,
                efectivo decimal(18,2) NOT NULL CONSTRAINT DF_caja_comp_efe DEFAULT 0,
                cheques decimal(18,2) NOT NULL CONSTRAINT DF_caja_comp_che DEFAULT 0,
                otros decimal(18,2) NOT NULL CONSTRAINT DF_caja_comp_otr DEFAULT 0,
                dif decimal(18,2) NULL,
                id_cab int NULL,
                datos varchar(max) NOT NULL,
                reimp int NOT NULL CONSTRAINT DF_caja_comp_reimp DEFAULT 0,
                reimp_fecha datetime NULL,
                reimp_usuario varchar(30) NULL,
                CONSTRAINT UQ_caja_comp_tipo_nro UNIQUE (tipo, nro)
            );
            CREATE INDEX IX_caja_comp_fecha ON dbo.caja_comp (fecha);
        END");
    $ok = true;
}

/**
 * Valida lo que rinde el cajero: efectivo a rendir (obligatorio), arqueo de billetes y monedas (opcional, pero si se carga tiene que sumar lo mismo) y observación.
 * @return array{rendido:float,b:array,m:float,contado:?float,obs:string}
 */
function litoral_cjr_normalizar(array $in)
{
    $r = $in['rendido'] ?? null;
    if ($r === null || $r === '' || !is_numeric($r)) {
        throw new DomainException('Ingresá el efectivo a rendir (si la caja quedó sin efectivo, poné 0).');
    }
    $rendido = litoral_cj_n($r);
    if ($rendido < 0) {
        throw new DomainException('El efectivo a rendir no puede ser negativo.');
    }
    $raw = is_array($in['billetes'] ?? null) ? $in['billetes'] : [];
    foreach (array_keys($raw) as $k) {
        if (!in_array((int)$k, LITORAL_CJR_DENOM, true)) {
            throw new DomainException('La denominación $' . $k . ' no existe.');
        }
    }
    $b = [];
    $suma = 0.0;
    foreach (LITORAL_CJR_DENOM as $den) {
        $q = $raw[$den] ?? $raw[(string)$den] ?? 0;
        if ($q === '' || $q === null) {
            $q = 0;
        }
        if (!is_numeric($q) || (float)$q < 0 || floor((float)$q) != (float)$q || (float)$q > 1000000) {
            throw new DomainException('La cantidad de billetes de $' . number_format($den, 0, ',', '.') . ' no es válida.');
        }
        $b[$den] = (int)$q;
        $suma += $b[$den] * $den;
    }
    $m = $in['monedas'] ?? 0;
    if ($m === '' || $m === null) {
        $m = 0;
    }
    if (!is_numeric($m) || (float)$m < 0) {
        throw new DomainException('El importe de monedas no es válido.');
    }
    $m = litoral_cj_n($m);
    $suma = litoral_cj_n($suma + $m);
    $contado = $suma > 0 ? $suma : null;
    if ($contado !== null && abs($contado - $rendido) > 0.005) {
        throw new DomainException('El arqueo de billetes y monedas suma $' . number_format($contado, 2, ',', '.')
            . ' y el efectivo a rendir es $' . number_format($rendido, 2, ',', '.') . ': tienen que coincidir.');
    }
    $obs = mb_substr(litoral_tab_str($in['obs'] ?? ''), 0, 250);
    return ['rendido' => $rendido, 'b' => $b, 'm' => $m, 'contado' => $contado, 'obs' => $obs];
}

/** Movimientos manuales (gastos, retiros, rendiciones) de una caja, para el comprobante de cierre. */
function litoral_cjr_movs(PDO $pdo, $nom, $fecha, $num = null, $numAbierta = 0)
{
    $sql = "SELECT id, hora, conc_cod, RTRIM(ISNULL(detalle,'')) AS det, efectivo, cheques, otros
        FROM caja WHERE sucu = ? AND RTRIM(ISNULL(nom_caja,'')) = ? AND RTRIM(tal_Cod) = 'MAN'";
    $args = [LITORAL_FE_SUC, $nom];
    if ((int)$numAbierta > 0) {
        $sql .= ' AND (ISNULL(num_caja,0) = ? OR (ISNULL(num_caja,0) = 0 AND CAST(fecha AS date) = ?))';
        array_push($args, (int)$numAbierta, $fecha);
    } elseif ($num !== null && $num !== '' && (int)$num > 0) {
        $sql .= ' AND ISNULL(num_caja,0) = ?';
        $args[] = (int)$num;
    } else {
        $sql .= ' AND CAST(fecha AS date) = ?';
        $args[] = $fecha;
    }
    $st = $pdo->prepare($sql . ' ORDER BY id');
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = ['hora' => $r['hora'] ? date('H:i', strtotime((string)$r['hora'])) : '', 'detalle' => trim((string)$r['det']),
            'efe' => litoral_cj_n($r['efectivo']), 'cheq' => litoral_cj_n($r['cheques']), 'otros' => litoral_cj_n($r['otros'])];
    }
    return $out;
}

/** Guarda el comprobante dentro de la transacción de quien lo llama. Numeración correlativa por tipo (CIE / MOV). */
function litoral_cjr_comp_guardar(PDO $pdo, $tipo, array $c, array $datos)
{
    $st = $pdo->prepare('SELECT ISNULL(MAX(nro), 0) + 1 FROM caja_comp WITH (UPDLOCK, HOLDLOCK) WHERE tipo = ?');
    $st->execute([$tipo]);
    $nro = (int)$st->fetchColumn();
    $pdo->prepare('INSERT INTO caja_comp (tipo, nro, nom_caja, num_caja, destino, usuario, efectivo, cheques, otros, dif, id_cab, datos)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$tipo, $nro, (string)$c['caja'], (int)($c['num'] ?? 0), ($c['destino'] ?? '') !== '' ? $c['destino'] : null, litoral_usuario(),
            litoral_cj_n($c['efe'] ?? 0), litoral_cj_n($c['cheq'] ?? 0), litoral_cj_n($c['otros'] ?? 0), isset($c['dif']) ? litoral_cj_n($c['dif']) : null,
            isset($c['id_cab']) ? (int)$c['id_cab'] : null, json_encode($datos, JSON_UNESCAPED_SLASHES)]);
    return ['id' => (int)$pdo->lastInsertId(), 'nro' => $nro, 'tipo' => $tipo];
}

/** Foto del cierre para el PDF. */
function litoral_cjr_datos_cierre(PDO $pdo, array $info, array $cab, array $tot, array $ar, $sistema, $dif, ?array $sig)
{
    $t = litoral_cj_turno_de(litoral_cj_turnos($pdo, false), (int)$cab['turno']);
    $nom = $info['rel']['nom'];
    return [
        'v' => 1, 'tipo' => 'CIE', 'caja' => $nom, 'num' => (int)$cab['num'], 'modo' => $info['modoLbl'],
        'turno' => $t ? litoral_cj_turno_lbl($t) : '', 'usuario' => litoral_usuario(),
        'apertura_fecha' => $cab['fecha'], 'cierre_fecha' => date('Y-m-d H:i:s'), 'apert' => $cab['apert'],
        'tot' => $tot, 'sistema' => $sistema, 'rendido' => $ar['rendido'], 'dif' => $dif,
        'b' => $ar['b'], 'm' => $ar['m'], 'contado' => $ar['contado'], 'obs' => $ar['obs'],
        'movs' => litoral_cjr_movs($pdo, $nom, $cab['fecha'], $info['nocaja'] ? $cab['num'] : null, !$info['nocaja'] ? (int)$cab['num'] : 0),
        'sig' => $sig && empty($sig['existia']) ? ['num' => (int)($sig['num'] ?? 0), 'fecha' => $sig['fecha'], 'apert' => $sig['apert']] : null,
    ];
}

function litoral_cjr_comp_get(PDO $pdo, $id)
{
    $st = $pdo->prepare('SELECT id, tipo, nro, fecha, RTRIM(nom_caja) AS nom, num_caja, RTRIM(ISNULL(destino, \'\')) AS destino, RTRIM(ISNULL(usuario, \'\')) AS usuario,
            efectivo, cheques, otros, dif, reimp, datos FROM caja_comp WHERE id = ?');
    $st->execute([(int)$id]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $r['datos'] = json_decode((string)$r['datos'], true) ?: [];
    return $r;
}

/** PDF del comprobante. Con $reimp suma una reimpresión y la marca en la hoja. */
function litoral_cjr_comp_pdf(PDO $pdo, $id, $reimp = false)
{
    require_once __DIR__ . '/litoral_caja_pdf.php';
    $c = litoral_cjr_comp_get($pdo, $id);
    if (!$c) {
        throw new DomainException('El comprobante no existe.');
    }
    $n = (int)$c['reimp'];
    if ($reimp) {
        $n++;
        $pdo->prepare('UPDATE caja_comp SET reimp = ?, reimp_fecha = GETDATE(), reimp_usuario = ? WHERE id = ?')->execute([$n, litoral_usuario(), (int)$id]);
    }
    $comp = ['tipo' => $c['tipo'], 'nro' => (int)$c['nro'], 'fecha' => $c['fecha'], 'usuario' => $c['usuario']];
    return ['pdf' => litoral_cjr_pdf_armar($pdo, $comp, $c['datos'], $reimp ? $n : 0),
        'nombre' => $c['tipo'] . '-' . str_pad((string)(int)$c['nro'], 7, '0', STR_PAD_LEFT) . '.pdf'];
}

function litoral_cjr_comp_enviar(PDO $pdo, $id, $reimp = false)
{
    try {
        $r = litoral_cjr_comp_pdf($pdo, $id, $reimp);
    } catch (DomainException $e) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
        exit;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $r['nombre'] . '"');
    header('Content-Length: ' . strlen($r['pdf']));
    header('Cache-Control: private, no-store');
    echo $r['pdf'];
    exit;
}

/** Listado para reimprimir. Filtra por tipo, fechas y caja (origen o destino). */
function litoral_cjr_comp_listar(PDO $pdo, array $f)
{
    $tipo = in_array((string)($f['tipo'] ?? ''), ['CIE', 'MOV'], true) ? (string)$f['tipo'] : '';
    $desde = trim((string)($f['desde'] ?? '')) === '' ? date('Y-m-d', strtotime('-30 days')) : litoral_cj_fecha($f['desde']);
    $hasta = trim((string)($f['hasta'] ?? '')) === '' ? date('Y-m-d') : litoral_cj_fecha($f['hasta']);
    $caja = litoral_tab_str($f['caja'] ?? '');
    $sql = 'SELECT TOP 500 id, tipo, nro, fecha, RTRIM(nom_caja) AS nom, num_caja, RTRIM(ISNULL(destino, \'\')) AS destino, RTRIM(ISNULL(usuario, \'\')) AS usuario,
            efectivo, cheques, otros, dif, reimp FROM caja_comp WHERE CAST(fecha AS date) >= ? AND CAST(fecha AS date) <= ?';
    $args = [$desde, $hasta];
    if ($tipo !== '') {
        $sql .= ' AND tipo = ?';
        $args[] = $tipo;
    }
    if ($caja !== '') {
        $sql .= ' AND (RTRIM(nom_caja) = ? OR RTRIM(ISNULL(destino, \'\')) = ?)';
        $args[] = $caja;
        $args[] = $caja;
    }
    $st = $pdo->prepare($sql . ' ORDER BY id DESC');
    $st->execute($args);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = ['id' => (int)$r['id'], 'tipo' => trim((string)$r['tipo']), 'nro' => (int)$r['nro'],
            'fecha' => date('d/m/Y H:i', strtotime((string)$r['fecha'])), 'caja' => $r['nom'], 'num' => (int)$r['num_caja'],
            'destino' => $r['destino'], 'usuario' => $r['usuario'], 'efe' => litoral_cj_n($r['efectivo']), 'cheq' => litoral_cj_n($r['cheques']),
            'otros' => litoral_cj_n($r['otros']), 'dif' => $r['dif'] === null ? null : litoral_cj_n($r['dif']), 'reimp' => (int)$r['reimp']];
    }
    return $rows;
}

// ---------------------------------------------------------------------------------------------------------------- pantallas

/** Panel del arqueo: contador de billetes, efectivo a rendir y diferencia. Lo usan Apertura / Cierre y Cerrar caja (turno). */
function litoral_cjr_panel()
{
    echo '<section class="abm-ficha cj-arq" id="fichaArq">';
    litoral_cli_sec_open('Rendición del efectivo · arqueo de billetes');
    echo '<p class="abm-hint w12">Contá los billetes que hay en la caja: el total pasa solo a <strong>Efectivo a rendir</strong> y el sistema lo compara con el efectivo que calculó. '
        . 'Si hay diferencia, queda guardada como <strong>faltante</strong> o <strong>sobrante</strong> en el cierre. '
        . 'Solo se rinde el efectivo: los cheques y transferencias se envían a la caja central desde Movimientos manuales.</p>';
    echo '<div class="w7"><table class="cj-arq-tab" id="arqTab"><thead><tr><th>Billete</th><th class="num">Cantidad</th><th class="num">Subtotal</th></tr></thead><tbody>';
    foreach (LITORAL_CJR_DENOM as $d) {
        echo '<tr><td>$ ' . number_format($d, 0, ',', '.') . '</td><td class="num"><input type="text" inputmode="numeric" class="arq-q" data-den="' . $d . '" maxlength="6" autocomplete="off" '
            . 'aria-label="Cantidad de billetes de $' . $d . '"></td><td class="num arq-sub">0,00</td></tr>';
    }
    echo '<tr><td>Monedas / otros ($)</td><td class="num"><input type="text" inputmode="decimal" id="arqMon" autocomplete="off" aria-label="Monedas"></td><td class="num" id="arqMonSub">0,00</td></tr>';
    echo '</tbody><tfoot><tr><th>Total contado</th><th class="num" id="arqCant">0</th><th class="num" id="arqTotal">0,00</th></tr></tfoot></table></div>';
    echo '<div class="w5 cj-arq-side">';
    echo '<div><label for="arqSis">Efectivo según el sistema</label><input id="arqSis" type="text" readonly tabindex="-1"></div>';
    echo '<div><label for="arqRend">Efectivo a rendir <span class="req">*</span></label><input id="arqRend" type="text" inputmode="decimal" class="fe-num" autocomplete="off"></div>';
    echo '<div><label for="arqDif">Diferencia</label><input id="arqDif" type="text" readonly tabindex="-1"><span class="cj-dif" id="arqDifTxt">Ingresá el efectivo a rendir</span></div>';
    echo '<div><label for="arqObs">Observación</label><input id="arqObs" type="text" maxlength="250" autocomplete="off" placeholder="Motivo de la diferencia, si la hay"></div>';
    echo '<div><button type="button" class="btn ghost" id="arqUsar">Usar el total contado</button></div>';
    echo '</div>';
    echo '<div class="w12 cj-arq-aviso" id="arqAviso" hidden></div>';
    litoral_cli_sec_close();
    echo '</section>';
    echo <<<'JS'
<script>
window.LitArqueo = (function () {
  var DEN = [100, 200, 500, 1000, 2000, 10000, 20000], sis = 0, on = false, manual = false;
  function $(id) { return document.getElementById(id); }
  function money(n) { return (Number(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function num(s) {
    s = String(s || '').trim().replace(/[\s$]/g, '');
    if (s.indexOf(',') >= 0 || /^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '').replace(',', '.');
    return Number(s) || 0;
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function qty(el) { var n = parseInt(String(el.value || '').replace(/\D/g, ''), 10); return isNaN(n) ? 0 : n; }
  function r2(n) { return Math.round(n * 100) / 100; }
  function inputs() { return Array.prototype.slice.call(document.querySelectorAll('#arqTab .arq-q')); }
  function contado() {
    var t = 0, cant = 0;
    inputs().forEach(function (el) {
      var q = qty(el), d = Number(el.dataset.den);
      cant += q; t += q * d;
      el.closest('tr').querySelector('.arq-sub').textContent = money(q * d);
    });
    var m = num($('arqMon').value);
    $('arqMonSub').textContent = money(m);
    t = r2(t + m);
    $('arqCant').textContent = String(cant);
    $('arqTotal').textContent = money(t);
    return { total: t, hay: t > 0 };
  }
  function difer() {
    var c = contado(), txt = $('arqDifTxt'), vacio = $('arqRend').value.trim() === '';
    if (!on || vacio) {
      $('arqDif').value = ''; txt.className = 'cj-dif';
      txt.textContent = on ? 'Ingresá el efectivo a rendir' : 'Sin caja abierta';
      return;
    }
    var d = r2(num($('arqRend').value) - sis);
    $('arqDif').value = money(d);
    if (Math.abs(d) < 0.005) { txt.className = 'cj-dif is-ok'; txt.textContent = 'Sin diferencia'; }
    else if (d < 0) { txt.className = 'cj-dif is-bad'; txt.textContent = 'Faltante de $' + money(-d); }
    else { txt.className = 'cj-dif is-warn'; txt.textContent = 'Sobrante de $' + money(d); }
    if (c.hay && Math.abs(c.total - num($('arqRend').value)) > 0.005) {
      txt.textContent += ' · el contador suma $' + money(c.total) + ' (no coincide)';
    }
  }
  function aviso(tot) {
    var box = $('arqAviso'), p = [];
    if (on && tot) {
      if ((tot.cheq || 0) > 0.004) p.push('cheques $' + money(tot.cheq));
      if ((tot.otros || 0) > 0.004) p.push('transferencias $' + money(tot.otros));
    }
    box.hidden = !p.length;
    if (p.length) box.innerHTML = 'En la caja quedan <strong>' + esc(p.join(' y ')) + '</strong> que no se rinden en el cierre. '
      + 'Enviálos a la caja central desde <a href="dashboardLitoral.php?menu=cajas&item=caja-mov">Movimientos manuales</a> (Rendición de dinero) y se genera el comprobante.';
  }
  function limpiar() {
    inputs().forEach(function (el) { el.value = ''; });
    $('arqMon').value = ''; $('arqRend').value = ''; $('arqObs').value = ''; manual = false;
    difer();
  }
  // conservar: deshabilita el panel sin borrar lo que el cajero ya contó (Actualizar vuelve a habilitarlo).
  function set(s, activo, tot, conservar) {
    sis = Number(s) || 0; on = !!activo;
    $('arqSis').value = on ? money(sis) : '';
    Array.prototype.slice.call(document.querySelectorAll('#fichaArq input, #fichaArq button')).forEach(function (el) {
      if (el.id !== 'arqSis' && el.id !== 'arqDif') el.disabled = !on;
    });
    if (!on && !conservar) limpiar();
    aviso(tot); difer();
  }
  function valores() {
    var c = contado(), o = { ok: false, error: '', rendido: null, billetes: {}, monedas: num($('arqMon').value), obs: $('arqObs').value.trim(), contado: c.total, dif: 0 };
    inputs().forEach(function (el) { o.billetes[el.dataset.den] = qty(el); });
    if ($('arqRend').value.trim() === '') { o.error = 'Ingresá el efectivo a rendir (si la caja quedó sin efectivo, poné 0).'; return o; }
    o.rendido = num($('arqRend').value);
    if (o.rendido < 0) { o.error = 'El efectivo a rendir no puede ser negativo.'; return o; }
    if (c.hay && Math.abs(c.total - o.rendido) > 0.005) {
      o.error = 'El arqueo suma $' + money(c.total) + ' y el efectivo a rendir es $' + money(o.rendido) + ': tienen que coincidir (o dejá el contador vacío).'; return o;
    }
    o.dif = r2(o.rendido - sis); o.ok = true; return o;
  }
  function desdeContador() {
    var c = contado();
    if (!manual) $('arqRend').value = c.hay ? money(c.total) : '';
    difer();
  }
  inputs().concat([$('arqMon')]).forEach(function (el, i, all) {
    el.addEventListener('input', function () {
      if (el.classList.contains('arq-q')) el.value = el.value.replace(/\D/g, '');
      desdeContador();
    });
    el.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); var n = all[i + 1]; if (n) { n.focus(); n.select(); } else $('arqRend').focus(); }
    });
    el.addEventListener('focus', function () { el.select(); });
  });
  $('arqRend').addEventListener('input', function () { manual = $('arqRend').value.trim() !== ''; difer(); });
  $('arqUsar').addEventListener('click', function () { manual = false; desdeContador(); });
  return { set: set, valores: valores, limpiar: limpiar, money: money, num: num };
})();
</script>
JS;
}

/** Abre el PDF en la pestaña reservada antes de la llamada (así el navegador no la bloquea). */
function litoral_cjr_js_pdf()
{
    echo <<<'JS'
<script>
window.LitPdf = {
  reservar: function () { var w = null; try { w = window.open('', '_blank'); } catch (e) { w = null; } return w; },
  mostrar: function (w, url) { if (!url) { if (w) w.close(); return; } if (w) w.location = url; else window.open(url, '_blank'); },
  url: function (base, id, reimp) { return base + 'pdf&id=' + id + (reimp ? '&reimp=1' : ''); }
};
</script>
JS;
}

function litoral_sim_caja_comprobantes()
{
    $hoy = date('Y-m-d');
    $ini = date('Y-m-d', strtotime('-30 days'));
    echo '<div class="cli-abm lit-inf">';
    echo '<p class="abm-hint">Comprobantes de <strong>cierre de caja</strong> (con la rendición del efectivo y la diferencia) y de <strong>movimientos</strong> (gastos, retiros y rendiciones a otra caja). '
        . 'Cada uno queda guardado tal como se emitió: <strong>Reimprimir</strong> abre el mismo PDF marcado como reimpresión y suma una al contador.</p>';
    echo '<section class="abm-ficha no-print" id="infFiltro">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w3"><label for="fTipo">Tipo</label><select id="fTipo"><option value="">Todos</option><option value="CIE">Cierres de caja</option><option value="MOV">Movimientos</option></select></div>';
    echo '<div class="w3"><label for="fCaja">Caja</label><select id="fCaja"></select></div>';
    echo '<div class="w3"><label for="fDes">Desde</label><input id="fDes" type="date" value="' . $ini . '"></div>';
    echo '<div class="w3"><label for="fHas">Hasta</label><input id="fHas" type="date" value="' . $hoy . '"></div>';
    litoral_cli_sec_close();
    echo '<div id="infErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions"><button type="button" class="btn" id="btnVer">Buscar</button></div>';
    echo '</section>';
    echo '<article class="coscal-rpt lit-rpt cj-comp"><div class="coscal-rpt-body" id="compTab"></div></article>';
    echo '</div>';
    litoral_cj_js_head('caja-comprobantes');
    litoral_cjr_js_pdf();
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_CJ;
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function money(n) { return (Number(n) || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function td(n) { return '<td class="num">' + (Number(n) ? money(n) : '—') + '</td>'; }
  function difTxt(d) {
    if (d === null || d === undefined) return '<td class="num">—</td>';
    if (Math.abs(d) < 0.005) return '<td class="num"><span class="cj-dif is-ok">Sin dif.</span></td>';
    return '<td class="num"><span class="cj-dif ' + (d < 0 ? 'is-bad' : 'is-warn') + '">' + (d < 0 ? 'Faltante ' : 'Sobrante ') + money(Math.abs(d)) + '</span></td>';
  }
  function pintar(rows) {
    var h = '<table class="coscal-rpt-table"><thead><tr><th>Comprobante</th><th>Fecha</th><th>Caja</th><th>Recibe</th><th>Usuario</th>'
      + '<th class="num">Efectivo</th><th class="num">Cheques</th><th class="num">Transf.</th><th class="num">Diferencia</th><th class="num">Reimp.</th><th></th></tr></thead><tbody>';
    if (!rows.length) h += '<tr><td colspan="11">No hay comprobantes para ese filtro.</td></tr>';
    rows.forEach(function (r) {
      var nro = r.tipo + '-' + ('0000000' + r.nro).slice(-7);
      h += '<tr><td><strong>' + esc(nro) + '</strong> <small>' + (r.tipo === 'CIE' ? 'Cierre' : 'Movimiento') + '</small></td><td>' + esc(r.fecha) + '</td>'
        + '<td>' + esc(r.caja) + (r.num ? ' Nº ' + r.num : '') + '</td><td>' + esc(r.destino || '—') + '</td><td>' + esc(r.usuario) + '</td>'
        + td(r.efe) + td(r.cheq) + td(r.otros) + difTxt(r.dif) + '<td class="num">' + r.reimp + '</td>'
        + '<td><button type="button" class="btn secondary" data-id="' + r.id + '">Reimprimir</button></td></tr>';
    });
    $('compTab').innerHTML = h + '</tbody></table>';
  }
  function filtro() {
    return 'tipo=' + encodeURIComponent($('fTipo').value) + '&caja=' + encodeURIComponent($('fCaja').value)
      + '&desde=' + encodeURIComponent($('fDes').value) + '&hasta=' + encodeURIComponent($('fHas').value);
  }
  function buscar() {
    var e = $('infErr'); e.hidden = true;
    fetch(C.base + 'listar&' + filtro(), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { e.innerHTML = '<strong>No se pudo consultar</strong><ul><li>' + esc(d.error || 'Error.') + '</li></ul>'; e.hidden = false; return; }
      pintar(d.rows);
    }, function () { e.innerHTML = '<strong>No se pudo consultar</strong><ul><li>Error de conexión.</li></ul>'; e.hidden = false; });
  }
  $('compTab').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-id]');
    if (!b) return;
    window.open(window.LitPdf.url(C.base, b.dataset.id, true), '_blank');
    setTimeout(buscar, 1500);
  });
  $('btnVer').addEventListener('click', buscar);
  fetch(C.base + 'datos', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
    if (d.ok) {
      $('fCaja').innerHTML = '<option value="">Todas</option>' + d.cajas.map(function (n) { return '<option>' + esc(n) + '</option>'; }).join('');
      if (d.propia) $('fCaja').value = d.propia;
    }
    buscar();
  });
})();
</script>
JS;
}
