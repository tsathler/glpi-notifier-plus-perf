<?php

if (!defined('GLPI_ROOT')) {
    include(dirname(__DIR__, 3) . '/inc/includes.php');
}

Session::checkLoginUser();

Html::header(
    __('Notifications', 'notifier'),
    $_SERVER['PHP_SELF'],
    'helpdesk',
    'notifier',
    'notifications'
);

$users_id       = (int)Session::getLoginUserID();
$can_see_others = GlpiPlugin\Notifier\Notification::canSeeOthers($users_id);
$prefs          = GlpiPlugin\Notifier\Notification::getPreferences($users_id);
$show_resolved  = (bool)($prefs['show_resolved'] ?? 1);
$show_closed    = (bool)($prefs['show_closed'] ?? 1);
$tabs           = ['all' => __('All', 'notifier'), 'new' => __('New', 'notifier'), 'mine' => __('Mine', 'notifier'), 'team' => __('Team', 'notifier')];
if ($can_see_others) {
    $tabs['other'] = __('Others', 'notifier');
}
if ($prefs['resolved_closed_style'] === 'ended') {
    if ($show_resolved || $show_closed) {
        $tabs['ended'] = __('Ended', 'notifier');
    }
} else {
    if ($show_resolved) {
        $tabs['resolved'] = __('Resolved', 'notifier');
    }
    if ($show_closed) {
        $tabs['closed'] = __('Closed', 'notifier');
    }
}
$priority_names = [];
for ($i = 1; $i <= 6; $i++) {
    $priority_names[$i] = CommonITILObject::getPriorityName($i);
}

// URLs defined in JS via CFG_GLPI to avoid Plugin::getWebDir issues
?>

<div class="notifier-ui notifier-page" data-notifier-theme="<?= htmlspecialchars($prefs['panel_theme']) ?>">

  <div class="notifier-page-bar">
    <div class="notifier-page-title">
      <a href="javascript:history.back()" class="notifier-icon-btn" title="<?= htmlspecialchars(__('Back')) ?>" aria-label="<?= htmlspecialchars(__('Back')) ?>">
        <i class="ti ti-arrow-left"></i>
      </a>
      <h1><?= __('Notifications', 'notifier') ?></h1>
      <span class="notifier-tag notifier-tag-unread" id="notifier-unread" hidden></span>
    </div>
    <label class="notifier-page-check">
      <input type="checkbox" id="notifier-show-read">
      <?= __('Show read', 'notifier') ?>
    </label>
    <select class="notifier-select" id="notifier-filter-type" aria-label="<?= htmlspecialchars(__('Status')) ?>">
      <option value=""><?= __('All statuses', 'notifier') ?></option>
      <?php foreach (Ticket::getAllStatusArray() as $status => $label): ?>
      <option value="<?= (int)$status ?>"><?= htmlspecialchars($label) ?></option>
      <?php endforeach; ?>
    </select>
    <select class="notifier-select" id="notifier-filter-period" aria-label="<?= htmlspecialchars(__('Period', 'notifier')) ?>">
      <option value=""><?= __('All periods', 'notifier') ?></option>
      <option value="today"><?= __('Today', 'notifier') ?></option>
      <option value="week"><?= __('Last 7 days', 'notifier') ?></option>
      <option value="month"><?= __('Last 30 days', 'notifier') ?></option>
    </select>
    <button type="button" class="notifier-btn" id="notifier-mark-all-read">
      <i class="ti ti-checks"></i><?= __('Mark all as read', 'notifier') ?>
    </button>
  </div>

  <div class="notifier-page-bar">
    <div class="notifier-tabs" id="notifier-tabs">
      <?php foreach ($tabs as $tab => $label): ?>
      <button type="button" class="notifier-tab<?= $tab === 'all' ? ' is-active' : '' ?>" data-tab="<?= $tab ?>" aria-pressed="<?= $tab === 'all' ? 'true' : 'false' ?>">
        <span><?= htmlspecialchars($label) ?></span><span class="tab-badge" hidden>0</span>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="notifier-page-error" id="notifier-page-error" role="alert" hidden></div>

  <ul id="notifier-rows" role="list">
    <li class="notifier-state"><span><?= __('Loading...') ?></span></li>
  </ul>

  <div class="notifier-page-bar notifier-page-footer">
    <span id="notifier-count-label"></span>
    <div class="notifier-page-pages">
      <div id="notifier-pagination" class="notifier-page-pages"></div>
      <select class="notifier-select" id="notifier-per-page" aria-label="<?= htmlspecialchars(__('Items per page', 'notifier')) ?>">
        <option value="10">10</option>
        <option value="25">25</option>
        <option value="50">50</option>
      </select>
    </div>
  </div>

