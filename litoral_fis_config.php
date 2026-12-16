<?php
// Configuración › Impresoras fiscales: las dos impresoras (Hasar en red, Epson USB), cada una con sus talonarios,
// y qué impresora usa el puesto de cada usuario. Emitir factura fiscal no elige: solo verifica que detecta la asignada.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}
require_once __DIR__ . '/litoral_fis.php';

function litoral_fis_cfg_imp_grabar(PDO $pdo, array $v)
{
    $imp = litoral_fis_impresoras($pdo)[(int)($v['id'] ?? 0)] ?? null;
    if (!$imp) {
        throw new DomainException('Elegí la impresora.');
    }
    $nombre = trim((string)($v['nombre'] ?? ''));
    $dir = $imp['conexion'] === 'RED' ? trim((string)($v['direccion'] ?? '')) : 'USB';
    $pv = (int)($v['pv'] ?? 0);
    $activa = !empty($v['activa']);
    if ($nombre === '') {
        throw new DomainException('Poné un nombre a la impresora.');
    }
    if ($imp['conexion'] === 'RED' && !preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/i', $dir)) {
        throw new DomainException('La dirección de red es la IP de la impresora (ej. 192.168.10.55).');
    }
    if ($pv < 1 || $pv > 9999) {
        throw new DomainException('El punto de venta va de 1 a 9999 (el que tiene cargado la impresora).');
    }
    $otra = $pdo->prepare("SELECT TOP 1 RTRIM(tal_Cod) FROM Talonarios WHERE suc_cod = ? AND tal_PVta = ? AND RTRIM(tal_Cod) NOT IN ('" . implode("','", $imp['tals']) . "')
        AND (RTRIM(tal_Cod) LIKE '[A-Z][FN][ABC]' OR CAST(cod_tipo_afip AS int) > 0)");
    $otra->execute([LITORAL_FE_SUC, str_pad((string)$pv, 4, '0', STR_PAD_LEFT)]);
    if ($c = $otra->fetchColumn()) {
        throw new DomainException('El punto de venta ' . str_pad((string)$pv, 4, '0', STR_PAD_LEFT) . ' ya lo usa el talonario ' . $c . '.');
    }
    if (!$activa) {
        $n = $pdo->prepare('SELECT COUNT(*) FROM lit_fis_puesto WHERE activo = 1 AND imp_principal = ?');
        $n->execute([$imp['id']]);
        if ((int)$n->fetchColumn() > 0) {
            throw new DomainException('Hay puestos que facturan con esta impresora: cambiales la impresora antes de desactivarla.');
        }
    }
    $usados = $pdo->prepare("SELECT COUNT(*) FROM VentasCab WHERE suc_cod = ? AND RTRIM(tal_Cod) IN ('" . implode("','", $imp['tals']) . "')");
    $usados->execute([LITORAL_FE_SUC]);
    if ($pv !== $imp['pv'] && (int)$usados->fetchColumn() > 0) {
        throw new DomainException('Los talonarios de esta impresora ya tienen comprobantes con el PV ' . str_pad((string)$imp['pv'], 4, '0', STR_PAD_LEFT)
            . ': no se puede cambiar el punto de venta.');
    }
    $pvTxt = str_pad((string)$pv, 4, '0', STR_PAD_LEFT);
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE lit_fis_impresora SET nombre = ?, modelo = ?, direccion = ?, pv = ?, activa = ?, usuario = ?, fec_mod = GETDATE() WHERE id = ?')
        ->execute([mb_substr($nombre, 0, 40), mb_substr(trim((string)($v['modelo'] ?? '')), 0, 40), mb_substr($dir, 0, 80), $pv, $activa ? 1 : 0, litoral_usuario(), $imp['id']]);
    $pdo->prepare("UPDATE Talonarios SET tal_PVta = ?, pvta_fe = ? WHERE suc_cod = ? AND RTRIM(tal_Cod) IN ('" . implode("','", $imp['tals']) . "')")
        ->execute([$pvTxt, $pvTxt, LITORAL_FE_SUC]);
    $pdo->commit();
}

function litoral_fis_cfg_puestos(PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT * FROM lit_fis_puesto ORDER BY usuario')->fetchAll() as $r) {
        $out[] = ['id' => (int)$r['id'], 'usuario' => trim((string)$r['usuario']), 'nombre' => trim((string)$r['nombre']), 'imp' => (int)$r['imp_principal'],
            'activo' => (int)$r['activo'] === 1,
            'uso' => $r['ultimo_uso'] ? date('d/m/Y H:i', strtotime((string)$r['ultimo_uso'])) : ''];
    }
    return $out;
}

