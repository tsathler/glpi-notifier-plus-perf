<?php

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
$tab      = $_GET['tab'] ?? $_POST['tab'] ?? 'all';

$valid_tabs = ['all', 'new', 'mine', 'team', 'other', 'resolved', 'closed', 'ended'];
if (!in_array($tab, $valid_tabs, true)) $tab = 'all';

$ok = GlpiPlugin\Notifier\Notification::markAllReadByTab($users_id, $tab);

echo json_encode(['success' => $ok]);
