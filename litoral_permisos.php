<?php
/**
 * Usuarios (UsuCab) y perfiles (perfil_cab / perfil_det) de Litoral web.
 * Como el Visual: perfil_det guarda lo que el perfil NO ve; sin filas ve todo; el perfil 1 (Administrador) ve siempre todo.
 * Las filas de la web van con perfil_item = 'web:<sección>' y perfil_subitem = id del ítem, para no pisar las del Visual.
 */

const LITORAL_PERFIL_ADMIN = 1;

/** Ítems a los que se puede escribir (POST) aunque el perfil no los tenga en el menú: la puerta de caja de facturación. */
const LITORAL_PERM_POST_LIBRE = ['caja-apertura' => ['abrir'], 'caja-cerrar' => ['turno']];

/** Login contra UsuCab (clave en texto, como el Visual). */
function litoral_try_login($user, $pass)
{
    $user = trim((string)$user);
    $pdo = function_exists('litoral_db') ? litoral_db() : null;
    if (!$pdo || $user === '') {
        return false;
    }
    $st = $pdo->prepare('SELECT TOP 1 usu_Id, RTRIM(usu_nombre) AS nom, RTRIM(ISNULL(usu_Clave,\'\')) AS clave, ISNULL(perfil_id, 0) AS perfil
        FROM UsuCab WHERE RTRIM(usu_nombre) = ?');
    $st->execute([$user]);
    $r = $st->fetch();
    if (!$r || !hash_equals((string)$r['clave'], trim((string)$pass))) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['coscal_user'] = trim((string)$r['nom']);
    $_SESSION['coscal_login_at'] = time();
    $_SESSION['litoral_usu_id'] = (int)$r['usu_Id'];
    return true;
}

/** Perfil del usuario logueado (se relee de UsuCab en cada pedido, así un cambio de perfil se ve sin volver a entrar). */
function litoral_perm_perfil()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $p = 0;
    $pdo = function_exists('litoral_db') ? litoral_db() : null;
    $usu = (string)($_SESSION['coscal_user'] ?? '');
    if ($pdo && $usu !== '') {
        try {
            $st = $pdo->prepare('SELECT TOP 1 ISNULL(perfil_id, 0) FROM UsuCab WHERE RTRIM(usu_nombre) = ?');
            $st->execute([$usu]);
            $p = (int)$st->fetchColumn();
        } catch (Throwable $e) {
            $p = 0;
        }
    }
    return $p;
}

function litoral_perm_es_admin()
{
    return litoral_perm_perfil() === LITORAL_PERFIL_ADMIN;
}

/** @return string[] ids de ítems que el perfil no ve */
function litoral_perm_negados(PDO $pdo, $perfil)
{
    $st = $pdo->prepare("SELECT RTRIM(perfil_subitem) FROM perfil_det WHERE perfil_id = ? AND perfil_item LIKE 'web:%'");
    $st->execute([(int)$perfil]);
    return array_map('trim', $st->fetchAll(PDO::FETCH_COLUMN));
}

function litoral_perm_puede($itemId)
{
    static $neg = null;
    if (litoral_perm_es_admin()) {
        return true;
    }
    if ($neg === null) {
        $neg = [];
        $pdo = function_exists('litoral_db') ? litoral_db() : null;
        if ($pdo) {
            try {
                $neg = array_flip(litoral_perm_negados($pdo, litoral_perm_perfil()));
            } catch (Throwable $e) {
                $neg = [];
            }
        }
    }
    return !isset($neg[(string)$itemId]);
}

/** Corta los ajax de escritura de ítems que el perfil no tiene (las lecturas siguen: facturación busca clientes, imprime, etc.). */
function litoral_perm_guard_ajax($itemId, $ajax)
{
    if ($itemId === '' || $ajax === '' || $_SERVER['REQUEST_METHOD'] !== 'POST' || litoral_perm_puede($itemId)) {
        return;
    }
    if (in_array($ajax, LITORAL_PERM_POST_LIBRE[$itemId] ?? [], true)) {
        return;
    }
    litoral_json(['ok' => false, 'error' => 'Tu perfil no tiene acceso a esta opción. Lo habilita el Administrador en Tablas › Perfiles.']);
}

