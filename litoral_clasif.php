<?php

function litoral_clasif_path()
{
    return litoral_data_dir() . DIRECTORY_SEPARATOR . 'litoral_clasif.json';
}

function litoral_clasif_default()
{
    return [
        'niveles' => [
            ['nivel' => 1, 'nom' => 'Rubro', 'activo' => true],
            ['nivel' => 2, 'nom' => 'Línea', 'activo' => true],
            ['nivel' => 3, 'nom' => 'Familia', 'activo' => false],
            ['nivel' => 4, 'nom' => 'Subfamilia', 'activo' => false],
        ],
        'items' => [
            ['id' => 1, 'nivel' => 1, 'padre' => '', 'nom' => 'Ferretería', 'activo' => true],
            ['id' => 2, 'nivel' => 1, 'padre' => '', 'nom' => 'Maderas', 'activo' => true],
            ['id' => 3, 'nivel' => 1, 'padre' => '', 'nom' => 'Eléctrico', 'activo' => true],
            ['id' => 4, 'nivel' => 2, 'padre' => '1', 'nom' => 'Tornillería', 'activo' => true],
            ['id' => 5, 'nivel' => 2, 'padre' => '1', 'nom' => 'Cerrajería', 'activo' => true],
            ['id' => 6, 'nivel' => 2, 'padre' => '2', 'nom' => 'Tablas y tirantes', 'activo' => true],
            ['id' => 7, 'nivel' => 2, 'padre' => '3', 'nom' => 'Cables y caños', 'activo' => true],
        ],
        'next_id' => 8,
        'articulos' => [],
    ];
}

function litoral_clasif_load()
{
    $path = litoral_clasif_path();
    if (!is_file($path)) {
        $data = litoral_clasif_default();
        litoral_clasif_save($data);
        return $data;
    }
    $raw = @file_get_contents($path);
    $data = json_decode((string)$raw, true);
    if (!is_array($data) || empty($data['niveles'])) {
        $data = litoral_clasif_default();
        litoral_clasif_save($data);
    }
    if (!isset($data['items']) || !is_array($data['items'])) {
        $data['items'] = [];
    }
    if (!isset($data['next_id'])) {
        $data['next_id'] = 1;
    }
    if (!isset($data['articulos']) || !is_array($data['articulos'])) {
        $data['articulos'] = [];
    }
    return $data;
}

function litoral_clasif_art_path($cod)
{
    $path = ['', '', '', ''];
    $cod = trim((string)$cod);
    if ($cod === '') {
        return $path;
    }
    $data = litoral_clasif_load();
    $leaf = (string)($data['articulos'][$cod] ?? '');
    if ($leaf === '') {
        return $path;
    }
    $byId = [];
    foreach ($data['items'] as $it) {
        $byId[(string)$it['id']] = $it;
    }
    $cur = $leaf;
    $guard = 0;
    while ($cur !== '' && isset($byId[$cur]) && $guard++ < 4) {
        $it = $byId[$cur];
        $n = (int)($it['nivel'] ?? 0);
        if ($n >= 1 && $n <= 4) {
            $path[$n - 1] = (string)$it['id'];
        }
        $cur = (string)($it['padre'] ?? '');
    }
    return $path;
}

function litoral_clasif_art_set($cod, $leaf)
{
    $cod = trim((string)$cod);
    if ($cod === '') {
        return;
    }
    $data = litoral_clasif_load();
    if ($leaf === '' || $leaf === null) {
        unset($data['articulos'][$cod]);
    } else {
        $data['articulos'][$cod] = (string)$leaf;
    }
    litoral_clasif_save($data);
}

function litoral_clasif_save(array $data)
{
    $path = litoral_clasif_path();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return @file_put_contents($path, $json) !== false;
}

/**
 * Niveles de clasificación (Parámetros generales › Artículos), en la tabla del Visual `NivelesClasificacion`.
 * La primera vez se migran desde data/litoral_clasif.json.
 */