</div>

<script>
(function() {
    var notifierBase = (typeof window.CFG_GLPI === 'object' && window.CFG_GLPI && window.CFG_GLPI.root_doc)
        ? window.CFG_GLPI.root_doc + '/plugins/notifier'
        : '/plugins/notifier';
    var ajaxUrl  = notifierBase + '/ajax/notifications_page.php';
    var csrfUrl  = notifierBase + '/ajax/csrftoken.php';
    var state = { tab: 'all', type: '', period: '', show_read: 0, page: 1, per_page: 10 };

    // Only GETs carry X-Requested-With: with it, GLPI expects the CSRF token of a
    // POST in a header instead of the body.
    function request(url, options) {
        return fetch(url, options || {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function(r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json(); // an expired session may answer with the login page: rejects too
        });
    }

    function showError(e) {
        console.error(e);
        var box = document.getElementById('notifier-page-error');
        box.textContent = <?= json_encode(__('The request failed. Reload the page: your session may have expired.', 'notifier'), JSON_HEX_TAG) ?>;
        box.hidden = false;
    }

    var loadSeq = 0;

    function load() {
        var seq = ++loadSeq;
        var params = new URLSearchParams({
            tab:       state.tab,
            type:      state.type,
            period:    state.period,
            show_read: state.show_read,
            page:      state.page,
            per_page:  state.per_page,
        });
        request(ajaxUrl + '?' + params)
            .then(function(data) {
                if (seq !== loadSeq) return; // a newer request is on its way
                document.getElementById('notifier-page-error').hidden = true;
                render(data);
            })
            .catch(function(e) {
                if (seq !== loadSeq) return;
                if (!window._lastRenderData) document.getElementById('notifier-rows').innerHTML = '';
                showError(e);
            });
    }

    function render(data) {
        window._lastRenderData = data;
        // Badges come from server already deduplicated per unique ticket
        renderBadges(data.unread_by_tab);
        renderRows(data.items);
        renderPagination(data.page, data.total_pages, data.total, data.per_page);
    }

    function renderBadges(byTab) {
        document.querySelectorAll('#notifier-tabs [data-tab]').forEach(function(btn) {
            var badge = btn.querySelector('.tab-badge');
            badge.textContent = byTab[btn.dataset.tab] || 0;
            badge.hidden = !byTab[btn.dataset.tab];
        });
        var unread = document.getElementById('notifier-unread');
        unread.textContent = byTab.all + ' ' + <?= json_encode(__('unread', 'notifier'), JSON_HEX_TAG) ?>;
        unread.hidden = !byTab.all;
    }

    function formatDate(dateStr) {
        return dateStr ? new Date(dateStr.replace(' ', 'T')).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'short', timeStyle: 'short' }) : '';
    }

    function esc(str) {
        return String(str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    var expandedGroups = {};
    var statusLabels = <?= json_encode(Ticket::getAllStatusArray() + Change::getAllStatusArray() + Problem::getAllStatusArray(), JSON_HEX_TAG) ?>;
    var prioLabels   = <?= json_encode($priority_names, JSON_HEX_TAG) ?>;
    var itemTypes    = <?= json_encode(['Change' => Change::getTypeName(1), 'Problem' => Problem::getTypeName(1), 'ProjectTask' => ProjectTask::getTypeName(1)], JSON_HEX_TAG) ?>;

    function renderRows(items) {
        var list = document.getElementById('notifier-rows');
        if (!items.length) {
            list.innerHTML = '<li class="notifier-state"><span class="notifier-ico is-ok"><i class="ti ti-check"></i></span><strong>'
                + esc(<?= json_encode(__('No notifications', 'notifier'), JSON_HEX_TAG) ?>) + '</strong></li>';
            return;
        }
        // sub_events only come in the "combined" style
        list.innerHTML = items.map(function(item) {
            var subs = expandedGroups[item.itemtype + ':' + item.items_id] && item.sub_events || [];
            return buildRow(item) + subs.map(function(ev) { return buildRow(ev, true); }).join('');
        }).join('');
    }

    function actionButton(cls, icon, label, extra) {
        return '<button type="button" class="notifier-icon-btn ' + cls + '" title="' + esc(label) + '" aria-label="' + esc(label) + '"' + (extra || '')
            + '><i class="ti ' + icon + '"></i></button>';
    }

    function buildRow(item, isSub) {
        var icon   = (window.notifierEventIcons || {})[item.event] || 'ti-bell';
        var number = (itemTypes[item.itemtype] ? itemTypes[item.itemtype] + ' ' : '') + '#' + item.items_id;
        var openLabel = <?= json_encode(__('Open in a new tab', 'notifier'), JSON_HEX_TAG) ?>;

        var actions = '';
        if (!isSub && item.sub_events) {
            var expanded = !!expandedGroups[item.itemtype + ':' + item.items_id];
            actions += actionButton('notifier-expand-group', expanded ? 'ti-chevron-up' : 'ti-chevron-down',
                expanded ? <?= json_encode(__('Collapse', 'notifier'), JSON_HEX_TAG) ?> : <?= json_encode(__('Expand', 'notifier'), JSON_HEX_TAG) ?>,
                ' aria-expanded="' + expanded + '"');
        }
        if (!isSub && item.category === 'new' && item.itemtype === 'Ticket') {
            actions += actionButton('notifier-assign-me', 'ti-user-plus', <?= json_encode(__('Take ticket', 'notifier'), JSON_HEX_TAG) ?>);
        }
        actions += item.is_read
            ? actionButton('notifier-toggle-read', 'ti-arrow-back-up', <?= json_encode(__('Mark as unread', 'notifier'), JSON_HEX_TAG) ?>)
            : actionButton('notifier-toggle-read', 'ti-check', <?= json_encode(__('Mark as read', 'notifier'), JSON_HEX_TAG) ?>);
        actions += '<a href="' + esc(item.url) + '" target="_blank" rel="noopener" class="notifier-icon-btn" title="' + esc(openLabel) + '" aria-label="' + esc(openLabel) + '"><i class="ti ti-external-link"></i></a>';

        return '<li class="notifier-page-row' + (item.is_read ? '' : ' is-unread') + (isSub ? ' is-sub' : '') + '" data-id="' + item.id
            + '" data-read="' + (item.is_read ? 1 : 0) + '" data-items-id="' + item.items_id + '" data-itemtype="' + esc(item.itemtype) + '">'
            + '<span class="notifier-ico" data-event="' + esc(item.event) + '"><i class="ti ' + icon + '"></i></span>'
            + '<div><a class="notifier-page-row-title" href="' + esc(item.url) + '">' + esc(item.title) + '</a>'
            +   '<small>' + esc(number) + ' · ' + (item.actor_name ? '<strong>' + esc(item.actor_name) + '</strong> ' : '') + esc(item.message)
            +   (!isSub && item.update_count > 1 ? ' · ' + esc(<?= json_encode(__('{n} updates', 'notifier'), JSON_HEX_TAG) ?>.replace('{n}', item.update_count)) : '') + '</small></div>'
            + '<div class="notifier-page-cells">'
            +   '<span>' + esc(item.entity) + '</span>'
            +   '<div class="notifier-page-tags">'
            +     (statusLabels[item.ticket_status] ? '<span class="notifier-tag" data-status="' + item.ticket_status + '">' + esc(statusLabels[item.ticket_status]) + '</span>' : '')
            +     (item.priority >= 4 ? '<span class="notifier-tag" data-priority="' + item.priority + '">' + esc(prioLabels[item.priority]) + '</span>' : '')
            +   '</div>'
            +   '<span>' + esc(formatDate(item.date_creation)) + '</span>'
            + '</div>'
            + '<div class="notifier-page-actions">' + actions + '</div></li>';
    }

    document.getElementById('notifier-rows').addEventListener('click', function(e) {
        var btn = e.target.closest('button');
        if (!btn) return;
        var row = btn.closest('.notifier-page-row');
        if (btn.classList.contains('notifier-expand-group')) {
            var key = row.dataset.itemtype + ':' + row.dataset.itemsId;
            expandedGroups[key] = !expandedGroups[key];
            renderRows(window._lastRenderData.items);
        } else if (btn.classList.contains('notifier-assign-me')) {
            assignMe(row, btn);
        } else {
            toggleRead(row.dataset.id, parseInt(row.dataset.read), row);
        }
    });

    function assignMe(row, btn) {
        btn.disabled = true;
        getCsrf(function(token) {
            return request(notifierBase + '/ajax/assignme.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'items_id=' + row.dataset.itemsId + '&itemtype=' + row.dataset.itemtype + '&_glpi_csrf_token=' + token
            }).then(function(data) {
                if (data.success) {
                    btn.innerHTML = '<i class="ti ti-check"></i>';
                    setTimeout(load, 800);
                } else {
                    btn.disabled = false;
                    alert(data.message);
                }
            });
        }).catch(function(e) {
            btn.disabled = false;
            showError(e);
        });
    }

    function renderPagination(page, totalPages, total, perPage) {
        var label = document.getElementById('notifier-count-label');
        var from  = (page-1)*perPage + 1;
        var to    = Math.min(page*perPage, total);
        label.textContent = total > 0
            ? <?= json_encode(__('Showing', 'notifier'), JSON_HEX_TAG) ?> + ' ' + from + '-' + to + ' ' + <?= json_encode(__('of', 'notifier'), JSON_HEX_TAG) ?> + ' ' + total
            : <?= json_encode(__('No notifications', 'notifier'), JSON_HEX_TAG) ?>;

        var pag = document.getElementById('notifier-pagination');
        pag.innerHTML = '';
        if (totalPages <= 1) return;

        function mkBtn(label, p, disabled, active, name) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'notifier-btn' + (active ? ' notifier-btn-primary' : '');
            if (active) b.setAttribute('aria-current', 'page');
            if (name) b.setAttribute('aria-label', name);
            b.textContent = label;
            b.disabled = disabled;
            if (!disabled) b.addEventListener('click', function() { state.page = p; load(); });
            return b;
        }

        pag.appendChild(mkBtn('‹', page-1, page===1, false, <?= json_encode(__('Previous'), JSON_HEX_TAG) ?>));
        var start = Math.max(1, page-2), end = Math.min(totalPages, page+2);
        for (var i = start; i <= end; i++) {
            pag.appendChild(mkBtn(i, i, false, i===page));
        }
        pag.appendChild(mkBtn('›', page+1, page===totalPages, false, <?= json_encode(__('Next'), JSON_HEX_TAG) ?>));
    }

    function getCsrf(cb) {
        return request(csrfUrl).then(function(d) { return cb(d.token); });
    }

    function toggleRead(id, isRead, row) {
        // Negative ids are unassigned tickets without a stored row (same rule as the bell).
        if (id < 0) {
            request(notifierBase + '/ajax/markreadreactive.php?tickets_id=' + (-id))
                .then(load)
                .catch(showError);
            return;
        }
        getCsrf(function(token) {
            var endpoint = isRead
                ? notifierBase + '/ajax/markunread.php'
                : notifierBase + '/ajax/markread.php';
            // Pass ticket_id + itemtype to mark ALL notifications of this item at once
            var ticketId = row.dataset.itemsId || '';
            var body = 'id=' + id + '&_glpi_csrf_token=' + token;
            if (!isRead && ticketId) {
                body += '&ticket_id=' + ticketId + '&itemtype=' + encodeURIComponent(row.dataset.itemtype);
            }
            return request(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body
            }).then(load);
        }).catch(showError);
    }

    document.getElementById('notifier-tabs').addEventListener('click', function(e) {
        var btn = e.target.closest('[data-tab]');
        if (!btn) return;
        document.querySelectorAll('#notifier-tabs [data-tab]').forEach(function(b) {
            b.classList.toggle('is-active', b === btn);
            b.setAttribute('aria-pressed', String(b === btn));
        });
        state.tab = btn.dataset.tab;
        state.page = 1;
        load();
    });

    document.getElementById('notifier-filter-type').addEventListener('change', function() {
        state.type = this.value; state.page = 1; load();
    });
    document.getElementById('notifier-filter-period').addEventListener('change', function() {
        state.period = this.value; state.page = 1; load();
    });
    document.getElementById('notifier-show-read').addEventListener('change', function() {
        state.show_read = this.checked ? 1 : 0; state.page = 1; load();
    });
    document.getElementById('notifier-per-page').addEventListener('change', function() {
        state.per_page = parseInt(this.value); state.page = 1; load();
    });

    document.getElementById('notifier-mark-all-read').addEventListener('click', function() {
        getCsrf(function(token) {
            return request(notifierBase + '/ajax/markallread.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: '_glpi_csrf_token=' + token + '&tab=' + encodeURIComponent(state.tab)
            }).then(load);
        }).catch(showError);
    });

    // notifier.js (icons) loads at the end of the page
    document.addEventListener('DOMContentLoaded', load);

    // Auto-refresh every 60 seconds (same interval as the bell)
    setInterval(function() {
        // Only refresh if page is visible
        if (!document.hidden) {
            load();
        }
    }, 60000);
})();
</script>

<?php
Html::footer();
