<?php
// Marks all resolved ticket notifications as read for the current user.
// Called when the user enables the "Show resolved" toggle for the first time.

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

global $DB;
$DB->update(
    'glpi_plugin_notifier_notifications',
    ['is_read' => 1, 'date_mod' => date('Y-m-d H:i:s')],
    [
        'users_id' => $users_id,
        'itemtype' => 'Ticket',
        'is_read'  => 0,
        'items_id' => new QuerySubQuery([
            'SELECT' => 'id',
            'FROM'   => 'glpi_tickets',
            'WHERE'  => ['status' => 5],
        ]),
    ]
);

echo json_encode(['success' => true]);
