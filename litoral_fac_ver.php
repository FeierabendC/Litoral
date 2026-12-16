<?php
require_once __DIR__ . '/litoral_db.php';
require_once __DIR__ . '/litoral_pago.php';

function litoral_fv_num_sql()
{
    return "RTRIM(c.tal_Cod) + ' ' + RIGHT('00000' + RTRIM(ISNULL(NULLIF(NULLIF(RTRIM(t.pvta_fe), ''), '0000'), c.tal_PVta)), 5) + '-' + RTRIM(c.tal_Nro)";
}

function litoral_fv_lista(PDO $pdo, array $f)
{
    $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['desde'] ?? '')) ? $f['desde'] : date('Y-m-d', strtotime('-30 days'));
    $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['hasta'] ?? '')) ? $f['hasta'] : date('Y-m-d');
    $sql = 'SELECT TOP 501 c.id, c.fecha, ' . litoral_fv_num_sql() . ' AS nro, c.cli_cod, RTRIM(ISNULL(c.cli_razsoc, \'\')) AS cli,
            c.total, c.efectivo, c.ctacte, RTRIM(ISNULL(c.CAE, \'\')) AS cae, c.CAE_Vto, RTRIM(ISNULL(c.usuario, \'\')) AS usuario, c.anulado,
            CASE WHEN RTRIM(ISNULL(t.tal_Signo, \'\')) = \'+\' THEN 1 ELSE 0 END AS es_nc, CASE WHEN RTRIM(c.tal_Cod) = \'' . LITORAL_REM_TAL . '\' THEN 1 ELSE 0 END AS es_rem, ISNULL(c.facturado, 0) AS facturado, RTRIM(ISNULL(c.tal_cod_anu, \'\')) AS tal_anu, RTRIM(ISNULL(c.nro_anu, \'\')) AS nro_anu,
            CASE WHEN EXISTS (SELECT 1 FROM VentasCab o WHERE RTRIM(o.tal_Cod) = RTRIM(c.tal_cod_anu) AND RTRIM(o.tal_PVta) + RTRIM(o.tal_Nro) = RTRIM(c.nro_anu)
                AND o.cli_cod = c.cli_cod AND ISNULL(o.anulado, 0) = 1) THEN 1 ELSE 0 END AS orig_anu
        FROM VentasCab c
        LEFT JOIN Talonarios t ON t.suc_cod = c.suc_cod AND RTRIM(t.tal_Cod) = RTRIM(c.tal_Cod)
        WHERE c.fecha >= ? AND c.fecha < DATEADD(day, 1, CAST(? AS date))';
    $args = [$desde, $hasta];
    $tal = trim((string)($f['tal'] ?? ''));
    if ($tal !== '') {
        $sql .= ' AND RTRIM(c.tal_Cod) = ?';
        $args[] = $tal;
    }
    $cli = trim((string)($f['cli'] ?? ''));
    if ($cli !== '') {
        if (ctype_digit($cli)) {
            $sql .= ' AND c.cli_cod = ?';
            $args[] = (int)$cli;
        } else {
            $sql .= ' AND c.cli_razsoc LIKE ?';
            $args[] = '%' . $cli . '%';
        }
    }
    $nro = preg_replace('/\D+/', '', (string)($f['nro'] ?? ''));
    if ($nro !== '') {
        $sql .= ' AND CAST(c.tal_Nro AS bigint) = ?';
        $args[] = (int)$nro;
    }
    $st = $pdo->prepare($sql . ' ORDER BY c.fecha DESC, c.id DESC');
    $st->execute($args);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = [
            'id' => (int)$r['id'],
            'fecha' => substr((string)$r['fecha'], 0, 10),
            'nro' => litoral_tab_str($r['nro']),
            'cliCod' => litoral_cli_id($r['cli_cod']),
            'cli' => litoral_tab_str($r['cli']),
            'total' => (float)$r['total'],
            'efectivo' => (float)$r['efectivo'],
            'ctacte' => (float)$r['ctacte'],
            'cae' => litoral_tab_str($r['cae']),
            'usuario' => litoral_tab_str($r['usuario']),
            'anulado' => (int)$r['anulado'] === 1,
            'nc' => (int)$r['es_nc'] === 1,
            'anu' => litoral_fv_anu($r['tal_anu'], $r['nro_anu']),
            'origAnu' => (int)$r['orig_anu'] === 1,
            'rem' => (int)$r['es_rem'] === 1,
            'facturado' => (int)$r['facturado'] === 1,
        ];
    }
    $mas = count($rows) > 500;
    return ['rows' => array_slice($rows, 0, 500), 'mas' => $mas, 'desde' => $desde, 'hasta' => $hasta];
}

/** Comprobante que acredita una NC (tal_cod_anu + nro_anu = PV 4 + número 8), legible. */
function litoral_fv_anu($tal, $nro)
{
    $tal = litoral_tab_str($tal);
    $nro = preg_replace('/\D+/', '', (string)$nro);
    if ($tal === '' || strlen($nro) < 12) {
        return '';
    }
    return $tal . ' ' . substr($nro, 0, 4) . '-' . substr($nro, 4, 8);
}

function litoral_fv_ficha(PDO $pdo, $id)
{
    $st = $pdo->prepare('SELECT c.*, ' . litoral_fv_num_sql() . ' AS nro, RTRIM(ISNULL(t.tal_Signo, \'\')) AS signo, RTRIM(ISNULL(t.tal_Desc, \'\')) AS tal_des, RTRIM(ISNULL(v.ven_Desc, \'\')) AS ven_nom, RTRIM(ISNULL(s.siv_Desc, \'\')) AS iva_nom
        FROM VentasCab c
        LEFT JOIN Talonarios t ON t.suc_cod = c.suc_cod AND RTRIM(t.tal_Cod) = RTRIM(c.tal_Cod)
        LEFT JOIN vendedor v ON v.ven_Cod = c.ven_cod
        LEFT JOIN SitIVA s ON CAST(s.siv_Cod AS varchar(5)) = RTRIM(c.clisiv_cod)
        WHERE c.id = ?');
    $st->execute([(int)$id]);
    $c = $st->fetch();
    $st->closeCursor();
    if (!$c) {
        throw new DomainException('La factura no existe.');
    }
    $st = $pdo->prepare('SELECT RTRIM(art_cod) AS cod, RTRIM(ISNULL(art_des, \'\')) AS des, cant, RTRIM(ISNULL(umed, \'\')) AS umed, punit, total,
            tasa_iva, imp_iva, p_descu, i_descu, RTRIM(ISNULL(desc_extra, \'\')) AS extra
        FROM VentasDet WHERE id_ped = ? ORDER BY id');
    $st->execute([(int)$id]);
    $det = [];
    foreach ($st->fetchAll() as $d) {
        $det[] = [
            'cod' => litoral_tab_str($d['cod']), 'des' => litoral_tab_str($d['des']), 'cant' => (float)$d['cant'], 'umed' => litoral_tab_str($d['umed']),
            'punit' => (float)$d['punit'], 'total' => (float)$d['total'], 'tasa' => (float)$d['tasa_iva'], 'iva' => (float)$d['imp_iva'],
            'pdesc' => (float)$d['p_descu'], 'idesc' => (float)$d['i_descu'], 'kit' => litoral_tab_str($d['extra']) === 'kitcab' || (litoral_tab_str($d['extra']) === 'kit' && (float)$d['total'] != 0),
            'comp' => litoral_tab_str($d['extra']) === 'kit' && (float)$d['total'] == 0,
            'extra' => in_array(litoral_tab_str($d['extra']), ['kit', 'kitcab'], true) ? '' : litoral_tab_str($d['extra']),
        ];
    }
    $st = $pdo->prepare('SELECT FVto, IDebe, ISaldo FROM ctacte WHERE id_fact = ? AND RTRIM(cccvttal_Cod) = RTRIM(?)');
    $st->execute([(int)$id, (string)$c['tal_Cod']]);
    $cc = $st->fetch();
    $st->closeCursor();
    $esRem = litoral_tab_str($c['tal_Cod']) === LITORAL_REM_TAL;
    $st = $pdo->prepare('SELECT ' . litoral_fv_num_sql() . ' AS nro, c.id
        FROM lit_rel_rem_fac r
        JOIN VentasCab c ON c.id = r.' . ($esRem ? 'id_fac' : 'id_rem') . '
        LEFT JOIN Talonarios t ON t.suc_cod = c.suc_cod AND RTRIM(t.tal_Cod) = RTRIM(c.tal_Cod)
        WHERE r.' . ($esRem ? 'id_rem' : 'id_fac') . ' = ? ORDER BY c.id');
    $st->execute([(int)$id]);
    $rel = [];
    foreach ($st->fetchAll() as $r) {
        $rel[] = ['id' => (int)$r['id'], 'nro' => litoral_tab_str($r['nro'])];
    }
    // Números de serie: los que movió este comprobante (y, si es factura de remitos, los de esos remitos), repartidos por renglón
    // (también a los componentes de un kit).
    $series = litoral_serie_de_ref($pdo, 'VTA', $esRem ? [(int)$id] : array_merge([(int)$id], array_column($rel, 'id')));
    foreach ($det as &$d) {
        if (!empty($series[$d['cod']])) {
            $d['series'] = array_splice($series[$d['cod']], 0, max(1, (int)round($d['cant'])));
        }
    }
    unset($d);
    $ccVto = $cc && $cc['FVto'] ? substr((string)$cc['FVto'], 0, 10) : '';
    $pagos = $esRem ? [] : litoral_pago_detalle($pdo, $c, $ccVto);
    return [
        'pagos' => $pagos,
        'condicion' => litoral_pago_condicion($pagos),
        'id' => (int)$c['id'],
        'nro' => litoral_tab_str($c['nro']),
        'letra' => litoral_tab_str($c['tal_Letra']),
        'fecha' => substr((string)$c['fecha'], 0, 10),
        'hora' => $c['hora'] ? substr((string)$c['hora'], 11, 5) : '',
        'cliCod' => litoral_cli_id($c['cli_cod']),
        'cli' => litoral_tab_str($c['cli_razsoc']),
        'cuit' => litoral_tab_str($c['cli_cuit']),
        'iva' => litoral_tab_str($c['iva_nom']),
        'direc' => litoral_tab_str($c['cli_direc']),
        'ven' => litoral_cli_id($c['ven_cod']) . ($c['ven_nom'] !== '' ? ' · ' . litoral_tab_str($c['ven_nom']) : ''),
        'lista' => (int)$c['lista'],
        'subtotal' => (float)$c['subtotal'],
        'subtotal1' => (float)$c['subtotal1'],
        'exento' => (float)$c['exento'],
        'iva21' => (float)$c['iva'],
        'iva105' => (float)$c['iva1'],
        'pdesc' => (float)$c['pdescuento'],
        'desc' => (float)$c['descuento'],
        'percDgr' => (float)$c['perc_dgr'],
        'percMun' => (float)$c['perc_mun'],
        'total' => (float)$c['total'],
        'efectivo' => (float)$c['efectivo'],
        'ctacte' => (float)$c['ctacte'],
        'ccVto' => $cc && $cc['FVto'] ? substr((string)$cc['FVto'], 0, 10) : '',
        'ccSaldo' => $cc ? (float)$cc['ISaldo'] : null,
        'cae' => litoral_tab_str($c['CAE']),
        'caeVto' => $c['CAE_Vto'] ? substr((string)$c['CAE_Vto'], 0, 10) : '',
        'usuario' => litoral_tab_str($c['usuario']),
        'anulado' => (int)$c['anulado'] === 1,
        'nc' => $c['signo'] === '+',
        'talDes' => litoral_tab_str($c['tal_des']),
        'anu' => litoral_fv_anu($c['tal_cod_anu'], $c['nro_anu']),
        'rem' => $esRem,
        'facturado' => (int)$c['facturado'] === 1,
        'rel' => $rel,
        'det' => $det,
    ];
}

function litoral_fv_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    try {
        if ($ajax === 'lista') {
            litoral_json(['ok' => true] + litoral_fv_lista($pdo, $_GET));
        }
        if ($ajax === 'ficha') {
            litoral_json(['ok' => true, 'fac' => litoral_fp_datos($pdo, (int)($_GET['id'] ?? 0))]);
        }
        if ($ajax === 'ticket-pos') {
            litoral_json(['ok' => true, 'ticket' => litoral_fp_ticket_pos($pdo, (int)($_GET['id'] ?? 0))]);
        }
        if ($ajax === 'pdf') {
            litoral_fp_enviar_pdf($pdo, (int)($_GET['id'] ?? 0));
        }
        if ($ajax === 'mail' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $r = litoral_fp_mail($pdo, (int)($_POST['id'] ?? 0), (string)($_POST['email'] ?? ''), (string)($_POST['guardar'] ?? '') === '1');
            litoral_json(['ok' => true] + $r);
        }
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e, 'Error leyendo la base: ')]);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_fac_ver()
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    $tals = $pdo->query("SELECT DISTINCT RTRIM(tal_Cod) AS cod FROM Talonarios WHERE CAST(cod_tipo_afip AS int) > 0 OR RTRIM(tal_Cod) IN ('"
        . implode("','", array_merge(LITORAL_FE_INTERNOS, LITORAL_NC_INTERNOS, [LITORAL_REM_TAL])) . "') ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);

    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Facturas grabadas desde Emitir factura electrónica (y las que haya del Visual en esta base). Click en una fila para ver el detalle.</p>';
    echo '<section class="abm-ficha">';
    litoral_cli_sec_open('Filtro');
    echo '<div class="w2"><label for="vDesde">Desde</label><input id="vDesde" type="date" value="' . date('Y-m-d', strtotime('-30 days')) . '"></div>';
    echo '<div class="w2"><label for="vHasta">Hasta</label><input id="vHasta" type="date" value="' . date('Y-m-d') . '"></div>';
    echo '<div class="w2"><label for="vTal">Comprobante</label><select id="vTal"><option value="">Todos</option>';
    foreach ($tals as $t) {
        echo '<option value="' . coscal_h($t) . '">' . coscal_h($t) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="w3"><label for="vCli">Cliente</label><input id="vCli" type="text" maxlength="50" placeholder="Código o nombre" autocomplete="off"></div>';
    echo '<div class="w2"><label for="vNro">Número</label><input id="vNro" type="text" maxlength="8" data-pad="8" inputmode="numeric" placeholder="Ej. 3" autocomplete="off"></div>';
    echo '<div class="w1 chk-end"><button type="button" class="btn" id="btnBuscar">Buscar</button></div>';
    litoral_cli_sec_close();

    litoral_cli_sec_open('Facturas');
    echo '<div class="w12"><div class="cat-scroll fv-scroll"><table class="cat-det fe-det" id="tblFv"><thead><tr>';
    echo '<th>Fecha</th><th>Comprobante</th><th>Cliente</th><th>Total</th><th>Efectivo</th><th>Cta. cte.</th><th>CAE</th><th>Usuario</th>';
    echo '</tr></thead><tbody></tbody><tfoot></tfoot></table></div></div>';
    echo '<p class="abm-hint w12" id="vResumen"></p>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha" id="fvFicha" hidden>';
    litoral_cli_sec_open('Factura', 'fvCab');
    echo '<div class="w12" id="fvCabBody"></div>';
    echo '<div class="w12 form-actions fv-acc"><button type="button" class="btn" id="btnFvTicket" hidden>Ticket comandera</button><button type="button" class="btn" id="btnFvPdf">Imprimir</button>'
        . '<button type="button" class="btn secondary" id="btnFvMail">Enviar por correo</button></div>';
    echo '<div class="w12 cli-grid fv-mail" id="fvMail" hidden>';
    echo '<div class="w4"><label for="fvEmail">Correo del cliente</label><input id="fvEmail" type="text" inputmode="email" maxlength="100" autocomplete="off" placeholder="cliente@correo.com"></div>';
    echo '<div class="w4 chk-end"><label class="check"><input type="checkbox" id="fvGuardar"> Guardar en la ficha del cliente</label></div>';
    echo '<div class="w4 chk-end form-actions"><button type="button" class="btn" id="btnFvEnviar">Enviar</button>'
        . '<button type="button" class="btn ghost" id="btnFvMailCan">Cancelar</button></div>';
    echo '<p class="abm-hint w12" id="fvMailHint"></p>';
    echo '</div>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Detalle');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det fe-det kit-grid" id="tblFvDet"><thead><tr>';
    echo '<th>Código</th><th>Descripción</th><th>Cant.</th><th>U.M.</th><th>P. unit.</th><th>Desc. %</th><th>Descuento</th><th>Total</th>';
    echo '</tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Totales y cobro');
    echo '<div class="w12"><div class="fe-tot" id="fvTot"></div></div>';
    litoral_cli_sec_close();
    echo '</section></div>';

    echo '<script src="litoral_cmd.js?v=1"></script>';
    echo <<<'JS'
<script>
(function () {
  var BASE = 'dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=';
  function el(id) { return document.getElementById(id); }
  function val(id) { return String(el(id).value || '').trim(); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function money(n) { return Number(n || 0).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function fec(s) { return s ? s.split('-').reverse().join('/') : ''; }
  function corto(n) { return String(Math.round(n * 100) / 100).replace('.', ','); }
  var selId = 0, fac = null;

  function buscar() {
    var q = 'desde=' + encodeURIComponent(val('vDesde')) + '&hasta=' + encodeURIComponent(val('vHasta'))
      + '&tal=' + encodeURIComponent(val('vTal')) + '&cli=' + encodeURIComponent(val('vCli')) + '&nro=' + encodeURIComponent(val('vNro'));
    el('btnBuscar').disabled = true;
    fetch(BASE + 'lista&' + q, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      var tb = el('tblFv').querySelector('tbody');
      if (!d.ok) { tb.innerHTML = '<tr><td colspan="8">' + esc(d.error) + '</td></tr>'; return; }
      var tot = 0, efe = 0, cta = 0, n = 0;
      tb.innerHTML = d.rows.map(function (r) {
        var sg = r.nc ? -1 : 1;
        if (!r.anulado && !r.rem && !(r.nc && r.origAnu)) { tot += sg * r.total; efe += sg * r.efectivo; cta += sg * r.ctacte; n++; }
        return '<tr data-id="' + r.id + '"' + (r.id === selId ? ' class="is-sel"' : '') + (r.anulado ? ' style="opacity:.55"' : '') + '><td>' + fec(r.fecha) + '</td><td>' + esc(r.nro)
          + (r.anulado ? ' <span class="fe-tag">anulada</span>' : '') + (r.nc ? ' <span class="fe-tag">acredita ' + esc(r.anu || '?') + '</span>' : '') + (r.rem ? ' <span class="fe-tag fe-tag-rem">' + (r.facturado ? 'remito facturado' : 'remito sin facturar') + '</span>' : '') + '</td><td>' + esc(r.cliCod + ' · ' + r.cli) + '</td><td><strong>' + money(r.total)
          + '</strong></td><td>' + (r.efectivo ? money(r.efectivo) : '') + '</td><td>' + (r.ctacte ? money(r.ctacte) : '') + '</td><td>'
          + (r.cae ? esc(r.cae) : '<span class="fe-tag">sin CAE</span>') + '</td><td>' + esc(r.usuario) + '</td></tr>';
      }).join('') || '<tr><td colspan="8">No hay facturas con ese filtro.</td></tr>';
      el('tblFv').querySelector('tfoot').innerHTML = d.rows.length
        ? '<tr><td colspan="3"><strong>' + n + ' factura(s)</strong></td><td><strong>' + money(tot) + '</strong></td><td>' + money(efe) + '</td><td>' + money(cta) + '</td><td colspan="2"></td></tr>' : '';
      el('vResumen').textContent = 'Del ' + fec(d.desde) + ' al ' + fec(d.hasta) + (d.mas ? ' · se muestran las 500 más recientes, acotá el filtro.' : '') + ' Las anuladas y los remitos no suman; las notas de crédito restan.';
    }).catch(function () {
      el('tblFv').querySelector('tbody').innerHTML = '<tr><td colspan="8">Error de conexión.</td></tr>';
    }).finally(function () { el('btnBuscar').disabled = false; });
  }

  function ver(id) {
    selId = id;
    document.querySelectorAll('#tblFv tbody tr').forEach(function (tr) { tr.classList.toggle('is-sel', Number(tr.getAttribute('data-id')) === id); });
    fetch(BASE + 'ficha&id=' + id, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { window.alert(d.error); return; }
      var f = d.fac;
      var ped = /^PED\b/.test(f.nro);
      el('btnFvTicket').hidden = !ped;
      el('btnFvPdf').textContent = ped ? 'PDF A4' : 'Imprimir';
      el('btnFvPdf').classList.toggle('secondary', ped);
      el('fvCab').querySelector('legend').textContent = (f.nc ? (f.talDes || 'Nota de crédito') : f.rem ? 'Remito' : ped ? 'Pedido' : 'Factura') + ' ' + f.nro + (f.nc && f.anu ? ' · acredita ' + f.anu : '') + (f.anulado ? ' · ANULADA' : '');
      var rel = f.rel.map(function (x) { return x.nro; }).join(', ');
      if (f.rem) rel = rel ? 'Facturado en ' + rel : (f.facturado ? 'Facturado' : 'Pendiente de facturar');
      else if (rel) rel = 'Incluye ' + rel;
      var dato = function (l, v, w) { return '<div class="' + (w || 'w3') + '"><span class="mini-lbl">' + esc(l) + '</span><div class="fv-dato">' + (v === '' || v == null ? '—' : esc(v)) + '</div></div>'; };
      el('fvCabBody').innerHTML = '<div class="cli-grid">'
        + dato('Fecha', fec(f.fecha) + (f.hora ? ' ' + f.hora : ''), 'w2') + dato('Cliente', f.cliCod + ' · ' + f.cli, 'w4') + dato('CUIT / Doc.', f.cuit, 'w2')
        + dato('Condición IVA', f.iva, 'w2') + dato('Lista', String(f.lista), 'w2')
        + dato('Vendedor', f.ven, 'w3') + dato('CAE', f.cae || 'sin CAE', 'w3') + dato('Vto. CAE', fec(f.caeVto), 'w2') + dato('Usuario', f.usuario, 'w2') + dato('Dirección', f.direc, 'w2')
        + (rel ? dato(f.rem ? 'Factura' : 'Remitos', rel, 'w6') : '')
        + '</div>';
      el('tblFvDet').querySelector('tbody').innerHTML = f.det.map(function (r) {
        if (r.comp) return '<tr class="fv-comp"><td></td><td>· ' + esc(r.cod) + ' ' + esc(r.des) + '</td><td>' + corto(r.cant) + '</td><td>' + esc(r.umed) + '</td><td colspan="4"></td></tr>';
        return '<tr><td>' + esc(r.cod) + '</td><td>' + esc(r.des) + (r.kit ? ' <span class="fe-tag">Kit</span>' : '') + (r.extra ? '<div class="fe-extra">' + esc(r.extra) + '</div>' : '') + (r.series && r.series.length ? '<div class="ser-txt-ren">S/N: ' + esc(r.series.join(', ')) + '</div>' : '') + '</td><td>' + corto(r.cant) + '</td><td>' + esc(r.umed)
          + '</td><td>' + money(r.punit) + '</td><td>' + (r.pdesc ? corto(r.pdesc) : '') + '</td><td>' + (r.idesc ? money(r.idesc) : '') + '</td><td><strong>' + money(r.total) + '</strong></td></tr>';
      }).join('') || '<tr><td colspan="8">Sin renglones.</td></tr>';
      var h = '';
      if (f.letra === 'C') {
        h += '<p class="fe-tot-note">Factura C: el IVA no se discrimina.</p>';
      } else {
        if (f.subtotal) h += '<div><span>Neto 21%</span><strong>' + money(f.subtotal) + '</strong></div><div><span>IVA 21%</span><strong>' + money(f.iva21) + '</strong></div>';
        if (f.subtotal1) h += '<div><span>Neto 10,5%</span><strong>' + money(f.subtotal1) + '</strong></div><div><span>IVA 10,5%</span><strong>' + money(f.iva105) + '</strong></div>';
        if (f.exento) h += '<div><span>Exento</span><strong>' + money(f.exento) + '</strong></div>';
      }
      if (f.desc) h += '<div><span>Dto. general ' + corto(f.pdesc) + '%</span><strong>' + money(f.desc) + '</strong></div>';
      if (f.percDgr) h += '<div class="fe-perc"><span>Percepción IIBB</span><strong>' + money(f.percDgr) + '</strong></div>';
      if (f.percMun) h += '<div class="fe-perc"><span>Percepción municipal</span><strong>' + money(f.percMun) + '</strong></div>';
      (f.pagos || []).forEach(function (p) { h += '<div><span>' + esc(p.nom) + '</span><strong>' + money(p.imp) + '</strong></div>'; });
      if (f.ccSaldo !== null && f.ctacte) h += '<div><span>Saldo pendiente</span><strong>' + money(f.ccSaldo) + '</strong></div>';
      h += '<div class="fe-tot-big"><span>Total</span><strong>$ ' + money(f.total) + '</strong></div>';
      el('fvTot').innerHTML = h;
      fac = f;
      el('fvMail').hidden = true;
      el('btnFvMail').disabled = !f.cae && f.afip > 0;
      el('btnFvMail').title = f.cae ? '' : 'Sin CAE no se envía';
      el('fvFicha').hidden = false;
      el('fvFicha').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () { window.alert('No se pudo leer la factura.'); });
  }

  el('tblFv').addEventListener('click', function (e) {
    var tr = e.target.closest('tbody tr[data-id]');
    if (tr) ver(Number(tr.getAttribute('data-id')));
  });
  el('btnFvTicket').addEventListener('click', function () { if (fac) LitCmd.imprimir(fac.id); });
  el('btnFvPdf').addEventListener('click', function () {
    if (fac) window.open(BASE + 'pdf&id=' + fac.id, '_blank');
  });
  el('btnFvMail').addEventListener('click', function () {
    if (!fac || this.disabled) return;
    el('fvEmail').value = fac.email || '';
    el('fvGuardar').checked = !fac.email;
    el('fvMailHint').textContent = fac.email ? 'Correo cargado en la ficha del cliente. Podés cambiarlo para este envío.'
      : 'El cliente no tiene correo cargado.';
    el('fvMail').hidden = false;
    el('fvEmail').focus();
  });
  el('btnFvMailCan').addEventListener('click', function () { el('fvMail').hidden = true; });
  function enviar() {
    var b = el('btnFvEnviar'), mail = val('fvEmail');
    if (!fac || b.disabled) return;
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(mail)) { window.alert('Escribí un correo válido.'); el('fvEmail').focus(); return; }
    var body = new URLSearchParams({ id: fac.id, email: mail, guardar: el('fvGuardar').checked ? '1' : '0' });
    b.disabled = true;
    b.textContent = 'Enviando…';
    fetch(BASE + 'mail', { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { el('fvMailHint').textContent = d.error; return; }
      if (d.guardado) fac.email = d.email;
      el('fvMailHint').textContent = 'Enviada a ' + d.email + (d.guardado ? ' · correo guardado en la ficha del cliente' : '') + '.';
    }).catch(function () {
      el('fvMailHint').textContent = 'Error de conexión.';
    }).finally(function () { b.disabled = false; b.textContent = 'Enviar'; });
  }
  el('btnFvEnviar').addEventListener('click', enviar);
  el('fvEmail').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); enviar(); } });
  el('btnBuscar').addEventListener('click', buscar);
  ['vCli', 'vNro'].forEach(function (id) {
    el(id).addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); buscar(); } });
  });
  ['vDesde', 'vHasta', 'vTal'].forEach(function (id) { el(id).addEventListener('change', buscar); });
  buscar();
  var abrir = Number(new URLSearchParams(location.search).get('id') || 0);
  if (abrir > 0) ver(abrir);
})();
</script>
JS;
}