function litoral_clasif_niveles(PDO $pdo = null)
{
    $pdo = $pdo ?: (function_exists('litoral_db') ? litoral_db() : null);
    $json = litoral_clasif_load()['niveles'];
    if (!$pdo) {
        return litoral_clasif_niveles_norm($json);
    }
    if ($pdo->query("SELECT OBJECT_ID('NivelesClasificacion', 'U')")->fetchColumn() === null) {
        $pdo->exec('CREATE TABLE NivelesClasificacion (
            Nivel int NOT NULL CONSTRAINT PK_NivelesClasificacion PRIMARY KEY,
            Descripcion varchar(40) NOT NULL,
            Activo bit NOT NULL CONSTRAINT DF_NivelesClasificacion_Activo DEFAULT 0
        )');
    }
    $rows = $pdo->query('SELECT Nivel, RTRIM(Descripcion) AS Descripcion, Activo FROM NivelesClasificacion WHERE Nivel BETWEEN 1 AND 4')->fetchAll();
    $have = [];
    foreach ($rows as $r) {
        $have[(int)$r['Nivel']] = ['nivel' => (int)$r['Nivel'], 'nom' => (string)$r['Descripcion'], 'activo' => (int)$r['Activo'] === 1];
    }
    if (count($have) < 4) {
        $ins = $pdo->prepare('INSERT INTO NivelesClasificacion (Nivel, Descripcion, Activo) VALUES (?, ?, ?)');
        foreach (litoral_clasif_niveles_norm($json) as $n) {
            if (!isset($have[$n['nivel']])) {
                $ins->execute([$n['nivel'], mb_substr($n['nom'], 0, 40), $n['activo'] ? 1 : 0]);
                $have[$n['nivel']] = $n;
            }
        }
    }
    ksort($have);
    return array_values($have);
}

function litoral_clasif_niveles_norm(array $niv)
{
    $out = [];
    for ($i = 1; $i <= 4; $i++) {
        $out[$i] = ['nivel' => $i, 'nom' => 'Nivel ' . $i, 'activo' => false];
    }
    foreach ($niv as $n) {
        $i = (int)($n['nivel'] ?? 0);
        if ($i >= 1 && $i <= 4) {
            $out[$i] = ['nivel' => $i, 'nom' => (string)($n['nom'] ?? ('Nivel ' . $i)), 'activo' => !empty($n['activo'])];
        }
    }
    return array_values($out);
}

/** Graba los 4 niveles; los habilitados tienen que ser consecutivos desde el 1 (son una cascada). */
function litoral_clasif_niveles_grabar(PDO $pdo, array $niv)
{
    litoral_clasif_niveles($pdo);
    $out = [];
    $corte = false;
    for ($i = 1; $i <= 4; $i++) {
        $row = $niv[$i - 1] ?? [];
        $nom = trim((string)($row['nom'] ?? ''));
        $act = !empty($row['activo']);
        if ($nom === '') {
            throw new DomainException('El nombre del nivel ' . $i . ' de clasificación es obligatorio.');
        }
        if (mb_strlen($nom) > 40) {
            throw new DomainException('El nombre del nivel ' . $i . ' no puede pasar los 40 caracteres.');
        }
        if ($act && $corte) {
            throw new DomainException('El nivel ' . $i . ' no se puede habilitar si el nivel ' . ($i - 1) . ' está deshabilitado (son en cascada).');
        }
        $corte = $corte || !$act;
        $out[] = [$nom, $act ? 1 : 0, $i];
    }
    $up = $pdo->prepare('UPDATE NivelesClasificacion SET Descripcion = ?, Activo = ? WHERE Nivel = ?');
    foreach ($out as $o) {
        $up->execute($o);
    }
}

function litoral_clasif_tree()
{
    $data = litoral_clasif_load();
    $niveles = litoral_clasif_niveles();
    $items = [];
    foreach ($data['items'] as $it) {
        if (empty($it['activo'])) {
            continue;
        }
        $items[] = [
            'id' => (string)($it['id'] ?? ''),
            'nivel' => (int)($it['nivel'] ?? 0),
            'padre' => (string)($it['padre'] ?? ''),
            'nom' => (string)($it['nom'] ?? ''),
            'activo' => !empty($it['activo']),
        ];
    }
    return ['niveles' => $niveles, 'items' => $items];
}

