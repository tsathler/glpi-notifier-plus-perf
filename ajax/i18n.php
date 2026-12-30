<?php

// Hydrates the JS-side T dictionary so the bell respects the session
// language. JS keeps English fallbacks if this fails.

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

header('Content-Type: application/json');

Session::checkLoginUser();

echo json_encode([
    'notifications'        => __('Notifications', 'notifier'),
    'markAllRead'          => __('Mark all as read', 'notifier'),
    'markAsRead'           => __('Mark as read', 'notifier'),
    'markAsUnread'         => __('Mark as unread', 'notifier'),
    'noNotifications'      => __('No notifications', 'notifier'),
    'noNotificationsHint'  => __("You're all caught up.", 'notifier'),
    'minimize'             => __('Minimize', 'notifier'),
    'expand'               => __('Expand notifications', 'notifier'),
    'tabAll'               => __('All', 'notifier'),
    'tabNew'               => __('New', 'notifier'),
    'tabMine'              => __('Mine', 'notifier'),
    'tabTeam'              => __('Team', 'notifier'),
    'tabOther'             => __('Others', 'notifier'),
    'tabResolved'          => __('Resolved', 'notifier'),
    'tabClosed'            => __('Closed', 'notifier'),
    'tabEnded'             => __('Ended', 'notifier'),
    'showResolved'         => __('Show resolved tickets', 'notifier'),
    'soundPerTab'          => __('Sound per queue', 'notifier'),
    'showClosed'           => __('Show closed tickets', 'notifier'),
    'resolvedClosedStyle'  => __('Ended tickets display', 'notifier'),
    'resolvedClosedSeparate' => __('Separate (Resolved | Closed)', 'notifier'),
    'resolvedClosedEnded'  => __('Unified (Ended)', 'notifier'),
    'settings'             => __('Settings', 'notifier'),
    'viewAll'              => __('View all', 'notifier'),
    'preferencesTitle'     => __('Notification preferences', 'notifier'),
    'preferencesIntro'     => __('Choose which updates you want to receive. Direct updates are about items assigned to you; group updates are about items assigned to one of your groups.', 'notifier'),
    'colDirect'            => __('Assigned to me', 'notifier'),
    'colGroup'             => __('Assigned to my group', 'notifier'),
    'typeTicket'           => __('Tickets', 'notifier'),
    'typeChange'           => __('Changes', 'notifier'),
    'typeProblem'          => __('Problems', 'notifier'),
    'typeProjectTask'      => __('Project tasks', 'notifier'),
    'save'                 => __('Save', 'notifier'),
    'cancel'               => __('Cancel', 'notifier'),
    'saved'                => __('Preferences saved', 'notifier'),
    'close'                => __('Close', 'notifier'),
    'soundEnabled'         => __('Notification sound', 'notifier'),
    'notifyOthers'         => __('Notify activity on tickets I have access to', 'notifier'),
    'newFollowup'          => __('New followup', 'notifier'),
    'categoryChanged'      => __('Category changed', 'notifier'),
    'priorityChanged'      => __('Priority changed', 'notifier'),
    'actorsChanged'        => __('Actors changed', 'notifier'),
    'descriptionUpdated'   => __('Description updated', 'notifier'),
    'updateMessageStyle'   => __('Update message style', 'notifier'),
    'updateStylePriority'  => __('Priority message', 'notifier'),
    'updateStyleCombined'  => __('Combined messages', 'notifier'),
    'updateStyleMultiple'  => __('Multiple changes', 'notifier'),
    'groupedUpdates'       => __('{n} updates', 'notifier'),
    'expandGroup'          => __('Show all updates', 'notifier'),
    'collapseGroup'        => __('Hide updates', 'notifier'),
    'ticketStatus'         => Ticket::getAllStatusArray(),
    'loadFailed'           => __('Could not load your preferences.', 'notifier'),
    'saveFailed'           => __('Could not save your preferences.', 'notifier'),
]);
