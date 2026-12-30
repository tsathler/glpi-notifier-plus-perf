<?php

namespace GlpiPlugin\Notifier;

use Glpi\Search\Provider\SQLProvider;
use CommonDBTM;
use CommonITILObject;
use CommonITILActor;
use CommonITILValidation;
use Session;
use Ticket;
use Change;
use Problem;
use ProjectTask;
use ProjectTaskTeam;
use ITILFollowup;
use TicketTask;
use ChangeTask;
use ProblemTask;
use ITILSolution;
use Ticket_User;
use Change_User;
use Problem_User;
use Group_User;
use Toolbox;
use QueryExpression;

/**
 * Persistent store for in-app bell notifications. setup.php wires this
 * into GLPI's item_add / item_update hooks and the dispatcher fans the
 * event out to every affected user.
 */
class Notification extends CommonDBTM
{
    public static $rightname = '';
    public $dohistory        = false;

    // Slugs double as CSS modifier and i18n key — keep short.
    const EVENT_ASSIGNED          = 'assigned';
    const EVENT_CREATED           = 'created';
    const EVENT_COMMENTED         = 'commented';
    const EVENT_TASK_ADDED        = 'task_added';
    const EVENT_SOLUTION          = 'solution';
    const EVENT_STATUS_CHANGED    = 'status_changed';
    const EVENT_UPDATED           = 'updated';
    const EVENT_VALIDATION_ASKED  = 'validation_asked';
    const EVENT_VALIDATION_DONE   = 'validation_done';
    const EVENT_SOLUTION_REFUSED  = 'solution_refused';

    public static function getTypeName($nb = 0): string
    {
        return _n('Notification', 'Notifications', $nb, 'notifier');
    }

    public static function getTable($classname = null): string
    {
        return 'glpi_plugin_notifier_notifications';
    }

    // ------------------------------------------------------------------ preferences
    //
    // Per-user opt-out flags in glpi_plugin_notifier_preferences, missing
    // row = all defaults. Preferences are a *view filter*, not a
    // subscription — every event is still stored, the filter applies at
    // read time so flipping a flag back on resurfaces history.

    // Allowed values of the text preferences, default first.
    private const PREFERENCE_CHOICES = [
        'update_message_style'  => ['priority', 'combined', 'multiple'],
        'resolved_closed_style' => ['separate', 'ended'],
        'panel_layout'          => ['card', 'drawer', 'compact'],
        'panel_theme'           => ['auto', 'light', 'dark'],
    ];

    public static function getDefaultPreferences(): array
    {
        return [
            'notify_ticket_direct'      => 1,
            'notify_ticket_group'       => 1,
            'notify_change_direct'      => 1,
            'notify_change_group'       => 1,
            'notify_problem_direct'     => 1,
            'notify_problem_group'      => 1,
            'notify_projecttask_direct' => 1,
            'notify_projecttask_group'  => 1,
            'sound_enabled'             => 1,
            'sound_new'                 => 1,
            'sound_mine'                => 1,
            'sound_team'                => 1,
            'sound_other'               => 1,
            'sound_ended'               => 0,
            'notify_others'             => 0,
            'show_resolved'             => 1,
            'show_closed'               => 1,
            'resolved_closed_style'     => 'separate',
            'panel_layout'              => 'card',
            'panel_theme'               => 'auto',
            'update_message_style'      => 'priority',
        ];
    }

    /** @var array<int, array<string, int>> per-request memo for getPreferences() */
    private static array $prefsCache = [];

    private static bool $schemaEnsured = false;

    public static function getPreferences(int $users_id): array
    {
        global $DB;

        if (isset(self::$prefsCache[$users_id])) {
            return self::$prefsCache[$users_id];
        }

        $prefs = self::getDefaultPreferences();
        if ($users_id <= 0 || !$DB->tableExists('glpi_plugin_notifier_preferences')) {
            return self::$prefsCache[$users_id] = $prefs;
        }

        $rs = $DB->request([
            'FROM'  => 'glpi_plugin_notifier_preferences',
            'WHERE' => ['users_id' => $users_id],
            'LIMIT' => 1,
        ]);
        $row = $rs->current();
        if (!$row) {
            return self::$prefsCache[$users_id] = $prefs;
        }
        $stringCols = array_keys(self::PREFERENCE_CHOICES);
        foreach ($prefs as $k => $_default) {
            if (array_key_exists($k, $row)) {
                if (in_array($k, $stringCols, true)) {
                    $prefs[$k] = (string)$row[$k];
                } else {
                    $prefs[$k] = (int)$row[$k] ? 1 : 0;
                }
            }
        }
        return self::$prefsCache[$users_id] = $prefs;
    }

    public static function savePreferences(int $users_id, array $input): bool
    {
        global $DB;

        if ($users_id <= 0) {
            return false;
        }

        $row = ['users_id' => $users_id];
        foreach (array_keys(self::getDefaultPreferences()) as $col) {
            $choices = self::PREFERENCE_CHOICES[$col] ?? null;
            if ($choices !== null) {
                $value     = $input[$col] ?? '';
                $row[$col] = in_array($value, $choices, true) ? $value : $choices[0];
            } else {
                $row[$col] = !empty($input[$col]) ? 1 : 0;
            }
        }
        $row['date_mod'] = date('Y-m-d H:i:s');

        $DB->updateOrInsert('glpi_plugin_notifier_preferences', $row, ['users_id' => $users_id]);

        unset(self::$prefsCache[$users_id]);
        return true;
    }

    /**
     * WHERE fragment that excludes (itemtype, channel) combos the user
     * has opted out of. Returns null when no filter applies.
     */
    private static function prefFilterExpression(int $users_id): ?QueryExpression
    {
        $prefs = self::getPreferences($users_id);

        $typeMap = [
            'ticket'      => 'Ticket',
            'change'      => 'Change',
            'problem'     => 'Problem',
            'projecttask' => 'ProjectTask',
        ];

        // Pre-channel rows carry channel='' and can't be backfilled.
        // Full opt-out hides them too; partial opt-out leaves them
        // visible since we can't tell which channel they belonged to.
        $disabled = [];
        foreach ($typeMap as $slug => $itemtype) {
            $directOff = empty($prefs['notify_' . $slug . '_direct']);
            $groupOff  = empty($prefs['notify_' . $slug . '_group']);

            if ($directOff && $groupOff) {
                $disabled[] = "(`itemtype` = '{$itemtype}')";
            } elseif ($directOff) {
                $disabled[] = "(`itemtype` = '{$itemtype}' AND `channel` = 'direct')";
            } elseif ($groupOff) {
                $disabled[] = "(`itemtype` = '{$itemtype}' AND `channel` = 'group')";
            }
        }

        if (empty($disabled)) {
            return null;
        }

        return new QueryExpression('NOT (' . implode(' OR ', $disabled) . ')');
    }

    // ------------------------------------------------------------------ event dispatch

    public static function handleItemEvent($item): void
    {
        if (!is_object($item) || !isset($item->fields['id'])) {
            return;
        }

        // If the item is in trash (is_deleted = 1), clean up notifications.
        if (
            in_array($item::getType(), ['Ticket', 'Change', 'Problem'], true)
            && !empty($item->fields['is_deleted'])
        ) {
            global $DB;
            $DB->delete('glpi_plugin_notifier_notifications', [
                'itemtype' => $item::getType(),
                'items_id' => (int)$item->fields['id'],
            ]);
            return;
        }

        // If the item was transferred to another entity, clean up notifications
        // for users who no longer have access to the new entity, then notify
        // technicians of the destination entity as if it were a new assignment.
        if (
            in_array($item::getType(), ['Ticket', 'Change', 'Problem'], true)
            && in_array('entities_id', $item->updates ?? [], true)
        ) {
            global $DB;
            $newEntityId = (int)($item->fields['entities_id'] ?? 0);
            self::cleanNotificationsForEntityTransfer($item::getType(), (int)$item->fields['id'], $newEntityId);
            self::handleEntityTransferNotification($item, $newEntityId);
            return;
        }

        $type = $item::getType();

        if (in_array($type, ['Ticket', 'Change', 'Problem'], true)) {
            self::handleItilParent($item);
            return;
        }

        if ($type === 'ProjectTask') {
            self::handleProjectTask($item);
            return;
        }

        if ($type === 'ITILFollowup') {
            self::handleFollowup($item);
            return;
        }

        if (in_array($type, ['TicketTask', 'ChangeTask', 'ProblemTask'], true)) {
            self::handleItilTask($item);
            return;
        }

        if ($type === 'ITILSolution') {
            self::handleSolution($item);
            return;
        }

        if (in_array($type, ['TicketValidation', 'ChangeValidation'], true)) {
            self::handleValidation($item);
            return;
        }

        $itilUserMap = [
            'Ticket_User'  => ['parent' => 'Ticket',  'fk' => 'tickets_id'],
            'Change_User'  => ['parent' => 'Change',  'fk' => 'changes_id'],
            'Problem_User' => ['parent' => 'Problem', 'fk' => 'problems_id'],
        ];
        if (isset($itilUserMap[$type])) {
            self::handleItilUserLink($item, $itilUserMap[$type]['parent'], $itilUserMap[$type]['fk']);
            return;
        }

        $itilGroupMap = [
            'Group_Ticket'  => ['parent' => 'Ticket',  'fk' => 'tickets_id'],
            'Change_Group'  => ['parent' => 'Change',  'fk' => 'changes_id'],
            'Group_Problem' => ['parent' => 'Problem', 'fk' => 'problems_id'],
        ];
        if (isset($itilGroupMap[$type])) {
            self::handleItilGroupLink($item, $itilGroupMap[$type]['parent'], $itilGroupMap[$type]['fk']);
            return;
        }

        if ($type === 'ProjectTaskTeam') {
            self::handleProjectTaskTeamLink($item);
            return;
        }
    }

