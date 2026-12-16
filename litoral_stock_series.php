<?php

function litoral_sim_stock_series()
{
    $pdo = litoral_db();
    $q = trim((string)($_GET['q'] ?? ''));
    $art = trim((string)($_GET['art'] ?? ''));
    echo '<div class="cli-abm">';
    echo '<p class="abm-hint">Trazabilidad por número de serie: dónde está cada unidad y por qué comprobantes pasó. '
        . 'La serie se activa desde Artículos (abrir el artículo › Activar número de serie).</p>';
    echo '<section class="abm-ficha">';
    echo '<form method="get" action="dashboardLitoral.php">';
    echo '<input type="hidden" name="menu" value="stock"><input type="hidden" name="item" value="stock-series">';
    litoral_cli_sec_open('Buscar');
    echo '<div class="w5"><label for="serQ">Número de serie (o parte)</label>'
        . '<input id="serQ" name="q" type="text" maxlength="60" autofocus value="' . coscal_h($q) . '"></div>';
    echo '<div class="w4"><label for="serArt">Código de artículo</label>'
        . '<input id="serArt" name="art" type="text" maxlength="40" value="' . coscal_h($art) . '"></div>';
    echo '<div class="w3 chk-end"><button type="submit" class="btn">Buscar</button> '
        . '<a class="btn secondary" href="dashboardLitoral.php?menu=stock&amp;item=stock-series">Limpiar</a></div>';
    litoral_cli_sec_close();
    echo '</form>';

    if (!$pdo) {
        echo '<div class="cli-err">No hay conexión con la base.</div></section></div>';
        return;
    }
    try {
        if ($q === '' && $art === '') {
            litoral_stser_resumen($pdo);
        } else {
            litoral_stser_resultado(litoral_serie_buscar($pdo, $q, $art));
        }
    } catch (Throwable $e) {
        echo '<div class="cli-err">' . coscal_h($e->getMessage()) . '</div>';
    }
    echo '</section></div>';
}

function litoral_stser_resumen(PDO $pdo)
{
    litoral_serie_ensure($pdo);
    $st = $pdo->query('SELECT LTRIM(RTRIM(x.art_cod)) AS cod, RTRIM(ISNULL(a.Descripcion, \'\')) AS nombre, x.desde,
            (SELECT COUNT(*) FROM lit_serie s WHERE s.art_cod = x.art_cod AND s.en_stock = 1) AS en_stock,
            (SELECT COUNT(*) FROM lit_serie s WHERE s.art_cod = x.art_cod) AS total
        FROM lit_art_serie x LEFT JOIN Articulos a ON LTRIM(RTRIM(CAST(a.Codigo AS varchar(40)))) = LTRIM(RTRIM(x.art_cod))
        ORDER BY nombre');
    $rows = $st->fetchAll();
    litoral_cli_sec_open('Artículos con número de serie');
    if (!$rows) {
        echo '<p class="abm-hint w12">Todavía ningún artículo usa número de serie.</p>';
        litoral_cli_sec_close();
        return;
    }
    echo '<div class="w12"><div class="cat-scroll"><table class="cat-det"><thead><tr>'
        . '<th>Código</th><th>Artículo</th><th>Desde</th><th>En stock</th><th>Series registradas</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $cod = litoral_tab_str($r['cod']);
        echo '<tr><td>' . coscal_h($cod) . '</td><td>' . coscal_h(litoral_tab_str($r['nombre'])) . '</td>'
            . '<td>' . coscal_h(date('d/m/Y', strtotime((string)$r['desde']))) . '</td>'
            . '<td>' . (int)$r['en_stock'] . '</td><td>' . (int)$r['total'] . '</td>'
            . '<td><a href="dashboardLitoral.php?menu=stock&amp;item=stock-series&amp;art=' . rawurlencode($cod) . '">Ver series</a></td></tr>';
    }
    echo '</tbody></table></div></div>';
    litoral_cli_sec_close();
}

function litoral_stser_resultado(array $lista)
{
    litoral_cli_sec_open('Resultado');
    echo '<div class="w12">';
    if (!$lista) {
        echo '<p class="abm-hint">No se encontró ninguna serie con ese criterio.</p></div>';
        litoral_cli_sec_close();
        return;
    }
    $enStock = count(array_filter($lista, static function ($s) { return $s['enStock']; }));
    echo '<p class="abm-hint">' . count($lista) . (count($lista) >= 100 ? '+ (se muestran las primeras 100)' : '')
        . ' serie(s) · ' . $enStock . ' en stock.</p>';
    foreach ($lista as $s) {
        echo '<div class="ser-card"><h4><code>' . coscal_h($s['serie']) . '</code>'
            . '<span>' . coscal_h($s['cod'] . ' · ' . $s['nombre']) . '</span>'
            . '<span class="ser-est' . ($s['enStock'] ? ' is-on' : '') . '">' . coscal_h($s['estado']) . '</span></h4>';
        if ($s['hist']) {
            echo '<table class="ser-hist"><colgroup><col class="c-fec"><col class="c-que"><col class="c-cte"><col><col class="c-suc"><col class="c-usu"></colgroup>'
                . '<thead><tr><th>Fecha</th><th>Movimiento</th><th>Comprobante</th><th>Cliente / proveedor</th>'
                . '<th>Suc.</th><th>Usuario</th></tr></thead><tbody>';
            foreach ($s['hist'] as $h) {
                $cte = coscal_h($h['cte']);
                if ($h['origen'] === 'VTA' && $h['ref'] > 0 && !$h['anulado']) {
                    $cte = '<a href="dashboardLitoral.php?menu=facturacion&amp;item=fac-ver&amp;id=' . $h['ref'] . '" target="_blank" title="Abrir el comprobante">' . $cte . '</a>';
                }
                echo '<tr' . ($h['anulado'] ? ' class="is-anu" title="Anulado (se borró el comprobante)"' : '') . '>'
                    . '<td>' . coscal_h($h['fecha']) . '</td><td>' . coscal_h($h['que']) . '</td>'
                    . '<td>' . $cte . '</td><td>' . coscal_h($h['quien']) . '</td>'
                    . '<td>' . (int)$h['suc'] . '</td><td>' . coscal_h($h['usuario']) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }
    echo '</div>';
    litoral_cli_sec_close();
}