function litoral_fis_cfg_datos(PDO $pdo)
{
    litoral_fis_ensure($pdo);
    return ['imps' => array_values(litoral_fis_impresoras($pdo)), 'puestos' => litoral_fis_cfg_puestos($pdo), 'puesto' => LITORAL_FIS_PUESTO,
        'usuarios' => array_map('trim', $pdo->query('SELECT RTRIM(usu_nombre) FROM UsuCab ORDER BY usu_nombre')->fetchAll(PDO::FETCH_COLUMN))];
}

function litoral_fis_cfg_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    try {
        litoral_fis_ensure($pdo);
        $post = $_SERVER['REQUEST_METHOD'] === 'POST';
        $body = $post ? litoral_body() : [];
        if ($ajax === 'imp-grabar' && $post) {
            litoral_fis_cfg_imp_grabar($pdo, $body['values'] ?? []);
            litoral_json(['ok' => true, 'msg' => 'Impresora grabada.', 'datos' => litoral_fis_cfg_datos($pdo)]);
        }
        if ($ajax === 'imp-probar' && $post) {
            $imp = litoral_fis_impresoras($pdo)[(int)($body['id'] ?? 0)] ?? null;
            if (!$imp) {
                throw new DomainException('Elegí la impresora.');
            }
            litoral_json(['ok' => true, 'estado' => litoral_fis_estado($imp)]);
        }
        if ($ajax === 'puesto-grabar' && $post) {
            $v = $body['values'] ?? [];
            litoral_fis_puesto_grabar($pdo, (string)($v['usuario'] ?? ''), (int)($v['imp'] ?? 0), !empty($v['activo']), ($body['modo'] ?? '') === 'agregar');
            litoral_json(['ok' => true, 'msg' => 'Puesto grabado.', 'datos' => litoral_fis_cfg_datos($pdo)]);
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

function litoral_sim_fis_config()
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    $datos = litoral_fis_cfg_datos($pdo);
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Cada impresora tiene sus talonarios: la Hasar va por red y la comparten los puestos que la usan; la Epson va por USB a la PC desde la que se factura, a través del programa Puente Epson instalado en esa PC. Abajo se asigna la impresora al puesto de cada usuario; Emitir factura fiscal solo verifica que la detecta.</p>';

    echo '<section class="abm-ficha" id="fichaImp">';
    echo '<p class="socio-modo" id="lblModoImp">Impresoras · Modo: Consulta</p>';
    litoral_cli_sec_open('Impresoras fiscales');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblImp"><thead><tr><th>Nombre</th><th>Marca / modelo</th><th>Conexión</th><th>Dirección</th><th>P. venta</th><th>Talonarios</th><th>Activa</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w3"><label for="iNom">Nombre</label><input id="iNom" type="text" maxlength="40" autocomplete="off"></div>';
    echo '<div class="w2"><label for="iMar">Marca · conexión</label><input id="iMar" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w2"><label for="iMod">Modelo</label><input id="iMod" type="text" maxlength="40" autocomplete="off"></div>';
    echo '<div class="w2"><label for="iDir">Dirección IP</label><input id="iDir" type="text" maxlength="80" autocomplete="off" placeholder="192.168.10.55"></div>';
    echo '<div class="w1"><label for="iPv">P. venta</label><input id="iPv" type="text" inputmode="numeric" maxlength="5" data-pad="5" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w2 chk-end"><label class="check"><input type="checkbox" id="iAct"> Activa</label></div>';
    echo '<p class="abm-hint w12">El punto de venta se graba en los seis talonarios de esa impresora (FC y NC A/B/C) y tiene que ser el que tiene cargado la impresora. La Epson USB imprime en la PC desde la que se factura: esa PC tiene que tener los drivers de Epson y el Puente Epson abierto (icono junto al reloj).</p>';
    echo '<p class="abm-hint w12" id="iEstado"></p>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnImpGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnImpModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn secondary" id="btnImpProbar" disabled>Probar conexión</button>';
    echo '<button type="button" class="btn ghost" id="btnImpCancelar" disabled>Cancelar</button>';
    echo '</div></section>';

    echo '<section class="abm-ficha" id="fichaPue">';
    echo '<p class="socio-modo" id="lblModoPue">Puestos · Modo: Consulta</p>';
    litoral_cli_sec_open('Puestos (impresora de cada usuario)');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblPue"><thead><tr><th>Usuario</th><th>Puesto</th><th>Impresora</th><th>Activo</th><th>Último uso</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w3"><label for="pUsu">Usuario</label><select id="pUsu"></select></div>';
    echo '<div class="w3"><label for="pNom">Puesto</label><input id="pNom" type="text" readonly tabindex="-1"></div>';
    echo '<div class="w4"><label for="pImp">Impresora</label><select id="pImp"></select></div>';
    echo '<div class="w2 chk-end"><label class="check"><input type="checkbox" id="pAct"> Activo</label></div>';
    echo '<p class="abm-hint w12">Por ahora cada usuario factura siempre desde la misma PC: el puesto es "' . htmlspecialchars(LITORAL_FIS_PUESTO, ENT_QUOTES, 'UTF-8') . '" y usa los talonarios de la impresora asignada.</p>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnPueAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnPueGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnPueModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnPueCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';

    echo '<script>window.LIT_FIS_CFG = ' . json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var D = window.LIT_FIS_CFG;
  var BASE = 'dashboardLitoral.php?menu=config&item=fis-config&ajax=';
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 3500); }
  function $(id) { return document.getElementById(id); }
  function val(id) { return String($(id).value || '').trim(); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function post(ajax, body) {
    return fetch(BASE + ajax, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  function impDe(id) { return D.imps.filter(function (x) { return x.id === id; })[0] || null; }
  function pv4(n) { return String(n || 0).padStart(5, '0'); }

  // ----- Impresoras (fijas: Hasar red y Epson USB; solo se modifican) -----
  var impEd = false, impSel = null;
  var impCampos = ['iNom', 'iMod', 'iDir', 'iPv', 'iAct'];
  function impLimpiar() { ['iNom', 'iMar', 'iMod', 'iDir', 'iPv'].forEach(function (id) { $(id).value = ''; }); $('iAct').checked = false; }
  function impCargar(i) {
    $('iNom').value = i.nombre; $('iMar').value = i.marca + ' · ' + (i.conexion === 'RED' ? 'red' : 'USB'); $('iMod').value = i.modelo;
    $('iDir').value = i.conexion === 'RED' ? i.direccion : ''; $('iPv').value = pv4(i.pv); $('iAct').checked = i.activa;
  }
  function impPintar() {
    impCampos.forEach(function (id) { $(id).disabled = !impEd; });
    if (impEd && impSel && impSel.conexion !== 'RED') $('iDir').disabled = true;
    $('iDir').placeholder = impSel && impSel.conexion !== 'RED' ? 'USB en la PC del puesto' : '192.168.10.55';
    $('btnImpGrabar').disabled = !impEd; $('btnImpCancelar').disabled = !impEd;
    $('btnImpModificar').disabled = impEd || !impSel; $('btnImpProbar').disabled = impEd || !impSel || impSel.conexion !== 'RED';
    $('lblModoImp').textContent = 'Impresoras · Modo: ' + (impEd ? 'Modificar' : 'Consulta');
    document.querySelector('#tblImp tbody').innerHTML = D.imps.map(function (i) {
      return '<tr' + (impSel && impSel.id === i.id ? ' class="is-sel"' : '') + '><td>' + esc(i.nombre) + '</td><td>' + esc(i.marca + ' ' + i.modelo) + '</td><td>'
        + (i.conexion === 'RED' ? 'Red' : 'USB') + '</td><td>' + esc(i.conexion === 'RED' ? i.direccion : '—') + '</td><td>' + pv4(i.pv) + '</td><td>' + esc(i.tals.join(', '))
        + '</td><td>' + (i.activa ? 'Sí' : 'No') + '</td><td><button type="button" class="btn ghost btnImpSel" data-id="' + i.id + '"' + (impEd ? ' disabled' : '') + '>Ver</button></td></tr>';
    }).join('');
  }
  document.querySelector('#tblImp').addEventListener('click', function (e) {
    var b = e.target.closest('.btnImpSel'); if (!b || impEd) return;
    impSel = impDe(Number(b.getAttribute('data-id')));
    if (impSel) impCargar(impSel);
    $('iEstado').textContent = '';
    impPintar();
  });
  $('btnImpModificar').addEventListener('click', function () { if (!impSel) return; impEd = true; impPintar(); $('iNom').focus(); });
  $('btnImpCancelar').addEventListener('click', function () { impEd = false; impSel = null; impLimpiar(); impPintar(); });
  $('btnImpGrabar').addEventListener('click', function () {
    if (!val('iNom')) { say('Poné un nombre a la impresora.'); $('iNom').focus(); return; }
    if (impSel.conexion === 'RED' && !val('iDir')) { say('Falta la IP de la impresora.'); $('iDir').focus(); return; }
    if (!(Number(val('iPv')) > 0)) { say('Falta el punto de venta.'); $('iPv').focus(); return; }
    if (Number(val('iPv')) !== impSel.pv && !window.confirm('¿Cambiar el punto de venta de ' + impSel.nombre + ' a ' + pv4(val('iPv')) + '?\nSe cambia en los talonarios ' + impSel.tals.join(', ') + '.')) return;
    var btn = this; btn.disabled = true;
    post('imp-grabar', { values: { id: impSel.id, nombre: val('iNom'), modelo: val('iMod'), direccion: val('iDir'), pv: val('iPv'), activa: $('iAct').checked ? 1 : 0 } }).then(function (d) {
      if (!d.ok) { say(d.error); btn.disabled = false; return; }
      D = d.datos; impEd = false; impSel = null; impLimpiar(); say(d.msg); impPintar(); puePintar();
    }).catch(function () { say('Error de conexión.'); btn.disabled = false; });
  });
  $('btnImpProbar').addEventListener('click', function () {
    if (!impSel) return;
    var btn = this; btn.disabled = true;
    $('iEstado').textContent = 'Consultando ' + impSel.direccion + '…';
    post('imp-probar', { id: impSel.id }).then(function (d) {
      if (!d.ok) { $('iEstado').textContent = d.error; return; }
      var e = d.estado;
      $('iEstado').innerHTML = (e.bloqueo ? '<strong>' + esc(e.bloqueo) + '</strong> ' : '<strong>Responde bien.</strong> ')
        + (e.entrenamiento ? 'MODO ENTRENAMIENTO (sin validez fiscal). ' : '') + 'Jornada: ' + esc(e.jornada) + ' · registro ' + esc(e.registro)
        + ' · P. venta en la impresora ' + e.pos + (e.cuit ? ' · CUIT ' + esc(e.cuit) : '') + (e.alertas.length ? ' · avisos: ' + esc(e.alertas.join(', ')) : '');
    }).catch(function () { $('iEstado').textContent = 'Error de conexión.'; }).then(function () { btn.disabled = false; impPintar(); });
  });

  // ----- Puestos: un usuario = un puesto (Caja Ventas) con una impresora -----
  var pueModo = '', pueSel = null;
  function pueLimpiar() { $('pUsu').value = ''; $('pNom').value = ''; $('pImp').value = ''; $('pAct').checked = false; }
  function puePintar() {
    var conPuesto = D.puestos.map(function (p) { return p.usuario; });
    $('pUsu').innerHTML = '<option value="">Elegí…</option>' + D.usuarios.filter(function (u) {
      return pueModo !== 'agregar' || conPuesto.indexOf(u) < 0 || (pueSel && pueSel.usuario === u);
    }).map(function (u) { return '<option value="' + esc(u) + '">' + esc(u) + '</option>'; }).join('');
    $('pImp').innerHTML = '<option value="">Elegí…</option>' + D.imps.filter(function (i) { return i.activa; }).map(function (i) {
      return '<option value="' + i.id + '">' + esc(i.nombre + ' · ' + (i.conexion === 'RED' ? 'red ' + i.direccion : 'USB') + ' · PV ' + pv4(i.pv)) + '</option>';
    }).join('');
    if (pueSel) { $('pUsu').value = pueSel.usuario; $('pNom').value = pueSel.nombre; $('pImp').value = pueSel.imp || ''; $('pAct').checked = pueSel.activo; }
    $('pUsu').disabled = pueModo !== 'agregar';
    $('pImp').disabled = !pueModo; $('pAct').disabled = !pueModo;
    $('btnPueAgregar').disabled = !!pueModo;
    $('btnPueGrabar').disabled = !pueModo; $('btnPueCancelar').disabled = !pueModo; $('btnPueModificar').disabled = !!pueModo || !pueSel;
    $('lblModoPue').textContent = 'Puestos · Modo: ' + (pueModo === 'agregar' ? 'Agregar' : pueModo === 'modificar' ? 'Modificar' : 'Consulta');
    document.querySelector('#tblPue tbody').innerHTML = D.puestos.map(function (p) {
      var i = impDe(p.imp);
      return '<tr' + (pueSel && pueSel.id === p.id ? ' class="is-sel"' : '') + '><td>' + esc(p.usuario) + '</td><td>' + esc(p.nombre) + '</td><td>'
        + esc(i ? i.nombre + ' · PV ' + pv4(i.pv) : '—') + '</td><td>' + (p.activo ? 'Sí' : 'No') + '</td><td>' + esc(p.uso)
        + '</td><td><button type="button" class="btn ghost btnPueSel" data-id="' + p.id + '"' + (pueModo ? ' disabled' : '') + '>Ver</button></td></tr>';
    }).join('') || '<tr><td colspan="6">Ningún usuario tiene impresora fiscal asignada: tocá Agregar.</td></tr>';
  }
  document.querySelector('#tblPue').addEventListener('click', function (e) {
    var b = e.target.closest('.btnPueSel'); if (!b || pueModo) return;
    pueSel = D.puestos.filter(function (x) { return x.id === Number(b.getAttribute('data-id')); })[0] || null;
    puePintar();
  });
  $('btnPueAgregar').addEventListener('click', function () {
    pueModo = 'agregar'; pueSel = null; pueLimpiar(); puePintar();
    $('pNom').value = D.puesto; $('pAct').checked = true;
    var act = D.imps.filter(function (i) { return i.activa; });
    if (act.length === 1) $('pImp').value = act[0].id;
    $('pUsu').focus();
  });
  $('btnPueModificar').addEventListener('click', function () {
    if (!pueSel) return;
    pueModo = 'modificar'; puePintar(); $('pImp').focus();
  });
  $('btnPueCancelar').addEventListener('click', function () { pueModo = ''; pueSel = null; pueLimpiar(); puePintar(); });
  $('btnPueGrabar').addEventListener('click', function () {
    if (!val('pUsu')) { say('Elegí el usuario.'); $('pUsu').focus(); return; }
    if (!val('pImp')) { say('Elegí la impresora.'); $('pImp').focus(); return; }
    var btn = this; btn.disabled = true;
    post('puesto-grabar', { modo: pueModo, values: { usuario: val('pUsu'), imp: val('pImp'), activo: $('pAct').checked ? 1 : 0 } }).then(function (d) {
      if (!d.ok) { say(d.error); btn.disabled = false; return; }
      D = d.datos; pueModo = ''; pueSel = null; pueLimpiar(); say(d.msg); puePintar();
    }).catch(function () { say('Error de conexión.'); btn.disabled = false; });
  });

  impLimpiar(); impPintar(); puePintar();
})();
</script>
JS;
}