function litoral_clasif_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $data = litoral_clasif_load();
    if ($ajax === 'tree') {
        litoral_json(['ok' => true] + litoral_clasif_tree());
    }
    if ($ajax === 'list') {
        $nivel = (int)($_GET['nivel'] ?? 0);
        $padre = trim((string)($_GET['padre'] ?? ''));
        $items = [];
        foreach ($data['items'] as $it) {
            if ((int)$it['nivel'] !== $nivel) {
                continue;
            }
            if ($nivel > 1 && $padre !== '' && (string)$it['padre'] !== $padre) {
                continue;
            }
            $items[] = $it;
        }
        litoral_json(['ok' => true, 'items' => $items]);
    }
    if ($ajax === 'save-item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = json_decode((string)file_get_contents('php://input'), true);
        $id = trim((string)($raw['id'] ?? ''));
        $nivel = (int)($raw['nivel'] ?? 0);
        $nom = trim((string)($raw['nom'] ?? ''));
        $padre = trim((string)($raw['padre'] ?? ''));
        $activo = !empty($raw['activo']);
        $habil = array_filter(litoral_clasif_niveles(), static function ($n) use ($nivel) {
            return $n['nivel'] === $nivel && $n['activo'];
        });
        if (!$habil) {
            litoral_json(['ok' => false, 'error' => 'Ese nivel no está habilitado (Configuración › Parámetros generales › Artículos).']);
        }
        if ($nom === '') {
            litoral_json(['ok' => false, 'error' => 'La descripción es obligatoria.']);
        }
        if ($nivel > 1 && $padre === '') {
            litoral_json(['ok' => false, 'error' => 'Elegí el padre del nivel anterior.']);
        }
        if ($id === '') {
            $id = (string)((int)$data['next_id']);
            $data['next_id'] = (int)$data['next_id'] + 1;
            $data['items'][] = ['id' => $id, 'nivel' => $nivel, 'padre' => $padre, 'nom' => $nom, 'activo' => $activo];
        } else {
            $found = false;
            foreach ($data['items'] as &$it) {
                if ((string)$it['id'] === $id) {
                    $it['nom'] = $nom;
                    $it['padre'] = $padre;
                    $it['activo'] = $activo;
                    $it['nivel'] = $nivel;
                    $found = true;
                    break;
                }
            }
            unset($it);
            if (!$found) {
                litoral_json(['ok' => false, 'error' => 'No se encontró el ítem.']);
            }
        }
        if (!litoral_clasif_save($data)) {
            litoral_json(['ok' => false, 'error' => 'No se pudo guardar el archivo de clasificaciones (data). Revisá los permisos de la carpeta.']);
        }
        $item = ['id' => $id, 'nivel' => $nivel, 'padre' => $padre, 'nom' => $nom, 'activo' => $activo];
        litoral_json(['ok' => true, 'id' => $id, 'item' => $item, 'msg' => 'Ítem guardado.']);
    }
    litoral_json(['ok' => false, 'error' => 'Pedido no válido.']);
}

