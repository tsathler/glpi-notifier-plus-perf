<?php

// Self-check without GLPI: php tests/notification_test.php

namespace Glpi\Search\Provider {
    class SQLProvider
    {
        public static function getDefaultJoinCriteria($type, $table, array &$joined): array { return ['LEFT JOIN' => []]; }
        public static function getDefaultWhereCriteria($type): array { return ['OR' => []]; }
    }
}

namespace {
    const READ = 1;

    class CommonDBTM
    {
        public array $fields = [];
        public array $updates = [];
        public static bool $canRead = true;

        public static function getType(): string { return static::class; }
        public static function getForeignKeyField(): string { return strtolower(static::class) . 's_id'; }
        public static function getFormURLWithID($id, $full = true): string { return "/item/$id"; }
        public function getFromDB($id): bool { $this->fields = ['id' => $id, 'name' => 'x']; return true; }
        public function can($id, $right): bool { return self::$canRead; }
    }
    class Ticket extends CommonDBTM
    {
        const INCOMING = 1;
        const SOLVED = 5;
        const CLOSED = 6;
        const READALL = 1024;
        const READNEWTICKET = 262144;
    }
    class TicketValidation extends CommonDBTM {}
    class TicketTask extends CommonDBTM { const SEEPRIVATE = 8192; public static $rightname = 'task'; }
    class ITILFollowup extends CommonDBTM { const SEEPRIVATE = 8192; public static $rightname = 'followup'; }
    class ProjectTask extends CommonDBTM {}
    class ProjectTaskTeam extends CommonDBTM {}
    class Ticket_User extends CommonDBTM {}
    class Group_Ticket extends CommonDBTM {}
    class CommonITILActor { const ASSIGN = 2; }
    class CommonITILValidation
    {
        const WAITING = 2;
        const ACCEPTED = 3;
        const REFUSED = 4;
    }
    class Session
    {
        public static int $rights = 0;
        public static int|false $login = 99;
        public static string $interface = 'central';
        public static function getCurrentInterface() { return self::$interface; }
        public static function getLoginUserID() { return self::$login; }
        public static function haveRight($name, $right) { return self::$rights & $right; }
    }
    class Toolbox { public static function substr($s, $a, $b) { return substr($s, $a, $b); } }

    class QueryExpression { public function __construct(public string $value) {} }

    function __($s, $domain = '') { return $s; }
    function getAncestorsOf($table, $id) { return []; }

    class FakeDB
    {
        public array $tables = [];
        public array $inserted = [];
        public array $deleted = [];
        public array $technicians = [];
        public string $sql = '';
        public array $lastWhere = [];
        public int $queries = 0;

        public function tableExists($t): bool { return true; }
        public function fieldExists($t, $f): bool { return true; }
        public function insert($t, $row): bool { $this->inserted[] = $row; return true; }
        public function delete($t, $where): bool { $this->deleted[] = $where; return true; }
        public function update($t, $set, $where): bool { return true; }
        public function updateOrInsert($t, $row, $where): bool { return $this->insert($t, $row); }
        public function doQuery(string $sql)
        {
            $this->sql = $sql;
            return new class ($this->technicians) {
                public function __construct(private array $ids) {}
                public function fetch_assoc() { $id = array_shift($this->ids); return $id ? ['id' => $id, 'users_id' => $id] : null; }
            };
        }
        public function request(array $q): \ArrayIterator
        {
            $this->queries++;
            if ($q['FROM'] === 'glpi_tickets AS t') {
                $this->lastWhere = $q['WHERE'];
            }
            // Applies "column = value" and "column IN (values)" to the columns a row has.
            $rows = array_filter($this->tables[strtok($q['FROM'], ' ')] ?? [], function ($r) use ($q) {
                foreach ($q['WHERE'] as $key => $value) {
                    $col = substr(strrchr(".$key", '.'), 1);
                    if ($value === null || !isset($r[$col]) || (is_array($value) && is_string($value[0] ?? null))) {
                        continue;
                    }
                    if (!in_array($r[$col], (array)$value)) {
                        return false;
                    }
                }
                return true;
            });
            return new \ArrayIterator(isset($q['COUNT']) ? [['cpt' => count($rows)]] : array_values($rows));
        }
    }
}

namespace GlpiPlugin\Notifier {
    require __DIR__ . '/../src/Notification.php';

    function check(string $name, $expected, $actual): void
    {
        if ($expected !== $actual) {
            fwrite(STDERR, "FAIL $name\n" . var_export($actual, true) . "\n");
            exit(1);
        }
        echo "ok $name\n";
    }