    /**
     * Returns the ID of the user who performed the current action, 0 if unknown.
     * Without a session (mail collector, cron) the author is only known on new
     * items; users_id_lastupdater is not refreshed there and must not be used.
     */
    private static function actionAuthor(CommonDBTM $item): int
    {
        $login = (int)Session::getLoginUserID();
        if ($login > 0 || !empty($item->updates)) {
            return $login;
        }

        $authorField = [
            'Ticket'       => 'users_id_recipient',
            'Change'       => 'users_id_recipient',
            'Problem'      => 'users_id_recipient',
            'ITILFollowup' => 'users_id',
            'TicketTask'   => 'users_id',
            'ChangeTask'   => 'users_id',
            'ProblemTask'  => 'users_id',
            'ITILSolution' => 'users_id',
        ][$item::getType()] ?? null;

        return $authorField === null ? 0 : (int)($item->fields[$authorField] ?? 0);
    }

    /**
     * Stores one notification per target, except for the author of the action.
     *
     * @param array<int,string> $targets [user_id => channel]
     */
    private static function notify(array $targets, CommonDBTM $parent, string $event, string $message, int $actor): void
    {
        unset($targets[$actor]);
        $id = (int)$parent->fields['id'];
        // Performance guard: at most 200 recipients. Technicians left out of a new
        // ticket still see it in the bell (getUnassignedTicketsForUser).
        foreach (array_slice($targets, 0, 200, true) as $uid => $channel) {
            self::insert([
                'users_id'       => $uid,
                'actor_users_id' => $actor,
                'itemtype'       => $parent::getType(),
                'items_id'       => $id,
                'event'          => $event,
                'channel'        => $channel,
                'title'          => self::formatItemTitle($parent),
                'message'        => $message,
                'url'            => $parent::getFormURLWithID($id, false),
            ]);
        }
    }

    // Same, for the other technicians who asked to follow every item (notify_others).
    private static function notifyOthers(array $targets, CommonDBTM $parent, string $event, string $message, int $actor): void
    {
        $others = self::collectOtherTechnicians($targets, $parent::getType(), (int)($parent->fields['entities_id'] ?? 0));
        self::notify($others, $parent, $event, $message, $actor);
    }

    private static function loadParent(string $itemtype, int $items_id): ?CommonDBTM
    {
        if ($items_id <= 0 || !class_exists($itemtype)) {
            return null;
        }
        $parent = new $itemtype();
        return $parent->getFromDB($items_id) ? $parent : null;
    }

    private static function handleItilParent(CommonDBTM $item): void
    {
        $type = $item::getType();
        $id   = (int)$item->fields['id'];
        // CommonDBTM leaves $item->updates empty on item_add.
        $isCreate = empty($item->updates ?? []);

        $updates = $item->updates ?? [];
        $watchedFields = ['status', 'content', 'name', 'priority', 'urgency', 'itilcategories_id'];
        $relevant = array_intersect($updates, $watchedFields);

        $actor   = self::actionAuthor($item);
        $targets = self::collectActorsForItil($item);
        unset($targets[$actor]);

        if ($isCreate) {
            // If no assignee (type=ASSIGN) is linked yet, broadcast to all
            // active technicians so the new ticket doesn't go unnoticed.
            // We check for assignees specifically, not just any actor
            // (requesters/observers are always present but not assignees).
            if (!self::hasAssignee($item)) {
                // Actors come first, so that the recipient limit never drops them.
                $targets = array_replace($targets, self::collectAllTechnicians($item, (int)($item->fields['entities_id'] ?? 0)));
                $message = __('New unassigned ticket', 'notifier');
            } else {
                $message = __('New item concerning you', 'notifier');
            }

            self::notify($targets, $item, self::EVENT_CREATED, $message, $actor);
            return;
        }

        if (in_array('status', $relevant, true)) {
            // GLPI marks the solution as refused straight in the database, without
            // an ITILSolution hook, while it reopens the item: detect it here.
            global $DB;
            $refusedSolution = $DB->request([
                'COUNT' => 'cpt',
                'FROM'  => 'glpi_itilsolutions',
                'WHERE' => [
                    'itemtype' => $type,
                    'items_id' => $id,
                    'status'   => CommonITILValidation::REFUSED,
                    new QueryExpression('`date_approval` > DATE_SUB(NOW(), INTERVAL 5 SECOND)'),
                ],
            ])->current();
            if ((int)($refusedSolution['cpt'] ?? 0) > 0) {
                $event   = self::EVENT_SOLUTION_REFUSED;
                $message = __('Solution refused', 'notifier');
            } else {
                $event   = self::EVENT_STATUS_CHANGED;
                $message = __('Status changed', 'notifier');
            }
        } elseif (!empty($relevant)) {
            $event   = self::EVENT_UPDATED;
            $message = self::buildUpdateMessage($relevant, $targets);
        } else {
            return;
        }

        self::notify($targets, $item, $event, $message, $actor);
        self::notifyOthers($targets, $item, $event, $message, $actor);
    }

    private static function handleProjectTask(CommonDBTM $item): void
    {
        $updates = $item->updates ?? [];

        if (empty($updates)) {
            $event   = self::EVENT_CREATED;
            $message = __('New project task concerning you', 'notifier');
        } elseif (in_array('projectstates_id', $updates, true) || in_array('percent_done', $updates, true)) {
            $event   = self::EVENT_STATUS_CHANGED;
            $message = __('Status changed', 'notifier');
        } else {
            $event   = self::EVENT_UPDATED;
            $message = __('Project task updated', 'notifier');
        }

        // ProjectTask uses its own team junction, not the ITIL actor pattern.
        $targets = self::collectProjectTaskMembers((int)$item->fields['id']);
        self::notify($targets, $item, $event, $message, self::actionAuthor($item));
    }

    private static function handleFollowup(CommonDBTM $item): void
    {
        // Only new followups: an edit is not a new message.
        if (!empty($item->updates)) {
            return;
        }

        $parent = self::loadParent((string)($item->fields['itemtype'] ?? ''), (int)($item->fields['items_id'] ?? 0));
        if ($parent === null) {
            return;
        }

        $actor     = self::actionAuthor($item);
        $message   = __('New followup', 'notifier');
        $isPrivate = (bool)($item->fields['is_private'] ?? false);

        $targets = self::collectChildTargets($item, $parent);
        self::notify($targets, $parent, self::EVENT_COMMENTED, $message, $actor);
        if (!$isPrivate) {
            self::notifyOthers($targets, $parent, self::EVENT_COMMENTED, $message, $actor);
        }
    }