function litoral_sim_clasificacion()
{
    $data = litoral_clasif_load();
    $niveles = array_values(array_filter(litoral_clasif_niveles(), static function ($n) {
        return $n['activo'];
    }));
    $data['niveles'] = $niveles;
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Contenido de cada nivel de clasificación. Los niveles (nombre y cuáles se usan) se definen en '
        . '<a href="dashboardLitoral.php?menu=config&item=parametros">Configuración › Parámetros generales › Artículos</a>.</p>';

    echo '<section class="abm-ficha" id="fichaClas">';
    if (!$niveles) {
        echo '<div class="dash-empty"><strong>No hay niveles habilitados</strong><span>Habilitalos en Parámetros generales › Artículos.</span></div></section></div>';
        return;
    }
    litoral_cli_sec_open('Ítems');
    echo '<p class="socio-modo" id="lblModoClas">Modo: Solo lectura</p>';
    echo '<div class="w4"><label for="cNivel">Nivel</label><select id="cNivel">';
    foreach ($niveles as $n) {
        echo '<option value="' . (int)$n['nivel'] . '">' . (int)$n['nivel'] . ' · ' . coscal_h($n['nom']) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="w8"></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblClas"><thead><tr><th>Código</th><th>Descripción</th><th>Padre</th><th>Activo</th></tr></thead><tbody></tbody></table></div></div>';
    echo '<div class="w2"><label for="cId">Código</label><input id="cId" type="text" readonly></div>';
    echo '<div class="w6"><label for="cNom">Descripción <span class="req">*</span></label><input id="cNom" type="text" maxlength="60"></div>';
    echo '<div class="w4" id="cPadreWrap"><label for="cPadre">Padre <span class="req">*</span></label><select id="cPadre"><option value="">Elegí…</option></select></div>';
    echo '<div class="w3 chk-end"><label class="check"><input type="checkbox" id="cAct" checked> Habilitado</label></div>';
    litoral_cli_sec_close();

    echo '<div id="clErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn secondary" id="btnAgregar">Agregar</button>';
    echo '<button type="button" class="btn secondary" id="btnModificar" disabled>Modificar</button>';
    echo '<button type="button" class="btn danger" id="btnBorrar" disabled>Inhabilitar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '</div></section></div>';
    echo '<script>window.LIT_CLASIF = ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>';
    echo <<<'JS'
<script>
(function () {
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
    timer = setTimeout(function () { toast.classList.remove('show'); }, 2200);
  }
  function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function el(id) { return document.getElementById(id); }
  var data = window.LIT_CLASIF || { niveles: [], items: [] };
  var modo = 'idle';
  function nivel() { return Number(el('cNivel').value || 1); }
  function nomDe(id) {
    var it = (data.items || []).filter(function (x) { return String(x.id) === String(id); })[0];
    return it ? it.nom : '';
  }
  function padresDelNivel(n) {
    return (data.items || []).filter(function (it) {
      return Number(it.nivel) === n && it.activo !== false;
    });
  }
  function fillPadre(selected) {
    var n = nivel();
    var wrap = el('cPadreWrap');
    wrap.style.display = n > 1 ? '' : 'none';
    var sel = el('cPadre');
    var list = n > 1 ? padresDelNivel(n - 1) : [];
    sel.innerHTML = '<option value="">Elegí…</option>' + list.map(function (it) {
      return '<option value="' + esc(it.id) + '">' + esc(it.id + ' · ' + it.nom) + '</option>';
    }).join('');
    if (selected) sel.value = String(selected);
  }
  function fillTabla(selId) {
    var n = nivel();
    var rows = (data.items || []).filter(function (it) { return Number(it.nivel) === n; });
    var tb = document.querySelector('#tblClas tbody');
    tb.innerHTML = rows.map(function (it) {
      var on = selId && String(it.id) === String(selId) ? ' class="is-sel"' : '';
      return '<tr data-id="' + esc(it.id) + '"' + on + '><td>' + esc(it.id) + '</td><td>' + esc(it.nom) + '</td><td>'
        + esc(it.padre ? (it.padre + ' · ' + nomDe(it.padre)) : '—') + '</td><td>' + (it.activo ? 'Sí' : 'No') + '</td></tr>';
    }).join('') || '<tr><td colspan="4">Sin ítems en este nivel.</td></tr>';
  }
  function limpiarItem() {
    el('cId').value = '';
    el('cNom').value = '';
    el('cAct').checked = true;
    fillPadre('');
  }
  function setFichaEdit(on) {
    el('cNom').disabled = !on;
    el('cPadre').disabled = !on;
    el('cAct').disabled = !on;
    el('cId').disabled = true;
    el('cNivel').disabled = false;
  }
  function setModo(m) {
    modo = m;
    var on = {
      idle:     { g: false, a: true,  mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' },
      alta:     { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Alta' },
      consulta: { g: false, a: true,  mo: true,  b: true,  c: true,  edit: false, lbl: 'Modo: Consulta' },
      edicion:  { g: true,  a: false, mo: false, b: false, c: true,  edit: true,  lbl: 'Modo: Edición' }
    }[m] || { g: false, a: true, mo: false, b: false, c: false, edit: false, lbl: 'Modo: Solo lectura' };
    el('btnGrabar').disabled = !on.g;
    el('btnAgregar').disabled = !on.a;
    el('btnModificar').disabled = !on.mo;
    el('btnBorrar').disabled = !on.b;
    el('btnCancelar').disabled = !on.c;
    setFichaEdit(on.edit);
    var extra = el('cNom').value;
    el('lblModoClas').textContent = on.lbl + (((m === 'consulta' || m === 'edicion') && extra) ? (' · ' + extra) : '');
  }
  function upsert(item) {
    var found = false;
    data.items = (data.items || []).map(function (it) {
      if (String(it.id) === String(item.id)) { found = true; return item; }
      return it;
    });
    if (!found) data.items.push(item);
  }
  function abrir(id) {
    var it = (data.items || []).filter(function (x) { return String(x.id) === String(id); })[0];
    if (!it) return;
    el('cId').value = it.id;
    el('cNom').value = it.nom;
    el('cAct').checked = !!it.activo;
    fillPadre(it.padre || '');
    fillTabla(it.id);
    setModo('consulta');
  }
  function postItem(extra) {
    var nom = (el('cNom').value || '').trim();
    el('clErr').hidden = true;
    document.querySelectorAll('.is-bad').forEach(function (x) { x.classList.remove('is-bad'); });
    function falta(id, m) { el('clErr').innerHTML = '<strong>Revisá estos datos</strong><ul><li>' + m + '</li></ul>'; el('clErr').hidden = false; el(id).classList.add('is-bad'); el(id).focus(); }
    if (!nom) { falta('cNom', 'La descripción es obligatoria.'); return; }
    var n = nivel();
    var padre = n > 1 ? el('cPadre').value : '';
    if (n > 1 && !padre) { falta('cPadre', 'Elegí el padre del nivel anterior.'); return; }
    var body = { id: el('cId').value, nivel: n, nom: nom, padre: padre, activo: el('cAct').checked };
    if (extra) Object.keys(extra).forEach(function (k) { body[k] = extra[k]; });
    fetch('dashboardLitoral.php?menu=articulos&item=clasificacion&ajax=save-item', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { litErr('clErr', d.error || 'No se pudo grabar.'); return; }
      say(d.msg || 'Listo.');
      if (!d.item) return;
      upsert(d.item);
      limpiarItem();
      fillTabla('');
      setModo('idle');
    });
  }
  el('cNivel').addEventListener('change', function () {
    limpiarItem();
    fillTabla('');
    setModo('idle');
  });
  document.querySelector('#tblClas tbody').addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    abrir(tr.getAttribute('data-id'));
  });
  el('btnAgregar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiarItem();
    fillTabla('');
    setModo('alta');
    el('cNom').focus();
    say('Alta: cargá la descripción' + (nivel() > 1 ? ' y el padre.' : '.'));
  });
  el('btnModificar').addEventListener('click', function () {
    if (this.disabled) return;
    setModo('edicion');
    el('cNom').focus();
  });
  el('btnBorrar').addEventListener('click', function () {
    if (this.disabled) return;
    if (!window.confirm('¿Inhabilitar ' + (el('cNom').value || 'el ítem') + '?')) return;
    el('cAct').checked = false;
    postItem({ activo: false });
  });
  el('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    postItem();
  });
  el('btnCancelar').addEventListener('click', function () {
    if (this.disabled) return;
    limpiarItem();
    fillTabla('');
    setModo('idle');
  });
  fillPadre('');
  fillTabla('');
  setFichaEdit(false);
  setModo('idle');
})();
</script>
JS;
}
