<?php
/**
 * Artículos › Etiquetas: impresión A4 para góndola (3×8 o 2×7).
 * Se arma una lista acumulando: rango de artículos, rango de proveedores o un artículo suelto.
 */

function litoral_eti_ajax()
{
    $ajax = (string)($_GET['ajax'] ?? '');
    $pdo = litoral_db();
    if (!$pdo) {
        litoral_json(['ok' => false, 'error' => 'No se pudo abrir la base.']);
    }
    try {
        if ($ajax === 'buscar') {
            litoral_json(['ok' => true, 'items' => litoral_eti_buscar($pdo, (string)($_GET['q'] ?? ''), (string)($_GET['tipo'] ?? 'todos'))]);
        }
        if ($ajax === 'datos') {
            $f = $_GET;
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $f = array_merge($f, litoral_body());
            }
            litoral_json(['ok' => true] + litoral_eti_datos($pdo, $f));
        }
        if ($ajax === 'precios') {
            $body = $_SERVER['REQUEST_METHOD'] === 'POST' ? litoral_body() : $_GET;
            litoral_json(['ok' => true] + litoral_eti_precios($pdo, $body));
        }
        litoral_json(['ok' => false, 'error' => 'Pedido no reconocido.']);
    } catch (DomainException $e) {
        litoral_json(['ok' => false, 'error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('litoral_eti: ' . $e->getMessage());
        litoral_json(['ok' => false, 'error' => 'No se pudieron cargar las etiquetas.']);
    }
}

function litoral_eti_tipo($v)
{
    $t = litoral_tab_str($v);
    return in_array($t, ['todos', 'art', 'kit'], true) ? $t : 'todos';
}

function litoral_eti_buscar(PDO $pdo, $q, $tipo)
{
    $tipo = litoral_eti_tipo($tipo);
    $cod = 'LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))';
    $sql = 'SELECT TOP 40 ' . $cod . ' AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre,
            RTRIM(ISNULL(a.CodigoB,\'\')) AS barras, a.Kit,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $cod . ') THEN 1 ELSE 0 END AS en_kit
        FROM Articulos a
        WHERE ISNULL(a.Activo, \'S\') <> \'N\'';
    $args = [];
    $q = trim((string)$q);
    if ($q !== '') {
        $sql .= ' AND (a.Descripcion LIKE ? OR CAST(a.Codigo AS varchar(40)) LIKE ? OR ISNULL(a.CodigoB,\'\') LIKE ?)';
        $like = '%' . $q . '%';
        $args = [$like, $like, $like];
    }
    $sql .= ' ORDER BY a.Descripcion, ' . $cod;
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $items = [];
    foreach ($st->fetchAll() as $r) {
        $kit = (int)$r['en_kit'] === 1 || strtoupper(litoral_tab_str($r['Kit'] ?? '')) === 'S';
        if ($tipo === 'art' && $kit) {
            continue;
        }
        if ($tipo === 'kit' && !$kit) {
            continue;
        }
        $items[] = [
            'codigo' => litoral_tab_str($r['codigo']),
            'nombre' => litoral_tab_str($r['nombre']),
            'extra' => ($kit ? 'Kit' : 'Artículo')
                . (litoral_tab_str($r['barras']) !== '' ? ' · ' . litoral_tab_str($r['barras']) : ''),
            'kit' => $kit,
        ];
    }
    return $items;
}

function litoral_eti_datos(PDO $pdo, array $f)
{
    litoral_lp_ensure($pdo);
    $listas = litoral_lp_listas($pdo);
    $lista = litoral_tab_str($f['lista'] ?? '1');
    if (!isset($listas[$lista])) {
        throw new DomainException('Elegí una lista de precios válida.');
    }
    $modo = litoral_tab_str($f['modo'] ?? 'art');
    if (!in_array($modo, ['art', 'prv', 'uno', 'cods'], true)) {
        throw new DomainException('Elegí cómo agregar: por artículo, por proveedor o uno suelto.');
    }
    $tipo = litoral_eti_tipo($f['tipo'] ?? 'todos');
    $soloPrecio = !empty($f['soloPrecio']);
    $nodo = litoral_tab_str($f['nodo'] ?? '');
    $codExpr = 'LTRIM(RTRIM(CAST(a.Codigo AS varchar(40))))';
    $sql = 'SELECT ' . $codExpr . ' AS codigo, RTRIM(ISNULL(a.Descripcion,\'\')) AS nombre,
            RTRIM(ISNULL(a.CodigoB,\'\')) AS barras, a.Kit, a.CodP,
            CASE WHEN EXISTS (SELECT 1 FROM kit_cab k WHERE LTRIM(RTRIM(k.kit_cod)) = ' . $codExpr . ') THEN 1 ELSE 0 END AS en_kit
        FROM Articulos a
        WHERE ISNULL(a.Activo, \'S\') <> \'N\'';
    $args = [];

    if ($modo === 'cods') {
        $cods = $f['codigos'] ?? [];
        if (!is_array($cods)) {
            $cods = array_filter(array_map('trim', explode(',', (string)$cods)));
        }
        $cods = array_values(array_unique(array_filter(array_map('litoral_tab_str', $cods))));
        if (!$cods) {
            throw new DomainException('No hay artículos para cargar en etiquetas.');
        }
        if (count($cods) > 500) {
            $cods = array_slice($cods, 0, 500);
        }
        $ph = implode(',', array_fill(0, count($cods), '?'));
        $sql .= ' AND ' . $codExpr . ' IN (' . $ph . ')';
        $args = $cods;
    } elseif ($modo === 'uno') {
        $id = litoral_tab_str($f['cod'] ?? '');
        if ($id === '') {
            throw new DomainException('Elegí el artículo a agregar.');
        }
        $sql .= ' AND ' . $codExpr . ' = ?';
        $args[] = $id;
    } elseif ($modo === 'art') {
        $artD = litoral_tab_str($f['artD'] ?? '');
        $artH = litoral_tab_str($f['artH'] ?? '');
        if ($artD === '' && $artH === '') {
            throw new DomainException('Indicá desde y/o hasta artículo (código).');
        }
        if ($artD !== '' && $artH !== '' && strcasecmp($artD, $artH) > 0) {
            throw new DomainException('El desde artículo no puede ser mayor que el hasta.');
        }
        if ($artD !== '') {
            $sql .= ' AND ' . $codExpr . ' >= ?';
            $args[] = $artD;
        }
        if ($artH !== '') {
            $sql .= ' AND ' . $codExpr . ' <= ?';
            $args[] = $artH;
        }
    } else { // prv
        $prvD = litoral_tab_str($f['prvD'] ?? '');
        $prvH = litoral_tab_str($f['prvH'] ?? '');
        if ($prvD === '' && $prvH === '') {
            throw new DomainException('Indicá desde y/o hasta proveedor.');
        }
        if ($prvD !== '' && $prvH !== '' && (int)$prvD > (int)$prvH) {
            throw new DomainException('El desde proveedor no puede ser mayor que el hasta.');
        }
        if ($prvD !== '') {
            $sql .= ' AND a.CodP >= ?';
            $args[] = (int)$prvD;
        }
        if ($prvH !== '') {
            $sql .= ' AND a.CodP <= ?';
            $args[] = (int)$prvH;
        }
    }

    $sql .= ' ORDER BY ' . $codExpr;
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $enNodo = $nodo !== '' ? litoral_stm_clasif_codigos($nodo) : null;
    $conf = litoral_fe_conf($pdo);
    $rows = [];
    $omit = 0;
    foreach ($st->fetchAll() as $r) {
        $c = litoral_tab_str($r['codigo']);
        if ($enNodo !== null && !isset($enNodo[$c])) {
            continue;
        }
        $kit = (int)$r['en_kit'] === 1 || strtoupper(litoral_tab_str($r['Kit'] ?? '')) === 'S';
        if ($tipo === 'art' && $kit) {
            continue;
        }
        if ($tipo === 'kit' && !$kit) {
            continue;
        }
        $precio = null;
        try {
            $art = litoral_fe_art($pdo, $c, $lista, $conf, true);
            $precio = ((float)$art['precio'] > 0) ? (float)$art['precio'] : null;
        } catch (Throwable $e) {
            $precio = null;
        }
        if ($soloPrecio && $precio === null) {
            $omit++;
            continue;
        }
        $barras = litoral_tab_str($r['barras']);
        if ($barras === '' || $barras === '0') {
            $barras = $c;
        }
        $rows[] = [
            'codigo' => $c,
            'nombre' => litoral_tab_str($r['nombre']),
            'barras' => $barras,
            'kit' => $kit,
            'precio' => $precio,
            'copias' => 1,
        ];
        if (count($rows) >= 500) {
            break;
        }
    }
    if (!$rows && $modo === 'uno') {
        throw new DomainException('No se encontró ese artículo activo (o no cumple el tipo / clasificación / precio).');
    }
    return [
        'lista' => ['id' => $lista, 'nom' => $listas[$lista]['nom'], 'desc' => $listas[$lista]['desc']],
        'rows' => $rows,
        'omit' => $omit,
        'tope' => count($rows) >= 500,
        'modo' => $modo,
    ];
}

function litoral_eti_precios(PDO $pdo, array $f)
{
    litoral_lp_ensure($pdo);
    $listas = litoral_lp_listas($pdo);
    $lista = litoral_tab_str($f['lista'] ?? '1');
    if (!isset($listas[$lista])) {
        throw new DomainException('Elegí una lista de precios válida.');
    }
    $cods = $f['codigos'] ?? [];
    if (!is_array($cods)) {
        $cods = array_filter(array_map('trim', explode(',', (string)$cods)));
    }
    $cods = array_values(array_unique(array_filter(array_map('litoral_tab_str', $cods))));
    if (count($cods) > 500) {
        throw new DomainException('Demasiados artículos para actualizar precios.');
    }
    $conf = litoral_fe_conf($pdo);
    $map = [];
    foreach ($cods as $c) {
        $precio = null;
        try {
            $art = litoral_fe_art($pdo, $c, $lista, $conf, true);
            $precio = ((float)$art['precio'] > 0) ? (float)$art['precio'] : null;
        } catch (Throwable $e) {
            $precio = null;
        }
        $map[$c] = $precio;
    }
    return [
        'lista' => ['id' => $lista, 'nom' => $listas[$lista]['nom'], 'desc' => $listas[$lista]['desc']],
        'precios' => $map,
    ];
}

function litoral_sim_etiquetas()
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    litoral_lp_ensure($pdo);
    $listas = litoral_lp_listas($pdo);
    $lo = '';
    foreach ($listas as $l) {
        $lo .= '<option value="' . coscal_h($l['id']) . '"' . ($l['id'] === '1' ? ' selected' : '') . '>'
            . coscal_h($l['id'] . ' · ' . $l['nom']) . '</option>';
    }
    $prvs = litoral_stm_proveedores($pdo);
    uksort($prvs, static function ($a, $b) {
        return (int)$a <=> (int)$b;
    });
    $po = '';
    foreach ($prvs as $cod => $nom) {
        $po .= '<option value="' . coscal_h($cod) . '">' . coscal_h($cod . ' · ' . $nom) . '</option>';
    }
    $co = '<option value="">Todas</option>';
    foreach (litoral_stm_clasif_opciones() as $o) {
        $co .= '<option value="' . coscal_h($o[0]) . '">' . coscal_h($o[1]) . '</option>';
    }

    echo '<div class="cli-abm lit-inf lit-eti">';
    echo '<p class="abm-hint">Armá la lista de etiquetas sumando de a poco: un rango de artículos, un rango de proveedores o un artículo suelto. '
        . 'Cada <strong>Agregar a la lista</strong> acumula (no borra lo anterior). El precio es el final con IVA, como en Emitir factura.</p>';

    echo '<section class="abm-ficha no-print" id="etiOpts">';
    litoral_cli_sec_open('Impresión');
    echo '<div class="w2"><label for="fLista">Lista de precios</label><select id="fLista">' . ($lo ?: '<option value="">(sin listas)</option>') . '</select></div>';
    echo '<div class="w2"><label for="fTipo">Tipo</label><select id="fTipo"><option value="todos">Artículos y kits</option><option value="art">Solo artículos</option><option value="kit">Solo kits</option></select></div>';
    echo '<div class="w2"><label for="fGrilla">Etiquetas por hoja</label><select id="fGrilla"><option value="3x8">3 × 8 (24, chicas)</option><option value="2x7">2 × 7 (14, más grandes)</option></select></div>';
    echo '<div class="w2"><label for="fSimbolo">Código en etiqueta</label><select id="fSimbolo">'
        . '<option value="barra">Código de barras</option>'
        . '<option value="qr">Código QR</option>'
        . '</select></div>';
    echo '<div class="w4"><label for="fNodo">Clasificación (opcional)</label><select id="fNodo">' . $co . '</select></div>';
    litoral_inf_chk('fSoloPrecio', 'Al agregar, omitir sin precio en la lista', true);
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha no-print" id="etiFiltro">';
    litoral_cli_sec_open('Agregar a la lista');
    echo '<div class="w3"><label for="fModo">Filtrar por</label><select id="fModo">'
        . '<option value="art">Rango de artículos</option>'
        . '<option value="prv">Rango de proveedores</option>'
        . '<option value="uno">Un artículo</option>'
        . '</select></div>';

    echo '<div class="w3 live-search eti-m-art eti-art-ini"><label for="fArtD">Desde artículo</label>'
        . '<input id="fArtD" type="text" maxlength="40" autocomplete="off" placeholder="Código, descripción o barras…">'
        . '<div id="suggestArtD" class="suggest" hidden></div></div>';
    echo '<div class="w9 eti-m-art eti-nom-sel" id="fArtDNom" aria-live="polite"></div>';
    echo '<div class="w3 live-search eti-m-art eti-art-ini"><label for="fArtH">Hasta artículo</label>'
        . '<input id="fArtH" type="text" maxlength="40" autocomplete="off" placeholder="Código, descripción o barras…">'
        . '<div id="suggestArtH" class="suggest" hidden></div></div>';
    echo '<div class="w9 eti-m-art eti-nom-sel" id="fArtHNom" aria-live="polite"></div>';

    echo '<div class="w4 eti-m-prv" hidden><label for="fPrvD">Desde proveedor</label><select id="fPrvD"><option value="">(el primero)</option>' . $po . '</select></div>';
    echo '<div class="w4 eti-m-prv" hidden><label for="fPrvH">Hasta proveedor</label><select id="fPrvH"><option value="">(el último)</option>' . $po . '</select></div>';

    echo '<div class="w6 live-search eti-m-uno" hidden><label for="fUno">Artículo</label>'
        . '<input id="fUno" type="text" maxlength="80" autocomplete="off" placeholder="Código, descripción o barras…">'
        . '<input type="hidden" id="fUnoCod" value="">'
        . '<div id="suggestEti" class="suggest" hidden></div></div>';

    echo '<p class="abm-hint w12" id="etiModoHint">Escribí y elegí de la lista. Podés dejar desde o hasta vacío.</p>';

    echo '<div id="etiErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions w12">';
    echo '<button type="button" class="btn" id="btnAdd">Agregar a la lista</button>';
    echo '<button type="button" class="btn secondary" id="btnVaciar" disabled>Vaciar lista</button>';
    echo '<button type="button" class="btn secondary" id="btnPrint" disabled>Imprimir</button>';
    echo '</div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<section class="abm-ficha no-print" id="etiSel" hidden>';
    litoral_cli_sec_open('Lista para imprimir');
    echo '<p class="abm-hint w12" id="etiResumen"></p>';
    echo '<div class="w12 form-actions" style="margin:0 0 8px">';
    echo '<button type="button" class="btn secondary" id="btnTodo">Marcar todos</button>';
    echo '<button type="button" class="btn secondary" id="btnNada">Desmarcar</button>';
    echo '<label class="check" style="margin-left:12px">Copias a todos <input id="fCopiasAll" type="number" min="1" max="99" value="1" style="width:4em;margin-left:6px"></label>';
    echo '</div>';
    echo '<div class="w12"><div class="cat-scroll lp-scroll"><table class="cat-det fe-det" id="etiTabla"><thead>'
        . '<tr><th style="width:36px"></th><th>Código</th><th>Artículo</th><th>Barras</th><th class="num">Precio</th><th style="width:70px">Copias</th><th style="width:44px"></th></tr>'
        . '</thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';

    echo '<div class="eti-print" id="etiPrint" hidden aria-hidden="true"></div>';
    echo '</div>';

    echo '<script>window.LIT_ETI = ' . json_encode(['usuario' => litoral_usuario()], JSON_UNESCAPED_UNICODE) . ';</script>';
    echo '<script src="assets/qrcode.min.js"></script>';
    echo <<<'JS'
<script>
(function () {
  var BASE = 'dashboardLitoral.php?menu=articulos&item=etiquetas&ajax=';
  var toast = document.getElementById('toast');
  if (!toast) { toast = document.createElement('div'); toast.id = 'toast'; toast.className = 'toast'; document.body.appendChild(toast); }
  var timer, rows = [], byCod = {}, ocupado = false, sugTimer = null;
  function say(t) { toast.textContent = t; toast.classList.add('show'); clearTimeout(timer); timer = setTimeout(function () { toast.classList.remove('show'); }, 3200); }
  function el(id) { return document.getElementById(id); }
  function val(id) { var n = el(id); return n ? String(n.value || '').trim() : ''; }
  function chk(id) { var n = el(id); return !!(n && n.checked); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  function money(n) {
    return n == null ? '—' : Number(n).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function qs(f) {
    return Object.keys(f).filter(function (k) { return f[k] !== '' && f[k] != null; }).map(function (k) {
      return k + '=' + encodeURIComponent(f[k]);
    }).join('&');
  }
  function fallo(msg) {
    var box = el('etiErr');
    box.innerHTML = '<strong>Revisá</strong><ul><li>' + esc(msg) + '</li></ul>';
    box.hidden = false;
  }
  function modo() { return val('fModo') || 'art'; }
  var hints = {
    art: 'Escribí y elegí de la lista (código, descripción o barras). Podés dejar desde o hasta vacío.',
    prv: 'Elegí desde y/o hasta proveedor. Suma los artículos activos de ese rango.',
    uno: 'Escribí, elegí el artículo de la lista y tocá Agregar.'
  };
  function setArtNom(nomId, nom) {
    var n = el(nomId);
    if (!n) return;
    n.textContent = nom || '';
    n.title = nom || '';
  }
  function mostrarModo() {
    var m = modo();
    document.querySelectorAll('.eti-m-art').forEach(function (n) { n.hidden = m !== 'art'; });
    document.querySelectorAll('.eti-m-prv').forEach(function (n) { n.hidden = m !== 'prv'; });
    document.querySelectorAll('.eti-m-uno').forEach(function (n) { n.hidden = m !== 'uno'; });
    document.querySelectorAll('#etiFiltro .suggest').forEach(function (n) { n.hidden = true; n.innerHTML = ''; });
    if (m !== 'art') {
      setArtNom('fArtDNom', '');
      setArtNom('fArtHNom', '');
    }
    el('etiModoHint').textContent = hints[m] || '';
  }
  /* Enter / elegir sugerencia → foco al siguiente (regla ABM). */
  function enfocar(n) {
    if (!n || n.disabled || n.offsetParent === null) return;
    n.focus();
    if (n.tagName === 'INPUT' && (n.type === 'text' || n.type === 'search' || !n.type)) {
      try { n.select(); } catch (e) {}
    }
  }
  function trasElegir(inp) {
    if (!inp) return;
    if (inp.id === 'fModo') {
      var m = modo();
      if (m === 'art') enfocar(el('fArtD'));
      else if (m === 'prv') enfocar(el('fPrvD'));
      else enfocar(el('fUno'));
      return;
    }
    if (inp.id === 'fArtD') { enfocar(el('fArtH')); return; }
    if (inp.id === 'fArtH' || inp.id === 'fUno' || inp.id === 'fPrvH') { enfocar(el('btnAdd')); return; }
    if (inp.id === 'fPrvD') { enfocar(el('fPrvH')); return; }
  }
  var porTecla = false;
  el('fModo').addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== 'Tab') porTecla = true;
  });
  el('fModo').addEventListener('change', function () {
    mostrarModo();
    if (!porTecla) setTimeout(function () { trasElegir(el('fModo')); }, 0);
    porTecla = false;
  });
  ['fPrvD', 'fPrvH'].forEach(function (id) {
    var n = el(id), tecla = false;
    n.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== 'Tab') tecla = true;
      if (e.key === 'Enter') { e.preventDefault(); trasElegir(n); }
    });
    n.addEventListener('change', function () {
      if (!tecla) setTimeout(function () { trasElegir(n); }, 0);
      tecla = false;
    });
  });

  /* Suggest compartido: desde/hasta artículo y uno suelto */
  function wireSug(inpId, boxId, onPick) {
    var inp = el(inpId), box = el(boxId), t = null;
    function cerrar() { box.hidden = true; box.innerHTML = ''; }
    function pintar(items) {
      if (!items.length) {
        box.innerHTML = '<div class="suggest-empty">Sin coincidencias</div>';
        box.hidden = false;
        return;
      }
      box.innerHTML = items.map(function (it) {
        return '<button type="button" class="suggest-item" data-cod="' + esc(it.codigo) + '" data-nom="' + esc(it.nombre) + '"><strong>'
          + esc(it.codigo) + ' · ' + esc(it.nombre) + '</strong><span>' + esc(it.extra || '') + '</span></button>';
      }).join('');
      box.hidden = false;
    }
    function pedir(forzar) {
      var q = String(inp.value || '').trim();
      // Al tipear hace falta texto; Enter vacío (forzar) lista todos, como en Artículos / Clientes.
      if (!q && !forzar) { cerrar(); return; }
      fetch(BASE + 'buscar&' + qs({ q: q, tipo: val('fTipo') }), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { cerrar(); return; }
          pintar(d.items || []);
        }).catch(function () { cerrar(); });
    }
    function elegir(cod, nom) {
      onPick(cod, nom);
      cerrar();
      trasElegir(inp);
    }
    inp.addEventListener('input', function () {
      clearTimeout(t);
      t = setTimeout(function () { pedir(false); }, 220);
    });
    inp.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { cerrar(); return; }
      if (e.key !== 'Enter') return;
      e.preventDefault();
      var first = box.querySelector('.suggest-item');
      if (first) {
        elegir(first.getAttribute('data-cod') || '', first.getAttribute('data-nom') || '');
        return;
      }
      // Vacío → listar todos; con texto sin lista aún → buscar.
      pedir(true);
    });
    box.addEventListener('click', function (e) {
      var b = e.target.closest('.suggest-item');
      if (!b) return;
      elegir(b.getAttribute('data-cod') || '', b.getAttribute('data-nom') || '');
    });
    inp.addEventListener('focus', function () {
      if (String(inp.value || '').trim()) pedir(false);
    });
  }
  wireSug('fArtD', 'suggestArtD', function (cod, nom) {
    el('fArtD').value = cod;
    setArtNom('fArtDNom', nom);
  });
  wireSug('fArtH', 'suggestArtH', function (cod, nom) {
    el('fArtH').value = cod;
    setArtNom('fArtHNom', nom);
  });
  wireSug('fUno', 'suggestEti', function (cod, nom) {
    el('fUnoCod').value = cod;
    el('fUno').value = cod + ' · ' + nom;
  });
  el('fArtD').addEventListener('input', function () { setArtNom('fArtDNom', ''); });
  el('fArtH').addEventListener('input', function () { setArtNom('fArtHNom', ''); });
  el('fUno').addEventListener('input', function () { el('fUnoCod').value = ''; });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.live-search')) {
      document.querySelectorAll('#etiFiltro .suggest').forEach(function (n) { n.hidden = true; });
    }
  });
  mostrarModo();

  function guardarCopias() {
    el('etiTabla').querySelectorAll('tbody tr[data-cod]').forEach(function (tr) {
      var c = tr.getAttribute('data-cod');
      var cp = tr.querySelector('.eti-cop');
      var ck = tr.querySelector('.eti-chk');
      if (byCod[c]) {
        byCod[c].copias = Math.max(1, Math.min(99, parseInt(cp && cp.value, 10) || 1));
        byCod[c]._chk = !!(ck && ck.checked);
      }
    });
    rows = Object.keys(byCod).sort().map(function (c) { return byCod[c]; });
  }

  function pintarTabla() {
    rows = Object.keys(byCod).sort(function (a, b) {
      return a < b ? -1 : (a > b ? 1 : 0);
    }).map(function (c) { return byCod[c]; });
    var tb = el('etiTabla').querySelector('tbody');
    tb.innerHTML = rows.map(function (r) {
      var on = r._chk !== false;
      return '<tr data-cod="' + esc(r.codigo) + '">'
        + '<td><input type="checkbox" class="eti-chk"' + (on ? ' checked' : '') + '></td>'
        + '<td>' + esc(r.codigo) + (r.kit ? ' <span class="fe-tag">Kit</span>' : '') + '</td>'
        + '<td>' + esc(r.nombre) + '</td>'
        + '<td>' + esc(r.barras) + '</td>'
        + '<td class="num">' + (r.precio == null ? '—' : '$ ' + money(r.precio)) + '</td>'
        + '<td><input type="number" class="eti-cop" min="1" max="99" value="' + (r.copias || 1) + '"></td>'
        + '<td><button type="button" class="btn secondary eti-del" title="Quitar">×</button></td>'
        + '</tr>';
    }).join('') || '<tr><td colspan="7">La lista está vacía. Agregá con el filtro de arriba.</td></tr>';
    el('etiSel').hidden = false;
    el('btnPrint').disabled = !rows.length;
    el('btnVaciar').disabled = !rows.length;
    var conPre = rows.filter(function (r) { return r.precio != null; }).length;
    el('etiResumen').textContent = rows.length
      ? (rows.length + ' en la lista · ' + conPre + ' con precio · lista ' + val('fLista'))
      : 'Lista vacía.';
  }

  function mergeRows(nuevos) {
    guardarCopias();
    var add = 0, skip = 0;
    (nuevos || []).forEach(function (r) {
      if (byCod[r.codigo]) { skip++; return; }
      byCod[r.codigo] = {
        codigo: r.codigo, nombre: r.nombre, barras: r.barras, kit: !!r.kit,
        precio: r.precio, copias: r.copias || 1, _chk: true
      };
      add++;
    });
    pintarTabla();
    return { add: add, skip: skip };
  }

  function filtroAdd() {
    var m = modo();
    var f = {
      modo: m, lista: val('fLista'), tipo: val('fTipo'), nodo: val('fNodo'),
      soloPrecio: chk('fSoloPrecio') ? 1 : ''
    };
    if (m === 'art') { f.artD = val('fArtD'); f.artH = val('fArtH'); }
    if (m === 'prv') { f.prvD = val('fPrvD'); f.prvH = val('fPrvH'); }
    if (m === 'uno') { f.cod = val('fUnoCod') || val('fUno'); }
    return f;
  }

  el('btnAdd').addEventListener('click', function () {
    if (ocupado) return;
    el('etiErr').hidden = true;
    if (!val('fLista')) { fallo('Elegí una lista de precios.'); return; }
    var f = filtroAdd();
    if (f.modo === 'art' && !f.artD && !f.artH) { fallo('Indicá desde y/o hasta artículo (código).'); return; }
    if (f.modo === 'prv' && !f.prvD && !f.prvH) { fallo('Indicá desde y/o hasta proveedor.'); return; }
    if (f.modo === 'uno' && !f.cod) { fallo('Buscá y elegí un artículo de la lista.'); return; }
    ocupado = true;
    el('btnAdd').disabled = true;
    fetch(BASE + 'datos&' + qs(f), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { fallo(d.error || 'Error.'); return; }
        var m = mergeRows(d.rows || []);
        var msg = m.add + ' agregado(s)';
        if (m.skip) msg += ' · ' + m.skip + ' ya estaban';
        if (d.omit) msg += ' · ' + d.omit + ' sin precio omitido(s)';
        if (d.tope) msg += ' · tope 500 en este agregado';
        if (!m.add && !m.skip) msg = d.omit ? ('Ninguno con precio (' + d.omit + ' omitido(s)).') : 'Ningún artículo para ese filtro.';
        say(msg);
        if (m.add) el('etiSel').scrollIntoView({ behavior: 'smooth', block: 'start' });
      })
      .catch(function () { fallo('Error de conexión.'); })
      .finally(function () { ocupado = false; el('btnAdd').disabled = false; });
  });

  el('btnVaciar').addEventListener('click', function () {
    if (!rows.length) return;
    if (!confirm('¿Vaciar toda la lista de etiquetas?')) return;
    byCod = {};
    rows = [];
    pintarTabla();
    say('Lista vacía.');
  });

  el('etiTabla').addEventListener('click', function (e) {
    var b = e.target.closest('.eti-del');
    if (!b) return;
    var tr = b.closest('tr[data-cod]');
    if (!tr) return;
    guardarCopias();
    delete byCod[tr.getAttribute('data-cod')];
    pintarTabla();
  });

  el('btnTodo').addEventListener('click', function () {
    el('etiTabla').querySelectorAll('.eti-chk').forEach(function (n) { n.checked = true; });
  });
  el('btnNada').addEventListener('click', function () {
    el('etiTabla').querySelectorAll('.eti-chk').forEach(function (n) { n.checked = false; });
  });
  el('fCopiasAll').addEventListener('change', function () {
    var n = Math.max(1, Math.min(99, parseInt(this.value, 10) || 1));
    this.value = n;
    el('etiTabla').querySelectorAll('.eti-cop').forEach(function (inp) { inp.value = n; });
  });

  el('fLista').addEventListener('change', function () {
    if (!Object.keys(byCod).length) return;
    var codigos = Object.keys(byCod);
    fetch(BASE + 'precios', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ lista: val('fLista'), codigos: codigos })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { say(d.error || 'No se actualizaron precios.'); return; }
      Object.keys(d.precios || {}).forEach(function (c) {
        if (byCod[c]) byCod[c].precio = d.precios[c];
      });
      pintarTabla();
      say('Precios actualizados a lista ' + d.lista.id + '.');
    }).catch(function () { say('No se pudieron actualizar los precios.'); });
  });

  /* Preferencia barras/QR (se recuerda en esta PC). */
  try {
    var simGuard = localStorage.getItem('litoral_eti_simbolo');
    if (simGuard === 'qr' || simGuard === 'barra') el('fSimbolo').value = simGuard;
  } catch (e) {}
  el('fSimbolo').addEventListener('change', function () {
    try { localStorage.setItem('litoral_eti_simbolo', val('fSimbolo')); } catch (e) {}
  });

  /* Code128B → SVG */
  var C128 = (function () {
    var B = [212222,222122,222221,121223,121322,131222,122213,122312,132212,221213,221312,231212,112232,122132,122231,113222,123122,123221,223211,221132,221231,213212,223112,312131,311222,321122,321221,312212,322112,322211,212123,212321,232121,111323,131123,131321,112313,132113,132311,211313,231113,231311,112133,112331,132131,113123,113321,133121,313121,211331,231131,213113,213311,213131,311123,311321,331121,312113,312311,332111,314111,221411,431111,111224,111422,121124,121421,141122,141221,112214,112412,122114,122411,142112,142211,241211,221114,413111,241112,134111,111242,121142,121241,114212,124112,124211,411212,421112,421211,212141,214121,412121,111143,111341,131141,114113,114311,411113,411311,113141,114131,311141,411131,211412,211214,211232,2331112];
    function digits(n) {
      var s = String(n), out = [];
      for (var i = 0; i < s.length; i++) out.push(+s.charAt(i));
      return out;
    }
    function encode(text) {
      text = String(text || '').replace(/[^\x20-\x7E]/g, '?');
      if (!text) text = ' ';
      var codes = [104], sum = 104;
      for (var i = 0; i < text.length; i++) {
        var c = text.charCodeAt(i) - 32;
        codes.push(c);
        sum += c * (i + 1);
      }
      codes.push(sum % 103);
      codes.push(106);
      return codes;
    }
    function svg(text, w, h) {
      var codes = encode(text), bars = [], x = 0;
      codes.forEach(function (c) {
        var d = digits(B[c]);
        for (var i = 0; i < d.length; i++) {
          if (i % 2 === 0) bars.push([x, d[i]]);
          x += d[i];
        }
      });
      var unit = (w / x);
      var parts = bars.map(function (b) {
        return '<rect x="' + (b[0] * unit).toFixed(2) + '" y="0" width="' + (b[1] * unit).toFixed(2) + '" height="' + h + '"/>';
      }).join('');
      return '<svg xmlns="http://www.w3.org/2000/svg" class="eti-bc" viewBox="0 0 ' + w + ' ' + h + '" width="' + w + '" height="' + h + '" preserveAspectRatio="none" aria-hidden="true">' + parts + '</svg>';
    }
    return { svg: svg };
  })();

  /* QR → PNG data URL (assets/qrcode.min.js). */
  var qrHold = null;
  function qrImg(text, size) {
    if (typeof QRCode === 'undefined') return '';
    if (!qrHold) {
      qrHold = document.createElement('div');
      qrHold.id = 'etiQrHold';
      qrHold.setAttribute('aria-hidden', 'true');
      qrHold.style.cssText = 'position:absolute;left:-9999px;top:0;width:' + size + 'px;height:' + size + 'px;';
      document.body.appendChild(qrHold);
    }
    qrHold.innerHTML = '';
    try {
      new QRCode(qrHold, {
        text: String(text || ' '),
        width: size,
        height: size,
        correctLevel: QRCode.CorrectLevel.M
      });
    } catch (e) { return ''; }
    var canvas = qrHold.querySelector('canvas');
    var img = qrHold.querySelector('img');
    var src = canvas ? canvas.toDataURL('image/png') : (img ? img.src : '');
    return src ? '<img class="eti-qr" src="' + src + '" width="' + size + '" height="' + size + '" alt="">' : '';
  }

  function simboloHtml(texto, grilla) {
    if (val('fSimbolo') === 'qr') {
      return qrImg(texto, grilla === '2x7' ? 72 : 56);
    }
    return C128.svg(texto, 220, 36);
  }

  function seleccion() {
    guardarCopias();
    var out = [];
    el('etiTabla').querySelectorAll('tbody tr[data-cod]').forEach(function (tr) {
      var c = tr.getAttribute('data-cod');
      var ck = tr.querySelector('.eti-chk');
      var cp = tr.querySelector('.eti-cop');
      if (!ck || !ck.checked || !byCod[c]) return;
      var n = Math.max(1, Math.min(99, parseInt(cp && cp.value, 10) || 1));
      out.push({ row: byCod[c], copias: n });
    });
    return out;
  }

  function armarHoja() {
    var sel = seleccion();
    if (!sel.length) { fallo('Marcá al menos un artículo de la lista.'); return null; }
    var grilla = val('fGrilla') === '2x7' ? '2x7' : '3x8';
    var esQr = val('fSimbolo') === 'qr';
    if (esQr && typeof QRCode === 'undefined') {
      fallo('No se pudo cargar el generador de QR. Probá recargar la página o usá código de barras.');
      return null;
    }
    var html = '<div class="eti-hoja eti-' + grilla + (esQr ? ' eti-con-qr' : '') + '">';
    var tot = 0;
    sel.forEach(function (s) {
      for (var k = 0; k < s.copias; k++) {
        tot++;
        var r = s.row;
        var sim = simboloHtml(r.barras, grilla);
        html += '<article class="eti-label' + (esQr ? ' is-qr' : '') + '">'
          + '<div class="eti-nom">' + esc(r.nombre) + '</div>'
          + (esQr
            ? '<div class="eti-mid"><div class="eti-pre">' + (r.precio == null ? 'Sin precio' : '$ ' + money(r.precio)) + '</div>' + sim + '</div>'
            : '<div class="eti-pre">' + (r.precio == null ? 'Sin precio' : '$ ' + money(r.precio)) + '</div>' + sim)
          + '<div class="eti-cod"><span>' + esc(r.barras) + '</span>'
          + (r.barras !== r.codigo ? '<span class="eti-int">' + esc(r.codigo) + '</span>' : '')
          + (r.kit ? '<span class="eti-kit">KIT</span>' : '')
          + '</div></article>';
      }
    });
    html += '</div>';
    if (tot > 400) {
      fallo('Son ' + tot + ' etiquetas. Bajá las copias o desmarcá ítems (máximo 400 por impresión).');
      return null;
    }
    return { html: html, tot: tot, grilla: grilla, sim: esQr ? 'QR' : 'barras' };
  }

  el('btnPrint').addEventListener('click', function () {
    el('etiErr').hidden = true;
    var hoja = armarHoja();
    if (!hoja) return;
    var box = el('etiPrint');
    box.innerHTML = hoja.html;
    box.hidden = false;
    document.body.classList.add('eti-printing');
    setTimeout(function () {
      window.print();
      setTimeout(function () {
        document.body.classList.remove('eti-printing');
        box.hidden = true;
        box.innerHTML = '';
      }, 300);
    }, 180);
    say(hoja.tot + ' etiqueta(s) · ' + (hoja.grilla === '2x7' ? '2×7' : '3×8') + ' · ' + hoja.sim);
  });

  /* Carga desde Actualizar lista de precios/costos (sessionStorage). */
  (function cargarDesdePrecios() {
    var raw = null;
    try { raw = sessionStorage.getItem('litoral_eti_carga'); sessionStorage.removeItem('litoral_eti_carga'); } catch (e) { return; }
    if (!raw) return;
    var pack;
    try { pack = JSON.parse(raw); } catch (e) { return; }
    if (!pack || !pack.codigos || !pack.codigos.length) return;
    if (pack.lista && el('fLista')) el('fLista').value = String(pack.lista);
    ocupado = true;
    el('btnAdd').disabled = true;
    fetch(BASE + 'datos', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        modo: 'cods', lista: val('fLista') || pack.lista || '1', tipo: 'todos',
        soloPrecio: '', codigos: pack.codigos
      })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { fallo(d.error || 'No se pudieron cargar los artículos actualizados.'); return; }
      var m = mergeRows(d.rows || []);
      say(m.add + ' etiqueta(s) desde la actualización de precios'
        + (m.skip ? ' · ' + m.skip + ' ya estaban' : ''));
      if (m.add) el('etiSel').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }).catch(function () { fallo('Error al cargar los artículos actualizados.'); })
      .finally(function () { ocupado = false; el('btnAdd').disabled = false; });
  })();
})();
</script>
JS;
}