    private static function handleItilTask(CommonDBTM $item): void
    {
        [$parentType, $fk] = [
            'TicketTask'  => ['Ticket', 'tickets_id'],
            'ChangeTask'  => ['Change', 'changes_id'],
            'ProblemTask' => ['Problem', 'problems_id'],
        ][$item::getType()];

        $updates = $item->updates ?? [];
        $newTech  = empty($updates) || in_array('users_id_tech', $updates, true);
        $newGroup = empty($updates) || in_array('groups_id_tech', $updates, true);
        if (!$newTech && !$newGroup) {
            return; // e.g. marked as done: not a new task for anyone
        }

        $parent = self::loadParent($parentType, (int)($item->fields[$fk] ?? 0));
        if ($parent === null) {
            return;
        }

        // The named tech is marked 'direct' so a group-only opt-out can't silence them.
        $targets = [];
        if ($newTech && !empty($item->fields['users_id_tech'])) {
            $targets[(int)$item->fields['users_id_tech']] = 'direct';
        }

        $isPrivate = (bool)($item->fields['is_private'] ?? false);
        if (empty($updates)) {
            $targets += self::collectChildTargets($item, $parent);
        }
        if ($newGroup) {
            $targets += array_fill_keys(self::groupMembers([(int)($item->fields['groups_id_tech'] ?? 0)]), 'group');
        }

        $actor   = self::actionAuthor($item);
        $message = __('New task', 'notifier');
        self::notify($targets, $parent, self::EVENT_TASK_ADDED, $message, $actor);
        if (empty($updates) && !$isPrivate) {
            self::notifyOthers($targets, $parent, self::EVENT_TASK_ADDED, $message, $actor);
        }
    }

    private static function handleSolution(CommonDBTM $item): void
    {
        // Only new solutions: refusals are detected in handleItilParent().
        if (!empty($item->updates)) {
            return;
        }

        $parent = self::loadParent((string)($item->fields['itemtype'] ?? ''), (int)($item->fields['items_id'] ?? 0));
        if ($parent === null) {
            return;
        }

        $actor   = self::actionAuthor($item);
        $message = __('Solution proposed', 'notifier');
        $targets = self::collectActorsForItil($parent);
        self::notify($targets, $parent, self::EVENT_SOLUTION, $message, $actor);
        self::notifyOthers($targets, $parent, self::EVENT_SOLUTION, $message, $actor);
    }

    // Only assignees get a bell — requesters and observers are noise during
    // ticket creation. Other edits of the link (e.g. its e-mail options) are
    // not a new assignment.
    private static function isNewAssignment(CommonDBTM $item, string $memberField): bool
    {
        return (int)($item->fields['type'] ?? 0) === CommonITILActor::ASSIGN
            && (int)($item->fields[$memberField] ?? 0) > 0
            && (empty($item->updates) || array_intersect($item->updates, ['type', $memberField]));
    }

    private static function handleItilUserLink(CommonDBTM $item, string $parentType, string $fk): void
    {
        if (!self::isNewAssignment($item, 'users_id')) {
            return;
        }
        $parent = self::loadParent($parentType, (int)($item->fields[$fk] ?? 0));
        if ($parent === null) {
            return;
        }

        $targets = [(int)$item->fields['users_id'] => 'direct'];
        self::notify($targets, $parent, self::EVENT_ASSIGNED, __('You have been assigned', 'notifier'), self::actionAuthor($item));
    }

    private static function handleItilGroupLink(CommonDBTM $item, string $parentType, string $fk): void
    {
        if (!self::isNewAssignment($item, 'groups_id')) {
            return;
        }
        $parent = self::loadParent($parentType, (int)($item->fields[$fk] ?? 0));
        if ($parent === null) {
            return;
        }

        $targets = array_fill_keys(self::groupMembers([(int)$item->fields['groups_id']]), 'group');
        self::notify($targets, $parent, self::EVENT_ASSIGNED, __('Your group has been assigned', 'notifier'), self::actionAuthor($item));
    }

    private static function handleProjectTaskTeamLink(CommonDBTM $item): void
    {
        $task = self::loadParent('ProjectTask', (int)($item->fields['projecttasks_id'] ?? 0));
        if ($task === null) {
            return;
        }

        $targets = self::usersFromTarget((string)($item->fields['itemtype'] ?? ''), (int)($item->fields['items_id'] ?? 0));
        self::notify($targets, $task, self::EVENT_ASSIGNED, __('You have been added to a project task', 'notifier'), self::actionAuthor($item));
    }

    /**
     * @return array<int,string> [user_id => channel] for a user or a group
     */
    private static function usersFromTarget(string $itemtype, int $items_id): array
    {
        if ($itemtype === 'User' && $items_id > 0) {
            return [$items_id => 'direct'];
        }
        return $itemtype === 'Group' ? array_fill_keys(self::groupMembers([$items_id]), 'group') : [];
    }

    // ------------------------------------------------------------------ actor collection

    /**
     * Returns [user_id => channel] where channel is 'direct' (personal
     * actor) or 'group' (via group link). Direct beats group when both
     * apply, so a group-only opt-out can't silence a personal actor.
     */
    private static function collectActorsForItil(CommonDBTM $item, bool $onlyAssignees = false): array
    {
        global $DB;

        $type = $item::getType();
        $id   = (int)$item->fields['id'];

        $linkMap = [
            'Ticket'  => ['users' => 'glpi_tickets_users',  'groups' => 'glpi_groups_tickets',  'fk' => 'tickets_id'],
            'Change'  => ['users' => 'glpi_changes_users',  'groups' => 'glpi_changes_groups',  'fk' => 'changes_id'],
            'Problem' => ['users' => 'glpi_problems_users', 'groups' => 'glpi_groups_problems', 'fk' => 'problems_id'],
        ];
        if (!isset($linkMap[$type])) {
            return [];
        }

        $where = [$linkMap[$type]['fk'] => $id];
        if ($onlyAssignees) {
            $where['type'] = CommonITILActor::ASSIGN;
        }

        $users = [];
        $rs = $DB->request([
            'SELECT' => ['users_id'],
            'FROM'   => $linkMap[$type]['users'],
            'WHERE'  => $where,
        ]);
        foreach ($rs as $row) {
            if ((int)$row['users_id'] > 0) {
                $users[(int)$row['users_id']] = 'direct';
            }
        }

        $groups = [];
        $rs = $DB->request([
            'SELECT' => ['groups_id'],
            'FROM'   => $linkMap[$type]['groups'],
            'WHERE'  => $where,
        ]);
        foreach ($rs as $row) {
            $groups[] = (int)$row['groups_id'];
        }

        return $users + array_fill_keys(self::groupMembers($groups), 'group');
    }

    /**
     * Actors to tell about a followup or task. Private ones: only assignees
     * whose profile can see private notes, never requesters or observers.
     */
    private static function collectChildTargets(CommonDBTM $child, CommonDBTM $parent): array
    {
        if (empty($child->fields['is_private'])) {
            return self::collectActorsForItil($parent);
        }
        $readers = self::findTechnicians($child::$rightname, $child::SEEPRIVATE, (int)($parent->fields['entities_id'] ?? 0));
        return array_intersect_key(self::collectActorsForItil($parent, true), array_flip($readers));
    }

