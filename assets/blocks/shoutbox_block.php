<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\ShoutboxService;
use JH\Http;
use JH\Init\Init;
use JH\Theme\Template as T;
use JH\User\Permissions;

$curuser = Http::getSession('CURUSER', Config::guests());
$uid = (int) (\is_array($curuser) ? ($curuser['id'] ?? 0) : 0);
if ($uid > 0 && ($curuser['hideshoutbox'] ?? 'no') === 'yes') {
    return;
}

$svc = new ShoutboxService();
if (!$svc->canView($curuser)) {
    return;
}

$settings = $svc->settings();
$mute = $uid > 0 ? $svc->activeMute($uid) : null;
$canPost = $svc->canPost($curuser) && $mute === null;
$canModerate = $svc->canModerate($curuser);
$canStaffManage = $uid > 0 && (Permissions::can($curuser, 'admin.full') || Permissions::can($curuser, 'staff.shoutbox.manage'));
$listing = $svc->listMessages($curuser);
$items = $listing['rows'];
$csrfToken = (string) (Init::getToken() ?: '');
$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

T::beginBlock($lang->trans('shoutbox', [], 'common'));

echo '<div id="jh-shoutbox" class="jh-shoutbox"'
    . ' data-refresh="' . (int) $settings['refresh'] . '"'
    . ' data-max-length="' . (int) $settings['max_length'] . '"'
    . ' data-can-post="' . ($canPost ? '1' : '0') . '"'
    . ' data-can-moderate="' . ($canModerate ? '1' : '0') . '"'
    . ' data-csrf="' . $e($csrfToken) . '">';

if ($settings['announcement'] !== '') {
    echo '<div id="jh-shoutbox-announcement" class="alert theme-info py-2 px-3 small mb-2 d-flex align-items-center gap-2">'
        . '<i class="bi bi-megaphone-fill flex-shrink-0" aria-hidden="true"></i>'
        . '<span>' . $e($settings['announcement']) . '</span>'
        . '</div>';
}

echo '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">';
echo '<span class="small fg-2">'
    . ($settings['refresh'] >= 5
        ? 'Auto-refresh: ' . (int) $settings['refresh'] . 's'
        : 'Manual refresh')
    . '</span>';
echo '<div class="d-flex align-items-center gap-2">';
if ($canModerate) {
    echo '<button type="button" id="jh-shoutbox-purge" class="btn-outline theme-danger btn-sm" title="Purge all shouts">'
        . '<i class="bi bi-trash3 me-1" aria-hidden="true"></i>Purge</button>';
}
if ($canStaffManage) {
    echo '<a href="/staffpanel/shoutbox/" class="btn-outline theme-secondary btn-sm" title="Shoutbox Settings">'
        . '<i class="bi bi-sliders" aria-hidden="true"></i></a>';
}
echo '<button type="button" id="jh-shoutbox-refresh" class="btn-outline theme-secondary btn-sm" title="Refresh">'
    . '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i></button>';
echo '</div></div>';

if ($canModerate) {
    echo '<div id="jh-shoutbox-mute-bar" class="border rounded-3 p-2 mb-2 bg-1 d-none">'
        . '<div class="d-flex flex-wrap align-items-center gap-2">'
        . '<span class="small fw-semibold">Mute <span id="jh-sb-mute-user"></span>:</span>'
        . '<input type="hidden" id="jh-sb-mute-uid" value="0">'
        . '<select id="jh-sb-mute-min" class="form-control form-control-sm" style="width:auto;">'
        . '<option value="15">15 min</option>'
        . '<option value="60" selected>1 hour</option>'
        . '<option value="1440">24 hours</option>'
        . '<option value="10080">7 days</option>'
        . '<option value="0">Permanent</option>'
        . '</select>'
        . '<input type="text" id="jh-sb-mute-reason" class="form-control form-control-sm flex-grow-1" maxlength="200" placeholder="Reason (optional)" style="min-width:140px;">'
        . '<button type="button" id="jh-sb-mute-confirm" class="btn-solid theme-warning btn-sm">Mute</button>'
        . '<button type="button" id="jh-sb-mute-cancel" class="btn-outline theme-secondary btn-sm">Cancel</button>'
        . '</div></div>';
}