/** Secciones e ítems para tildar (todos, incluso los que dependen de Parámetros). */
function litoral_perm_menu()
{
    $out = [];
    foreach (litoral_menu_base() as $secId => $sec) {
        $items = [];
        foreach ($sec['items'] as $it) {
            if (!empty($it['admin']) || !empty($it['libre'])) {
                continue;
            }
            $items[] = ['id' => $it['id'], 'label' => $it['label'], 'group' => $it['group'] ?? ''];
        }
        $out[] = ['id' => $secId, 'label' => $sec['label'], 'items' => $items];
    }
    return $out;
}

function litoral_perm_perfiles(PDO $pdo)
{
    $usos = [];
    foreach ($pdo->query('SELECT ISNULL(perfil_id,0) AS p, RTRIM(usu_nombre) AS u FROM UsuCab ORDER BY usu_nombre')->fetchAll() as $r) {
        $usos[(int)$r['p']][] = trim((string)$r['u']);
    }
    $out = [];
    foreach ($pdo->query('SELECT perfil_id, RTRIM(ISNULL(perfil_desc,\'\')) AS nom FROM perfil_cab ORDER BY perfil_id')->fetchAll() as $r) {
        $id = (int)$r['perfil_id'];
        $out[] = ['id' => $id, 'nom' => trim((string)$r['nom']), 'usuarios' => $usos[$id] ?? [],
            'neg' => $id === LITORAL_PERFIL_ADMIN ? [] : litoral_perm_negados($pdo, $id)];
    }
    return $out;
}

