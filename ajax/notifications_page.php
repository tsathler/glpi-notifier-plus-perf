<?php

// GET — returns paginated grouped notifications for the full notifications page.
// Groups events by itemtype+items_id BEFORE paginating, so each "row" is one ticket.

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

header('Content-Type: application/json');

Session::checkLoginUser();

$users_id  = (int)Session::getLoginUserID();
$tab       = $_GET['tab']      ?? 'all';
$status    = $_GET['type']     ?? ''; // 'type' param now filters by ticket_status
$period    = $_GET['period']   ?? '';
$show_read = (int)($_GET['show_read'] ?? 0);
$page      = max(1, (int)($_GET['page']     ?? 1));
$per_page  = in_array((int)($_GET['per_page'] ?? 0), [10, 25, 50], true) ? (int)$_GET['per_page'] : 10;

$all_items = $show_read
    ? GlpiPlugin\Notifier\Notification::getForUserIncludingRead($users_id, 500)
    : GlpiPlugin\Notifier\Notification::getForUser($users_id, 500);

$prefs          = GlpiPlugin\Notifier\Notification::getPreferences($users_id);
$update_style   = $prefs['update_message_style'] ?? 'priority';

// Same rule as the bell: resolved/closed rows are hidden when the preference is off.
$all_items = array_filter($all_items, function($item) use ($prefs) {
    $cat = $item['category'] ?? '';
    return !in_array($cat, ['resolved', 'closed'], true) || (bool)($prefs['show_' . $cat] ?? 1);
});

// Badges: count unique tickets per tab (unread only, from ALL items)
$byTab   = ['all' => 0, 'new' => 0, 'mine' => 0, 'team' => 0, 'other' => 0, 'resolved' => 0, 'closed' => 0];
$seenAll = [];
$seenTab = [];
foreach ($all_items as $item) {
    if ($item['is_read']) continue;
    $key = $item['itemtype'] . ':' . $item['items_id'];
    if (!isset($seenAll[$key])) { $seenAll[$key] = true; $byTab['all']++; }
    $cat = $item['category'] ?? '';
    if (isset($byTab[$cat]) && !isset($seenTab[$cat][$key])) {
        $seenTab[$cat][$key] = true;
        $byTab[$cat]++;
    }
}

// Filter by tab, type, period
$byTab['ended'] = $byTab['resolved'] + $byTab['closed'];
$valid_tabs = ['all', 'new', 'mine', 'team', 'other', 'resolved', 'closed', 'ended'];
$categories = $tab === 'ended' ? ['resolved', 'closed'] : [$tab];
if (!in_array($tab, $valid_tabs, true)) $tab = 'all';

$cutoff = 0;
if ($period === 'today') $cutoff = strtotime('today');
elseif ($period === 'week')  $cutoff = time() - 7 * 86400;
elseif ($period === 'month') $cutoff = time() - 30 * 86400;

$filtered = array_values(array_filter($all_items, function($item) use ($tab, $categories, $show_read, $status, $period, $cutoff) {
    if (!$show_read && $item['is_read']) return false;
    if ($tab !== 'all' && !in_array($item['category'] ?? '', $categories, true)) return false;
    if ($status !== '' && (string)($item['ticket_status'] ?? '') !== $status) return false;
    if ($period !== '' && $cutoff > 0 && strtotime($item['date_creation']) < $cutoff) return false;
    return true;
}));

// Group by itemtype:items_id BEFORE paginating
$groups     = [];
$groupOrder = [];
foreach ($filtered as $item) {
    $key = $item['itemtype'] . ':' . $item['items_id'];
    if (!isset($groups[$key])) { $groups[$key] = []; $groupOrder[] = $key; }
    $groups[$key][] = $item;
}

$total_groups = count($groupOrder);
$total_pages  = max(1, (int)ceil($total_groups / $per_page));
$page         = min($page, $total_pages);
$paged_keys   = array_slice($groupOrder, ($page - 1) * $per_page, $per_page);

// Item metadata cache, so the same item is not queried twice
$ticketMeta = [];
function getTicketMeta(string $type, int $id): array {
    global $DB, $ticketMeta;
    $key = $type . ':' . $id;
    if (isset($ticketMeta[$key])) return $ticketMeta[$key];
    $meta = ['priority' => 0, 'entity' => ''];
    $tbl = ['Ticket' => 'glpi_tickets', 'Change' => 'glpi_changes', 'Problem' => 'glpi_problems'];
    if (!isset($tbl[$type])) return $ticketMeta[$key] = $meta;
    // A stored notification does not prove the user may still read the item.
    if (!(new $type())->can($id, READ)) return $ticketMeta[$key] = $meta;
    $rs = $DB->request(['SELECT' => ['priority', 'entities_id'], 'FROM' => $tbl[$type], 'WHERE' => ['id' => $id], 'LIMIT' => 1]);
    if ($row = $rs->current()) {
        $meta['priority'] = (int)($row['priority'] ?? 0);
        $entRs = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => (int)$row['entities_id']], 'LIMIT' => 1]);
        if ($entRow = $entRs->current()) $meta['entity'] = $entRow['name'] ?? '';
    }
    return $ticketMeta[$key] = $meta;
}

function enrichItem(array $item): array {
    $meta = getTicketMeta($item['itemtype'] ?? '', (int)($item['items_id'] ?? 0));
    $item['priority'] = $meta['priority'];
    $item['entity']   = $meta['entity'];
    return $item;
}

// Build response — enrich items on this page only
$response_items = [];
foreach ($paged_keys as $key) {
    $events = $groups[$key];
    $count  = count($events);
    $primary = enrichItem($events[0]);
    $primary['update_count'] = $count;

    // For combined mode, include sub_events
    if ($update_style === 'combined' && $count > 1) {
        $subs = [];
        for ($i = 1; $i < $count; $i++) {
            $subs[] = enrichItem($events[$i]);
        }
        $primary['sub_events'] = $subs;
    }

    // For multiple mode, add all events as separate items
    if ($update_style === 'multiple' && $count > 1) {
        foreach ($events as $ev) {
            $response_items[] = enrichItem($ev);
        }
        continue;
    }

    $response_items[] = $primary;
}

echo json_encode([
    'items'                => $response_items,
    'total'                => $total_groups,
    'page'                 => $page,
    'per_page'             => $per_page,
    'total_pages'          => $total_pages,
    'unread_by_tab'        => $byTab,
]);