echo '<div id="jh-shoutbox-list" class="list-group list-group-flush border rounded-3 mb-2" style="max-height: 320px; overflow-y: auto;">';
if ($items === []) {
    echo '<div class="list-group-item text-center fg-2 small py-4">No shouts yet. Say hello!</div>';
} else {
    foreach ($items as $item) {
        $id = (int) $item['id'];
        $targetUid = (int) $item['user_id'];
        $uname = $e((string) $item['username']);
        echo '<div class="list-group-item py-2 px-3 d-flex align-items-start gap-2" data-sb-id="' . $id . '">'
            . '<img src="' . $e((string) $item['avatar']) . '" alt="' . $uname . '" width="28" height="28" class="rounded-circle object-fit-cover flex-shrink-0 mt-1" loading="lazy" decoding="async">'
            . '<div class="flex-grow-1 text-break" style="min-width:0;">'
            . '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2">'
            . '<div class="small">' . $item['user_html'] . ' <span class="fg-2 ms-1">' . $item['time_tag'] . '</span></div>';
        if (!empty($item['can_delete']) || !empty($item['can_mute'])) {
            echo '<div class="d-inline-flex align-items-center gap-1">';
            if (!empty($item['can_mute'])) {
                echo '<button type="button" class="btn-outline theme-warning btn-sm py-0 px-1" data-sb-mute="' . $targetUid . '" data-sb-user="' . $uname . '" title="Mute user">'
                    . '<i class="bi bi-volume-mute-fill" aria-hidden="true"></i></button>';
            }
            if (!empty($item['can_delete'])) {
                echo '<button type="button" class="btn-outline theme-danger btn-sm py-0 px-1" data-sb-delete="' . $id . '" title="Delete shout">'
                    . '<i class="bi bi-trash" aria-hidden="true"></i></button>';
            }
            echo '</div>';
        }
        echo '</div>'
            . '<div class="small mt-1">' . $item['message_html'] . '</div>'
            . '</div></div>';
    }
}
echo '</div>';

echo '<div id="jh-shoutbox-status" class="small mb-2 d-none" role="status" aria-live="polite"></div>';

if ($mute !== null) {
    $until = $mute['expires_at'] !== null ? (' until ' . $e((string) $mute['expires_at'])) : ' permanently';
    $reason = $mute['reason'] !== '' ? (' (' . $e((string) $mute['reason']) . ')') : '';
    echo '<div class="alert theme-warning small py-2 px-3 mb-0">'
        . '<i class="bi bi-volume-mute-fill me-1" aria-hidden="true"></i>'
        . 'You are muted from the shoutbox' . $until . $reason . '.'
        . '</div>';
} elseif ($canPost) {
    $maxLen = (int) $settings['max_length'];
    echo '<form id="jh-shoutbox-form" class="d-flex flex-wrap align-items-center gap-2">'
        . '<label for="jh-shoutbox-input" class="visually-hidden">Shoutbox message</label>'
        . '<input id="jh-shoutbox-input" type="text" name="message" class="form-control form-control-sm flex-grow-1" maxlength="' . $maxLen . '" placeholder="Write a shout..." autocomplete="off" required>'
        . '<span id="jh-shoutbox-count" class="small fg-2 text-nowrap">0/' . $maxLen . '</span>'
        . '<button type="submit" id="jh-shoutbox-send" class="btn-solid theme-primary btn-sm">'
        . '<i class="bi bi-send-fill me-1" aria-hidden="true"></i>Send</button>'
        . '</form>';
} elseif ($uid <= 0) {
    echo '<div class="small fg-2">Sign in to post in the shoutbox.</div>';
}

echo '</div>';

T::endBlock();