function litoral_perm_grabar(PDO $pdo, array $v, $nuevo)
{
    if (!litoral_perm_es_admin()) {
        throw new DomainException('Solo el Administrador puede modificar perfiles.');
    }
    $id = (int)($v['id'] ?? 0);
    $nom = trim((string)($v['nom'] ?? ''));
    if ($id <= 0 || $id > 9999) {
        throw new DomainException('El código del perfil va de 1 a 9999.');
    }
    if ($nom === '') {
        throw new DomainException('Falta el nombre del perfil.');
    }
    $ex = $pdo->prepare('SELECT COUNT(*) FROM perfil_cab WHERE perfil_id = ?');
    $ex->execute([$id]);
    $hay = (int)$ex->fetchColumn() > 0;
    if ($nuevo && $hay) {
        throw new DomainException('Ya existe el perfil ' . $id . '.');
    }
    if (!$nuevo && !$hay) {
        throw new DomainException('El perfil ' . $id . ' no existe.');
    }
    $dup = $pdo->prepare('SELECT COUNT(*) FROM perfil_cab WHERE RTRIM(perfil_desc) = ? AND perfil_id <> ?');
    $dup->execute([$nom, $id]);
    if ((int)$dup->fetchColumn() > 0) {
        throw new DomainException('Ya hay otro perfil llamado ' . $nom . '.');
    }
    $ok = array_flip(array_map('strval', (array)($v['permitidos'] ?? [])));
    $neg = [];
    foreach (litoral_perm_menu() as $sec) {
        foreach ($sec['items'] as $it) {
            if (!isset($ok[$it['id']])) {
                $neg[] = [$sec['id'], $it];
            }
        }
    }
    if ($id !== LITORAL_PERFIL_ADMIN && count($neg) === array_sum(array_map(function ($s) { return count($s['items']); }, litoral_perm_menu()))) {
        throw new DomainException('Tildá al menos un módulo: sin ninguno el usuario no puede hacer nada.');
    }
    $pdo->beginTransaction();
    try {
        if ($nuevo) {
            $pdo->prepare('INSERT INTO perfil_cab (perfil_id, perfil_desc) VALUES (?, ?)')->execute([$id, mb_substr($nom, 0, 40)]);
        } else {
            $pdo->prepare('UPDATE perfil_cab SET perfil_desc = ? WHERE perfil_id = ?')->execute([mb_substr($nom, 0, 40), $id]);
        }
        $pdo->prepare("DELETE FROM perfil_det WHERE perfil_id = ? AND perfil_item LIKE 'web:%'")->execute([$id]);
        if ($id !== LITORAL_PERFIL_ADMIN) {
            $ins = $pdo->prepare("INSERT INTO perfil_det (perfil_id, perfil_item, perfil_subitem, perfil_subsub, perfil_text) VALUES (?, ?, ?, '', ?)");
            foreach ($neg as [$sec, $it]) {
                $ins->execute([$id, 'web:' . $sec, $it['id'], mb_substr($it['label'], 0, 100)]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function litoral_perm_ajax()
{
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    $ajax = (string)($_GET['ajax'] ?? '');
    try {
        if ($ajax === 'datos') {
            litoral_json(['ok' => true, 'perfiles' => litoral_perm_perfiles($pdo), 'menu' => litoral_perm_menu(), 'admin' => litoral_perm_es_admin()]);
        }
        if ($ajax === 'grabar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $b = litoral_body();
            litoral_perm_grabar($pdo, (array)($b['values'] ?? []), ($b['modo'] ?? '') === 'agregar');
            litoral_json(['ok' => true, 'msg' => 'Perfil grabado.', 'perfiles' => litoral_perm_perfiles($pdo)]);
        }
        if ($ajax === 'eliminar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!litoral_perm_es_admin()) {
                throw new DomainException('Solo el Administrador puede eliminar perfiles.');
            }
            $id = (int)(litoral_body()['id'] ?? 0);
            if ($id === LITORAL_PERFIL_ADMIN) {
                throw new DomainException('El perfil Administrador no se puede eliminar.');
            }
            $st = $pdo->prepare('SELECT RTRIM(usu_nombre) FROM UsuCab WHERE perfil_id = ?');
            $st->execute([$id]);
            if ($u = $st->fetchAll(PDO::FETCH_COLUMN)) {
                throw new DomainException('Lo usan: ' . implode(', ', array_map('trim', $u)) . '. Cambiales el perfil en Usuarios antes de eliminarlo.');
            }
            $pdo->prepare('DELETE FROM perfil_det WHERE perfil_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM perfil_cab WHERE perfil_id = ?')->execute([$id]);
            litoral_json(['ok' => true, 'msg' => 'Perfil eliminado.', 'perfiles' => litoral_perm_perfiles($pdo)]);
        }
        litoral_json(['ok' => false, 'error' => 'Acción no válida.']);
    } catch (Throwable $e) {
        litoral_json(['ok' => false, 'error' => litoral_err_txt($e)]);
    }
}

function litoral_sim_perfiles()
{
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Qué módulos ve y usa cada perfil. Se asigna a cada usuario en Tablas › Usuarios. '
        . 'El perfil 1 (Administrador) ve todo y es el único que puede cambiar perfiles. Lo que se destilda desaparece del menú del usuario al recargar la página.</p>';
    echo '<section class="abm-ficha" id="fichaPerf">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Perfiles');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblPerf"><thead><tr><th>Nº</th><th>Nombre</th><th>Usuarios</th><th>Módulos</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w2"><label for="pId">Nº <span class="req">*</span></label><input id="pId" type="text" inputmode="numeric" maxlength="4" class="fe-num" autocomplete="off"></div>';
    echo '<div class="w6"><label for="pNom">Nombre <span class="req">*</span></label><input id="pNom" type="text" maxlength="40" autocomplete="off" placeholder="Vendedor"></div>';
    echo '<div class="w4 perm-tot"><span id="pTot"></span></div>';
    litoral_cli_sec_close();
    litoral_cli_sec_open('Módulos que puede ver y usar');
    echo '<div class="w12 perm-bar"><button type="button" class="btn ghost" id="btnTodo">Tildar todo</button> <button type="button" class="btn ghost" id="btnNada">Destildar todo</button>'
        . ' <span class="abm-hint" id="pNota"></span></div>';
    echo '<div class="w12"><div class="perm-grid" id="permBox"></div></div>';
    litoral_cli_sec_close();
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn ghost" id="btnEliminar" disabled>Eliminar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<style>
.perm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}
.perm-sec{border:1px solid #dbe3ef;border-radius:10px;padding:10px 12px;background:#fff}
.perm-sec>label.check{font-weight:700;color:#0b3a75;border-bottom:1px solid #e6ecf5;padding-bottom:6px;margin-bottom:6px;display:flex}
.perm-sec .perm-grp{font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#7a8699;margin:6px 0 2px}
.perm-sec label.check{display:flex;gap:6px;align-items:center;font-size:13px;padding:2px 0}
.perm-tot{display:flex;align-items:flex-end;padding-bottom:8px;color:#4a5568}
.perm-bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
</style>';
    echo '<script>window.LIT_PERF = ' . json_encode(['base' => 'dashboardLitoral.php?menu=tablas&item=perfiles&ajax='], JSON_UNESCAPED_SLASHES) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var C = window.LIT_PERF, P = [], MENU = [], ADMIN = false, modo = '', sel = null;
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]; }); }
  function ed() { return modo === 'agregar' || modo === 'edicion'; }
  function esAdm(p) { return p && Number(p.id) === 1; }
  function totalItems() { return MENU.reduce(function (n, s) { return n + s.items.length; }, 0); }
  function chks() { return Array.prototype.slice.call(document.querySelectorAll('#permBox .perm-it')); }
  function armarGrilla() {
    $('permBox').innerHTML = MENU.map(function (s) {
      var g = '', h = '<div class="perm-sec"><label class="check"><input type="checkbox" class="perm-sec-chk" data-sec="' + esc(s.id) + '"> ' + esc(s.label) + '</label>';
      s.items.forEach(function (it) {
        if (it.group && it.group !== g) { g = it.group; h += '<div class="perm-grp">' + esc(g) + '</div>'; }
        h += '<label class="check"><input type="checkbox" class="perm-it" data-sec="' + esc(s.id) + '" data-id="' + esc(it.id) + '"> ' + esc(it.label) + '</label>';
      });
      return h + '</div>';
    }).join('');
  }
  function secEstado() {
    document.querySelectorAll('#permBox .perm-sec-chk').forEach(function (sc) {
      var its = chks().filter(function (c) { return c.getAttribute('data-sec') === sc.getAttribute('data-sec'); });
      var on = its.filter(function (c) { return c.checked; }).length;
      sc.checked = on === its.length; sc.indeterminate = on > 0 && on < its.length;
    });
    var n = chks().filter(function (c) { return c.checked; }).length;
    $('pTot').textContent = (modo ? n + ' de ' + totalItems() + ' módulos' : '');
  }
  function pintarChecks(neg) {
    var no = {}; (neg || []).forEach(function (x) { no[x] = 1; });
    chks().forEach(function (c) { c.checked = !no[c.getAttribute('data-id')]; });
    secEstado();
  }
  function bloquear() {
    var on = ed() && !esAdm(sel && modo === 'edicion' ? sel : null);
    chks().concat(Array.prototype.slice.call(document.querySelectorAll('#permBox .perm-sec-chk'))).forEach(function (c) { c.disabled = !on; });
    $('btnTodo').disabled = $('btnNada').disabled = !on;
  }
  function setModo(m) {
    modo = m;
    $('lblModo').textContent = 'Modo: ' + (m === 'agregar' ? 'Agregar' : m === 'edicion' ? 'Modificar' : 'Consulta');
    $('pNom').disabled = !ed(); $('pId').disabled = m !== 'agregar';
    $('btnAgregar').disabled = ed() || !ADMIN; $('btnGrabar').disabled = !ed(); $('btnCancelar').disabled = !ed();
    $('btnModificar').disabled = ed() || !sel || !ADMIN; $('btnEliminar').disabled = ed() || !sel || !ADMIN || esAdm(sel);
    $('pNota').textContent = !ADMIN ? 'Solo el Administrador puede cambiar perfiles.'
      : (esAdm(sel) && m ? 'El Administrador ve todo: no se puede restringir.' : 'Tocá el nombre de la sección para tildar o destildar toda la sección.');
    bloquear(); pintar(); secEstado();
  }
  function limpiar() {
    sel = null; $('pId').value = ''; $('pNom').value = ''; pintarChecks([]);
    setModo('');
  }
  function pintar() {
    var tot = totalItems();
    $('tblPerf').querySelector('tbody').innerHTML = P.length ? P.map(function (p) {
      return '<tr><td>' + p.id + '</td><td>' + esc(p.nom) + '</td><td>' + esc(p.usuarios.join(', ') || '—') + '</td><td>'
        + (esAdm(p) ? 'Todos' : (tot - p.neg.length) + ' de ' + tot)
        + '</td><td><button type="button" class="btn ghost btnSel" data-id="' + p.id + '"' + (ed() ? ' disabled' : '') + '>Ver</button></td></tr>';
    }).join('') : '<tr><td colspan="5">No hay perfiles.</td></tr>';
  }
  function cargar(p) {
    sel = p; $('pId').value = p.id; $('pNom').value = p.nom; pintarChecks(p.neg);
    setModo('consulta');
  }
  function post(acc, body) {
    return fetch(C.base + acc, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  $('permBox').addEventListener('change', function (e) {
    var t = e.target;
    if (t.classList.contains('perm-sec-chk')) {
      chks().forEach(function (c) { if (c.getAttribute('data-sec') === t.getAttribute('data-sec')) c.checked = t.checked; });
    }
    secEstado();
  });
  $('btnTodo').addEventListener('click', function () { chks().forEach(function (c) { c.checked = true; }); secEstado(); });
  $('btnNada').addEventListener('click', function () { chks().forEach(function (c) { c.checked = false; }); secEstado(); });
  $('tblPerf').addEventListener('click', function (e) {
    var b = e.target.closest('.btnSel'); if (!b || ed()) return;
    var id = Number(b.getAttribute('data-id'));
    cargar(P.filter(function (p) { return p.id === id; })[0]);
  });
  $('btnAgregar').addEventListener('click', function () {
    limpiar();
    $('pId').value = P.reduce(function (m, p) { return Math.max(m, p.id); }, 0) + 1;
    setModo('agregar'); pintarChecks([]); $('pNom').focus();
  });
  $('btnModificar').addEventListener('click', function () { if (sel) { setModo('edicion'); $('pNom').focus(); } });
  $('btnCancelar').addEventListener('click', limpiar);
  $('btnGrabar').addEventListener('click', function () {
    var ok = chks().filter(function (c) { return c.checked; }).map(function (c) { return c.getAttribute('data-id'); });
    post('grabar', { modo: modo, values: { id: $('pId').value, nom: $('pNom').value, permitidos: ok } })
      .then(function (d) { if (!d.ok) { window.alert(d.error); return; } P = d.perfiles; window.alert(d.msg); limpiar(); });
  });
  $('btnEliminar').addEventListener('click', function () {
    if (!sel || !window.confirm('¿Eliminar el perfil ' + sel.id + ' · ' + sel.nom + '?')) return;
    post('eliminar', { id: sel.id }).then(function (d) { if (!d.ok) { window.alert(d.error); return; } P = d.perfiles; window.alert(d.msg); limpiar(); });
  });
  fetch(C.base + 'datos', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
    if (!d.ok) { window.alert(d.error); return; }
    P = d.perfiles; MENU = d.menu; ADMIN = !!d.admin;
    armarGrilla(); limpiar();
  });
})();
</script>
JS;
}
