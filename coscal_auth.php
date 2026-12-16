<?php
date_default_timezone_set('America/Argentina/Buenos_Aires');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('COSCALWEB');
    session_start();
}

require_once __DIR__ . '/cooplus_coops.php';

const COSCAL_USER = 'facundo';
const COSCAL_PASS = '3112';

function coscal_h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function coscal_logged_in()
{
    return !empty($_SESSION['coscal_user']);
}

function cooplus_entry_login()
{
    $entry = (string)($_SESSION['cooplus_entry'] ?? '');
    if ($entry === 'coscal') {
        return 'loginCoscal.php';
    }
    if ($entry === 'litoral') {
        return empty($_SESSION['litoral_web']) ? 'loginLitoral.php' : 'loginLitoralWeb.php';
    }
    return 'loginCooplus.php';
}

function coscal_require_login()
{
    if (!coscal_logged_in()) {
        if (isset($_GET['ajax'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'sesion' => false, 'error' => 'La sesión venció: no se grabó nada. Volvé a ingresar (F5) y repetí.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header('Location: ' . cooplus_entry_login());
        exit;
    }
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $entry = (string)($_SESSION['cooplus_entry'] ?? '');
    if ($entry === 'litoral' && stripos($script, 'Litoral') === false) {
        header('Location: dashboardLitoral.php');
        exit;
    }
}

function cooplus_require_admin()
{
    if (!coscal_logged_in() || !cooplus_is_admin()) {
        header('Location: loginCooplus.php');
        exit;
    }
}

function coscal_try_login($user, $pass)
{
    $user = trim((string)$user);
    $okUser = hash_equals(COSCAL_USER, $user);
    $okPass = hash_equals(COSCAL_PASS, (string)$pass);
    if (!$okUser || !$okPass) {
        return false;
    }
    $_SESSION['coscal_user'] = COSCAL_USER;
    $_SESSION['coscal_login_at'] = time();
    return true;
}

function cooplus_start_session($role, $coopId, $entry)
{
    $_SESSION['cooplus_role'] = $role;
    $_SESSION['coop_id'] = $coopId;
    $_SESSION['cooplus_entry'] = $entry;
}

function coscal_logout()
{
    $login = cooplus_entry_login();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    return $login;
}