static $shoutboxJsAdded = false;
if (!$shoutboxJsAdded) {
    $shoutboxJsAdded = true;
    $js = <<<'JS'
(function () {
    const root = document.getElementById('jh-shoutbox');
    if (!root) return;

    const listEl = document.getElementById('jh-shoutbox-list');
    const formEl = document.getElementById('jh-shoutbox-form');
    const inputEl = document.getElementById('jh-shoutbox-input');
    const countEl = document.getElementById('jh-shoutbox-count');
    const statusEl = document.getElementById('jh-shoutbox-status');
    const refreshBtn = document.getElementById('jh-shoutbox-refresh');
    const purgeBtn = document.getElementById('jh-shoutbox-purge');
    const muteBar = document.getElementById('jh-shoutbox-mute-bar');
    const muteUid = document.getElementById('jh-sb-mute-uid');
    const muteUser = document.getElementById('jh-sb-mute-user');
    const muteMin = document.getElementById('jh-sb-mute-min');
    const muteReason = document.getElementById('jh-sb-mute-reason');
    const muteConfirm = document.getElementById('jh-sb-mute-confirm');
    const muteCancel = document.getElementById('jh-sb-mute-cancel');

    const csrf = root.dataset.csrf || '';
    const maxLen = parseInt(root.dataset.maxLength || '300', 10) || 300;
    const refreshSec = parseInt(root.dataset.refresh || '15', 10) || 0;
    let busy = false;
    let timer = null;

    const applyTimeago = () => {
        if (listEl && typeof window.Timeago === 'function') {
            new window.Timeago(listEl.querySelectorAll('time.timeago'));
        }
    };

    const showStatus = (msg, isError) => {
        if (!statusEl) return;
        if (!msg) {
            statusEl.textContent = '';
            statusEl.className = 'small mb-2 d-none';
            return;
        }
        statusEl.textContent = msg;
        statusEl.className = 'small mb-2 ' + (isError ? 'fg-danger' : 'fg-success');
    };

    const renderItems = (items) => {
        if (!listEl) return;
        listEl.innerHTML = '';
        if (!Array.isArray(items) || items.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'list-group-item text-center fg-2 small py-4';
            empty.textContent = 'No shouts yet. Say hello!';
            listEl.appendChild(empty);
            return;
        }
        items.forEach((item) => {
            const row = document.createElement('div');
            row.className = 'list-group-item py-2 px-3 d-flex align-items-start gap-2';
            row.dataset.sbId = String(item.id || 0);

            const img = document.createElement('img');
            img.src = item.avatar || '';
            img.alt = item.username || '';
            img.width = 28;
            img.height = 28;
            img.className = 'rounded-circle object-fit-cover flex-shrink-0 mt-1';
            img.loading = 'lazy';
            row.appendChild(img);

            const body = document.createElement('div');
            body.className = 'flex-grow-1 text-break';
            body.style.minWidth = '0';

            const top = document.createElement('div');
            top.className = 'd-flex flex-wrap align-items-center justify-content-between gap-2';

            const meta = document.createElement('div');
            meta.className = 'small';
            meta.innerHTML = (item.user_html || '') + ' <span class="fg-2 ms-1">' + (item.time_tag || '') + '</span>';
            top.appendChild(meta);

            if (item.can_delete || item.can_mute) {
                const actions = document.createElement('div');
                actions.className = 'd-inline-flex align-items-center gap-1';
                if (item.can_mute) {
                    const mb = document.createElement('button');
                    mb.type = 'button';
                    mb.className = 'btn-outline theme-warning btn-sm py-0 px-1';
                    mb.dataset.sbMute = String(item.user_id || 0);
                    mb.dataset.sbUser = item.username || '';
                    mb.title = 'Mute user';
                    mb.innerHTML = '<i class="bi bi-volume-mute-fill" aria-hidden="true"></i>';
                    actions.appendChild(mb);
                }
                if (item.can_delete) {
                    const db = document.createElement('button');
                    db.type = 'button';
                    db.className = 'btn-outline theme-danger btn-sm py-0 px-1';
                    db.dataset.sbDelete = String(item.id || 0);
                    db.title = 'Delete shout';
                    db.innerHTML = '<i class="bi bi-trash" aria-hidden="true"></i>';
                    actions.appendChild(db);
                }
                top.appendChild(actions);
            }

            const msg = document.createElement('div');
            msg.className = 'small mt-1';
            msg.innerHTML = item.message_html || '';

            body.appendChild(top);
            body.appendChild(msg);
            row.appendChild(body);
            listEl.appendChild(row);
        });
        applyTimeago();
    };

    const postAction = async (url, params) => {
        const body = new URLSearchParams(params || {});
        const resp = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-CSRF-Token': csrf,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: body.toString()
        });
        return resp.json();
    };

    const refresh = async () => {
        if (busy) return;
        try {
            const resp = await fetch('/shoutbox/messages/', {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await resp.json();
            if (data && data.ok) {
                renderItems(data.items);
            }
        } catch (e) {
        }
    };

    if (inputEl && countEl) {
        inputEl.addEventListener('input', () => {
            countEl.textContent = inputEl.value.length + '/' + maxLen;
        });
    }

    if (formEl && inputEl) {
        formEl.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            if (busy) return;
            const text = inputEl.value.trim();
            if (!text) return;
            busy = true;
            showStatus('', false);
            try {
                const data = await postAction('/shoutbox/post/', { message: text });
                if (data && data.ok) {
                    inputEl.value = '';
                    if (countEl) countEl.textContent = '0/' + maxLen;
                    renderItems(data.items);
                } else {
                    showStatus((data && data.error) || 'Failed to send shout.', true);
                }
            } catch (e) {
                showStatus('Network error while sending shout.', true);
            } finally {
                busy = false;
            }
        });
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', () => { refresh(); });
    }

    if (purgeBtn) {
        purgeBtn.addEventListener('click', async () => {
            if (!window.confirm('Purge all shoutbox messages?')) return;
            busy = true;
            try {
                const data = await postAction('/shoutbox/purge/', {});
                if (data && data.ok) {
                    renderItems([]);
                    showStatus('Shoutbox purged (' + (data.deleted || 0) + ' removed).', false);
                } else {
                    showStatus((data && data.error) || 'Could not purge shoutbox.', true);
                }
            } catch (e) {
                showStatus('Network error.', true);
            } finally {
                busy = false;
            }
        });
    }

    if (listEl) {
        listEl.addEventListener('click', async (ev) => {
            const delBtn = ev.target.closest('[data-sb-delete]');
            if (delBtn) {
                const id = delBtn.dataset.sbDelete;
                if (!id || busy) return;
                busy = true;
                try {
                    const data = await postAction('/shoutbox/delete/', { id: id });
                    if (data && data.ok) {
                        renderItems(data.items);
                        showStatus('', false);
                    } else {
                        showStatus((data && data.error) || 'Could not delete shout.', true);
                    }
                } catch (e) {
                    showStatus('Network error.', true);
                } finally {
                    busy = false;
                }
                return;
            }

            const muteBtn = ev.target.closest('[data-sb-mute]');
            if (muteBtn && muteBar && muteUid && muteUser) {
                muteUid.value = muteBtn.dataset.sbMute || '0';
                muteUser.textContent = muteBtn.dataset.sbUser || '';
                if (muteReason) muteReason.value = '';
                muteBar.classList.remove('d-none');
            }
        });
    }

    if (muteCancel && muteBar) {
        muteCancel.addEventListener('click', () => {
            muteBar.classList.add('d-none');
        });
    }

    if (muteConfirm && muteUid && muteBar) {
        muteConfirm.addEventListener('click', async () => {
            if (busy) return;
            busy = true;
            try {
                const data = await postAction('/shoutbox/mute/', {
                    user_id: muteUid.value,
                    minutes: muteMin ? muteMin.value : '60',
                    reason: muteReason ? muteReason.value : ''
                });
                if (data && data.ok) {
                    muteBar.classList.add('d-none');
                    showStatus(data.message || 'User muted.', false);
                    renderItems(data.items);
                } else {
                    showStatus((data && data.error) || 'Could not mute user.', true);
                }
            } catch (e) {
                showStatus('Network error.', true);
            } finally {
                busy = false;
            }
        });
    }

    const startTimer = () => {
        if (timer || refreshSec < 5) return;
        timer = setInterval(() => {
            if (!document.hidden) refresh();
        }, refreshSec * 1000);
    };
    const stopTimer = () => {
        if (timer) {
            clearInterval(timer);
            timer = null;
        }
    };
    document.addEventListener('jh:shoutbox-update', () => {
        refresh();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) stopTimer();
        else { refresh(); startTimer(); }
    });
    applyTimeago();
    startTimer();
})();
JS;
    T::addFooterScript($js, true);
}
