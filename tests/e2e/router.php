<?php
/**
 * Router for `php -S` (E2E only). php -S serves wp-admin/index.php at a
 * slashless /wp-admin, so relative admin links resolve against / and 404.
 * Add Apache's slash redirect for directories, and WordPress's .htaccess
 * rule: a path with no file or folder behind it goes to index.php (php -S
 * does that only for paths without an extension, so /sitemap.xml and
 * /llms.txt got its own 404). Serve everything else as-is.
 */
$cd_path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$cd_file = $_SERVER['DOCUMENT_ROOT'] . rawurldecode($cd_path);
if (substr($cd_path, -1) !== '/' && is_dir($cd_file)) {
    $cd_q = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $cd_path . '/' . ($cd_q !== '' ? '?' . $cd_q : ''), true, 301);
    return true;
}
if (!file_exists($cd_file)) {
    $_SERVER['SCRIPT_NAME']     = '/index.php';
    $_SERVER['PHP_SELF']        = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $_SERVER['DOCUMENT_ROOT'] . '/index.php';
    chdir($_SERVER['DOCUMENT_ROOT']);
    require $_SERVER['DOCUMENT_ROOT'] . '/index.php'; // At the top level, so WordPress's globals stay global.
    return true;
}
return false;
