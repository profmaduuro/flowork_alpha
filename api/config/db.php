<?php
// Load environment variables if available
require_once __DIR__ . '/../../includes/env_loader.php';

// The same database selection as the web app (includes/conn.php): the .env
// settings, or XAMPP's root/king on a local install. A live server without
// settings fails with a clear log line; it never guesses a login.
$_env_host = flowork_env('DB_HOST');
$_port = (int)flowork_env('DB_PORT', '3306');
$_db_problem = '';

if ($_env_host) {
    $_host = $_env_host;
    $_name = flowork_env('DB_NAME', 'king');
    $_user = flowork_env('DB_USER', 'flowork');
    $_pass = flowork_env('DB_PASS', '');
} elseif (flowork_is_local()) {
    $_host = 'localhost'; $_name = 'king'; $_user = 'root'; $_pass = '';
} else {
    $_host = $_name = $_user = $_pass = '';
    $_envf = dirname(__DIR__, 2) . '/.env';
    $_db_problem = 'no database settings: ' . (!file_exists($_envf) ? "$_envf does not exist"
        : (!is_readable($_envf) ? "$_envf exists but PHP cannot read it here (file permissions, or open_basedir="
            . (ini_get('open_basedir') ?: 'none') . ')' : "$_envf has no DB_HOST line"));
}

function getDB(): mysqli {
    static $conn = null;
    if ($conn !== null) return $conn;
    global $_host, $_port, $_name, $_user, $_pass, $_db_problem;
    if ($_db_problem !== '') {
        error_log('API: ' . $_db_problem);
        http_response_code(503);
        echo json_encode(['success'=>false,'message'=>'Server configuration error','data'=>null]);
        exit;
    }
    mysqli_report(MYSQLI_REPORT_OFF);   // report the failure below, not as an uncaught exception
    $conn = @new mysqli($_host, $_user, $_pass, $_name, $_port);
    if ($conn->connect_error) {
        error_log("API: DB connection failed for user '$_user' to database '$_name': " . $conn->connect_error . ' (check DB_* in .env)');
        http_response_code(503);
        echo json_encode(['success'=>false,'message'=>flowork_show_errors() ? 'DB connection failed: '.$conn->connect_error : 'Service unavailable','data'=>null]);
        exit;
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // as before for the API's queries
    $conn->set_charset('utf8mb4');
    return $conn;
}
