<?php

// GET (not POST): see markread.php for the rationale.

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

header('Content-Type: application/json');

Session::checkLoginUser();

// A bare GET (e.g. an <img> in a ticket) must not change data; GLPI core
// already checks the CSRF token on POST.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
    http_response_code(403);
    echo json_encode(['success' => false]);
    return;
}

$users_id = (int)Session::getLoginUserID();
$id       = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$ok = GlpiPlugin\Notifier\Notification::markUnread($id, $users_id);

echo json_encode(['success' => $ok]);
