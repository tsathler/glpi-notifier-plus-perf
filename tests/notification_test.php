<?php

// Self-check without GLPI: php tests/notification_test.php

namespace {
    const READ = 1;

    class CommonDBTM
    {
        public array $fields = [];
        public array $updates = [];
        public static bool $canRead = true;

        public static function getType(): string { return static::class; }
        public static function getFormURLWithID($id, $full = true): string { return "/item/$id"; }
        public function getFromDB($id): bool { $this->fields = ['id' => $id, 'name' => 'x']; return true; }
        public function can($id, $right): bool { return self::$canRead; }
    }
    class Ticket extends CommonDBTM
    {
        const INCOMING = 1;
        const READALL = 1024;
        const READASSIGN = 4096;
        const READNEWTICKET = 262144;
    }
    class TicketValidation extends CommonDBTM {}
    class CommonITILValidation
    {
        const WAITING = 2;
        const ACCEPTED = 3;
        const REFUSED = 4;
    }
    class Session
    {
        public static int $rights = 0;
        public static function getLoginUserID() { return 99; }
        public static function haveRight($name, $right) { return self::$rights & $right; }
    }
    class Toolbox { public static function substr($s, $a, $b) { return substr($s, $a, $b); } }

    class QueryExpression { public function __construct(public string $value) {} }

    function __($s, $domain = '') { return $s; }

    class FakeDB
    {
        public array $tables = [];
        public array $inserted = [];
        public array $technicians = [];
        public string $sql = '';
        public array $lastWhere = [];

        public function tableExists($t): bool { return true; }
        public function fieldExists($t, $f): bool { return true; }
        public function insert($t, $row): bool { $this->inserted[] = $row; return true; }
        public function doQuery(string $sql)
        {
            $this->sql = $sql;
            return new class ($this->technicians) {
                public function __construct(private array $ids) {}
                public function fetch_assoc() { return $this->ids ? ['id' => array_shift($this->ids)] : null; }
            };
        }
        public function request(array $q): \ArrayIterator
        {
            if ($q['FROM'] === 'glpi_tickets AS t') {
                $this->lastWhere = $q['WHERE'];
            }
            $rows = $this->tables[$q['FROM']] ?? [];
            if (isset($q['WHERE']['type'])) {
                $rows = array_filter($rows, fn($r) => $r['type'] === $q['WHERE']['type']);
            }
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
        $DB->tables['glpi_groups_users']  = [['users_id' => 21], ['users_id' => 22], ['users_id' => 99]];
        $v = new \TicketValidation();
        $v->fields  = $fields + ['id' => 1, 'tickets_id' => 50, 'users_id_validate' => 0];
        $v->updates = $updates;
        Notification::handleItemEvent($v);
        return array_map(fn($r) => [$r['users_id'], $r['message']], $DB->inserted);
    }

    $user  = ['itemtype_target' => 'User', 'items_id_target' => 5];
    $group = ['itemtype_target' => 'Group', 'items_id_target' => 3];

    check('asked: user', [[5, 'Validation requested']], validation($user + ['status' => 2]));
    check('asked: group, without the author', [[21, 'Validation requested'], [22, 'Validation requested']], validation($group + ['status' => 2]));
    check('asked: GLPI 10', [[5, 'Validation requested']], validation(['users_id_validate' => 5, 'status' => 2]));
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
        check("created (status $status): technicians and actors, not the author", [8, 7], array_column($DB->inserted, 'users_id'));
        return $DB->sql;
    }

    check('new ticket: see all or see new', true, str_contains(created(1), '(pr.rights & ' . (1024 | 262144) . ') <> 0'));
    check('other status: see all only', true, str_contains(created(2), '(pr.rights & 1024) <> 0'));

    function unassigned(int $rights): array
    {
        global $DB;
        $DB = new \FakeDB();
        $DB->tables['glpi_profiles_users AS gu'] = [['id' => 1]];
        $DB->tables['glpi_tickets AS t'] = [['id' => 50, 'name' => 'x', 'date_creation' => '2026-01-01 00:00:00', 'status' => 1]];
        \Session::$rights = $rights;
        $rows = (new \ReflectionMethod(Notification::class, 'getUnassignedTicketsForUser'))->invoke(null, 7);
        return [count($rows), $DB->lastWhere['t.status'] ?? null];
    }

    check('unassigned list: no right, no ticket', [0, null], unassigned(0));
    check('unassigned list: see new only', [1, 1], unassigned(262144));
    check('unassigned list: see all', [1, ['<>', 6]], unassigned(1024));
}