    private static function collectProjectTaskMembers(int $taskId): array
    {
        global $DB;

        $users  = [];
        $groups = [];

        $rs = $DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => 'glpi_projecttaskteams',
            'WHERE'  => ['projecttasks_id' => $taskId],
        ]);
        foreach ($rs as $row) {
            if ($row['itemtype'] === 'User') {
                $uid = (int)$row['items_id'];
                if ($uid > 0) {
                    $users[$uid] = 'direct';
                }
            } elseif ($row['itemtype'] === 'Group') {
                $gid = (int)$row['items_id'];
                if ($gid > 0) {
                    $groups[$gid] = $gid;
                }
            }
        }

        return $users + array_fill_keys(self::groupMembers($groups), 'group');
    }

    /**
     * Returns true if the ITIL item already has at least one assignee
     * (user or group with type = ASSIGN = 2).
     */
    private static function hasAssignee(CommonDBTM $item): bool
    {
        global $DB;

        $type = $item::getType();
        $id   = (int)$item->fields['id'];

        $linkMap = [
            'Ticket'  => ['users' => 'glpi_tickets_users',  'groups' => 'glpi_groups_tickets',  'fk' => 'tickets_id'],
            'Change'  => ['users' => 'glpi_changes_users',  'groups' => 'glpi_changes_groups',  'fk' => 'changes_id'],
            'Problem' => ['users' => 'glpi_problems_users', 'groups' => 'glpi_groups_problems', 'fk' => 'problems_id'],
        ];

        if (!isset($linkMap[$type])) {
            return false;
        }

        // type = 2 means ASSIGN in GLPI
        $rs = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => $linkMap[$type]['users'],
            'WHERE' => [$linkMap[$type]['fk'] => $id, 'type' => 2],
        ]);
        $row = $rs->current();
        if ((int)($row['cpt'] ?? 0) > 0) {
            return true;
        }

        $rs = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => $linkMap[$type]['groups'],
            'WHERE' => [$linkMap[$type]['fk'] => $id, 'type' => 2],
        ]);
        $row = $rs->current();
        return (int)($row['cpt'] ?? 0) > 0;
    }

    /**
     * Returns [user_id => 'broadcast'] for every active GLPI user that
     * has at least one profile with the technician interface (is_default_profile
     * or any profile linked via glpi_profiles_users). Used to fan out
     * notifications for new unassigned tickets.
     */

    /**
     * Returns the entity IDs the bell should show notifications for: the
     * entities currently active in the user's GLPI session (the entity
     * selector, including sub-entities when "+ sub-entities" is chosen).
     * Falls back to the single active entity when the list is not set.
     *
     * Only used on read paths for the logged-in user (getForUser, unassigned
     * tickets), so the session always belongs to $users_id.
     *
     * @return array<int,true>  keys are entity IDs
     */
    private static function getAllowedEntitiesForUser(int $users_id): array
    {
        $activeEntities = $_SESSION['glpiactiveentities'] ?? [];

        if (empty($activeEntities)) {
            $activeEntities = [(int)($_SESSION['glpiactive_entity'] ?? 0)];
        }

        $allowedEntities = [];
        foreach ($activeEntities as $entityId) {
            $allowedEntities[(int)$entityId] = true;
        }

        return $allowedEntities;
    }

    private static function collectAllTechnicians(CommonDBTM $item, int $entities_id): array
    {
        $right      = strtolower($item::getType()); // ticket, change, problem
        $rightsMask = Ticket::READALL;
        if ($right === 'ticket' && (int)($item->fields['status'] ?? 0) === Ticket::INCOMING) {
            $rightsMask |= Ticket::READNEWTICKET;
        }

        return array_fill_keys(self::findTechnicians($right, $rightsMask, $entities_id), 'broadcast');
    }

    /**
     * IDs of the active users with a central (technician) profile that covers
     * the entity and has at least one of the rights in $rightsMask.
     *
     * @return int[]
     */
    private static function findTechnicians(string $right, int $rightsMask, int $entities_id, bool $onlyNotifyOthers = false): array
    {
        global $DB;

        // Include all ancestors so that recursive profiles (is_recursive=1)
        // on parent entities are also matched. 0 = root, always included.
        $entityIds = [0];
        if ($entities_id > 0) {
            $entityIds[] = $entities_id;
            foreach (getAncestorsOf('glpi_entities', $entities_id) as $eid) {
                $entityIds[] = (int)$eid;
            }
        }
        $entityIn = implode(',', array_unique($entityIds));
        $prefJoin = $onlyNotifyOthers
            ? 'INNER JOIN glpi_plugin_notifier_preferences AS pref ON pref.users_id = u.id AND pref.notify_others = 1'
            : '';

        $result = $DB->doQuery("
            SELECT DISTINCT u.id
            FROM glpi_users AS u
            INNER JOIN glpi_profiles_users AS pu ON pu.users_id = u.id
            INNER JOIN glpi_profiles AS p ON p.id = pu.profiles_id
            INNER JOIN glpi_profilerights AS pr ON pr.profiles_id = p.id
            {$prefJoin}
            WHERE p.interface = 'central'
            AND u.is_active = 1
            AND u.is_deleted = 0
            AND pr.name = '{$right}'
            AND (pr.rights & {$rightsMask}) <> 0
            AND (
                pu.entities_id = {$entities_id}
                OR (pu.is_recursive = 1 AND pu.entities_id IN ({$entityIn}))
            )
        ");

        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        return $ids;
    }

    private static function formatItemTitle(CommonDBTM $item): string
    {
        $type = $item::getType();
        $id   = (int)$item->fields['id'];
        $name = (string)($item->fields['name'] ?? '');
        if ($name === '') {
            $name = '#' . $id;
        }
        $name = Toolbox::substr($name, 0, 180);
        return sprintf('[%s #%d] %s', $type, $id, $name);
    }

    // ------------------------------------------------------------------ insert / read / cleanup

    // Lazy migration: adds the `channel` column on installs that predate
    // read-time filtering. Once-per-request, no-op after the first call.
    private static function ensureNotificationsSchema(): void
    {
        global $DB;

        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        if (!$DB->tableExists('glpi_plugin_notifier_notifications')) {
            return;
        }
        if ($DB->fieldExists('glpi_plugin_notifier_notifications', 'channel')) {
            return;
        }
        $DB->doQuery(
            "ALTER TABLE `glpi_plugin_notifier_notifications`
             ADD COLUMN `channel` VARCHAR(10) NOT NULL DEFAULT '' AFTER `event`"
        );
    }

    /**
     * Insert a notification row, deduplicated against the most recent
     * unread row for the same user/item/event/message in the last 60 seconds —
     * a single form save can fire several hooks and we don't want spam.
     */
    public static function insert(array $data): void
    {
        global $DB;

        $users_id = (int)($data['users_id'] ?? 0);
        $itemtype = (string)($data['itemtype'] ?? '');
        $items_id = (int)($data['items_id'] ?? 0);
        $event    = (string)($data['event'] ?? '');
        $channel  = (string)($data['channel'] ?? '');

        if ($users_id <= 0 || $itemtype === '' || $items_id === 0 || $event === '') {
            return;
        }

        self::ensureNotificationsSchema();

        $recent = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_plugin_notifier_notifications',
            'WHERE'  => [
                'users_id'      => $users_id,
                'itemtype'      => $itemtype,
                'items_id'      => $items_id,
                'event'         => $event,
                'message'       => (string)($data['message'] ?? ''),
                'is_read'       => 0,
                'date_creation' => ['>', date('Y-m-d H:i:s', time() - 60)],
            ],
            'LIMIT'  => 1,
        ]);
        if (count($recent) > 0) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        $DB->insert('glpi_plugin_notifier_notifications', [
            'users_id'       => $users_id,
            'actor_users_id' => (int)($data['actor_users_id'] ?? 0),
            'itemtype'       => $itemtype,
            'items_id'       => $items_id,
            'event'          => $event,
            'channel'        => $channel,
            'title'          => (string)($data['title'] ?? ''),
            'message'        => (string)($data['message'] ?? ''),
            'url'            => (string)($data['url'] ?? ''),
            'is_read'        => 0,
            'date_creation'  => $now,
            'date_mod'       => $now,
        ]);
    }

    /**
     * Returns [user_id => 'other'] for every active technician who:
     * - has notify_others = 1 in their preferences
     * - is NOT already in $existingTargets (not an actor of the item)
     * - has access to the given itemtype (based on GLPI profile rights)
     */
    private static function collectOtherTechnicians(array $existingTargets, string $itemtype, int $entities_id = 0): array
    {
        if (!in_array($itemtype, ['Ticket', 'Change', 'Problem'], true)) {
            return [];
        }

        $ids = self::findTechnicians(strtolower($itemtype), Ticket::READALL, $entities_id, true);

        return array_diff_key(array_fill_keys($ids, 'other'), $existingTargets);
    }

    /**
     * Returns true if the given user has the READALL right on tickets (Ticket::READALL).
     * This is used to control visibility of the "Demais" tab and notify_others toggle.
     */
    public static function canSeeOthers(int $users_id): bool
    {
        global $DB;
        $rs = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => 'glpi_profilerights AS pr',
            'INNER JOIN' => [
                'glpi_profiles_users AS pu' => [
                    'ON' => ['pu' => 'profiles_id', 'pr' => 'profiles_id'],
                ],
            ],
            'WHERE' => [
                'pu.users_id' => $users_id,
                'pr.name'     => 'ticket',
                new QueryExpression('(`pr`.`rights` & ' . \Ticket::READALL . ') = ' . \Ticket::READALL),
            ],
        ]);
        return (int)($rs->current()['cpt'] ?? 0) > 0;
    }

    /**
     * Builds the update message based on what fields changed and the user's
     * update_message_style preference.
     *
     * @param array $relevant  Intersected list of changed fields
     * @param array $targets   [users_id => channel] map of recipients
     */
    private static function buildUpdateMessage(array $relevant, array $targets): string
    {
        $fieldMessages = [];
        if (in_array('itilcategories_id', $relevant, true)) {
            $fieldMessages[] = __('Category changed', 'notifier');
        }
        if (in_array('priority', $relevant, true) || in_array('urgency', $relevant, true)) {
            $fieldMessages[] = __('Priority changed', 'notifier');
        }
        if (in_array('content', $relevant, true)) {
            $fieldMessages[] = __('Description updated', 'notifier');
        }

        if (empty($fieldMessages)) {
            return __('Item updated', 'notifier');
        }

        // We don't have a specific user here, so we use the first target's
        // preference as reference (all targets see the same message).
        // Default to 'priority' if no target found.
        $style = 'priority';
        if (!empty($targets)) {
            $firstUid = array_key_first($targets);
            $prefs = self::getPreferences((int)$firstUid);
            $style = $prefs['update_message_style'] ?? 'priority';
        }

        if ($style === 'multiple' && count($fieldMessages) > 1) {
            return __('Multiple changes', 'notifier');
        }

        if ($style === 'combined' && count($fieldMessages) > 1) {
            return implode(' + ', $fieldMessages);
        }

        // 'priority' or single change: return first (most important)
        return $fieldMessages[0];
    }

    /**
     * Active users who belong to the given groups. As in GLPI
     * (Session::loadGroups), members of a parent group with
     * recursive_membership = 1 also belong to its child groups.
     *
     * @param int[] $groupIds
     * @return int[]
     */
    private static function groupMembers(array $groupIds): array
    {
        global $DB;

        $all = $level = array_filter($groupIds);
        while (!empty($level)) {
            $parents = [];
            foreach ($DB->request(['SELECT' => ['groups_id'], 'FROM' => 'glpi_groups', 'WHERE' => ['id' => $level]]) as $row) {
                $parents[] = (int)$row['groups_id'];
            }
            $parents = array_diff(array_filter($parents), $all);
            $level   = [];
            if (!empty($parents)) {
                foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_groups', 'WHERE' => ['id' => $parents, 'recursive_membership' => 1]]) as $row) {
                    $level[] = (int)$row['id'];
                }
            }
            $all = array_merge($all, $level);
        }
        if (empty($all)) {
            return [];
        }

        $rs = $DB->request([
            'SELECT'     => ['gu.users_id'],
            'FROM'       => 'glpi_groups_users AS gu',
            'INNER JOIN' => [
                'glpi_users AS u' => ['ON' => ['u' => 'id', 'gu' => 'users_id']],
            ],
            'WHERE' => [
                'gu.groups_id' => $all,
                'u.is_active'  => 1,
                'u.is_deleted' => 0,
            ],
        ]);
        $members = [];
        foreach ($rs as $row) {
            $members[(int)$row['users_id']] = (int)$row['users_id'];
        }
        return array_values($members);
    }

    /**
     * When a ticket/change/problem is transferred to another entity,
     * remove notifications from users who no longer have access to the new entity.
     */
    /**
     * When a ticket/change/problem is transferred to a new entity, notify
     * technicians of the destination entity:
     * - If the item has no assignee: broadcast to all technicians of the new entity
     *   (same as a new unassigned ticket arriving there).
     * - If the item has assignees: notify only the current actors who still have
     *   access to the new entity, plus other-technicians with notify_others=1.
     */
    /**
     * Handle TicketValidation / ChangeValidation events.
     *
     * ITEM_ADD, or status back to waiting → notify the validator (user or group)
     * ITEM_UPDATE (status changed to accepted/refused) → notify actors of the parent item
     */
    private static function handleValidation(CommonDBTM $item): void
    {
        $isCreate = empty($item->updates ?? []);
        $status   = (int)($item->fields['status'] ?? 0);

        // Other edits (e.g. the request comment) are not a request nor an answer.
        if (!$isCreate && !in_array('status', $item->updates, true)) {
            return;
        }

        $parent = self::validationParent($item);
        if ($parent === null) {
            return;
        }
        $actor = self::actionAuthor($item);

        if ($isCreate || $status === CommonITILValidation::WAITING) {
            $targets = self::usersFromTarget($item->fields['itemtype_target'] ?? '', (int)($item->fields['items_id_target'] ?? 0));
            self::notify($targets, $parent, self::EVENT_VALIDATION_ASKED, __('Validation requested', 'notifier'), $actor);
            return;
        }

        // Validation answered (accepted or refused) — notify actors of the parent
        if (in_array($status, [CommonITILValidation::ACCEPTED, CommonITILValidation::REFUSED], true)) {
            $message = $status === CommonITILValidation::ACCEPTED
                ? __('Validation accepted', 'notifier')
                : __('Validation refused', 'notifier');
            self::notify(self::collectActorsForItil($parent), $parent, self::EVENT_VALIDATION_DONE, $message, $actor);
        }
    }

    private static function validationParent(CommonDBTM $item): ?CommonDBTM
    {
        return $item::getType() === 'TicketValidation'
            ? self::loadParent('Ticket', (int)($item->fields['tickets_id'] ?? 0))
            : self::loadParent('Change', (int)($item->fields['changes_id'] ?? 0));
    }

    private static function handleEntityTransferNotification(CommonDBTM $item, int $new_entities_id): void
    {
        $actor   = self::actionAuthor($item);
        $message = __('Ticket transferred to your entity', 'notifier');

        if (!self::hasAssignee($item)) {
            // No assignee — broadcast to all technicians of the destination entity
            self::notify(self::collectAllTechnicians($item, $new_entities_id), $item, self::EVENT_CREATED, $message, $actor);
            return;
        }

        // $item already carries the new entity
        $targets = self::collectActorsForItil($item);
        self::notify($targets, $item, self::EVENT_UPDATED, $message, $actor);
        self::notifyOthers($targets, $item, self::EVENT_UPDATED, $message, $actor);
    }

    private static function cleanNotificationsForEntityTransfer(string $itemtype, int $items_id, int $new_entities_id): void
    {
        global $DB;

        // Get all users with notifications for this item
        $notifRs = $DB->doQuery("
            SELECT DISTINCT users_id
            FROM glpi_plugin_notifier_notifications
            WHERE itemtype = '{$itemtype}'
            AND items_id = {$items_id}
        ");

        if (!$notifRs) {
            return;
        }

        // Pre-compute entity ancestors once (not inside the loop)
        // A user covers the new entity if they have a direct profile there,
        // or a recursive profile on any ancestor (including root=0).
        $entityAncestors = array_merge(
            [0, $new_entities_id],
            array_map('intval', array_keys(getAncestorsOf('glpi_entities', $new_entities_id)))
        );
        $entityIn = implode(',', array_unique($entityAncestors));

        // Fetch in one query all users who DO have access to the new entity
        $accessRs = $DB->doQuery("
            SELECT DISTINCT pu.users_id
            FROM glpi_profiles_users AS pu
            INNER JOIN glpi_profiles AS p ON p.id = pu.profiles_id
            WHERE p.interface = 'central'
            AND (
                pu.entities_id = {$new_entities_id}
                OR (pu.is_recursive = 1 AND pu.entities_id IN ({$entityIn}))
            )
        ");
        $usersWithAccess = [];
        if ($accessRs) {
            while ($arow = $accessRs->fetch_assoc()) {
                $usersWithAccess[(int)$arow['users_id']] = true;
            }
        }

        $toDelete = [];
        while ($row = $notifRs->fetch_assoc()) {
            $uid = (int)$row['users_id'];
            if ($uid <= 0) {
                continue;
            }
            if (!isset($usersWithAccess[$uid])) {
                $toDelete[] = $uid;
            }
        }

        if (!empty($toDelete)) {
            $DB->delete('glpi_plugin_notifier_notifications', [
                'itemtype' => $itemtype,
                'items_id' => $items_id,
                'users_id' => $toDelete,
            ]);
        }
    }

    /**
     * Batch-loads the lookups getForUser() needs for a set of notification
     * rows: actor display names, source item statuses, ticket assignees
     * (users and groups) and the current user's groups.
     *
     * @param array<int,array<string,mixed>> $rows Raw notification rows
     * @return array{
     *     actors: array<int,string>,
     *     status: array<string,array<int,int>>,
     *     assignedUsers: array<int,array<int,true>>,
     *     assignedGroups: array<int,array<int,true>>,
     *     userGroups: array<int,true>
     * }
     */
    private static function loadRowContext(array $rows): array
    {
        global $DB;

        $ctx = [
            'actors'         => [],
            'status'         => ['Ticket' => [], 'Change' => [], 'Problem' => []],
            'assignedUsers'  => [],
            'assignedGroups' => [],
            'userGroups'     => [],
        ];

        $actorIds = [];
        $idsByType = ['Ticket' => [], 'Change' => [], 'Problem' => []];
        foreach ($rows as $row) {
            $actorId = (int)$row['actor_users_id'];
            if ($actorId > 0) {
                $actorIds[$actorId] = true;
            }
            $itemsId = (int)$row['items_id'];
            if ($itemsId > 0 && isset($idsByType[$row['itemtype']])) {
                $idsByType[$row['itemtype']][$itemsId] = true;
            }
        }

        // Actor display names. Not in the self-service interface: its entity may
        // hide the names of the support agents (anonymize_support_agents).
        if (!empty($actorIds) && Session::getCurrentInterface() !== 'helpdesk') {
            $rs = $DB->request([
                'SELECT' => ['id', 'name', 'firstname', 'realname'],
                'FROM'   => 'glpi_users',
                'WHERE'  => ['id' => array_keys($actorIds)],
            ]);
            foreach ($rs as $u) {
                $full = trim(($u['firstname'] ?? '') . ' ' . ($u['realname'] ?? ''));
                $ctx['actors'][(int)$u['id']] = $full !== '' ? $full : (string)($u['name'] ?? '');
            }
        }

        // Source item statuses
        $tableMap = ['Ticket' => 'glpi_tickets', 'Change' => 'glpi_changes', 'Problem' => 'glpi_problems'];
        foreach ($idsByType as $itemtype => $ids) {
            if (empty($ids)) {
                continue;
            }
            $rs = $DB->request([
                'SELECT' => ['id', 'status'],
                'FROM'   => $tableMap[$itemtype],
                'WHERE'  => ['id' => array_keys($ids)],
            ]);
            foreach ($rs as $r) {
                $ctx['status'][$itemtype][(int)$r['id']] = (int)$r['status'];
            }
        }

        // Ticket assignees
        $ticketIds = array_keys($idsByType['Ticket']);
        if (!empty($ticketIds)) {
            $rs = $DB->request([
                'SELECT' => ['tickets_id', 'users_id'],
                'FROM'   => 'glpi_tickets_users',
                'WHERE'  => ['tickets_id' => $ticketIds, 'type' => 2],
            ]);
            foreach ($rs as $r) {
                $ctx['assignedUsers'][(int)$r['tickets_id']][(int)$r['users_id']] = true;
            }

            $rs = $DB->request([
                'SELECT' => ['tickets_id', 'groups_id'],
                'FROM'   => 'glpi_groups_tickets',
                'WHERE'  => ['tickets_id' => $ticketIds, 'type' => 2],
            ]);
            foreach ($rs as $r) {
                $ctx['assignedGroups'][(int)$r['tickets_id']][(int)$r['groups_id']] = true;
            }

            // Includes child groups of recursive memberships
            $ctx['userGroups'] = array_fill_keys($_SESSION['glpigroups'] ?? [], true);
        }

        return $ctx;
    }

    /**
     * Returns the category (bell tab) of a notification for the given user,
     * using the lookups preloaded by loadRowContext():
     * - 'closed' / 'resolved': ticket status
     * - 'new'   : ticket has no assignee (user or group)
     * - 'mine'  : user is directly assigned
     * - 'team'  : user's group is assigned, but not the user directly
     * - 'other' : user has a notification but no direct/group assignment
     */
    private static function classifyWithContext(array $item, int $users_id, array $ctx): string
    {
        if ($item['itemtype'] !== 'Ticket') {
            if ($item['channel'] === 'direct') { return 'mine'; }
            if ($item['channel'] === 'group')  { return 'team'; }
            return 'other';
        }

        $status = (int)($item['ticket_status'] ?? 0);
        if ($status === 6) { return 'closed'; }
        if ($status === 5) { return 'resolved'; }

        $ticketId = (int)$item['items_id'];
        $users    = $ctx['assignedUsers'][$ticketId] ?? [];
        $groups   = $ctx['assignedGroups'][$ticketId] ?? [];

        if (empty($users) && empty($groups)) {
            return 'new';
        }
        if (isset($users[$users_id])) {
            return 'mine';
        }
        if (!empty(array_intersect_key($groups, $ctx['userGroups']))) {
            return 'team';
        }

        return 'other';
    }

    /**
     * Drops the rows of items the user can no longer read: a stored
     * notification does not prove it (left the group, other profile...).
     * One query per item type, with the rule GLPI uses for its own lists.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private static function keepReadable(array $rows): array
    {
        global $DB;

        $idsByType = [];
        foreach ($rows as $row) {
            $idsByType[$row['itemtype']][(int)$row['items_id']] = true;
        }

        $tables = ['Ticket' => 'glpi_tickets', 'Change' => 'glpi_changes', 'Problem' => 'glpi_problems'];
        foreach ($idsByType as $type => $ids) {
            if (!isset($tables[$type])) {
                // shortcut: a few queries per project task (the list rule of GLPI
                // hides tasks from their own team); batch it if users pile up hundreds.
                foreach (array_keys($ids) as $id) {
                    $idsByType[$type][$id] = (new $type())->can($id, READ);
                }
                continue;
            }
            if (Session::haveRight(strtolower($type), Ticket::READALL)) {
                continue;
            }
            $joined   = [];
            $criteria = SQLProvider::getDefaultJoinCriteria($type, $tables[$type], $joined);
            $criteria['SELECT']   = "{$tables[$type]}.id";
            $criteria['DISTINCT'] = true;
            $criteria['FROM']     = $tables[$type];
            $criteria['WHERE']    = [
                "{$tables[$type]}.id" => array_keys($ids),
                SQLProvider::getDefaultWhereCriteria($type),
            ];
            $idsByType[$type] = [];
            foreach ($DB->request($criteria) as $item) {
                $idsByType[$type][(int)$item['id']] = true;
            }
        }

        return array_values(array_filter($rows, fn($row) => !empty($idsByType[$row['itemtype']][(int)$row['items_id']])));
    }

    public static function getForUser(int $users_id, int $limit = 100, bool $include_read = false): array
    {
        global $DB;

        // Periodic cleanup, on about 1 call in 100. Not a session counter: most
        // sessions end before 100 calls.
        if (mt_rand(1, 100) === 1) {
            self::purgeStaleNotifications();
        }

        self::ensureNotificationsSchema();

        $filter = self::prefFilterExpression($users_id);

        // Get allowed entities for this user so we can filter stored notifications
        // by the entity of the source ticket/change/problem.
        $allowedEntities = self::getAllowedEntitiesForUser($users_id);
        $entityIn = implode(',', array_keys($allowedEntities));

        // Join with the source item table to enforce entity access.
        // Non-ticket items (Change, Problem, ProjectTask) are also filtered.
        // We use a raw query to support the dynamic JOIN across item types.
        $notifTable = 'glpi_plugin_notifier_notifications';

        // Only the newest rows can make it into the returned slice, so there
        // is no need to load the user's whole backlog. Twice the limit leaves
        // headroom for rows dropped below (items no longer readable).
        $fetchLimit = max(1, $limit) * 2;

        $whereStr = "n.users_id = {$users_id}" . ($include_read ? '' : ' AND n.is_read = 0');
        if ($filter !== null) {
            $whereStr .= ' AND ' . $filter->getValue();
        }

        $rawSql = "
            SELECT n.*
            FROM {$notifTable} AS n
            LEFT JOIN glpi_tickets   AS t  ON (n.itemtype = 'Ticket'      AND n.items_id = t.id)
            LEFT JOIN glpi_changes   AS c  ON (n.itemtype = 'Change'      AND n.items_id = c.id)
            LEFT JOIN glpi_problems  AS pr ON (n.itemtype = 'Problem'     AND n.items_id = pr.id)
            LEFT JOIN glpi_projecttasks AS pt ON (n.itemtype = 'ProjectTask' AND n.items_id = pt.id)
            WHERE {$whereStr}
            AND (
                (n.itemtype = 'Ticket'      AND t.is_deleted = 0 AND t.entities_id  IN ({$entityIn}))
                OR (n.itemtype = 'Change'   AND c.is_deleted = 0 AND c.entities_id  IN ({$entityIn}))
                OR (n.itemtype = 'Problem'  AND pr.is_deleted = 0 AND pr.entities_id IN ({$entityIn}))
                OR (n.itemtype = 'ProjectTask' AND pt.is_deleted = 0 AND pt.entities_id IN ({$entityIn}))
            )
            ORDER BY n.date_creation DESC
            LIMIT {$fetchLimit}
        ";

        $rs = $DB->doQuery($rawSql);

        $rawRows = [];
        while ($row = $rs->fetch_assoc()) {
            $rawRows[] = $row;
        }
        $rawRows = self::keepReadable($rawRows);

        // Load everything the rows need in a fixed number of queries instead
        // of several queries per row (actor, status and category lookups).
        $ctx = self::loadRowContext($rawRows);

        $rows = [];
        $storedTicketIds = [];
        foreach ($rawRows as $row) {
            $itemtype = $row['itemtype'];
            $itemsId  = (int)$row['items_id'];
            if ($itemtype === 'Ticket') {
                $storedTicketIds[$itemsId] = true;
            }
            $item = [
                'id'            => (int)$row['id'],
                'itemtype'      => $itemtype,
                'items_id'      => $itemsId,
                'event'         => $row['event'],
                'channel'       => $row['channel'],
                // Stored as "[Ticket #1] name"; the number is shown on its own.
                'title'         => preg_replace('/^\[\w+ #\d+\] /', '', $row['title']),
                'message'       => $row['message'],
                'url'           => $row['url'],
                'is_read'       => (bool)$row['is_read'],
                'actor_name'    => $ctx['actors'][(int)$row['actor_users_id']] ?? '',
                'date_creation' => $row['date_creation'],
                'ticket_status' => $ctx['status'][$itemtype][$itemsId] ?? 0,
            ];
            $item['category'] = self::classifyWithContext($item, $users_id, $ctx);
            $rows[] = $item;
        }

        // Merge reactive unassigned tickets
        $unassigned = self::getUnassignedTicketsForUser($users_id, $storedTicketIds);
        foreach ($unassigned as $u) {
            $u['category'] = 'new';
            $rows[] = $u;
        }

        // Sort by date descending (all unread)
        usort($rows, function (array $a, array $b): int {
            return strcmp($b['date_creation'], $a['date_creation']);
        });

        return array_slice($rows, 0, $limit);
    }

    private static function getUnassignedTicketsForUser(int $users_id, array $excludeTicketIds = []): array
    {
        global $DB;

        $canSeeAll = (bool)Session::haveRight('ticket', Ticket::READALL);
        if (!$canSeeAll && !Session::haveRight('ticket', Ticket::READNEWTICKET)) {
            return [];
        }

        // Check user has a central interface profile
        $profileCheck = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => 'glpi_profiles_users AS gu',
            'INNER JOIN' => [
                'glpi_profiles AS p' => ['ON' => ['p' => 'id', 'gu' => 'profiles_id']],
            ],
            'WHERE' => [
                'gu.users_id' => $users_id,
                'p.interface' => 'central',
            ],
        ]);
        $profileRow = $profileCheck->current();
        if ((int)($profileRow['cpt'] ?? 0) === 0) {
            return [];
        }

        $allowedEntities = self::getAllowedEntitiesForUser($users_id);

        $sevenDaysAgo = date('Y-m-d H:i:s', strtotime('-7 days'));

        $where = [
            // Not "< SOLVED": the Approval status is 10.
            $canSeeAll ? ['NOT' => ['t.status' => [Ticket::SOLVED, Ticket::CLOSED]]] : ['t.status' => Ticket::INCOMING],
            't.is_deleted'    => 0,
            't.date_creation' => ['>', $sevenDaysAgo],
            'tech.id'         => null,
            'grp.id'          => null,
        ];

        // Filter tickets by entities the user has access to
        if (!empty($allowedEntities)) {
            $where[] = new QueryExpression(
                '`t`.`entities_id` IN (' . implode(',', array_keys($allowedEntities)) . ')'
            );
        }

        if (!empty($excludeTicketIds)) {
            $where[] = new QueryExpression(
                '`t`.`id` NOT IN (' . implode(',', array_map('intval', array_keys($excludeTicketIds))) . ')'
            );
        }

        $rs = $DB->request([
            'SELECT'    => ['t.id', 't.name', 't.date_creation', 't.status'],
            'FROM'      => 'glpi_tickets AS t',
            'LEFT JOIN' => [
                'glpi_tickets_users AS tech' => [
                    'ON' => [
                        'tech' => 'tickets_id',
                        't'    => 'id',
                        ['AND' => ['tech.type' => 2]],
                    ],
                ],
                'glpi_groups_tickets AS grp' => [
                    'ON' => [
                        'grp' => 'tickets_id',
                        't'   => 'id',
                        ['AND' => ['grp.type' => 2]],
                    ],
                ],
            ],
            'WHERE' => $where,
            'ORDER' => ['t.date_creation DESC'],
            'LIMIT' => 100,
        ]);

        // Find which of these tickets already have a stored row (read or unread).
        // Those are handled by the normal DB query in getForUser,
        // so we must exclude them from the reactive list to avoid double-counting.
        $storedInDb = [];
        if (count($rs) > 0) {
            $storedRs = $DB->request([
                'SELECT' => ['items_id', 'is_read'],
                'FROM'   => 'glpi_plugin_notifier_notifications',
                'WHERE'  => [
                    'users_id' => $users_id,
                    'itemtype' => 'Ticket',
                    'items_id' => array_column(iterator_to_array($rs, false), 'id'),
                ],
            ]);
            foreach ($storedRs as $r) {
                $storedInDb[(int)$r['items_id']] = (bool)$r['is_read'];
            }
        }

        $rows = [];
        foreach ($rs as $row) {
            $ticketId = (int)$row['id'];
            // Skip tickets already in DB — they appear via the normal stored query
            if (isset($storedInDb[$ticketId])) {
                continue;
            }
            $isRead = false;
            $name     = Toolbox::substr((string)($row['name'] ?? ''), 0, 180);
            if ($name === '') {
                $name = '#' . $ticketId;
            }
            $rows[] = [
                'id'            => -$ticketId,
                'itemtype'      => 'Ticket',
                'items_id'      => $ticketId,
                'event'         => self::EVENT_CREATED,
                'title'         => $name,
                'message'       => __('New unassigned ticket', 'notifier'),
                'url'           => Ticket::getFormURLWithID($ticketId, false),
                'is_read'       => $isRead,
                'actor_name'    => '',
                'date_creation' => $row['date_creation'],
                'ticket_status' => (int)$row['status'],
            ];
        }

        return $rows;
    }

    public static function getForUserIncludingRead(int $users_id, int $limit = 100): array
    {
        return self::getForUser($users_id, $limit, true);
    }

    /**
     * Persist a read row for a reactive (unassigned) ticket that has no
     * stored notification yet. Called when the user clicks the item in
     * the bell dropdown — id is negative (synthetic).
     */
    public static function markReadReactive(int $tickets_id, int $users_id): bool
    {
        global $DB;
        if ($tickets_id <= 0 || $users_id <= 0) {
            return false;
        }

        self::ensureNotificationsSchema();

        // Check if a row already exists
        $exists = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => 'glpi_plugin_notifier_notifications',
            'WHERE' => [
                'users_id' => $users_id,
                'itemtype' => 'Ticket',
                'items_id' => $tickets_id,
                'event'    => self::EVENT_CREATED,
            ],
        ]);
        $row = $exists->current();
        if ((int)($row['cpt'] ?? 0) > 0) {
            // Already exists — just mark it read
            return (bool)$DB->update(
                'glpi_plugin_notifier_notifications',
                ['is_read' => 1, 'date_mod' => date('Y-m-d H:i:s')],
                [
                    'users_id' => $users_id,
                    'itemtype' => 'Ticket',
                    'items_id' => $tickets_id,
                    'event'    => self::EVENT_CREATED,
                ]
            );
        }

        // Insert a new read row
        $ticket = new \Ticket();
        if (!$ticket->getFromDB($tickets_id) || !$ticket->can($tickets_id, READ)) {
            return false;
        }
        // The bell calls this for every opened ticket: only unassigned ones need a row.
        if (self::hasAssignee($ticket)) {
            return true;
        }
        $name = \Toolbox::substr((string)($ticket->fields['name'] ?? ''), 0, 180);
        if ($name === '') {
            $name = '#' . $tickets_id;
        }
        $now = date('Y-m-d H:i:s');
        $DB->insert('glpi_plugin_notifier_notifications', [
            'users_id'       => $users_id,
            'actor_users_id' => 0,
            'itemtype'       => 'Ticket',
            'items_id'       => $tickets_id,
            'event'          => self::EVENT_CREATED,
            'channel'        => 'broadcast',
            'title'          => sprintf('[Ticket #%d] %s', $tickets_id, $name),
            'message'        => __('New unassigned ticket', 'notifier'),
            'url'            => \Ticket::getFormURLWithID($tickets_id, false),
            'is_read'        => 1,
            'date_creation'  => $now,
            'date_mod'       => $now,
        ]);
        return true;
    }

    public static function markRead(int $id, int $users_id): bool
    {
        global $DB;
        if ($id <= 0 || $users_id <= 0) {
            return false;
        }
        return (bool)$DB->update(
            'glpi_plugin_notifier_notifications',
            ['is_read' => 1, 'date_mod' => date('Y-m-d H:i:s')],
            ['id' => $id, 'users_id' => $users_id]
        );
    }

    public static function markUnread(int $id, int $users_id): bool
    {
        global $DB;
        if ($id <= 0 || $users_id <= 0) {
            return false;
        }
        return (bool)$DB->update(
            'glpi_plugin_notifier_notifications',
            ['is_read' => 0, 'date_mod' => date('Y-m-d H:i:s')],
            ['id' => $id, 'users_id' => $users_id]
        );
    }

    public static function markAllReadByTab(int $users_id, string $tab = 'all'): bool
    {
        global $DB;
        if ($users_id <= 0) return false;

        // Get all items to determine which tickets belong to this tab
        $allItems = self::getForUser($users_id, 500);

        // Filter by tab if not 'all'
        if ($tab !== 'all') {
            $categories = $tab === 'ended' ? ['resolved', 'closed'] : [$tab];
            $allItems = array_filter($allItems, fn($i) => in_array($i['category'], $categories, true));
        }

        // Collect IDs of stored notifications to mark as read
        $storedIds = [];
        foreach ($allItems as $item) {
            if ($item['is_read']) continue;
            if ($item['id'] > 0) {
                $storedIds[] = $item['id'];
            }
        }

        $now = date('Y-m-d H:i:s');

        // Mark stored notifications
        if (!empty($storedIds)) {
            $DB->update(
                'glpi_plugin_notifier_notifications',
                ['is_read' => 1, 'date_mod' => $now],
                ['users_id' => $users_id, 'is_read' => 0,
                 new QueryExpression('`id` IN (' . implode(',', $storedIds) . ')')]
            );
        }

        // Handle reactive (unassigned) tickets in 'new' or 'all' tab
        if ($tab === 'all' || $tab === 'new') {
            $unassigned = self::getUnassignedTicketsForUser($users_id);
            foreach ($unassigned as $u) {
                if ($u['is_read']) continue;
                $ticketId = (int)$u['items_id'];
                $exists = $DB->request([
                    'COUNT' => 'cpt', 'FROM' => 'glpi_plugin_notifier_notifications',
                    'WHERE' => ['users_id' => $users_id, 'itemtype' => 'Ticket',
                                'items_id' => $ticketId, 'event' => self::EVENT_CREATED],
                ])->current();
                if ((int)($exists['cpt'] ?? 0) > 0) continue;
                $DB->insert('glpi_plugin_notifier_notifications', [
                    'users_id' => $users_id, 'actor_users_id' => 0,
                    'itemtype' => 'Ticket', 'items_id' => $ticketId,
                    'event' => self::EVENT_CREATED, 'channel' => 'broadcast',
                    'title' => $u['title'], 'message' => $u['message'],
                    'url' => $u['url'], 'is_read' => 1,
                    'date_creation' => $now, 'date_mod' => $now,
                ]);
            }
        }

        return true;
    }

    /**
     * Purges stale notifications:
     * - Read notifications older than 30 days
     * - Notifications for deleted or inactive users
     * - Unread notifications of deleted, long closed or long solved tickets
     * Called on about 1 poll in 100 to avoid overhead.
     */
    public static function purgeStaleNotifications(): void
    {
        global $DB;

        // Remove read notifications older than 30 days
        $cutoff = date('Y-m-d H:i:s', strtotime('-30 days'));
        $DB->delete('glpi_plugin_notifier_notifications', [
            'is_read'       => 1,
            ['date_mod' => ['<', $cutoff]],
        ]);

        // Remove unread notifications nobody will act on: tickets closed for
        // more than 7 days or solved for more than 30 days. Without this,
        // unread rows were never purged and backlogs grew without bound.
        $DB->doQuery("
            DELETE n FROM glpi_plugin_notifier_notifications AS n
            INNER JOIN glpi_tickets AS t ON (n.itemtype = 'Ticket' AND t.id = n.items_id)
            WHERE n.is_read = 0
            AND (
                t.is_deleted = 1
                OR (t.status = 6 AND t.closedate < NOW() - INTERVAL 7 DAY)
                OR (t.status = 5 AND t.solvedate < NOW() - INTERVAL 30 DAY)
            )
        ");

        // Remove notifications for deleted or inactive users
        $DB->doQuery("
            DELETE n FROM glpi_plugin_notifier_notifications AS n
            LEFT JOIN glpi_users AS u ON u.id = n.users_id
            WHERE u.id IS NULL OR u.is_deleted = 1 OR u.is_active = 0
        ");
    }

    // PLUGIN_HOOKS item_purge and item_delete — keeps the bell from dangling.
    public static function cleanForItem($item): void
    {
        global $DB;
        if (!is_object($item) || !isset($item->fields['id'])) {
            return;
        }

        $type = $item::getType();

        // --- Ator (usuário ou grupo) removido do ticket/change/problem ---
        // Quem não é mais ator por nenhum outro caminho deixa de ver as notificações do item.
        $actorMap = [
            'Ticket_User'   => ['User', 'Ticket', 'tickets_id'],
            'Change_User'   => ['User', 'Change', 'changes_id'],
            'Problem_User'  => ['User', 'Problem', 'problems_id'],
            'Group_Ticket'  => ['Group', 'Ticket', 'tickets_id'],
            'Change_Group'  => ['Group', 'Change', 'changes_id'],
            'Group_Problem' => ['Group', 'Problem', 'problems_id'],
            'ProjectTaskTeam' => [(string)($item->fields['itemtype'] ?? ''), 'ProjectTask', 'projecttasks_id'],
        ];
        if (isset($actorMap[$type])) {
            [$memberType, $parentType, $fk] = $actorMap[$type];
            $memberField = $type === 'ProjectTaskTeam' ? 'items_id' : ($memberType === 'User' ? 'users_id' : 'groups_id');
            $members = self::usersFromTarget($memberType, (int)($item->fields[$memberField] ?? 0));
            $parent  = self::loadParent($parentType, (int)($item->fields[$fk] ?? 0));
            if ($parent !== null) {
                $remaining = $parentType === 'ProjectTask'
                    ? self::collectProjectTaskMembers((int)$parent->fields['id'])
                    : self::collectActorsForItil($parent);
                $removed = array_diff_key($members, $remaining);
                if (!empty($removed)) {
                    $DB->delete('glpi_plugin_notifier_notifications', [
                        'itemtype' => $parentType,
                        'items_id' => (int)$parent->fields['id'],
                        'users_id' => array_keys($removed),
                    ]);
                }
            }
            return;
        }

        // --- Followup/Tarefa deletado ---
        // Notificações de followup e tarefa são armazenadas com itemtype=Ticket/Change/Problem
        // e items_id = id do pai — NÃO existem linhas com itemtype=ITILFollowup/TicketTask etc.
        // Portanto não há orphans para limpar: a notificação do evento já foi entregue
        // e fica no histórico do ticket pai, o que é o comportamento correto.
        $childTypes = ['ITILFollowup', 'TicketTask', 'ChangeTask', 'ProblemTask'];
        if (in_array($type, $childTypes, true)) {
            return;
        }

        // --- Validação deletada ---
        if (in_array($type, ['TicketValidation', 'ChangeValidation'], true)) {
            // A notificação do pedido é gravada no item pai, para o aprovador
            $parent     = self::validationParent($item);
            $validators = self::usersFromTarget($item->fields['itemtype_target'] ?? '', (int)($item->fields['items_id_target'] ?? 0));
            // Mantém o aviso se o mesmo aprovador tem outro pedido pendente no item
            $pending = $parent === null ? null : $DB->request([
                'COUNT' => 'cpt',
                'FROM'  => 'glpi_' . strtolower($type) . 's',
                'WHERE' => [
                    $parent::getForeignKeyField() => (int)$parent->fields['id'],
                    'status'          => CommonITILValidation::WAITING,
                    'itemtype_target' => $item->fields['itemtype_target'] ?? '',
                    'items_id_target' => (int)($item->fields['items_id_target'] ?? 0),
                ],
            ])->current();
            if ($pending !== null && (int)$pending['cpt'] === 0 && !empty($validators)) {
                $DB->delete('glpi_plugin_notifier_notifications', [
                    'itemtype' => $parent::getType(),
                    'items_id' => (int)$parent->fields['id'],
                    'event'    => self::EVENT_VALIDATION_ASKED,
                    'users_id' => array_keys($validators),
                ]);
            }
            return;
        }

        // --- Default: limpar todas as notificações do item ---
        $DB->delete('glpi_plugin_notifier_notifications', [
            'itemtype' => $type,
            'items_id' => (int)$item->fields['id'],
        ]);
    }
}
