/**
 * Notifier plugin — bell widget. Central interface only (setup.php gates
 * the JS hook off in helpdesk mode, so no runtime guard here).
 */
(function() {
    'use strict';

    // 60 s keeps the bell responsive while halving the server load of the
    // previous 30 s interval (one request per open tab).
    var POLL_INTERVAL_MS = 60000;
    var LS_COLLAPSED_KEY  = 'notifier:collapsed';
    var LS_TAB_KEY        = 'notifier:tab';
    var LS_COUNTS_KEY     = 'notifier:counts:'; // + user id
    var BASE_URL          = null;
    var pollTimer         = null;
    var pollInFlight      = false;
    var refreshQueued     = false;
    var lastUnreadByTab   = null;
    var lastSoundPlayed   = 0;

    // ---------------------------------------------------------------- sound

    function playNotificationSound() {
        try {
            var now = Date.now();
            if ((now - lastSoundPlayed) < 5000) { return; }
            lastSoundPlayed = now;

            var audio = new Audio(BASE_URL + '/public/sound/notification.mp3');
            audio.volume = 0.5;
            var p = audio.play();
            if (p !== undefined) {
                p.catch(function() { /* autoplay blocked — silent fail */ });
            }
        } catch (e) { /* silent fail */ }
    }

    // typeLabelKey points at a T entry so the modal stays i18n-aware.
    var PREF_TYPES = [
        { slug: 'ticket',      typeLabelKey: 'typeTicket',      direct: 'notify_ticket_direct',      group: 'notify_ticket_group' },
        { slug: 'change',      typeLabelKey: 'typeChange',      direct: 'notify_change_direct',      group: 'notify_change_group' },
        { slug: 'problem',     typeLabelKey: 'typeProblem',     direct: 'notify_problem_direct',     group: 'notify_problem_group' },
        { slug: 'projecttask', typeLabelKey: 'typeProjectTask', direct: 'notify_projecttask_direct', group: 'notify_projecttask_group' }
    ];

    // English fallbacks; ajax/i18n.php hydrates this on boot.
    var T = {
        notifications:       'Notifications',
        markAllRead:         'Mark all as read',
        markAsRead:          'Mark as read',
        noNotifications:     'No notifications',
        noNotificationsHint: "You're all caught up.",
        minimize:            'Minimize',
        expand:              'Expand notifications',
        tabAll:              'All',
        tabNew:              'New',
        tabMine:             'Mine',
        tabTeam:             'Team',
        tabOther:            'Other',
        tabResolved:         'Resolved',
        tabClosed:           'Closed',
        tabEnded:            'Ended',
        settings:            'Settings',
        viewAll:             'View all',
        preferencesTitle:    'Notification preferences',
        preferencesIntro:    'Choose which updates you want to receive. Direct updates are about items assigned to you; group updates are about items assigned to one of your groups.',
        colDirect:           'Assigned to me',
        colGroup:            'Assigned to my group',
        typeTicket:          'Tickets',
        typeChange:          'Changes',
        typeProblem:         'Problems',
        typeProjectTask:     'Project tasks',
        save:                'Save',
        cancel:              'Cancel',
        saved:               'Preferences saved',
        close:               'Close',
        groupedUpdates:      '{n} updates',
        expandGroup:         'Show all updates',
        collapseGroup:       'Hide updates',
        soundEnabled:        'Notification sound',
        notifyOthers:        'Notify me about activity on tickets I can access',
        updateMessageStyle:  'Update message style',
        updateStylePriority: 'Priority message',
        updateStyleCombined: 'Combined messages',
        updateStyleMultiple: 'Multiple changes',
        showResolved:        'Show resolved tickets',
        showClosed:          'Show closed tickets',
        resolvedClosedStyle: 'Display of ended tickets',
        resolvedClosedSeparate: 'Separate (Resolved | Closed)',
        resolvedClosedEnded: 'Unified (Ended)',
        loadFailed:          'Could not load your preferences.',
        saveFailed:          'Could not save your preferences.',
        ticketStatus:        { 1: 'New', 2: 'Processing (assigned)', 3: 'Processing (planned)', 4: 'Pending', 5: 'Solved', 6: 'Closed' }
    };

    // Before `state`: loadTab() needs it.
    var VALID_TABS = ['all', 'new', 'mine', 'team', 'other', 'resolved', 'closed', 'ended'];

    var state = {
        items: [],
        unreadGroups: 0,
        unreadByTab: { new: 0, mine: 0, team: 0, other: 0, resolved: 0, closed: 0, ended: 0 },
        tab: loadTab(),
        expanded: new Set(),
        soundEnabled: true,
        soundByTab: { new: true, mine: true, team: true, other: true, ended: false },
        canSeeOthers: false,
        showResolved: true,
        showClosed: true,
        resolvedClosedStyle: 'separate'
    };

    // ------------------------------------------------------------------ utils

    function resolveBaseUrl() {
        if (typeof window.CFG_GLPI === 'object' && window.CFG_GLPI && window.CFG_GLPI.root_doc) {
            return window.CFG_GLPI.root_doc + '/plugins/notifier';
        }
        var match = window.location.pathname.match(/^(.*?)\/(front|plugins|index\.php)/);
        var root  = match ? match[1] : '';
        return root + '/plugins/notifier';
    }

    function fetchJson(url, opts) {
        opts = opts || {};
        opts.credentials = 'same-origin';
        opts.headers = opts.headers || {};
        opts.headers['X-Requested-With'] = 'XMLHttpRequest';
        return fetch(url, opts).then(function(r) {
            if (!r.ok) {
                var err = new Error('HTTP ' + r.status);
                err.status = r.status;
                throw err;
            }
            return r.json();
        });
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function isSameOrigin(url) {
        try {
            var resolved = new URL(url, window.location.href);
            return resolved.origin === window.location.origin;
        } catch (e) {
            return false;
        }
    }

    function timeAgo(dateStr) {
        if (!dateStr) return '';
        // GLPI TIMESTAMP "2026-04-14 13:37:00" — treat as local.
        var d = new Date(dateStr.replace(' ', 'T'));
        var diff = (Date.now() - d.getTime()) / 1000;
        if (diff < 60)    return Math.floor(diff) + 's';
        if (diff < 3600)  return Math.floor(diff / 60) + 'm';
        if (diff < 86400) return Math.floor(diff / 3600) + 'h';
        return Math.floor(diff / 86400) + 'd';
    }

    function loadTab() {
        try {
            var v = localStorage.getItem(LS_TAB_KEY);
            return VALID_TABS.indexOf(v) >= 0 ? v : 'all';
        } catch (e) { return 'all'; }
    }
    function saveTab(tab) {
        try { localStorage.setItem(LS_TAB_KEY, tab); } catch (e) { /* ignore */ }
    }

    // ---------------------------------------------------------------- mount

    function buildBell() {
        var wrap = document.createElement('div');
        wrap.className = 'notifier-bell-wrap';
        wrap.innerHTML = ''
            + '<button type="button" class="notifier-bell-btn" aria-label="' + escapeHtml(T.notifications) + '" aria-haspopup="true" aria-expanded="false">'
            +   '<i class="fas fa-bell"></i>'
            +   '<span class="notifier-bell-badge" hidden>0</span>'
            + '</button>'
            + '<button type="button" class="notifier-bell-restore" aria-label="' + escapeHtml(T.expand) + '" title="' + escapeHtml(T.expand) + '">'
            +   '<i class="fas fa-chevron-left"></i>'
            + '</button>'
            + '<div class="notifier-bell-panel" role="dialog" aria-label="' + escapeHtml(T.notifications) + '" hidden>'
            +   '<div class="notifier-bell-panel-header">'
            +     '<div class="notifier-bell-panel-titlebar">'
            +       '<span class="notifier-bell-panel-title">'
            +         escapeHtml(T.notifications)
            +         ' <span class="notifier-bell-panel-count">(0)</span>'
            +       '</span>'
            +       '<button type="button" class="notifier-bell-minimize" title="' + escapeHtml(T.minimize) + '" aria-label="' + escapeHtml(T.minimize) + '">'
            +         '<i class="fas fa-minus"></i>'
            +       '</button>'
            +     '</div>'
            +     '<div class="notifier-bell-tabs" role="tablist">'
            +       '<button type="button" class="notifier-bell-tab" data-tab="all"  role="tab"><span class="tab-label">' + escapeHtml(T.tabAll)   + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab" data-tab="new"  role="tab"><span class="tab-label">' + escapeHtml(T.tabNew)   + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab" data-tab="mine" role="tab"><span class="tab-label">' + escapeHtml(T.tabMine)  + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab" data-tab="team" role="tab"><span class="tab-label">' + escapeHtml(T.tabTeam)  + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab notifier-tab-others" data-tab="other" role="tab"><span class="tab-label">' + escapeHtml(T.tabOther) + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab notifier-tab-resolved" data-tab="resolved" role="tab"><span class="tab-label">' + escapeHtml(T.tabResolved) + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab notifier-tab-closed" data-tab="closed" role="tab"><span class="tab-label">' + escapeHtml(T.tabClosed) + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-tab notifier-tab-ended" data-tab="ended" role="tab"><span class="tab-label">' + escapeHtml(T.tabEnded) + '</span><span class="tab-badge" hidden>0</span></button>'
            +       '<button type="button" class="notifier-bell-markall">' + escapeHtml(T.markAllRead) + '</button>'
            +     '</div>'
            +   '</div>'
            +   '<div class="notifier-bell-panel-body">'
            +     '<ul class="notifier-bell-list" role="list"></ul>'
            +     '<div class="notifier-bell-empty" hidden>'
            +       '<div class="notifier-bell-empty-art" aria-hidden="true">'
            +         '<i class="fas fa-bell-slash"></i>'
            +       '</div>'
            +       '<div class="notifier-bell-empty-title">' + escapeHtml(T.noNotifications) + '</div>'
            +       '<div class="notifier-bell-empty-hint">' + escapeHtml(T.noNotificationsHint) + '</div>'
            +     '</div>'
            +   '</div>'
            +   '<div class="notifier-bell-panel-footer">'
            +     '<a href="' + BASE_URL + '/front/notifications.php" class="notifier-bell-viewall">'
            +       '<i class="fas fa-list"></i> ' + escapeHtml(T.viewAll)
            +     '</a>'
            +     '<button type="button" class="notifier-bell-settings" title="' + escapeHtml(T.settings) + '">'
            +       '<i class="fas fa-cog"></i> ' + escapeHtml(T.settings)
            +     '</button>'
            +   '</div>'
            + '</div>';
        return wrap;
    }

    function setCollapsed(wrap, collapsed) {
        try { localStorage.setItem(LS_COLLAPSED_KEY, collapsed ? '1' : '0'); } catch (e) { /* ignore */ }
        if (!wrap) return;
        wrap.classList.toggle('is-collapsed', !!collapsed);
        var btn = wrap.querySelector('.notifier-bell-btn');
        if (btn) btn.setAttribute('aria-hidden', collapsed ? 'true' : 'false');
        if (collapsed) {
            var panel = wrap.querySelector('.notifier-bell-panel');
            if (panel) panel.hidden = true;
            if (btn) btn.setAttribute('aria-expanded', 'false');
        }
    }

    function isStoredCollapsed() {
        try { return localStorage.getItem(LS_COLLAPSED_KEY) === '1'; } catch (e) { return false; }
    }

    function installBell() {
        if (document.querySelector('.notifier-bell-wrap')) return true;
        // Floating mount: GLPI's header DOM varies by version/theme and
        // every selector-based mount we tried had edge cases. Fixed
        // bottom-right is theme-independent and always visible.
        var bell = buildBell();
        bell.classList.add('notifier-bell-floating');
        document.body.appendChild(bell);
        wireEvents(bell);
        return true;
    }

    // ---------------------------------------------------------------- render

    function visibleItems() {
        var items = state.items.filter(function(i) { return !i.is_read; });

        // Filter out resolved/closed if user disabled them
        items = items.filter(function(i) {
            if (i.category === 'resolved' && !state.showResolved) { return false; }
            if (i.category === 'closed' && !state.showClosed) { return false; }
            return true;
        });

        if (state.tab === 'all') { return items; }
        if (state.tab === 'ended') {
            return items.filter(function(i) { return i.category === 'resolved' || i.category === 'closed'; });
        }
        return items.filter(function(i) { return i.category === state.tab; });
    }

    function groupKey(item) {
        return item.itemtype + ':' + item.items_id;
    }

    function groupItems(items) {
        var byKey = Object.create(null);
        var order = [];
        items.forEach(function(item) {
            var key = groupKey(item);
            if (!byKey[key]) {
                byKey[key] = {
                    key:      key,
                    itemtype: item.itemtype,
                    items_id: item.items_id,
                    title:    item.title,
                    url:      item.url,
                    events:   []
                };
                order.push(key);
            }
            byKey[key].events.push(item);
        });
        return order.map(function(k) { return byKey[k]; });
    }

    // Group-level actions cover every unread event of the item, not just the
    // tab-filtered ones.
    function unreadEventsForKey(key) {
        return state.items.filter(function(ev) {
            return groupKey(ev) === key && !ev.is_read;
        });
    }

    function formatGroupedUpdates(n) {
        return T.groupedUpdates.replace('{n}', n);
    }

    function render() {
        var wrap = document.querySelector('.notifier-bell-wrap');
        if (!wrap) return;

        var displayCount = state.unreadGroups;

        var badge = wrap.querySelector('.notifier-bell-badge');
        if (displayCount > 0) {
            badge.textContent = displayCount > 99 ? '99+' : String(displayCount);
            badge.hidden = false;
            wrap.classList.add('has-unread');
        } else {
            badge.hidden = true;
            wrap.classList.remove('has-unread');
        }

        var countEl = wrap.querySelector('.notifier-bell-panel-count');
        if (countEl) countEl.textContent = '(' + displayCount + ')';

        // Show/hide tabs based on state
        var othersTab = wrap.querySelector('.notifier-tab-others');
        if (othersTab) { othersTab.hidden = !state.canSeeOthers; }

        var resolvedTab = wrap.querySelector('.notifier-tab-resolved');
        var closedTab = wrap.querySelector('.notifier-tab-closed');
        var endedTab = wrap.querySelector('.notifier-tab-ended');

        if (state.resolvedClosedStyle === 'ended') {
            if (resolvedTab) { resolvedTab.hidden = true; }
            if (closedTab) { closedTab.hidden = true; }
            if (endedTab) { endedTab.hidden = !state.showResolved && !state.showClosed; }
        } else {
            if (resolvedTab) { resolvedTab.hidden = !state.showResolved; }
            if (closedTab) { closedTab.hidden = !state.showClosed; }
            if (endedTab) { endedTab.hidden = true; }
        }

        // The remembered tab may no longer be available to this user.
        var activeTab = wrap.querySelector('.notifier-bell-tab[data-tab="' + state.tab + '"]');
        if (activeTab && activeTab.hidden) {
            state.tab = 'all';
            saveTab(state.tab);
        }

        var tabBtns = wrap.querySelectorAll('.notifier-bell-tab');
        tabBtns.forEach(function(btn) {
            var isActive = btn.dataset.tab === state.tab;
            btn.classList.toggle('is-active', isActive);
            btn.setAttribute('aria-selected', String(isActive));

            // Update per-tab badge
            var tabKey = btn.dataset.tab;
            var badgeEl = btn.querySelector('.tab-badge');
            if (badgeEl && tabKey !== 'all') {
                var cnt = state.unreadByTab[tabKey] || 0;
                if (cnt > 0) {
                    badgeEl.textContent = cnt > 99 ? '99+' : String(cnt);
                    badgeEl.hidden = false;
                } else {
                    badgeEl.hidden = true;
                }
            } else if (badgeEl && tabKey === 'all') {
                var total = displayCount;
                if (total > 0) {
                    badgeEl.textContent = total > 99 ? '99+' : String(total);
                    badgeEl.hidden = false;
                } else {
                    badgeEl.hidden = true;
                }
            }
        });

        var list  = wrap.querySelector('.notifier-bell-list');
        var empty = wrap.querySelector('.notifier-bell-empty');
        list.innerHTML = '';

        var items = visibleItems();
        if (!items.length) {
            empty.hidden = false;
            return;
        }
        empty.hidden = true;

        var groups = groupItems(items);
        groups.forEach(function(group) {
            list.appendChild(buildGroupNode(group));
        });
    }

    // A real link, so keyboard, middle-click and open-in-new-tab work.
    // Open-redirect guard: the `url` column is a VARCHAR(500) with no DB
    // constraint, refuse off-origin even though getFormURLWithID() should
    // never produce one.
    function titleHtml(url, cls, html) {
        return url && isSameOrigin(url)
            ? '<a class="' + cls + '" href="' + escapeHtml(url) + '">' + html + '</a>'
            : '<div class="' + cls + '">' + html + '</div>';
    }

    function markReadButtonHtml() {
        var label = escapeHtml(T.markAsRead);
        return '<button type="button" class="notifier-bell-item-toggle"'
            + ' title="' + label + '" aria-label="' + label + '">'
            + '<i class="fas fa-check"></i>'
            + '</button>';
    }

    // The bell only lists unread notifications (see visibleItems).
    function buildGroupNode(group) {
        var primary      = group.events[0];
        var batched      = group.events.length > 1;
        var isExpanded   = batched && state.expanded.has(group.key);

        var li = document.createElement('li');
        li.className = 'notifier-bell-group notifier-event-' + escapeHtml(primary.event)
            + ' is-unread'
            + (batched     ? ' is-batched' : '')
            + (isExpanded  ? ' is-expanded' : '');
        li.dataset.key = group.key;
        li.dataset.url = group.url;

        var expandHtml = '';
        var metaExtra  = '';
        if (batched) {
            var label = isExpanded ? T.collapseGroup : T.expandGroup;
            expandHtml = '<button type="button" class="notifier-bell-group-expand"'
                + ' data-action="expand"'
                + ' aria-expanded="' + (isExpanded ? 'true' : 'false') + '"'
                + ' title="' + escapeHtml(label) + '" aria-label="' + escapeHtml(label) + '">'
                + '<i class="fas fa-chevron-down"></i>'
                + '</button>';
            metaExtra = ' <span class="notifier-bell-group-meta-count">· '
                + escapeHtml(formatGroupedUpdates(group.events.length))
                + '</span>';
        }

        var header = document.createElement('div');
        header.className = 'notifier-bell-item notifier-bell-group-header is-unread';
        header.innerHTML = ''
            + '<div class="notifier-bell-item-icon"><i class="fas ' + eventIcon(primary.event) + '"></i></div>'
            + '<div class="notifier-bell-item-body">'
            +   titleHtml(group.url, 'notifier-bell-item-title', escapeHtml(group.title))
            +   '<div class="notifier-bell-item-msg">'
            +     (primary.actor_name ? '<strong>' + escapeHtml(primary.actor_name) + '</strong> ' : '')
            +     escapeHtml(primary.message)
            +   '</div>'
            +   '<div class="notifier-bell-item-meta">'
            +     statusBadgeHtml(primary.ticket_status)
            +     (primary.ticket_status ? ' &nbsp;' : '')
            +     escapeHtml(timeAgo(primary.date_creation))
            +     metaExtra
            +   '</div>'
            + '</div>'
            + expandHtml
            + markReadButtonHtml();
        li.appendChild(header);

        if (isExpanded) {
            var ul = document.createElement('ul');
            ul.className = 'notifier-bell-subs';
            group.events.forEach(function(ev) {
                ul.appendChild(buildSubNode(ev));
            });
            li.appendChild(ul);
        }

        return li;
    }

    function buildSubNode(item) {
        var li = document.createElement('li');
        li.className = 'notifier-bell-sub-item notifier-event-' + escapeHtml(item.event) + ' is-unread';
        li.dataset.id = item.id;
        li.dataset.url = item.url;

        li.innerHTML = ''
            + '<div class="notifier-bell-sub-icon"><i class="fas ' + eventIcon(item.event) + '"></i></div>'
            + '<div class="notifier-bell-sub-body">'
            +   titleHtml(item.url, 'notifier-bell-sub-msg',
                    (item.actor_name ? '<strong>' + escapeHtml(item.actor_name) + '</strong> ' : '')
                    + escapeHtml(item.message))
            +   '<div class="notifier-bell-item-meta">' + escapeHtml(timeAgo(item.date_creation)) + '</div>'
            + '</div>'
            + markReadButtonHtml();
        return li;
    }

    function eventIcon(event) {
        switch (event) {
            case 'assigned':       return 'fa-user-check';
            case 'commented':      return 'fa-comment-dots';
            case 'status_changed': return 'fa-arrows-rotate';
            case 'solution':       return 'fa-lightbulb';
            case 'task_added':     return 'fa-list-check';
            case 'created':        return 'fa-plus';
            case 'updated':        return 'fa-pen';
            default:               return 'fa-bell';
        }
    }

    var STATUS_COLORS = { 1: '#4caf50', 2: '#2196f3', 3: '#2196f3', 4: '#ff9800', 5: '#9c27b0', 6: '#607d8b' };

    function statusBadgeHtml(status) {
        var color = STATUS_COLORS[status];
        if (!color) { return ''; }
        return '<span class="notifier-status-badge" style="color:' + color + '">'
            + '<i class="fas fa-circle"></i> ' + escapeHtml(T.ticketStatus[status])
            + '</span>';
    }

    // GET, not POST: GLPI 11's Symfony CheckCsrfListener only runs on POST
    // routes. Endpoint is still session + ownership protected.
    function fireMarkRead(id) {
        // Negative IDs are synthetic (reactive unassigned tickets).
        // Persist a read row in the DB so it survives the next poll.
        if (id < 0) {
            var ticketsId = -id;
            // Optimistically flip local state immediately
            state.items = state.items.map(function(item) {
                if (item.id === id) { return Object.assign({}, item, { is_read: true }); }
                return item;
            });
            return fetchJson(BASE_URL + '/ajax/markreadreactive.php?tickets_id=' + encodeURIComponent(ticketsId))
                .catch(function(err) {
                    if (window.console) console.warn('[notifier] markreadreactive failed:', err);
                });
        }
        return fetchJson(BASE_URL + '/ajax/markread.php?id=' + encodeURIComponent(id))
            .catch(function(err) {
                if (window.console) console.warn('[notifier] markread failed:', err);
            });
    }

    // One request per item, however many events it has.
    function fireMarkGroupRead(key) {
        var events = unreadEventsForKey(key);
        if (!events.length) return Promise.resolve();
        // A synthetic event is always alone: the server only adds it when the
        // ticket has no stored notification.
        if (events[0].id < 0) return fireMarkRead(events[0].id);
        return fetchJson(BASE_URL + '/ajax/markread.php?ticket_id=' + encodeURIComponent(events[0].items_id)
                + '&itemtype=' + encodeURIComponent(events[0].itemtype))
            .catch(function(err) {
                if (window.console) console.warn('[notifier] markread failed:', err);
            });
    }

    // ---------------------------------------------------------------- preferences modal

    function switchHtml(pref, label, small) {
        return '<label class="notifier-switch' + (small ? ' notifier-switch-sm' : '') + '">'
            + '<input type="checkbox" data-pref="' + pref + '" aria-label="' + escapeHtml(label) + '" checked>'
            + '<span class="notifier-switch-slider"></span>'
            + '</label>';
    }

    function buildPreferencesModal() {
        var overlay = document.createElement('div');
        overlay.className = 'notifier-modal-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-label', T.preferencesTitle);

        var rows = PREF_TYPES.map(function(p) {
            var type = T[p.typeLabelKey];
            return ''
                + '<tr>'
                +   '<th scope="row">' + escapeHtml(type) + '</th>'
                +   '<td>' + switchHtml(p.direct, type + ' - ' + T.colDirect) + '</td>'
                +   '<td>' + switchHtml(p.group, type + ' - ' + T.colGroup) + '</td>'
                + '</tr>';
        }).join('');

        var endedLabel = state.resolvedClosedStyle === 'ended' ? T.tabEnded : T.tabResolved + ' / ' + T.tabClosed;

        overlay.innerHTML = ''
            + '<div class="notifier-modal" tabindex="-1">'
            +   '<div class="notifier-modal-header">'
            +     '<h3 class="notifier-modal-title"><i class="fas fa-cog"></i> ' + escapeHtml(T.preferencesTitle) + '</h3>'
            +     '<button type="button" class="notifier-modal-close" aria-label="' + escapeHtml(T.close) + '" title="' + escapeHtml(T.close) + '">'
            +       '<i class="fas fa-times"></i>'
            +     '</button>'
            +   '</div>'
            +   '<div class="notifier-modal-body">'
            +     '<p class="notifier-modal-intro">' + escapeHtml(T.preferencesIntro) + '</p>'
            +     '<table class="notifier-pref-table">'
            +       '<thead>'
            +         '<tr>'
            +           '<th></th>'
            +           '<th>' + escapeHtml(T.colDirect) + '</th>'
            +           '<th>' + escapeHtml(T.colGroup) + '</th>'
            +         '</tr>'
            +       '</thead>'
            +       '<tbody>' + rows + '</tbody>'
            +     '</table>'
            +     '<div class="notifier-pref-sound">'
            +       '<label class="notifier-pref-sound-label">'
            +         '<i class="fas fa-volume-up"></i> ' + escapeHtml(T.soundEnabled) + '</label>'
            +       switchHtml('sound_enabled', T.soundEnabled)
            +     '</div>'
            +     '<div class="notifier-pref-sound-subtoggle" id="notifier-sound-subtoggle">'
            +       '<div class="notifier-sound-sub-item">'
            +         '<label class="notifier-pref-sound-sublabel"><i class="fas fa-plus-circle"></i> ' + escapeHtml(T.tabNew) + '</label>'
            +         switchHtml('sound_new', T.soundEnabled + ' - ' + T.tabNew, true)
            +       '</div>'
            +       '<div class="notifier-sound-sub-item">'
            +         '<label class="notifier-pref-sound-sublabel"><i class="fas fa-user"></i> ' + escapeHtml(T.tabMine) + '</label>'
            +         switchHtml('sound_mine', T.soundEnabled + ' - ' + T.tabMine, true)
            +       '</div>'
            +       '<div class="notifier-sound-sub-item">'
            +         '<label class="notifier-pref-sound-sublabel"><i class="fas fa-users"></i> ' + escapeHtml(T.tabTeam) + '</label>'
            +         switchHtml('sound_team', T.soundEnabled + ' - ' + T.tabTeam, true)
            +       '</div>'
            +       '<div class="notifier-sound-sub-item">'
            +         '<label class="notifier-pref-sound-sublabel"><i class="fas fa-bell"></i> ' + escapeHtml(T.tabOther) + '</label>'
            +         switchHtml('sound_other', T.soundEnabled + ' - ' + T.tabOther, true)
            +       '</div>'
            +       (state.showResolved || state.showClosed ? '<div class="notifier-sound-sub-item">'
            +         '<label class="notifier-pref-sound-sublabel"><i class="fas fa-check-circle"></i> ' + escapeHtml(endedLabel) + '</label>'
            +         switchHtml('sound_ended', T.soundEnabled + ' - ' + endedLabel, true)
            +       '</div>' : '')
            +     '</div>'
            +     (state.canSeeOthers ? '<div class="notifier-pref-sound">'
            +       '<label class="notifier-pref-sound-label">'
            +         '<i class="fas fa-bell"></i> ' + escapeHtml(T.notifyOthers) + '</label>'
            +       switchHtml('notify_others', T.notifyOthers)
            +     '</div>' : '')
            +     '<div class="notifier-pref-sound">'
            +       '<label class="notifier-pref-sound-label">'
            +         '<i class="fas fa-edit"></i> ' + escapeHtml(T.updateMessageStyle) + '</label>'
            +       '<select class="notifier-pref-select" data-pref="update_message_style" aria-label="' + escapeHtml(T.updateMessageStyle) + '">'
            +         '<option value="priority">' + escapeHtml(T.updateStylePriority) + '</option>'
            +         '<option value="combined">' + escapeHtml(T.updateStyleCombined) + '</option>'
            +         '<option value="multiple">' + escapeHtml(T.updateStyleMultiple) + '</option>'
            +       '</select>'
            +     '</div>'
            +     '<div class="notifier-pref-sound">'
            +       '<label class="notifier-pref-sound-label">'
            +         '<i class="fas fa-check-circle"></i> ' + escapeHtml(T.showResolved) + '</label>'
            +       switchHtml('show_resolved', T.showResolved)
            +     '</div>'
            +     '<div class="notifier-pref-sound">'
            +       '<label class="notifier-pref-sound-label">'
            +         '<i class="fas fa-lock"></i> ' + escapeHtml(T.showClosed) + '</label>'
            +       switchHtml('show_closed', T.showClosed)
            +     '</div>'
            +     '<div class="notifier-pref-sound">'
            +       '<label class="notifier-pref-sound-label">'
            +         '<i class="fas fa-layer-group"></i> ' + escapeHtml(T.resolvedClosedStyle) + '</label>'
            +       '<select class="notifier-pref-select" data-pref="resolved_closed_style" aria-label="' + escapeHtml(T.resolvedClosedStyle) + '">'
            +         '<option value="separate">' + escapeHtml(T.resolvedClosedSeparate) + '</option>'
            +         '<option value="ended">' + escapeHtml(T.resolvedClosedEnded) + '</option>'
            +       '</select>'
            +     '</div>'
            +     '<div class="notifier-modal-toast" hidden><i class="fas fa-check-circle"></i> ' + escapeHtml(T.saved) + '</div>'
            +   '</div>'
            +   '<div class="notifier-modal-error" role="alert" hidden></div>'
            +   '<div class="notifier-modal-footer">'
            +     '<button type="button" class="notifier-btn notifier-btn-secondary" data-action="cancel">' + escapeHtml(T.cancel) + '</button>'
            +     '<button type="button" class="notifier-btn notifier-btn-primary" data-action="save" disabled>' + escapeHtml(T.save) + '</button>'
            +   '</div>'
            + '</div>';

        return overlay;
    }

    function wirePreferencesModal(overlay) {
        overlay.addEventListener('click', function(e) {
            // Keeps the bell panel open: its outside-click handler is on document.
            e.stopPropagation();
            if (e.target === overlay) {
                closePreferences(overlay);
            }
        });

        overlay.querySelector('.notifier-modal-close').addEventListener('click', function() {
            closePreferences(overlay);
        });
        overlay.querySelector('[data-action="cancel"]').addEventListener('click', function() {
            closePreferences(overlay);
        });
        overlay.querySelector('[data-action="save"]').addEventListener('click', function() {
            savePreferences(overlay);
        });
        overlay.querySelector('input[data-pref="sound_enabled"]').addEventListener('change', function() {
            syncSoundOptions(overlay);
        });

        overlay.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closePreferences(overlay);
            }
        });
    }

    function syncSoundOptions(overlay) {
        var enabled = overlay.querySelector('input[data-pref="sound_enabled"]').checked;
        overlay.querySelector('#notifier-sound-subtoggle').style.display = enabled ? '' : 'none';
    }

    function showPreferencesError(overlay, message) {
        var error = overlay.querySelector('.notifier-modal-error');
        error.textContent = message;
        error.hidden = false;
    }

    // Built on every opening: which options it offers depends on the current state.
    function openPreferences() {
        if (document.querySelector('.notifier-modal-overlay')) return;
        var overlay = buildPreferencesModal();
        document.body.appendChild(overlay);
        wirePreferencesModal(overlay);
        overlay.querySelector('.notifier-modal').focus();

        fetchJson(BASE_URL + '/ajax/preferences.php')
            .then(function(resp) {
                var prefs = resp.preferences;
                overlay.querySelectorAll('input[data-pref]').forEach(function(input) {
                    input.checked = !!+prefs[input.dataset.pref];
                });
                overlay.querySelectorAll('select[data-pref]').forEach(function(select) {
                    select.value = prefs[select.dataset.pref];
                    // Unknown stored value: fall back to the first option, the default.
                    if (select.selectedIndex < 0) select.selectedIndex = 0;
                });
                syncSoundOptions(overlay);
                overlay.loadedPrefs = prefs;
                overlay.querySelector('[data-action="save"]').disabled = false;
            })
            .catch(function(err) {
                if (window.console) console.error('[notifier] load preferences failed:', err);
                showPreferencesError(overlay, T.loadFailed);
            });
    }

    function closePreferences(overlay) {
        if (!overlay.isConnected) return;
        overlay.remove();
        var settings = document.querySelector('.notifier-bell-settings');
        if (settings) settings.focus();
    }

    function savePreferences(overlay) {
        // Start from the loaded values: the server resets every missing key,
        // and the modal hides options that do not apply to this user.
        var params = new URLSearchParams(overlay.loadedPrefs);
        params.set('save', '1');
        overlay.querySelectorAll('input[data-pref]').forEach(function(input) {
            params.set(input.dataset.pref, input.checked ? '1' : '0');
        });
        overlay.querySelectorAll('select[data-pref]').forEach(function(select) {
            params.set(select.dataset.pref, select.value);
        });

        // If user just enabled resolved/closed tabs, mark existing notifications as read
        // so they start fresh without being flooded by history
        var markEndpoints = [];
        if (params.get('show_resolved') === '1' && !state.showResolved) markEndpoints.push('markresolved');
        if (params.get('show_closed') === '1' && !state.showClosed) markEndpoints.push('markclosed');

        var saveBtn = overlay.querySelector('[data-action="save"]');
        saveBtn.disabled = true;
        overlay.querySelector('.notifier-modal-error').hidden = true;

        // Mint a fresh token: preferences.php rejects without it.
        fetchJson(BASE_URL + '/ajax/csrftoken.php')
            .then(function(r) {
                params.set('_glpi_csrf_token', r && r.token ? r.token : '');
                return fetchJson(BASE_URL + '/ajax/preferences.php?' + params.toString());
            })
            .then(function(resp) {
                if (!resp.success) throw new Error('not saved');
                overlay.querySelector('.notifier-modal-toast').hidden = false;
                setTimeout(function() { closePreferences(overlay); }, 900);
                Promise.all(markEndpoints.map(function(name) {
                    return fetchJson(BASE_URL + '/ajax/' + name + '.php').catch(function() {});
                })).then(refresh);
            })
            .catch(function(err) {
                if (window.console) console.error('[notifier] save preferences failed:', err);
                showPreferencesError(overlay, T.saveFailed);
                saveBtn.disabled = false;
                saveBtn.focus(); // disabling it dropped the focus
            });
    }

    // ---------------------------------------------------------------- events

    function wireEvents(wrap) {
        var btn      = wrap.querySelector('.notifier-bell-btn');
        var panel    = wrap.querySelector('.notifier-bell-panel');
        var list     = wrap.querySelector('.notifier-bell-list');
        var markAll  = wrap.querySelector('.notifier-bell-markall');
        var minimize = wrap.querySelector('.notifier-bell-minimize');
        var restore  = wrap.querySelector('.notifier-bell-restore');
        var settings = wrap.querySelector('.notifier-bell-settings');
        var tabs     = wrap.querySelectorAll('.notifier-bell-tab');

        btn.addEventListener('click', function(e) {
            e.stopPropagation();
            if (wrap.classList.contains('is-collapsed')) {
                setCollapsed(wrap, false);
                panel.hidden = false;
                btn.setAttribute('aria-expanded', 'true');
                refresh();
                return;
            }
            var open = !panel.hidden;
            panel.hidden = open;
            btn.setAttribute('aria-expanded', String(!open));
            if (!open) refresh();
        });

        if (restore) {
            restore.addEventListener('click', function(e) {
                e.stopPropagation();
                setCollapsed(wrap, false);
                panel.hidden = false;
                btn.setAttribute('aria-expanded', 'true');
                refresh();
            });
        }

        if (minimize) {
            minimize.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                setCollapsed(wrap, true);
            });
        }

        tabs.forEach(function(tab) {
            tab.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                var t = tab.dataset.tab;
                state.tab = VALID_TABS.indexOf(t) >= 0 ? t : 'all';
                saveTab(state.tab);
                render();
            });
        });

        if (settings) {
            settings.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                openPreferences();
            });
        }

        document.addEventListener('click', function(e) {
            if (panel.hidden) return;
            if (wrap.contains(e.target)) return;
            panel.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
        });

        list.addEventListener('click', function(e) {
            // Let the browser open the link in a new tab or window.
            if ((e.ctrlKey || e.metaKey || e.shiftKey) && e.target.closest('a')) return;

            var subLi = e.target.closest('.notifier-bell-sub-item');
            if (subLi) {
                e.stopPropagation();
                var subId = parseInt(subLi.dataset.id, 10);
                if (!subId) return;

                var subToggle = e.target.closest('.notifier-bell-item-toggle');
                if (subToggle) {
                    e.preventDefault();
                    fireMarkRead(subId).then(refresh);
                    return;
                }

                var subUrl = subLi.dataset.url;
                if (subUrl && isSameOrigin(subUrl)) {
                    e.preventDefault();
                    fireMarkRead(subId).then(function() {
                        window.location.href = subUrl;
                    });
                } else {
                    fireMarkRead(subId).then(refresh);
                }
                return;
            }

            var groupLi = e.target.closest('.notifier-bell-group');
            if (!groupLi) return;
            var key = groupLi.dataset.key;
            if (!key) return;

            var expandBtn = e.target.closest('.notifier-bell-group-expand');
            if (expandBtn) {
                e.preventDefault();
                e.stopPropagation();
                if (state.expanded.has(key)) state.expanded.delete(key);
                else                         state.expanded.add(key);
                render();
                return;
            }

            var toggleBtn = e.target.closest('.notifier-bell-item-toggle');
            if (toggleBtn) {
                e.preventDefault();
                e.stopPropagation();
                fireMarkGroupRead(key).then(refresh);
                return;
            }

            // Body click → navigate
            var url = groupLi.dataset.url;
            if (url && isSameOrigin(url)) {
                e.preventDefault();
                fireMarkGroupRead(key).then(function() {
                    window.location.href = url;
                });
            } else {
                fireMarkGroupRead(key).then(refresh);
            }
        });

        markAll.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();

            fetchJson(BASE_URL + '/ajax/markallread.php?tab=' + encodeURIComponent(state.tab))
                .then(refresh)
                .catch(function(err) {
                    if (window.console) console.error('[notifier] mark all as read failed:', err);
                });
        });
    }

    // ---------------------------------------------------------------- polling

    // Counters of the last poll, kept in localStorage so that page loads and
    // other tabs compare with the same ones. In-memory copy if it is blocked.
    function swapCounts(key, counts) {
        var previous = lastUnreadByTab;
        lastUnreadByTab = counts;
        try {
            previous = JSON.parse(localStorage.getItem(key)) || previous;
            localStorage.setItem(key, JSON.stringify(counts));
        } catch (e) { /* ignore */ }
        return previous;
    }

    function refresh() {
        // Background tabs do not need live updates; the visibilitychange
        // handler refreshes as soon as the tab is shown again.
        if (document.hidden) return;
        if (pollInFlight) {
            // The running poll may predate the change that asked for this one.
            refreshQueued = true;
            return;
        }
        pollInFlight = true;
        fetchJson(BASE_URL + '/ajax/list.php').then(function(data) {
            state.items        = (data && data.items) || [];
            state.unreadByTab       = (data && data.unread_by_tab) || { new: 0, mine: 0, team: 0, other: 0, resolved: 0, closed: 0, ended: 0 };
            state.canSeeOthers      = !!(data && data.can_see_others);
            state.showResolved      = data && data.show_resolved !== undefined ? !!data.show_resolved : true;
            state.showClosed        = data && data.show_closed !== undefined ? !!data.show_closed : true;
            state.resolvedClosedStyle = (data && data.resolved_closed_style) || 'separate';
            state.soundEnabled      = data && data.sound_enabled !== undefined ? !!data.sound_enabled : true;
            state.soundByTab = {
                new:   data && data.sound_new   !== undefined ? !!data.sound_new   : true,
                mine:  data && data.sound_mine  !== undefined ? !!data.sound_mine  : true,
                team:  data && data.sound_team  !== undefined ? !!data.sound_team  : true,
                other: data && data.sound_other !== undefined ? !!data.sound_other : true,
                ended: data && data.sound_ended !== undefined ? !!data.sound_ended : false,
            };

            // Recalculate unread counts excluding hidden categories
            if (!state.showResolved) {
                state.unreadByTab.resolved = 0;
            }
            if (!state.showClosed) {
                state.unreadByTab.closed = 0;
            }
            // ended tab badge = resolved + closed
            state.unreadByTab.ended = (state.unreadByTab.resolved || 0) + (state.unreadByTab.closed || 0);
            // Recalculate total
            state.unreadGroups = state.unreadByTab.new + state.unreadByTab.mine +
                                 state.unreadByTab.team + state.unreadByTab.other +
                                 state.unreadByTab.ended;

            // Play sound when new notifications arrive — check per-tab sound preferences.
            // No previous counters = first load ever for this user: stay silent.
            var previous = swapCounts(LS_COUNTS_KEY + (data && data.counts_scope), state.unreadByTab);
            if (previous && state.soundEnabled) {
                var shouldPlay = ['new', 'mine', 'team', 'other', 'ended'].some(function(tab) {
                    return state.soundByTab[tab] && state.unreadByTab[tab] > (previous[tab] || 0);
                });
                if (shouldPlay) { playNotificationSound(); }
            }

            render();
        }).catch(function(err) {
            // Session expired or access revoked: polling would only keep
            // hitting the server with failing requests.
            if (err && (err.status === 401 || err.status === 403)) {
                stopPolling();
            }
            /* otherwise leave previous state intact */
        }).then(function() {
            pollInFlight = false;
            if (refreshQueued) {
                refreshQueued = false;
                refresh();
            }
        });
    }

    function onVisibilityChange() {
        if (document.hidden) return;
        if (pollTimer) refresh();
        else           startPolling(); // stopped by a 401/403: try again
    }

    function startPolling() {
        if (pollTimer) return;
        refresh();
        // A tick during a slow poll is skipped, not queued: never pile up load.
        pollTimer = setInterval(function() { if (!pollInFlight) refresh(); }, POLL_INTERVAL_MS);
        document.addEventListener('visibilitychange', onVisibilityChange);
    }

    // The visibilitychange listener stays, so coming back to the tab retries.
    function stopPolling() {
        clearInterval(pollTimer);
        pollTimer = null;
    }

    // ---------------------------------------------------------------- boot

    // If the current page is a ticket form, mark that ticket as read
    // in the bell — covers the case where the user opens a ticket directly
    // from the GLPI list instead of clicking through the bell dropdown.
    function markCurrentTicketRead() {
        var match = window.location.href.match(/ticket\.form\.php.*[?&]id=(\d+)/i);
        if (!match) { return Promise.resolve(); }
        var ticketId = parseInt(match[1], 10);
        if (!ticketId) { return Promise.resolve(); }

        // Mark all stored notifications for this ticket immediately (covers all categories)
        // This runs right away without waiting for state.items to be populated
        var stored = fetchJson(BASE_URL + '/ajax/markread.php?ticket_id=' + ticketId)
            .catch(function() {});

        // Also try reactive mark (covers unassigned tickets)
        var reactive = fetchJson(BASE_URL + '/ajax/markreadreactive.php?tickets_id=' + ticketId)
            .catch(function() {});

        return Promise.all([stored, reactive]);
    }

    function mountAndStart() {
        installBell();
        var wrap = document.querySelector('.notifier-bell-wrap');

        var onNotificationsPage = window.location.pathname.indexOf('/plugins/notifier/front/notifications.php') !== -1;
        if (onNotificationsPage) {
            // Minimize when on full notifications page
            if (wrap) setCollapsed(wrap, true);
            try { sessionStorage.setItem('notifier:from_page', '1'); } catch(e) {}
        } else {
            // Reopen if coming from notifications page
            var fromPage = false;
            try { fromPage = sessionStorage.getItem('notifier:from_page') === '1'; } catch(e) {}
            if (fromPage) {
                try { sessionStorage.removeItem('notifier:from_page'); } catch(e) {}
                if (wrap) setCollapsed(wrap, false);
            } else if (wrap && isStoredCollapsed()) {
                setCollapsed(wrap, true);
            }
        }

        // Unlock audio API on first user interaction — browsers block
        // autoplay until the user clicks something on the page.
        document.addEventListener('click', function unlockAudio() {
            try {
                var a = new Audio();
                a.play().catch(function() {});
            } catch (e) {}
            document.removeEventListener('click', unlockAudio);
        }, { once: true });

        // Poll afterwards, or the ticket just opened could ring and show as unread.
        markCurrentTicketRead().then(startPolling);
    }

    function boot() {
        BASE_URL = resolveBaseUrl();
        // Hydrate T before mount so the first paint is in-language.
        fetchJson(BASE_URL + '/ajax/i18n.php')
            .then(function(dict) {
                Object.keys(dict || {}).forEach(function(k) { T[k] = dict[k]; });
            })
            .catch(function() { /* English fallbacks */ })
            .then(mountAndStart);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
