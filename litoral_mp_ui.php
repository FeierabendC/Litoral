<?php

// Pantallas de Mercado Pago. La lógica y el ajax están en litoral_mp.php; el JS común es window.LitCC (litoral_cc_ui.php).

function litoral_sim_mp($itemId)
{
    $pdo = litoral_db();
    if (!$pdo) {
        echo '<div class="dash-empty"><strong>No se pudo abrir la base</strong></div>';
        return;
    }
    litoral_mp_ensure($pdo);
    litoral_cc_ui_comun($pdo, $itemId, 'mp');
    echo '<style>
.lit-mp .mp-check{list-style:none;margin:0;padding:0;display:grid;gap:.3rem}
.lit-mp .mp-check li{display:flex;gap:.5rem;align-items:center;font-size:.9rem}
.lit-mp .mp-check li b{display:inline-flex;width:1.3rem;height:1.3rem;border-radius:50%;align-items:center;justify-content:center;font-size:.8rem;color:#fff;background:#b91c1c}
.lit-mp .mp-check li.ok b{background:#15803d}
.lit-mp .mp-modo{display:inline-block;padding:.1rem .55rem;border-radius:999px;font-size:.75rem;font-weight:700;background:#fef3c7;color:#92400e}
.lit-mp .mp-modo.p{background:#dcfce7;color:#166534}
.lit-mp .mp-qr{display:flex;gap:1.5rem;align-items:center;flex-wrap:wrap;padding:1rem;border:2px dashed #93c5fd;border-radius:12px;background:#f8fbff}
.lit-mp .mp-qr img{width:230px;height:230px;object-fit:contain;background:#fff;border-radius:8px}
.lit-mp .mp-qr .mp-imp{font-size:2rem;font-weight:800;font-variant-numeric:tabular-nums}
.lit-mp .mp-qr.ok{border-color:#86efac;background:#f0fdf4}.lit-mp .mp-qr.mal{border-color:#fca5a5;background:#fef2f2}
.lit-mp .mp-est{font-size:1.1rem;font-weight:700;margin:.4rem 0}
.lit-mp .mp-ok{color:#15803d}.lit-mp .mp-mal{color:#b91c1c}.lit-mp .mp-esp{color:#1d4ed8}
.lit-mp .mp-res{border:1px solid var(--line,#d6dde8);border-radius:10px;padding:.8rem 1rem;background:#fff}
.lit-mp .mp-res dl{display:grid;grid-template-columns:max-content 1fr;gap:.25rem 1rem;margin:.6rem 0 0}
.lit-mp .mp-res dt{opacity:.7}.lit-mp .mp-res dd{margin:0;font-weight:600}
.lit-mp tr.mp-off td{opacity:.55}
.lit-mp .mp-wiz-top{margin:0 0 .6rem}
.lit-mp .mp-pasos{list-style:none;margin:0;padding:0;display:grid;gap:.5rem}
.lit-mp .mp-paso{border:1px solid var(--line,#d6dde8);border-radius:12px;background:#fff;overflow:hidden}
.lit-mp .mp-paso-h{display:flex;align-items:center;gap:.7rem;padding:.65rem .9rem;cursor:pointer;font-weight:600}
.lit-mp .mp-paso-h b{display:inline-flex;width:1.7rem;height:1.7rem;border-radius:50%;align-items:center;justify-content:center;background:#e2e8f0;color:#334155;flex:none}
.lit-mp .mp-paso-h em{margin-left:auto;font-style:normal;font-size:.75rem;font-weight:700;color:#1d4ed8}
.lit-mp .mp-paso.hecho .mp-paso-h b{background:#15803d;color:#fff}.lit-mp .mp-paso.hecho .mp-paso-h em{color:#15803d}
.lit-mp .mp-paso.abierto{border-color:#93c5fd;box-shadow:0 0 0 3px rgba(37,99,235,.08)}
.lit-mp .mp-paso.abierto:not(.hecho) .mp-paso-h b{background:#2563eb;color:#fff}
.lit-mp .mp-paso.luego .mp-paso-h{opacity:.55}
.lit-mp .mp-paso-b{display:none;padding:0 1rem 1rem 3.3rem}
.lit-mp .mp-paso.abierto .mp-paso-b{display:block}
.lit-mp .mp-mini{margin:.2rem 0 .5rem;padding-left:1.1rem;display:grid;gap:.3rem}
.lit-mp .mp-radio{display:flex;flex-wrap:wrap;gap:.4rem 1.5rem}.lit-mp .mp-radio label{display:flex;gap:.4rem;align-items:center;font-weight:500;margin:0}
.lit-mp .mp-paso .mp-res{margin-top:.6rem}
.lit-mp details.mp-av{margin-top:1.5rem}.lit-mp details.mp-av>summary{cursor:pointer;font-weight:600;padding:.4rem 0;opacity:.8}
.lit-mp #fichaCajas{margin-top:2rem}
.lit-mp .mp-imp{margin-top:1.2rem}.lit-mp .mp-imp h4{margin:0 0 .3rem}
.lit-mp .mp-imp-l{display:flex;flex-wrap:wrap;gap:.8rem;margin-top:.6rem}
.lit-mp .mp-imp-c{display:flex;flex-direction:column;align-items:center;gap:.4rem;padding:.6rem .8rem;border:1px solid #d5deea;border-radius:10px;background:#fff}
.lit-mp .mp-imp-c img{width:110px;height:110px}
.lit-mp #fichaCajas .form-actions{margin-bottom:.6rem !important}
</style>';
    echo '<div class="cli-abm lit-cc lit-mp">';
    if ($itemId === 'mp-config') {
        litoral_mp_ui_config();
    } elseif ($itemId === 'mp-prueba') {
        litoral_mp_ui_prueba();
    } elseif ($itemId === 'mp-validar') {
        litoral_mp_ui_validar();
    } else {
        litoral_mp_ui_movs();
    }
    echo '</div>';
}

function litoral_mp_ui_config()
{
    echo '<p class="abm-hint">Conectá la cuenta de Mercado Pago del negocio siguiendo los pasos. No hace falta instalar nada: el Litoral le pregunta a Mercado Pago si el cliente ya pagó. '
        . 'Tocá un paso para abrirlo o volver a hacerlo.</p>';
    echo '<section class="abm-ficha mp-wiz" id="wiz">';
    echo '<p class="mp-wiz-top">Modo activo: <span class="mp-modo" id="chkModo"></span> · <strong id="chkHab"></strong></p>';
    echo '<ol class="mp-pasos">';
    echo '<li class="mp-paso" id="w1"><div class="mp-paso-h"><b>1</b><span>Crear la aplicación en Mercado Pago</span><em></em></div><div class="mp-paso-b">'
        . '<ol class="mp-mini"><li>Tocá <strong>Abrir Mercado Pago Developers</strong> e iniciá sesión con la cuenta del negocio (la misma de la app de Mercado Pago).</li>'
        . '<li>Tocá <strong>Crear aplicación</strong>. Nombre: <strong>Litoral</strong>. Cuando pregunte qué vas a integrar, elegí <strong>pagos presenciales / código QR</strong>.</li>'
        . '<li>Dentro de la aplicación entrá a <strong>Credenciales de producción</strong> (si pide datos del negocio, completalos) y tocá el botón de copiar del <strong>Access Token</strong>.</li></ol>'
        . '<p class="abm-hint">No uses "Credenciales de prueba" (empiezan con TEST-): con esas Mercado Pago no deja cobrar con QR.</p>'
        . '<div class="form-actions"><a class="btn secondary" href="https://www.mercadopago.com.ar/developers/panel/app" target="_blank" rel="noopener">Abrir Mercado Pago Developers</a>'
        . '<button type="button" class="btn" id="w1Ok">Ya copié el Access Token</button></div></div></li>';
    echo '<li class="mp-paso" id="w2"><div class="mp-paso-h"><b>2</b><span>Pegar el Access Token</span><em></em></div><div class="mp-paso-b"><div class="cli-grid">'
        . '<div class="w6"><label for="wTok">Access Token (empieza con APP_USR-)</label><input id="wTok" type="password" autocomplete="new-password" maxlength="300"></div>'
        . '<div class="w6"><label for="wPk">Public Key (opcional)</label><input id="wPk" type="text" autocomplete="off" maxlength="120"></div>'
        . '<div class="w12 mp-radio"><label><input type="radio" name="wReal" value="1" checked> Es la cuenta real del negocio (cobra de verdad)</label>'
            . '<label><input type="radio" name="wReal" value="0"> Es un usuario vendedor de prueba (su token también empieza con APP_USR-)</label></div>'
        . '<div class="w12 form-actions" style="margin:0"><button type="button" class="btn" id="w2Ok">Conectar</button></div></div>'
        . '<div class="mp-res" id="w2Res" hidden></div></div></li>';
    echo '<li class="mp-paso" id="w3"><div class="mp-paso-h"><b>3</b><span>Armar la cuenta y las cajas QR</span><em></em></div><div class="mp-paso-b">'
        . '<p>El sistema crea solo: la cuenta <strong>Mercado Pago</strong> en Bancos (donde se anotan los cobros), la sucursal en Mercado Pago con la dirección de la empresa '
        . 'y un QR para cada caja: <strong id="w3Cajas"></strong>.</p>'
        . '<div id="w3Suc" hidden><p class="abm-hint">No se pudo ubicar el local en el mapa. Revisá la dirección y completá latitud y longitud (en Google Maps, clic derecho sobre el local: el primer número es la latitud).</p><div class="cli-grid">'
        . '<div class="w4"><label for="wsNom">Nombre del local</label><input id="wsNom" type="text" maxlength="40"></div>'
        . '<div class="w4"><label for="wsCalle">Calle</label><input id="wsCalle" type="text" maxlength="60"></div>'
        . '<div class="w2"><label for="wsNro">Número</label><input id="wsNro" type="text" maxlength="10"></div>'
        . '<div class="w2"><label for="wsRef">Referencia</label><input id="wsRef" type="text" maxlength="60"></div>'
        . '<div class="w3"><label for="wsCiu">Ciudad</label><input id="wsCiu" type="text" maxlength="60"></div>'
        . '<div class="w3"><label for="wsPrv">Provincia</label><input id="wsPrv" type="text" maxlength="60"></div>'
        . '<div class="w3"><label for="wsLat">Latitud</label><input id="wsLat" type="text" maxlength="20" placeholder="-27.3671"></div>'
        . '<div class="w3"><label for="wsLng">Longitud</label><input id="wsLng" type="text" maxlength="20" placeholder="-55.8961"></div></div></div>'
        . '<div class="form-actions"><button type="button" class="btn" id="w3Ok">Armar automáticamente</button></div>'
        . '<div class="mp-res" id="w3Res" hidden></div></div></li>';
    echo '<li class="mp-paso" id="w4"><div class="mp-paso-h"><b>4</b><span>Hacer un cobro de prueba</span><em></em></div><div class="mp-paso-b">'
        . '<p>Generá un QR de $ 1 en una caja y que otra persona lo pague con su app de Mercado Pago (no te podés pagar a vos mismo). Después tocá <strong>Devolver</strong> y la plata vuelve.</p>'
        . '<div class="form-actions"><a class="btn" href="dashboardLitoral.php?menu=mp&item=mp-prueba">Ir a Cobro de prueba</a></div></div></li>';
    echo '<li class="mp-paso" id="w5"><div class="mp-paso-h"><b>5</b><span>Habilitar para cobrar</span><em></em></div><div class="mp-paso-b">'
        . '<p id="w5Txt"></p><div class="form-actions"><button type="button" class="btn" id="w5Ok">Habilitar Mercado Pago</button></div></div></li>';
    echo '</ol></section>';
    echo '<section class="abm-ficha mp-imp" id="qrImp" hidden><h4>QR impresos de las cajas</h4>'
        . '<p class="abm-hint">Imprimí el QR de cada caja y pegalo en el mostrador. Al cobrar, el cajero toca <strong>Generar QR</strong> con el importe y el cliente escanea el impreso '
        . '(o el de la pantalla, es el mismo). Cada QR es de su caja: no los mezcles entre puestos.</p><div class="mp-imp-l" id="qrImpL"></div></section>';

    echo '<details class="mp-av"><summary>Configuración avanzada</summary>';
    echo '<section class="abm-ficha" id="fichaCfg">';
    echo '<p class="socio-modo" id="lblModo">Modo: Consulta</p>';
    litoral_cli_sec_open('Uso');
    echo '<div class="w3"><label for="gModo">Modo</label><select id="gModo"><option value="T">Prueba</option><option value="P">Producción (cobra de verdad)</option></select></div>';
    echo '<div class="w5"><label for="gCtb">Se acredita en la cuenta</label><select id="gCtb"></select></div>';
    echo '<div class="w2"><label for="gEsp">Espera del pago (min)</label><input id="gEsp" type="text" inputmode="numeric" maxlength="2" autocomplete="off"></div>';
    echo '<div class="w2" style="padding-top:1.4rem"><label><input id="gHab" type="checkbox"> Habilitado</label></div>';
    echo '<p class="abm-hint w12 mp-mal" id="gCtbAyuda"></p>';
    echo '<p class="abm-hint w12">La cuenta es la de Bancos › Cuentas bancarias (creá una "Mercado Pago" con "Acredita transferencias de clientes"). '
        . 'Habilitado: aparece como opción en Transferencia al facturar y en recibos. Si el cliente no paga en la espera, el QR se anula solo.</p>';
    litoral_cli_sec_close();
    foreach (['T' => 'Credenciales de prueba', 'P' => 'Credenciales de producción'] as $k => $tit) {
        litoral_cli_sec_open($tit);
        echo '<div class="w5"><label for="gTok' . $k . '">Access Token</label><input id="gTok' . $k . '" type="password" autocomplete="new-password" maxlength="300"></div>';
        echo '<div class="w5"><label for="gPk' . $k . '">Public Key</label><input id="gPk' . $k . '" type="text" autocomplete="off" maxlength="120"></div>';
        echo '<div class="w2" style="padding-top:1.4rem"><label><input id="gQuitar' . $k . '" type="checkbox"> Quitar</label></div>';
        echo '<p class="abm-hint w12" id="gInfo' . $k . '"></p>';
        litoral_cli_sec_close();
    }
    echo '<p class="abm-hint">Las credenciales están en mercadopago.com.ar/developers › Tus integraciones › (tu aplicación) › Credenciales. '
        . 'Para probar: en la misma aplicación, "Cuentas de prueba" › crear un Vendedor y un Comprador; el token de prueba es el de producción del Vendedor de prueba '
        . 'y se paga con la app de Mercado Pago iniciada con el Comprador. El token se guarda cifrado y nunca se vuelve a mostrar completo.</p>';
    echo '<div id="abmErr" class="cli-err" hidden></div>';
    echo '<div class="form-actions">';
    echo '<button type="button" class="btn secondary" id="btnModificar">Modificar</button>';
    echo '<button type="button" class="btn" id="btnGrabar" disabled>Grabar</button>';
    echo '<button type="button" class="btn ghost" id="btnCancelar" disabled>Cancelar</button>';
    echo '<button type="button" class="btn secondary" id="btnProbar">Probar conexión</button>';
    echo '</div>';
    echo '<div class="arca-probar" id="gOut" hidden></div>';
    echo '</section>';

    echo '<section class="abm-ficha" id="fichaCajas">';
    litoral_cli_sec_open('Cajas con QR');
    echo '<p class="abm-hint w12">Cada caja del Litoral cobra con su propio QR de Mercado Pago (el de pantalla o el impreso en el mostrador). '
        . 'Tocá "Traer de Mercado Pago" para ver las sucursales y cajas de la cuenta del modo activo, y asigná o creá una por caja.</p>';
    echo '<div class="w12 form-actions" style="margin:0"><button type="button" class="btn secondary" id="btnTraer">Traer de Mercado Pago</button>'
        . '<label style="display:flex;gap:.4rem;align-items:center;margin:0">Sucursal de Mercado Pago <select id="cStore" disabled><option value="">—</option></select></label></div>';
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblCajas"><thead><tr><th>Caja del Litoral</th><th>Caja QR de Mercado Pago</th><th>QR</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '<div id="sucNueva" hidden>';
    litoral_cli_sec_open('Crear sucursal en Mercado Pago');
    echo '<p class="abm-hint w12">La cuenta no tiene sucursales. Mercado Pago pide la dirección y la ubicación del local (en Google Maps, clic derecho sobre el local muestra latitud y longitud).</p>';
    echo '<div class="w4"><label for="sNom">Nombre</label><input id="sNom" type="text" maxlength="40" autocomplete="off"></div>';
    echo '<div class="w4"><label for="sCalle">Calle</label><input id="sCalle" type="text" maxlength="60" autocomplete="off"></div>';
    echo '<div class="w2"><label for="sNro">Número</label><input id="sNro" type="text" maxlength="10" autocomplete="off"></div>';
    echo '<div class="w2"><label for="sRef">Referencia</label><input id="sRef" type="text" maxlength="60" autocomplete="off"></div>';
    echo '<div class="w3"><label for="sCiu">Ciudad</label><input id="sCiu" type="text" maxlength="60" autocomplete="off"></div>';
    echo '<div class="w3"><label for="sPrv">Provincia</label><input id="sPrv" type="text" maxlength="60" autocomplete="off"></div>';
    echo '<div class="w2"><label for="sLat">Latitud</label><input id="sLat" type="text" maxlength="20" autocomplete="off" placeholder="-27.3671"></div>';
    echo '<div class="w2"><label for="sLng">Longitud</label><input id="sLng" type="text" maxlength="20" autocomplete="off" placeholder="-55.8961"></div>';
    echo '<div class="w2 form-actions" style="margin:1.3rem 0 0"><button type="button" class="btn" id="btnSuc">Crear sucursal</button></div>';
    litoral_cli_sec_close();
    echo '</div>';
    echo '</section>';
    echo '</details>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc;
  var st = null, modo = 'idle', rem = null, w1Visto = false, abierto = null;
  var CAMPOS = ['gModo','gCtb','gEsp','gHab','gTokT','gPkT','gQuitarT','gTokP','gPkP','gQuitarP'];
  function modoNom(m) { return m === 'P' ? 'Producción' : 'Prueba'; }
  function pintarChk() {
    $('chkModo').textContent = modoNom(st.modo); $('chkModo').className = 'mp-modo' + (st.modo === 'P' ? ' p' : '');
    $('chkHab').textContent = st.habilitado ? 'Habilitado para cobrar' : 'Todavía no habilitado';
    $('chkHab').className = st.habilitado ? 'mp-ok' : 'mp-mal';
  }
  function ok(k) { return st.check.filter(function (c) { return c.k === k; })[0].ok; }
  function pintarWiz() {
    var tok = st.cred[st.modo], hecho = [
      w1Visto || ok('tok'),
      ok('tok'),
      ok('ctb') && ok('caja'),
      ok('prueba'),
      st.habilitado
    ];
    var actual = hecho.indexOf(false);
    if (abierto === null || hecho[abierto]) abierto = actual;
    [1, 2, 3, 4, 5].forEach(function (n, i) {
      var li = $('w' + n);
      li.className = 'mp-paso' + (hecho[i] ? ' hecho' : '') + (i === abierto ? ' abierto' : '') + (i > actual && actual >= 0 ? ' luego' : '');
      li.querySelector('em').textContent = hecho[i] ? 'Listo' : i === actual ? 'Paso actual' : '';
    });
    $('w2Ok').textContent = tok.tiene && ok('tok') ? 'Cambiar token' : 'Conectar';
    if (ok('tok') && $('w2Res').hidden) {
      $('w2Res').hidden = false;
      $('w2Res').innerHTML = '<p class="mp-ok"><strong>Conectado a: ' + esc(tok.cuenta) + '</strong> (' + modoNom(st.modo).toLowerCase() + ')</p>';
    }
    $('w3Cajas').textContent = st.cajas.map(function (c) { return c.nom; }).join(', ') || 'no hay cajas habilitadas';
    var conQr = st.cajas.filter(function (c) { return c.qr; });
    if (conQr.length && $('w3Res').hidden) {
      $('w3Res').hidden = false;
      $('w3Res').innerHTML = cajasQr();
    }
    var cuenta = (tok.cuenta || '').split(' · ')[0];
    var queModo = st.modo === 'P' ? 'con la cuenta REAL ' + cuenta + ': los cobros son con plata de verdad.'
      : 'en modo PRUEBA, con el vendedor de prueba ' + cuenta + ': los cobros no son plata real (sirve para practicar facturando).';
    $('w5Txt').textContent = (st.habilitado ? 'Habilitado ' : 'Se habilita ') + queModo
      + (st.habilitado ? '' : ok('prueba') ? ' Aparece como opción en Transferencia al facturar y en recibos.' : ' Conviene hacer antes el cobro de prueba.')
      + (st.modo === 'T' ? ' Para cobrar de verdad, volvé al paso 2 con el token de la cuenta real y repetí los pasos 3 a 5.' : '');
    $('w5Ok').textContent = st.habilitado ? 'Deshabilitar' : 'Habilitar Mercado Pago';
  }
  function cajasQr() {
    return '<ul class="mp-check">' + st.cajas.map(function (c) {
      return '<li class="' + (c.qr ? 'ok' : '') + '"><b>' + (c.qr ? '✓' : '✗') + '</b>' + esc(c.nom) + (c.qr ? ' · QR "' + esc(c.qr.nom) + '"'
        + (c.qr.img ? ' · <a href="' + esc(c.qr.pdf || c.qr.img) + '" target="_blank" rel="noopener">ver / imprimir el QR</a>' : '') : ' · sin QR') + '</li>';
    }).join('') + '</ul>';
  }
  document.querySelectorAll('.mp-paso-h').forEach(function (h, i) {
    h.addEventListener('click', function () { abierto = abierto === i ? -1 : i; pintarWiz(); });
  });
  L.enterSalta(document.querySelector('#w2 .mp-paso-b'), 'w2Ok');
  L.enterSalta($('w3Suc'), 'w3Ok');
  $('w1Ok').addEventListener('click', function () { w1Visto = true; abierto = null; pintarWiz(); $('wTok').focus(); });
  $('w2Ok').addEventListener('click', function () {
    var tok = $('wTok').value.trim(), btn = this;
    if (!tok) { L.say('Pegá el Access Token (Ctrl+V).'); $('wTok').focus(); return; }
    var real = document.querySelector('input[name=wReal]:checked').value === '1';
    btn.disabled = true; $('w2Res').hidden = false; $('w2Res').innerHTML = '<p class="abm-hint">Conectando con Mercado Pago…</p>';
    L.postJ('conectar', { tok: tok, pk: $('wPk').value.trim(), real: real }).then(function (d) {
      if (!d.ok) { $('w2Res').innerHTML = '<p class="arca-bad">' + esc(d.error) + '</p>'; return; }
      $('wTok').value = ''; $('wPk').value = '';
      $('w2Res').innerHTML = '<p class="mp-ok"><strong>Conectado a: ' + esc(d.r.cuenta) + '</strong>' + (d.r.nombre ? ' · ' + esc(d.r.nombre) : '') + '</p>'
        + (d.r.avisos.length ? '<p class="arca-bad">' + d.r.avisos.map(esc).join('<br>') + '</p>' : '');
      abierto = null; rem = null; aplicar(d.st);
    }).catch(function () { $('w2Res').innerHTML = '<p class="arca-bad">No se pudo conectar.</p>'; }).then(function () { btn.disabled = false; });
  });
  $('w3Ok').addEventListener('click', function () {
    var btn = this, suc = null;
    if (!$('w3Suc').hidden) {
      suc = { nom: $('wsNom').value, calle: $('wsCalle').value, nro: $('wsNro').value, ref: $('wsRef').value, ciudad: $('wsCiu').value, prov: $('wsPrv').value,
        lat: $('wsLat').value, lng: $('wsLng').value };
    }
    btn.disabled = true; btn.textContent = 'Armando…'; $('w3Res').hidden = false; $('w3Res').innerHTML = '<p class="abm-hint">Creando en Mercado Pago…</p>';
    L.postJ('armar', { suc: suc }).then(function (d) {
      if (!d.ok) { $('w3Res').innerHTML = '<p class="arca-bad">' + esc(d.error) + '</p>'; return; }
      if (d.r.falta === 'ubicacion') {
        var s = d.r.suc;
        $('wsNom').value = s.nom; $('wsCalle').value = s.calle; $('wsNro').value = s.nro; $('wsRef').value = s.ref || ''; $('wsCiu').value = s.ciudad; $('wsPrv').value = s.prov;
        $('wsLat').value = s.lat; $('wsLng').value = s.lng;
        $('w3Suc').hidden = false;
        $('w3Res').innerHTML = (d.r.msg ? '<p>' + esc(d.r.msg) + '</p>' : '') + '<p class="arca-bad">Falta la ubicación del local: completala arriba y tocá de nuevo Armar automáticamente.</p>';
        (s.lat ? $('wsNom') : $('wsLat')).focus();
        aplicar(d.st);
        return;
      }
      $('w3Suc').hidden = true; abierto = null; rem = null;
      aplicar(d.st);
      $('w3Res').innerHTML = '<p class="mp-ok">' + esc(d.r.msg) + '</p>' + cajasQr();
    }).catch(function () { $('w3Res').innerHTML = '<p class="arca-bad">No se pudo armar.</p>'; }).then(function () { btn.disabled = false; btn.textContent = 'Armar automáticamente'; });
  });
  $('w5Ok').addEventListener('click', function () {
    var on = !st.habilitado, btn = this;
    if (on && st.modo === 'P' && !confirm('Se habilita el cobro con Mercado Pago con la cuenta real. ¿Seguir?')) return;
    btn.disabled = true;
    L.postJ('habilitar', { on: on }).then(function (d) { L.say(d.ok ? d.msg : d.error); if (d.ok) { abierto = null; aplicar(d.st); } }).then(function () { btn.disabled = false; });
  });
  function pintarForm() {
    $('gModo').value = st.modo;
    $('gCtb').innerHTML = '<option value="0">' + (st.cuentas.length ? '— elegí la cuenta —' : '— no hay cuentas que acrediten transferencias —') + '</option>'
      + st.cuentas.map(function (c) { return '<option value="' + c.id + '">' + esc(c.nom) + '</option>'; }).join('');
    $('gCtb').value = String(st.ctb || 0);
    $('gCtbAyuda').innerHTML = st.cuentas.length ? '' : 'Creala en <a href="dashboardLitoral.php?menu=bancos&item=bco-ctas">Bancos › Cuentas bancarias</a>: '
      + 'banco 817 · MERCADO PAGO (habilitalo antes en <a href="dashboardLitoral.php?menu=tablas&item=bancos-tab">Tablas Generales › Bancos</a>), tildando "Acredita transferencias de clientes" y "Activa".';
    $('gEsp').value = st.espera; $('gHab').checked = st.habilitado;
    ['T','P'].forEach(function (k) {
      var c = st.cred[k];
      $('gTok' + k).value = ''; $('gQuitar' + k).checked = false; $('gPk' + k).value = c.pk;
      $('gTok' + k).placeholder = c.tiene ? 'Cargado ' + c.mask + ' · vacío = no cambiar' : 'APP_USR-…';
      $('gInfo' + k).innerHTML = !c.tiene ? 'Sin token cargado.' : (c.user ? 'Cuenta: <strong>' + esc(c.cuenta) + '</strong> (usuario ' + esc(c.user) + ')' : '<span class="mp-mal">Token cargado sin probar: tocá "Probar conexión" con ese modo activo.</span>');
    });
    if (st.fecMod) $('lblModo').textContent = (modo === 'edicion' ? 'Modo: Edición' : 'Modo: Consulta') + ' · modificado ' + st.fecMod;
  }
  function setModo(m) {
    modo = m;
    var ed = m === 'edicion';
    CAMPOS.forEach(function (id) { $(id).disabled = !ed; });
    $('btnModificar').disabled = ed; $('btnGrabar').disabled = !ed; $('btnCancelar').disabled = !ed; $('btnProbar').disabled = ed;
    $('btnTraer').disabled = ed;
    $('lblModo').textContent = (ed ? 'Modo: Edición' : 'Modo: Consulta') + (st && st.fecMod ? ' · modificado ' + st.fecMod : '');
  }
  function pintarCajas() {
    var tb = $('tblCajas').querySelector('tbody');
    if (!st.cajas.length) { tb.innerHTML = '<tr><td colspan="4">No hay cajas habilitadas (Cajas › ABM Cajas).</td></tr>'; return; }
    tb.innerHTML = st.cajas.map(function (c, i) {
      var sel = '';
      if (rem) {
        sel = '<select data-asig="' + i + '"><option value="">— sin QR —</option>' + rem.pos.map(function (p) {
          var s = rem.stores.filter(function (x) { return x.id === p.store; })[0];
          return '<option value="' + esc(p.id) + '"' + (c.qr && c.qr.pos === p.id ? ' selected' : '') + '>' + esc((s ? s.nom + ' · ' : '') + p.nom + (p.ext ? '' : ' (sin ID externo)')) + '</option>';
        }).join('') + '</select>';
      } else sel = c.qr ? esc(c.qr.nom) + ' <small>(' + esc(c.qr.ext) + ')</small>' : '<span class="mp-mal">Sin QR</span>';
      var qr = c.qr && c.qr.img ? '<a href="' + esc(c.qr.pdf || c.qr.img) + '" target="_blank" rel="noopener">Ver / imprimir</a>' : '';
      var acc = rem ? '<button type="button" class="btn ghost" data-crear="' + i + '">Crear en Mercado Pago</button>' : '';
      return '<tr><td><strong>' + esc(c.nom) + '</strong></td><td>' + sel + '</td><td>' + qr + '</td><td class="acc">' + acc + '</td></tr>';
    }).join('');
  }
  function pintarImp() {
    var conQr = st.cajas.filter(function (c) { return c.qr && c.qr.img; });
    $('qrImp').hidden = !conQr.length;
    $('qrImpL').innerHTML = conQr.map(function (c) {
      return '<div class="mp-imp-c"><strong>' + esc(c.nom) + '</strong><img src="' + esc(c.qr.img) + '" alt="QR ' + esc(c.nom) + '">'
        + '<a class="btn secondary" href="' + esc(c.qr.pdf || c.qr.img) + '" target="_blank" rel="noopener">Imprimir QR</a></div>';
    }).join('');
  }
  function aplicar(d) { st = d; pintarChk(); pintarForm(); pintarCajas(); pintarImp(); pintarWiz(); }
  function cargar() { return L.getJ('estado').then(function (d) { if (!d.ok) { L.say(d.error); return; } aplicar(d.st); setModo('consulta'); }); }
  L.enterSalta($('fichaCfg'), 'btnGrabar');
  $('gEsp').addEventListener('input', function () { this.value = this.value.replace(/\D/g, ''); });
  $('btnModificar').addEventListener('click', function () { $('abmErr').hidden = true; setModo('edicion'); $('gModo').focus(); });
  $('btnCancelar').addEventListener('click', function () { $('abmErr').hidden = true; pintarForm(); setModo('consulta'); L.enfocar($('btnModificar')); });
  $('btnGrabar').addEventListener('click', function () {
    if (this.disabled) return;
    var v = { modo: $('gModo').value, ctb: +$('gCtb').value, espera: $('gEsp').value, habilitado: $('gHab').checked };
    ['T','P'].forEach(function (k) { v['tok' + k] = $('gTok' + k).value.trim(); v['pk' + k] = $('gPk' + k).value.trim(); v['quitar' + k] = $('gQuitar' + k).checked; });
    if (v.modo === 'P' && st.modo !== 'P' && !confirm('Pasar a Producción: los cobros QR van a ser con plata real en la cuenta de Mercado Pago. ¿Seguro?')) return;
    var btn = this; btn.disabled = true;
    L.postJ('grabar', { values: v }).then(function (d) {
      if (!d.ok) { L.errores($('abmErr'), [d.error]); btn.disabled = false; return; }
      $('abmErr').hidden = true; rem = null; aplicar(d.st); setModo('consulta'); L.say(d.msg);
      $('gOut').hidden = false; $('gOut').innerHTML = '<p>' + esc(d.msg) + '</p>';
    }).catch(function () { L.say('No se pudo grabar.'); btn.disabled = false; });
  });
  $('btnProbar').addEventListener('click', function () {
    if (this.disabled) return;
    var btn = this, out = $('gOut'); btn.disabled = true; out.hidden = false; out.innerHTML = '<p class="abm-hint">Conectando con Mercado Pago…</p>';
    L.postJ('probar', { modo: st.modo }).then(function (d) {
      if (!d.ok) { out.innerHTML = '<p class="arca-bad">' + esc(d.error) + '</p>'; return; }
      var r = d.r;
      out.innerHTML = '<p><strong class="mp-ok">Conexión correcta</strong> · ' + modoNom(r.modo) + ' · ' + esc(r.cuenta) + ' · usuario ' + esc(r.id)
        + (r.prueba ? ' · <span class="mp-modo">usuario de prueba</span>' : '') + '</p>'
        + (r.avisos.length ? '<p class="arca-bad">' + r.avisos.map(esc).join('<br>') + '</p>' : '');
      aplicar(d.st);
    }).catch(function () { out.innerHTML = '<p class="arca-bad">No se pudo conectar.</p>'; }).then(function () { btn.disabled = false; });
  });
  $('btnTraer').addEventListener('click', function () {
    if (this.disabled) return;
    var btn = this; btn.disabled = true; btn.textContent = 'Consultando…';
    L.getJ('remotas').then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      rem = d.r;
      $('cStore').innerHTML = rem.stores.length ? rem.stores.map(function (s) { return '<option value="' + esc(s.id) + '">' + esc(s.nom + (s.dir ? ' · ' + s.dir : '')) + '</option>'; }).join('') : '<option value="">— sin sucursales —</option>';
      $('cStore').disabled = !rem.stores.length;
      $('sucNueva').hidden = rem.stores.length > 0;
      if (!rem.stores.length && d.suc) {
        $('sNom').value = d.suc.nom || ''; $('sCalle').value = d.suc.calle || ''; $('sNro').value = d.suc.nro || ''; $('sCiu').value = d.suc.ciudad || ''; $('sPrv').value = d.suc.prov || '';
      }
      pintarCajas();
      L.say(rem.pos.length + ' caja(s) QR y ' + rem.stores.length + ' sucursal(es) en Mercado Pago (' + modoNom(rem.modo) + ').');
    }).catch(function () { L.say('No se pudo consultar a Mercado Pago.'); }).then(function () { btn.disabled = false; btn.textContent = 'Traer de Mercado Pago'; });
  });
  $('tblCajas').addEventListener('change', function (e) {
    var s = e.target.closest('select[data-asig]'); if (!s) return;
    var c = st.cajas[+s.getAttribute('data-asig')];
    s.disabled = true;
    L.postJ('asignar', { caja: c.nom, pos: s.value }).then(function (d) {
      if (!d.ok) { L.say(d.error); s.value = c.qr ? c.qr.pos : ''; s.disabled = false; return; }
      L.say(d.msg); aplicar(d.st);
    });
  });
  $('tblCajas').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-crear]'); if (!b) return;
    var c = st.cajas[+b.getAttribute('data-crear')];
    if (!$('cStore').value) { L.say('Primero hace falta una sucursal en Mercado Pago (creala abajo).'); return; }
    if (!confirm('¿Crear en Mercado Pago una caja QR para "' + c.nom + '" en la sucursal elegida?')) return;
    b.disabled = true;
    L.postJ('crear-caja', { caja: c.nom, store: $('cStore').value }).then(function (d) {
      if (!d.ok) { L.say(d.error); b.disabled = false; return; }
      L.say(d.msg); aplicar(d.st); $('btnTraer').click();
    });
  });
  L.enterSalta($('sucNueva'), 'btnSuc');
  $('btnSuc').addEventListener('click', function () {
    var b = this; b.disabled = true;
    L.postJ('crear-suc', { values: { nom: $('sNom').value, calle: $('sCalle').value, nro: $('sNro').value, ref: $('sRef').value, ciudad: $('sCiu').value,
      prov: $('sPrv').value, lat: $('sLat').value, lng: $('sLng').value } }).then(function (d) {
      b.disabled = false;
      if (!d.ok) { L.say(d.error); return; }
      L.say(d.msg); $('btnTraer').click();
    }).catch(function () { b.disabled = false; L.say('No se pudo crear.'); });
  });
  cargar();
})();
</script>
JS;
}

function litoral_mp_ui_prueba()
{
    echo '<p class="abm-hint">Genera un cobro QR de verdad en la caja elegida, sin factura, para comprobar que todo funciona antes de usarlo con clientes. '
        . 'En modo Prueba pagá con la app de Mercado Pago iniciada con el Comprador de prueba. En Producción usá un importe chico y después tocá "Devolver".</p>';
    echo '<section class="abm-ficha" id="fichaPru">';
    litoral_cli_sec_open('Cobro de prueba');
    echo '<p class="w12" style="margin:0">Modo activo: <span class="mp-modo" id="pModo"></span></p>';
    echo '<div class="w4"><label for="pCaja">Caja</label><select id="pCaja"></select></div>';
    echo '<div class="w3"><label for="pImp">Importe</label><input id="pImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w5 form-actions" style="margin:1.3rem 0 0"><button type="button" class="btn" id="btnQr">Generar QR</button>'
        . '<button type="button" class="btn ghost" id="btnCancelarQr" hidden>Cancelar cobro</button></div>';
    echo '<p class="abm-hint w12" id="pAviso"></p>';
    litoral_cli_sec_close();
    echo '<div class="mp-qr" id="pPanel" hidden><img id="pImg" alt="QR de la caja"><div><div class="mp-imp" id="pMonto"></div><div id="pCajaTxt"></div>'
        . '<div class="mp-est" id="pEst"></div><div class="abm-hint" id="pDet"></div>'
        . '<div class="form-actions" style="margin-top:.6rem"><button type="button" class="btn secondary" id="btnDevolver" hidden>Devolver</button>'
        . '<a class="btn" id="btnSeguir" href="dashboardLitoral.php?menu=mp&item=mp-config" hidden>Continuar con el paso 5 (Habilitar)</a></div></div></div>';
    echo '</section>';
    echo '<section class="abm-ficha">';
    litoral_cli_sec_open('Últimos cobros de prueba');
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det" id="tblPru"><thead><tr><th>Fecha</th><th>Modo</th><th>Caja</th><th class="num">Importe</th><th>Estado</th><th>Operación</th><th>Detalle</th><th></th></tr></thead><tbody></tbody></table></div></div>';
    litoral_cli_sec_close();
    echo '</section>';
    echo <<<'JS'
<script>
(function () {
  var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money;
  var st = null, ref = null, timer = null, pruebas = [];
  var TXT = { PENDIENTE: 'Esperando que escanee y pague…', EN_PROCESO: 'Pago en proceso…', RECHAZADO: 'Pago rechazado: puede volver a intentar.',
    APROBADO: 'Pago aprobado', VENCIDO: 'Venció la espera: el QR se anuló.', CANCELADO: 'Cobro cancelado.', DEVUELTO: 'Pago devuelto.' };
  L.decimales($('fichaPru'));
  L.enterSalta($('fichaPru'), 'btnQr');
  function pintarPruebas() {
    $('tblPru').querySelector('tbody').innerHTML = pruebas.length ? pruebas.map(function (r, i) {
      return '<tr><td>' + esc(r.fecha) + '</td><td>' + (r.modo === 'P' ? 'Producción' : 'Prueba') + '</td><td>' + esc(r.caja) + '</td><td class="num">' + money(r.importe) + '</td><td>'
        + '<span class="' + (r.estado === 'APROBADO' ? 'mp-ok' : r.estado === 'PENDIENTE' ? 'mp-esp' : '') + '">' + esc(r.estado) + '</span></td><td>' + esc(r.pago) + '</td><td>' + esc(r.det) + '</td><td class="acc">'
        + (r.estado === 'APROBADO' ? '<button type="button" class="btn ghost" data-dev="' + i + '">Devolver</button>' : '') + '</td></tr>';
    }).join('') : '<tr><td colspan="8">Todavía no hay cobros de prueba.</td></tr>';
  }
  function cargarPruebas() { L.getJ('pruebas').then(function (d) { if (d.ok) { pruebas = d.rows; pintarPruebas(); } }); }
  function libre(on) { $('pCaja').disabled = $('pImp').disabled = $('btnQr').disabled = !on; $('btnCancelarQr').hidden = on; }
  function mmss(s) { s = Math.max(0, s | 0); return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2); }
  function pintar(r) {
    var fin = ['APROBADO', 'VENCIDO', 'CANCELADO', 'DEVUELTO'].indexOf(r.estado) >= 0;
    $('pPanel').className = 'mp-qr' + (r.estado === 'APROBADO' ? ' ok' : (r.estado === 'RECHAZADO' || r.estado === 'VENCIDO' || r.estado === 'CANCELADO') ? ' mal' : '');
    $('pEst').textContent = TXT[r.estado] || r.estado;
    $('pEst').className = 'mp-est ' + (r.estado === 'APROBADO' ? 'mp-ok' : r.estado === 'PENDIENTE' || r.estado === 'EN_PROCESO' ? 'mp-esp' : 'mp-mal');
    var det = '';
    if (r.estado === 'APROBADO' && r.pago) det = 'Operación ' + r.pago.id + ' · ' + (r.pago.det || '') + (r.pago.neto ? ' · neto recibido $ ' + money(r.pago.neto) : '');
    else if (r.aviso) det = r.aviso;
    else if (r.ultimo) det = 'Último intento: ' + r.ultimo.estado + (r.ultimo.medio ? ' · ' + r.ultimo.medio : '') + (r.ultimo.detalle ? ' (' + r.ultimo.detalle + ')' : '');
    if (!fin) det += (det ? ' · ' : '') + 'se anula en ' + mmss(r.restan);
    $('pDet').textContent = det;
    $('btnDevolver').hidden = r.estado !== 'APROBADO';
    $('btnSeguir').hidden = r.estado !== 'APROBADO' && r.estado !== 'DEVUELTO';
    if (fin) { clearInterval(timer); timer = null; libre(true); cargarPruebas(); }
  }
  function consultar() {
    if (!ref) return;
    L.getJ('qr-estado&ref=' + encodeURIComponent(ref)).then(function (d) { if (d.ok) pintar(d.r); });
  }
  L.getJ('estado').then(function (d) {
    if (!d.ok) { L.say(d.error); return; }
    st = d.st;
    $('pModo').textContent = st.modo === 'P' ? 'Producción' : 'Prueba'; $('pModo').className = 'mp-modo' + (st.modo === 'P' ? ' p' : '');
    var con = st.cajas.filter(function (c) { return c.qr; });
    $('pCaja').innerHTML = con.length ? con.map(function (c) { return '<option>' + esc(c.nom) + '</option>'; }).join('') : '<option value="">— ninguna caja tiene QR —</option>';
    $('pImp').value = money(st.modo === 'P' ? 1 : 10);
    $('pAviso').textContent = !st.cred[st.modo].tiene ? 'Falta el Access Token de ' + (st.modo === 'P' ? 'producción' : 'prueba') + ' (Mercado Pago › Cuenta y cajas).'
      : !con.length ? 'Ninguna caja tiene QR asignado (Mercado Pago › Cuenta y cajas › Cajas con QR).' : '';
    $('btnQr').disabled = !con.length || !st.cred[st.modo].tiene;
  });
  cargarPruebas();
  $('btnQr').addEventListener('click', function () {
    if (this.disabled) return;
    var imp = L.num($('pImp').value);
    if (imp <= 0) { L.say('Poné un importe.'); return; }
    if (st.modo === 'P' && !confirm('Modo Producción: se va a cobrar $ ' + money(imp) + ' de verdad. Después lo podés devolver. ¿Seguir?')) return;
    libre(false);
    L.postJ('qr-crear', { caja: $('pCaja').value, importe: imp }).then(function (d) {
      if (!d.ok) { L.say(d.error); libre(true); return; }
      var r = d.r; ref = r.ref;
      $('pImg').src = r.qr || ''; $('pImg').hidden = !r.qr;
      $('pMonto').textContent = '$ ' + money(r.importe);
      $('pCajaTxt').innerHTML = 'Caja <strong>' + esc(r.caja) + '</strong> · escaneá con la app de Mercado Pago (este QR o el impreso de la caja)';
      $('pPanel').hidden = false;
      pintar({ estado: 'PENDIENTE', restan: r.restan });
      timer = setInterval(consultar, 3000);
      cargarPruebas();
    }).catch(function () { L.say('No se pudo generar el QR.'); libre(true); });
  });
  $('btnCancelarQr').addEventListener('click', function () {
    if (!ref) return;
    L.postJ('qr-cancelar', { ref: ref }).then(function (d) { if (d.ok) pintar(d.r); else L.say(d.error); });
  });
  function devolver(r) {
    if (!confirm('¿Devolver $ ' + money(r.importe) + ' al que pagó?')) return;
    L.postJ('devolver', { ref: r.ref }).then(function (d) {
      L.say(d.ok ? d.msg : d.error);
      if (d.ok) { if (r.ref === ref) pintar({ estado: 'DEVUELTO', restan: 0 }); cargarPruebas(); }
    });
  }
  $('btnDevolver').addEventListener('click', function () { var r = pruebas.filter(function (x) { return x.ref === ref; })[0]; devolver(r || { ref: ref, importe: L.num($('pImp').value) }); });
  $('tblPru').addEventListener('click', function (e) { var b = e.target.closest('button[data-dev]'); if (b) devolver(pruebas[+b.getAttribute('data-dev')]); });
  window.addEventListener('beforeunload', function () { if (timer && ref) fetch(window.LIT_CC_BASE + 'qr-cancelar', { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ref: ref }) }); });
})();
</script>
JS;
}

function litoral_mp_ui_res_js()
{
    // Tarjeta con el detalle de un pago (la usan Validar operación y Últimos movimientos).
    return <<<'JS'
  function tarjeta(p) {
    var f = [['Operación', p.id], ['Fecha', p.fecha + (p.aprobado && p.aprobado !== p.fecha ? ' · aprobado ' + p.aprobado : '')], ['Estado', p.estadoTxt + (p.detalle ? ' (' + p.detalle + ')' : '')],
      ['Importe', '$ ' + money(p.importe)], ['Comisión', '$ ' + money(p.comision)], ['Neto recibido', '$ ' + money(p.neto)], ['Medio', p.medio + (p.cuotas > 1 ? ' · ' + p.cuotas + ' cuotas' : '')],
      ['Pagador', (p.pagador || '—') + (p.pagDoc ? ' · ' + p.pagDoc : '')], ['Descripción', p.desc || '—'], ['Referencia', p.ref || '—']];
    if (p.devuelto) f.push(['Devuelto', '$ ' + money(p.devuelto)]);
    return '<dl>' + f.map(function (x) { return '<dt>' + esc(x[0]) + '</dt><dd>' + esc(x[1]) + '</dd>'; }).join('') + '</dl>';
  }
JS;
}

function litoral_mp_ui_validar()
{
    echo '<p class="abm-hint">Para cuando el cliente muestra el comprobante: buscá el número de operación en Mercado Pago y fijate si sirve para cobrar '
        . '(aprobado, cobrado por esta cuenta, importe correcto y que no se haya usado antes en el Litoral). Es lo mismo que se va a poder hacer desde Transferencia al facturar.</p>';
    echo '<section class="abm-ficha" id="fichaVal">';
    litoral_cli_sec_open('Validar operación');
    echo '<p class="w12" style="margin:0">Modo activo: <span class="mp-modo" id="vModo"></span></p>';
    echo '<div class="w4"><label for="vNro">Número de operación</label><input id="vNro" type="text" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="Ej.: 98765432101"></div>';
    echo '<div class="w3"><label for="vImp">Importe esperado (opcional)</label><input id="vImp" type="text" inputmode="decimal" class="fe-num" data-dec autocomplete="off"></div>';
    echo '<div class="w5 form-actions" style="margin:1.3rem 0 0"><button type="button" class="btn" id="btnVal">Validar</button><button type="button" class="btn ghost" id="btnLimpiar">Limpiar</button></div>';
    litoral_cli_sec_close();
    echo '<div class="mp-res" id="vOut" hidden></div>';
    echo '</section>';
    echo '<script>(function () {var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money;' . litoral_mp_ui_res_js() . <<<'JS'
  L.decimales($('fichaVal'));
  L.enterSalta($('fichaVal'), 'btnVal');
  L.getJ('estado').then(function (d) { if (d.ok) { $('vModo').textContent = d.st.modo === 'P' ? 'Producción' : 'Prueba'; $('vModo').className = 'mp-modo' + (d.st.modo === 'P' ? ' p' : ''); } });
  $('vNro').addEventListener('input', function () { this.value = this.value.replace(/\D/g, ''); });
  $('btnVal').addEventListener('click', function () {
    var nro = $('vNro').value.trim(), out = $('vOut'), btn = this;
    if (!nro) { L.say('Escribí el número de operación.'); $('vNro').focus(); return; }
    btn.disabled = true; out.hidden = false; out.innerHTML = '<p class="abm-hint">Consultando a Mercado Pago…</p>';
    L.getJ('validar&nro=' + encodeURIComponent(nro) + '&importe=' + encodeURIComponent($('vImp').value ? L.num($('vImp').value) : '')).then(function (d) {
      if (!d.ok) { out.innerHTML = '<p class="arca-bad">' + esc(d.error) + '</p>'; return; }
      var r = d.r;
      if (!r.encontrado) { out.innerHTML = '<p class="mp-est mp-mal">No encontrada</p><p>' + esc(r.msg) + '</p>'; return; }
      out.innerHTML = '<p class="mp-est ' + (r.valido ? 'mp-ok' : 'mp-mal') + '">' + (r.valido ? 'Sirve para cobrar' : 'No sirve para cobrar') + '</p>'
        + '<ul class="mp-check">' + r.checks.map(function (c) { return '<li class="' + (c.ok ? 'ok' : '') + '"><b>' + (c.ok ? '✓' : '✗') + '</b>' + esc(c.txt) + '</li>'; }).join('') + '</ul>'
        + tarjeta(r.pago);
    }).catch(function () { out.innerHTML = '<p class="arca-bad">No se pudo consultar.</p>'; }).then(function () { btn.disabled = false; });
  });
  $('btnLimpiar').addEventListener('click', function () { $('vNro').value = ''; $('vImp').value = ''; $('vOut').hidden = true; $('vNro').focus(); });
  $('vNro').focus();
})();
</script>
JS;
}

function litoral_mp_ui_movs()
{
    $est = '<option value="">Todos</option>';
    foreach (LITORAL_MP_ESTADOS as $k => $v) {
        $est .= '<option value="' . $k . '">' . coscal_h($v) . '</option>';
    }
    echo '<p class="abm-hint">Los pagos que recibió la cuenta de Mercado Pago (del modo activo), consultados en el momento. "En el Litoral" dice si ese pago ya se usó en una venta, un recibo o un cobro de prueba.</p>';
    echo '<section class="abm-ficha" id="fichaMov">';
    litoral_cli_sec_open('Filtro');
    echo '<p class="w12" style="margin:0">Modo activo: <span class="mp-modo" id="mModo"></span></p>';
    echo '<div class="w2"><label for="mDes">Desde</label><input id="mDes" type="date"></div>';
    echo '<div class="w2"><label for="mHas">Hasta</label><input id="mHas" type="date"></div>';
    echo '<div class="w3"><label for="mEst">Estado</label><select id="mEst">' . $est . '</select></div>';
    echo '<div class="w5 form-actions" style="margin:1.3rem 0 0"><button type="button" class="btn" id="btnBuscar">Buscar</button></div>';
    litoral_cli_sec_close();
    echo '<div class="imp-bar" id="mKpi" hidden></div>';
    echo '<div class="cat-scroll"><table class="cat-det" id="tblMov"><thead><tr><th>Fecha</th><th>Operación</th><th>Estado</th><th>Medio</th><th>Pagador</th><th class="num">Importe</th>'
        . '<th class="num">Neto</th><th>En el Litoral</th></tr></thead><tbody></tbody></table></div>';
    echo '<div class="form-actions"><button type="button" class="btn secondary" id="btnMas" hidden>Ver 50 más</button></div>';
    echo '<div class="mp-res" id="mDet" hidden></div>';
    echo '</section>';
    echo '<script>(function () {var L = window.LitCC, $ = L.$, esc = L.esc, money = L.money;' . litoral_mp_ui_res_js() . <<<'JS'
  var rows = [], ult = null;
  var d0 = new Date(); d0.setDate(d0.getDate() - 6);
  $('mDes').value = d0.getFullYear() + '-' + L.pad(d0.getMonth() + 1, 2) + '-' + L.pad(d0.getDate(), 2); $('mHas').value = L.hoy();
  L.enterSalta($('fichaMov'), 'btnBuscar');
  function kpis() {
    var apr = rows.filter(function (r) { return r.estado === 'approved' && !r.ajeno; });
    var t = apr.reduce(function (a, r) { return a + r.importe; }, 0), n = apr.reduce(function (a, r) { return a + r.neto; }, 0);
    var sueltos = apr.filter(function (r) { return !r.vinculo; }).length;
    $('mKpi').innerHTML = '<div class="imp-kpi"><small>Movimientos</small><strong>' + rows.length + (ult && ult.total > rows.length ? ' de ' + ult.total : '') + '</strong></div>'
      + '<div class="imp-kpi k-imp"><small>Aprobado</small><strong>$ ' + money(t) + '</strong></div>'
      + '<div class="imp-kpi"><small>Neto recibido</small><strong>$ ' + money(n) + '</strong></div>'
      + '<div class="imp-kpi ' + (sueltos ? 'k-falta' : '') + '"><small>Aprobados sin usar en el Litoral</small><strong>' + sueltos + '</strong></div>';
    $('mKpi').hidden = false;
  }
  function pintar() {
    $('tblMov').querySelector('tbody').innerHTML = rows.length ? rows.map(function (r, i) {
      return '<tr class="iva-row' + (r.estado === 'approved' && !r.ajeno ? '' : ' mp-off') + '" tabindex="0" data-i="' + i + '"><td>' + esc(r.fecha) + '</td><td>' + esc(r.id) + '</td><td>'
        + '<span class="' + (r.estado === 'approved' ? 'mp-ok' : r.estado === 'rejected' ? 'mp-mal' : '') + '">' + esc(r.estadoTxt) + '</span>' + (r.ajeno ? ' <small>(pagado por esta cuenta)</small>' : '') + '</td><td>' + esc(r.medio)
        + '</td><td>' + esc(r.pagador) + '</td><td class="num">' + money(r.importe) + '</td><td class="num">' + money(r.neto) + '</td><td>'
        + (r.vinculo ? esc(r.vinculo) : (r.estado === 'approved' && !r.ajeno ? '<span class="cc-falta">Sin usar</span>' : '')) + '</td></tr>';
    }).join('') : '<tr><td colspan="8">No hay movimientos en esas fechas.</td></tr>';
    $('btnMas').hidden = !ult || rows.length >= ult.total;
    kpis();
  }
  function buscar(mas) {
    var btn = $('btnBuscar'); btn.disabled = true; btn.textContent = 'Consultando…';
    var off = mas ? rows.length : 0;
    L.getJ('movs&desde=' + $('mDes').value + '&hasta=' + $('mHas').value + '&estado=' + $('mEst').value + '&offset=' + off).then(function (d) {
      if (!d.ok) { L.say(d.error); return; }
      ult = d; rows = mas ? rows.concat(d.rows) : d.rows;
      $('mModo').textContent = d.modo === 'P' ? 'Producción' : 'Prueba'; $('mModo').className = 'mp-modo' + (d.modo === 'P' ? ' p' : '');
      if (!mas) $('mDet').hidden = true;
      pintar();
    }).catch(function () { L.say('No se pudo consultar a Mercado Pago.'); }).then(function () { btn.disabled = false; btn.textContent = 'Buscar'; });
  }
  $('btnBuscar').addEventListener('click', function () { buscar(false); });
  $('btnMas').addEventListener('click', function () { buscar(true); });
  $('tblMov').addEventListener('click', function (e) {
    var tr = e.target.closest('.iva-row'); if (!tr) return;
    document.querySelectorAll('#tblMov .iva-row.is-sel').forEach(function (x) { x.classList.remove('is-sel'); }); tr.classList.add('is-sel');
    var r = rows[+tr.getAttribute('data-i')];
    $('mDet').innerHTML = '<strong>Operación ' + esc(r.id) + '</strong>' + (r.vinculo ? ' · ' + esc(r.vinculo) : '') + tarjeta(r); $('mDet').hidden = false;
  });
  $('tblMov').addEventListener('keydown', function (e) { var tr = e.target.closest('.iva-row'); if (tr && e.key === 'Enter') { e.preventDefault(); tr.click(); } });
  buscar(false);
})();
</script>
JS;
}
