(function (w) {
  var URL = 'dashboardLitoral.php?menu=facturacion&item=fac-ver&ajax=ticket';

  function imprimir(id, ancho) {
    var viejo = document.getElementById('litCmdFrame');
    if (viejo) viejo.remove();
    var f = document.createElement('iframe');
    f.id = 'litCmdFrame';
    f.setAttribute('aria-hidden', 'true');
    f.style.cssText = 'position:fixed;left:-10000px;top:0;width:1px;height:1px;border:0';
    f.src = URL + '&id=' + encodeURIComponent(id) + (ancho ? '&ancho=' + ancho : '') + '&print=1';
    document.body.appendChild(f);
  }
  function ver(id) { w.open(URL + '&id=' + encodeURIComponent(id), '_blank'); }

  w.LitCmd = { imprimir: imprimir, ver: ver };
})(window);
