<?php

function cooplus_coops()
{
    return [
        'coscal' => [
            'id' => 'coscal',
            'nombre' => 'COSCAL',
            'lugar' => 'Candelaria',
            'servicios' => 'Agua potable',
            'base' => 'SBDACAND',
            'server' => 'BEJERMANPR',
            'login_url' => 'loginCoscal.php',
            'home_url' => 'dashboardCoscal.php',
            'logo' => 'coscal-logo.png',
            'theme' => 'coscal',
            'cuit' => '30-71234567-8',
            'domicilio' => 'Av. San Martín 450',
            'cesp' => '37389006509229',
            'cesp_vto' => '30/09/2026',
            'activa' => true,
        ],
        'capsi' => [
            'id' => 'capsi',
            'nombre' => 'CAPSI',
            'lugar' => 'A definir',
            'servicios' => 'Agua potable',
            'base' => 'SBDACAPS',
            'server' => 'BEJERMANPR',
            'login_url' => '',
            'home_url' => '',
            'activa' => false,
        ],
        'imas' => [
            'id' => 'imas',
            'nombre' => 'IMAS',
            'lugar' => 'A definir',
            'servicios' => 'Agua y energía',
            'base' => 'IMAS',
            'server' => 'BEJERMANPR',
            'login_url' => '',
            'home_url' => '',
            'activa' => false,
        ],
        'ceurosp' => [
            'id' => 'ceurosp',
            'nombre' => 'CEUROSP',
            'lugar' => 'Concepción',
            'servicios' => 'Agua y energía',
            'base' => 'Concepcion',
            'server' => 'BEJERMANPR',
            'login_url' => '',
            'home_url' => '',
            'activa' => false,
        ],
        'litoral' => [
            'id' => 'litoral',
            'nombre' => 'Litoral',
            'lugar' => 'Barrios Computación',
            'servicios' => '',
            'base' => 'SBDABSRL',
            'server' => 'serversql',
            'login_url' => 'loginLitoral.php',
            'home_url' => 'dashboardLitoral.php',
            'logo' => 'litoral-logo.png',
            'favicon' => 'litoral-favicon',
            'theme' => 'litoral',
            'tipo' => 'sistema',
            'rol_label' => 'Barrios',
            'activa' => true,
        ],
    ];
}

function cooplus_coop($id)
{
    $all = cooplus_coops();
    return $all[$id] ?? null;
}

function cooplus_current_coop()
{
    $id = (string)($_SESSION['coop_id'] ?? 'coscal');
    return cooplus_coop($id) ?: cooplus_coop('coscal');
}

function cooplus_is_admin()
{
    return ($_SESSION['cooplus_role'] ?? '') === 'admin';
}

function cooplus_logo_img($class = 'brand-logo')
{
    $cls = htmlspecialchars((string)$class, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<img src="cooplus-logo.jpg?v=1" alt="CooPlus" class="' . $cls . '">';
}

function cooplus_coop_logo_img($coop = null, $class = 'brand-logo')
{
    $coop = $coop ?: cooplus_current_coop();
    $cls = htmlspecialchars((string)$class, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $src = trim((string)($coop['logo'] ?? ''));
    if ($src === '') {
        return cooplus_logo_img($class);
    }
    $alt = htmlspecialchars((string)($coop['nombre'] ?? 'Cooperativa'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<img src="' . htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '?v=7" alt="' . $alt . '" class="' . $cls . '">';
}

function litoral_login_footer()
{
    return '<footer class="night-foot">'
        . '<span class="night-foot-brand">Litoral</span>'
        . '<span class="night-dev">Desarrollado por'
        . ' <img src="barrios-logo.png" alt="Barrios Computación" class="night-barrios">'
        . '</span></footer>';
}

function cooplus_tagline()
{
    return 'Soluciones integradas para cooperativas';
}

function cooplus_mark_svg()
{
    return '<span class="cp-mark" aria-hidden="true">'
        . '<svg viewBox="0 0 88 80" xmlns="http://www.w3.org/2000/svg">'
        . '<path fill="currentColor" d="M34 7C16.3 7 3 21.2 3 39.5S16.3 72 34 72c7.4 0 14.1-2.5 19.4-6.7l-7.1-8.1A21.3 21.3 0 0 1 34 61.2c-12.2 0-21.4-9.5-21.4-21.7S21.8 17.8 34 17.8c4.9 0 9.4 1.7 12.9 4.6l6.9-8.2A31.6 31.6 0 0 0 34 7z"/>'
        . '<path fill="currentColor" d="M57.2 21h9.2v49.2a4.6 4.6 0 0 1-9.2 0V21z"/>'
        . '<path fill="currentColor" d="M66.4 21c10.8 0 18.8 7.8 18.8 17.6S77.2 56.2 66.4 56.2V21z"/>'
        . '</svg></span>';
}

function cooplus_login_bg()
{
    return '<div class="night-bg" aria-hidden="true">'
        . '<div class="night-mesh"></div>'
        . '<span class="night-orb night-orb-a"></span>'
        . '<span class="night-orb night-orb-b"></span>'
        . '<svg class="night-rings" viewBox="0 0 800 800" preserveAspectRatio="xMidYMid slice">'
        . '<circle class="ring ring-a" cx="400" cy="390" r="210"/>'
        . '<circle class="ring ring-b" cx="400" cy="390" r="318"/>'
        . '<circle class="ring ring-c" cx="400" cy="390" r="430"/>'
        . '<circle class="node" cx="610" cy="390" r="3"/>'
        . '<circle class="node" cx="190" cy="390" r="3"/>'
        . '<circle class="node" cx="400" cy="180" r="3"/>'
        . '<circle class="node" cx="524" cy="166" r="2.4"/>'
        . '<circle class="node" cx="276" cy="614" r="2.4"/>'
        . '<path class="arc" d="M190 390 A210 210 0 0 1 400 180"/>'
        . '<path class="arc arc-slow" d="M610 390 A210 210 0 0 1 400 600"/>'
        . '</svg></div>';
}

function cooplus_login_footer()
{
    return '<footer class="night-foot">'
        . '<span class="night-foot-brand">CooPlus</span>'
        . '<span class="night-dev">Desarrollado por'
        . ' <img src="barrios-logo.png" alt="Barrios Computación" class="night-barrios">'
        . '</span></footer>';
}

function cooplus_app_footer()
{
    return '<footer class="app-foot"><span class="night-dev">Desarrollado por'
        . ' <img src="barrios-logo-oscuro.png?v=1" alt="Barrios Computación" class="night-barrios night-barrios-dark">'
        . '</span></footer>';
}