    function validation(array $fields, array $updates = []): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_tickets_users'] = [['users_id' => 7, 'type' => 1]];
        $DB->tables['glpi_groups_users']  = [['groups_id' => 3, 'users_id' => 21], ['groups_id' => 3, 'users_id' => 22], ['groups_id' => 3, 'users_id' => 99]];
        $v = new \TicketValidation();
        $v->fields  = $fields + ['id' => 1, 'tickets_id' => 50];
        $v->updates = $updates;
        Notification::handleItemEvent($v);
        return array_map(fn($r) => [$r['users_id'], $r['message']], $DB->inserted);
    }

    $user  = ['itemtype_target' => 'User', 'items_id_target' => 5];
    $group = ['itemtype_target' => 'Group', 'items_id_target' => 3];

    check('asked: user', [[5, 'Validation requested']], validation($user + ['status' => 2]));
    check('asked: group, without the author', [[21, 'Validation requested'], [22, 'Validation requested']], validation($group + ['status' => 2]));
    check('pending request edited', [], validation($user + ['status' => 2], ['comment_submission']));
    check('accepted', [[7, 'Validation accepted']], validation($user + ['status' => 3], ['status']));
    check('refused', [[7, 'Validation refused']], validation($user + ['status' => 4], ['status']));

    function reactive(bool $canRead, array $assignees): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_tickets_users'] = $assignees;
        \CommonDBTM::$canRead = $canRead;
        return [Notification::markReadReactive(50, 7), count($DB->inserted)];
    }

    check('unreadable ticket stores nothing', [false, 0], reactive(false, []));
    check('assigned ticket stores nothing', [true, 0], reactive(true, [['users_id' => 8, 'type' => 2]]));
    check('unassigned ticket stores a read row', [true, 1], reactive(true, [['users_id' => 7, 'type' => 1]]));

    // New ticket without assignee: 8 is a technician, 7 only an observer.
    function created(int $status): string
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->technicians = [8];
        $DB->tables['glpi_tickets_users'] = [['users_id' => 7, 'type' => 3], ['users_id' => 99, 'type' => 1]];
        $t = new \Ticket();
        $t->fields = ['id' => 50, 'name' => 'x', 'status' => $status, 'entities_id' => 0];
        Notification::handleItemEvent($t);
        check("created (status $status): actors and technicians, not the author", [7, 8], array_column($DB->inserted, 'users_id'));
        return $DB->sql;
    }

    check('new ticket: see all or see new', true, str_contains(created(1), '(pr.rights & ' . (1024 | 262144) . ') <> 0'));
    check('other status: see all only', true, str_contains(created(2), '(pr.rights & 1024) <> 0'));

    $DB = new \FakeDB();
    $DB->technicians = range(100, 400);
    $DB->tables['glpi_tickets_users'] = [['users_id' => 7, 'type' => 3]];
    $big = new \Ticket();
    $big->fields = ['id' => 50, 'name' => 'x', 'status' => 1, 'entities_id' => 0];
    Notification::handleItemEvent($big);
    check('at most 200 recipients, actors first', [200, 7], [count($DB->inserted), $DB->inserted[0]['users_id']]);

    function unassigned(int $rights): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_profiles_users'] = [['id' => 1]];
        $DB->tables['glpi_tickets'] = [['id' => 50, 'name' => 'x', 'date_creation' => '2026-01-01 00:00:00', 'status' => 1]];
        \Session::$rights = $rights;
        $rows = (new \ReflectionMethod(Notification::class, 'getUnassignedTicketsForUser'))->invoke(null, 7);
        return [count($rows), $DB->lastWhere[0] ?? null];
    }

    check('unassigned list: no right, no ticket', [0, null], unassigned(0));
    check('unassigned list: see new only', [1, ['t.status' => 1]], unassigned(262144));
    check('unassigned list: see all', [1, ['NOT' => ['t.status' => [5, 6]]]], unassigned(1024));

    // Group 1 (recursive) > 2 (not recursive) > 3, and 4 is a child of 1.
    // Each group N has the member 10 + N.
    function groupDb(): \FakeDB
    {
        $db = new \FakeDB();
        foreach ([1 => [0, 1], 2 => [1, 0], 3 => [2, 0], 4 => [1, 0]] as $id => [$parent, $recursive]) {
            $db->tables['glpi_groups'][]       = ['id' => $id, 'groups_id' => $parent, 'recursive_membership' => $recursive];
            $db->tables['glpi_groups_users'][] = ['groups_id' => $id, 'users_id' => 10 + $id];
        }
        return $db;
    }

    function members(int $group): array
    {
        global $DB;
        $DB = groupDb();
        return (new \ReflectionMethod(Notification::class, 'groupMembers'))->invoke(null, [$group]);
    }

    check('child group: parent members too', [11, 14], members(4));
    check('parent group: no child members', [11], members(1));
    check('non-recursive parent stops the chain', [13], members(3));

    function task(int $private, array $seePrivate = [8]): array
    {
        global $DB;
        $DB = groupDb();
        $DB->technicians = $seePrivate;
        $DB->tables['glpi_tickets_users']  = [['users_id' => 7, 'type' => 1], ['users_id' => 8, 'type' => 2]];
        $DB->tables['glpi_groups_tickets'] = [['groups_id' => 3, 'type' => 1]];
        $t = new \TicketTask();
        $t->fields = ['id' => 1, 'tickets_id' => 50, 'is_private' => $private];
        Notification::handleItemEvent($t);
        return array_column($DB->inserted, 'users_id');
    }

    check('public task: all actors', [7, 8, 13], task(0, []));
    check('private task: only assignees', [8], task(1, [7, 8]));
    check('private task: only who can see private tasks', [], task(1, [40]));

    function statusChange(array $solutions, array $updates = ['status']): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_tickets_users'] = [['users_id' => 8, 'type' => 2]];
        $DB->tables['glpi_itilsolutions'] = $solutions;
        $t = new \Ticket();
        $t->fields  = ['id' => 50, 'name' => 'x', 'status' => 2, 'entities_id' => 0];
        $t->updates = $updates;
        Notification::handleItemEvent($t);
        return array_column($DB->inserted, 'event');
    }

    check('solution refused', ['solution_refused'], statusChange([['status' => 4]]));
    check('plain status change', ['status_changed'], statusChange([['status' => 2]]));
    check('unwatched field', [], statusChange([], ['locations_id', 'users_id_lastupdater']));

    // 7 requester, 8 assignee, group 3 (member 13) assigned; 30 follows every item.
    function fire(\CommonDBTM $item, array $fields, array $updates = [], array $stored = [], array $technicians = [30]): array
    {
        global $DB;
        $DB = groupDb();
        $DB->technicians = $technicians;
        $DB->tables['glpi_tickets_users']  = [['users_id' => 7, 'type' => 1], ['users_id' => 8, 'type' => 2]];
        $DB->tables['glpi_groups_tickets'] = [['groups_id' => 3, 'type' => 2]];
        $DB->tables['glpi_plugin_notifier_notifications'] = $stored;
        $item->fields  = $fields + ['id' => 1, 'tickets_id' => 50, 'itemtype' => 'Ticket', 'items_id' => 50];
        $item->updates = $updates;
        Notification::handleItemEvent($item);
        return array_column($DB->inserted, 'users_id');
    }

    check('followup: actors and followers', [7, 8, 13, 30], fire(new \ITILFollowup(), []));
    check('private followup: only assignees', [8, 13], fire(new \ITILFollowup(), ['is_private' => 1], [], [], [7, 8, 13]));
    check('private followup: only who can see private ones', [13], fire(new \ITILFollowup(), ['is_private' => 1], [], [], [13]));
    check('followup edited', [], fire(new \ITILFollowup(), [], ['content']));
    check('task: tech and group too', [9, 7, 8, 13, 11, 14, 30], fire(new \TicketTask(), ['users_id_tech' => 9, 'groups_id_tech' => 4]));
    check('task done', [], fire(new \TicketTask(), ['users_id_tech' => 9], ['state']));
    check('task given to another tech', [9], fire(new \TicketTask(), ['users_id_tech' => 9], ['users_id_tech']));
    check('assigned', [8], fire(new \Ticket_User(), ['users_id' => 8, 'type' => 2]));
    check('e-mail option of the assignee', [], fire(new \Ticket_User(), ['users_id' => 8, 'type' => 2], ['use_notification']));

    $recent = ['users_id' => 8, 'event' => 'assigned', 'is_read' => 0];
    check('same message within 60 s', [], fire(new \Ticket_User(), ['users_id' => 8, 'type' => 2], [], [$recent + ['message' => 'You have been assigned']]));
    check('other message within 60 s', [8], fire(new \Ticket_User(), ['users_id' => 8, 'type' => 2], [], [$recent + ['message' => 'Your group has been assigned']]));

    \Session::$login = false;
    check('no session: the author is not notified', [8, 13, 30], fire(new \ITILFollowup(), ['users_id' => 7]));
    check('no session: the last editor is', [7, 8, 13, 30], fire(new \Ticket(), ['status' => 6, 'users_id_lastupdater' => 8, 'id' => 50], ['status']));
    \Session::$login = 99;

    function purge(\CommonDBTM $item, array $fields, array $pending = []): array
    {
        global $DB;
        fire(new \ITILFollowup(), [], ['content']); // only loads the fixture
        $DB->tables['glpi_ticketvalidations'] = $pending;
        $item->fields = $fields + ['id' => 1, 'tickets_id' => 50];
        Notification::cleanForItem($item);
        return array_map(fn($w) => [$w['itemtype'], $w['items_id'], $w['event'] ?? '', $w['users_id'] ?? []], $DB->deleted);
    }

    check('person removed, still in the group', [], purge(new \Ticket_User(), ['users_id' => 13]));
    check('person removed', [['Ticket', 50, '', [40]]], purge(new \Ticket_User(), ['users_id' => 40]));
    check('approval request deleted', [['Ticket', 50, 'validation_asked', [5]]], purge(new \TicketValidation(), $user));
    check('approval request deleted, another one pending', [], purge(new \TicketValidation(), $user, [$user + ['status' => 2]]));
    check('group removed: only members who are not actors', [['Ticket', 50, '', [11, 14]]], purge(new \Group_Ticket(), ['groups_id' => 4]));
    check('transfer: actors and followers', [7, 8, 13, 30], fire(new \Ticket(), ['id' => 50, 'entities_id' => 2], ['entities_id']));
    check('ticket deleted', [['Ticket', 50, '', []]], purge(new \Ticket(), ['id' => 50]));

    // Member 8 leaves the team of project task 60: 13 (group 3) and 9 stay.
    function leaveTeam(string $itemtype, int $id): array
    {
        global $DB;
        $DB = groupDb();
        $DB->tables['glpi_projecttaskteams'] = [['itemtype' => 'Group', 'items_id' => 3], ['itemtype' => 'User', 'items_id' => 9]];
        $link = new \ProjectTaskTeam();
        $link->fields = ['id' => 1, 'projecttasks_id' => 60, 'itemtype' => $itemtype, 'items_id' => $id];
        Notification::cleanForItem($link);
        return $DB->deleted;
    }

    check('project team: member removed', [['itemtype' => 'ProjectTask', 'items_id' => 60, 'users_id' => [8]]], leaveTeam('User', 8));
    check('project team: removed, still in the group', [], leaveTeam('User', 13));

    // Tickets 1 to 300 are stored for the user; $visible are the ones GLPI lists.
    function readable(int $rights, array $visible, string $type = 'Ticket'): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_tickets'] = array_map(fn($id) => ['id' => $id], $visible);
        \Session::$rights = $rights;
        $rows = array_map(fn($id) => ['itemtype' => $type, 'items_id' => $id, 'channel' => 'direct'], range(1, 300));
        $kept = (new \ReflectionMethod(Notification::class, 'keepReadable'))->invoke(null, $rows);
        return [array_column($kept, 'items_id'), $DB->queries];
    }

    check('lost access: only readable rows, in one query', [[2, 5], 1], readable(0, [2, 5]));
    check('see all: every row, no query', [range(1, 300), 0], readable(1024, []));
    \CommonDBTM::$canRead = false;
    check('project task: no access, no row', [[], 0], readable(1024, [], 'ProjectTask'));
    \CommonDBTM::$canRead = true;

    function actorNames(string $interface): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_users'] = [['id' => 8, 'name' => 'x', 'firstname' => 'Ana', 'realname' => 'Prado']];
        \Session::$interface = $interface;
        return (new \ReflectionMethod(Notification::class, 'loadRowContext'))
            ->invoke(null, [['actor_users_id' => 8, 'items_id' => 0, 'itemtype' => 'Ticket']])['actors'];
    }

    check('technician sees who did it', [8 => 'Ana Prado'], actorNames('central'));
    check('self-service does not', [], actorNames('helpdesk'));

    $DB = new \FakeDB();
    Notification::savePreferences(7, ['panel_layout' => 'drawer', 'panel_theme' => 'x"><script>', 'sound_new' => '1']);
    $saved = array_intersect_key($DB->inserted[0], array_flip(['panel_layout', 'panel_theme', 'update_message_style', 'sound_new', 'sound_mine']));
    check('preferences: known values kept, others back to the default', ['sound_new' => 1, 'sound_mine' => 0, 'update_message_style' => 'priority', 'panel_layout' => 'drawer', 'panel_theme' => 'auto'], array_replace(['sound_new' => null, 'sound_mine' => null, 'update_message_style' => null, 'panel_layout' => null, 'panel_theme' => null], $saved));
}
