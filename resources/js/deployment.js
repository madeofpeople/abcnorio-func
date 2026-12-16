/* global abcnorioDeployment */
(function () {
    const { ajaxUrl, triggerNonce, pollNonce, pullFromStagingNonce, pollPullFromStagingNonce, backupMediaStagingNonce, pollBackupMediaStagingNonce, backupDatabaseStagingNonce, pollBackupDatabaseStagingNonce, listMediaBackupsNonce, downloadMediaBackupNonce, deleteMediaBackupNonce, listDatabaseBackupsNonce, listReleaseBackupsNonce, downloadDatabaseBackupNonce, deleteDatabaseBackupNonce, targets = {} } = abcnorioDeployment;

    let pollTimer = null;
    let buildStartTime = null;
    let timerInterval = null;

    const NOTICE_TIMEOUT_MS = 4000;

    // --- Tab switching ---
    function showTab(target) {
        document.querySelectorAll('#deployment-tabs .nav-tab').forEach((t) => {
            t.classList.toggle('nav-tab-active', t.dataset.tab === target);
        });

        document.querySelectorAll('.deployment-tab').forEach((panel) => {
            panel.classList.toggle('hidden', panel.id !== 'tab-' + target);
        });

        if (target === 'production') {
            ['preview', 'production'].forEach((env) => refreshReleaseBackups(env).catch((error) => console.error('[deployment] Failed to refresh backups:', error)));
        }
    }

    document.querySelectorAll('#deployment-tabs .nav-tab').forEach((tab) => {
        tab.addEventListener('click', (e) => {
            e.preventDefault();
            const target = tab.dataset.tab;
            const url = new URL(window.location.href);

            if (url.searchParams.get('tab') !== target) {
                url.searchParams.set('tab', target);
                window.history.pushState(null, '', url);
            }
            showTab(target);
        });
    });

    window.addEventListener('popstate', () => {
        const defaultTab = document.querySelector('#deployment-tabs .nav-tab').dataset.tab;
        const target = new URL(window.location.href).searchParams.get('tab') || defaultTab;
        if (document.querySelector('#deployment-tabs .nav-tab[data-tab="' + target + '"]')) {
            showTab(target);
        }
    });

    // --- Spinner ---
    const SPINNER_SVG = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle;animation:abcnorio-spin 1s linear infinite" aria-hidden="true"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>';

    const styleEl = document.createElement('style');
    styleEl.textContent = '@keyframes abcnorio-spin { to { transform: rotate(360deg); } }';
    document.head.appendChild(styleEl);

    // --- Helpers ---
    function setButtonRunning(btn) {
        btn.disabled = true;
        btn.innerHTML = SPINNER_SVG + ' ' + btn.dataset.label + '&#8230;';
    }

    function setButtonIdle(btn) {
        btn.disabled = false;
        btn.textContent = btn.dataset.label;
    }

    function setStatus(panel, msg) {
        const el = panel.querySelector('.js-build-status');
        if (el) el.textContent = msg;
    }

    function formatElapsed(seconds) {
        const mins = Math.floor(seconds / 60);
        const secs = seconds % 60;
        if (mins > 0) {
            return mins + 'm ' + secs + 's';
        }
        return secs + 's';
    }

    function startTimer(panel, startMs) {
        buildStartTime = startMs || Date.now();
        clearInterval(timerInterval);
        timerInterval = setInterval(() => {
            const elapsed = Math.floor((Date.now() - buildStartTime) / 1000);
            setStatus(panel, 'Build running (' + formatElapsed(elapsed) + '&#8230;)');
        }, 500);
    }

    function stopTimer() {
        if (timerInterval) {
            clearInterval(timerInterval);
            timerInterval = null;
        }
        buildStartTime = null;
    }

    function dismissNotice(notice) {
        notice.style.transition = 'opacity 0.3s';
        notice.style.opacity = '0';
        setTimeout(() => notice.remove(), 500);
    }

    function showAdminNotice(msg, type) {
        const wrap = document.querySelector('.wrap');
        if (!wrap) return;
        const notice = document.createElement('div');
        notice.className = type === 'error' ? 'notice notice-error is-dismissible' : 'notice notice-success is-dismissible';
        notice.style.margin = '1rem 0';
        notice.style.maxWidth = '100%';
        notice.textContent = msg;
        wrap.insertBefore(notice, wrap.firstChild);
        setTimeout(() => notice.remove(), 5000);
    }

    const wrap = document.querySelector('.wrap');
    const notice = wrap ? wrap.querySelector('.notice') : null;
    const btn = notice ? notice.querySelector('button') : null;

    function escapeHtml(text) {
        return text
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function mediaDownloadUrl(name) {
        return '#';
    }

    function renderMediaBackupList(env) {
        const list = document.querySelector('.js-media-backup-list[data-env="' + env + '"]');
        const empty = document.querySelector('.js-media-backup-empty[data-env="' + env + '"]');
        if (!list || !empty) return;

        fetch(ajaxUrl, {
            method: 'POST',
            body: new URLSearchParams({
                action: 'abcnorio_list_media_backups',
                nonce: listMediaBackupsNonce,
                env: env,
            }),
        })
            .then((r) => r.json())
            .then((data) => {
                if (!data.success) return;

                list.innerHTML = '';
                if (data.data && data.data.length > 0) {
                    data.data.forEach((item) => {
                        const li = document.createElement('li');
                        li.className = 'backup-item';
                        li.innerHTML = '<span class="backup-item-name">' + escapeHtml(item.name) + '</span>' +
                            '<span style="margin-left: 0.5rem; display: inline-flex; gap: 0.5rem;">' +
                            '<a href="#" class="button button-secondary button-small">Download</a>' +
                            '<a href="#" class="button button-small" onclick="return confirm(\'Restore this backup to ' + env + '? This replaces the current files.\')">Restore</a>' +
                            '</span>';
                        list.appendChild(li);
                    });
                } else {
                    empty.textContent = 'No media backups found yet.';
                }
            })
            .catch((error) => console.error('[deployment] Failed to refresh media backups:', error));
    }

    function renderDatabaseBackupList(env) {
        const list = document.querySelector('.js-database-backup-list[data-env="' + env + '"]';
        const empty = document.querySelector('.js-database-backup-empty[data-env="' + env + '"]');
        if (!list || !empty) return;

        fetch(ajaxUrl, {
            method: 'POST',
            body: new URLSearchParams({
                action: 'abcnorio_list_database_backups',
                nonce: listDatabaseBackupsNonce,
                env: env,
            }),
        })
            .then((r) => r.json())
            .then((data) => {
                if (!data.success) return;

                list.innerHTML = '';
                if (data.data && data.data.length > 0) {
                    data.data.forEach((item) => {
                        const li = document.createElement('li');
                        li.className = 'backup-item';
                        li.innerHTML = '<span class="backup-item-name">' + escapeHtml(item.name) + '</span>' +
                            '<a href="#" class="button button-small" onclick="return confirm(\'Delete this database backup archive?\')">Delete</a>';
                        list.appendChild(li);
                    });
                } else {
                    empty.textContent = 'No database backups found yet.';
                }
            })
            .catch((error) => console.error('[deployment] Failed to refresh database backups:', error));
    }

    function refreshMediaBackupList(env) {
        renderMediaBackupList(env).catch((error) => {
            showAdminNotice(error.message || 'Could not refresh media backups.', 'error');
        });
    }

    function refreshDatabaseBackupList(env) {
        renderDatabaseBackupList(env).catch((error) => {
            showAdminNotice(error.message || 'Could not refresh database backups.', 'error');
        });
    }

    function redirectToDeploymentNotice(url, type, message) {
        if (url) {
            window.location.href = url;
        } else {
            showAdminNotice(message || 'Unknown error', type);
        }
    }

    function getFirstBackupName(env) {
        const list = document.querySelector('.js-media-backup-list[data-env="' + env + '"]');
        const first = list ? list.querySelector('.backup-item:first-child') : null;
        return first ? first.querySelector('.backup-item-name') : null;
    }

    function maybeHighlightNewBackup(env) {
        const list = document.querySelector('.js-media-backup-list[data-env="' + env + '"]');
        const empty = document.querySelector('.js-media-backup-empty[data-env="' + env + '"]');
        if (!list || !empty) return;

        let pending = false;
        let previousFirst = getFirstBackupName(env);

        setInterval(() => {
            if (pending) return;
            const currentFirst = getFirstBackupName(env);
            if (currentFirst && previousFirst && currentFirst.textContent !== previousFirst.textContent) {
                pending = true;
                setTimeout(() => {
                    previousFirst = currentFirst;
                    pending = false;
                }, 100);
                // Highlight the new item
                const items = list.querySelectorAll('.backup-item');
                items.forEach((item) => item.style.background = '#e6f7ff');
            }
        }, 2000);
    }

    function showPreview() {
        const link = document.querySelector('.js-preview-link');
        const url = link ? link.href : '';
        if (url) {
            window.open(url, '_blank');
        }
    }

    function initFromOrchestratorStatus() {
        fetch(ajaxUrl, {
            method: 'POST',
            body: new URLSearchParams({
                action: 'abcnorio_poll_build_status',
                nonce: pollNonce,
            }),
        })
            .then((r) => r.json())
            .then((data) => {
                if (!data.success) return;

                const st = data.data;
                if (!st || typeof st !== 'object') return;

                const target = st.target || 'staging';
                const panel = document.querySelector('.deployment-tab[data-env="' + target + '"]');
                if (!panel) return;

                const statusEl = panel.querySelector('.js-build-status');
                const btn = panel.querySelector('.js-trigger-build');

                if (st.status === 'done') {
                    setButtonIdle(btn);
                    if (statusEl) statusEl.textContent = st.message || 'Done';
                    showAdminNotice(st.message || 'Deployment complete.', 'success');
                    refreshMediaBackupList(target).catch((error) => {
                        showAdminNotice(error.message || 'Could not refresh media backups.', 'error');
                    });
                    refreshDatabaseBackupList(target).catch((error) => {
                        showAdminNotice(error.message || 'Could not refresh database backups.', 'error');
                    });
                } else if (st.status === 'failed') {
                    setButtonIdle(btn);
                    if (statusEl) statusEl.textContent = st.message || 'Check server logs';
                    showAdminNotice(st.message || 'Deployment failed.', 'error');
                } else if (st.status === 'in_progress' || st.status === 'pending') {
                    if (statusEl) statusEl.textContent = st.message || 'Deployment in progress';
                    if (btn) btn.disabled = true;
                }
            })
            .catch((error) => console.error('[deployment] Failed to poll status:', error));
    }

    function startPolling(btn, panel, target) {
        stopPolling();
        startTimer(panel);

        let elapsed = 0;
        timerInterval = setInterval(() => {
            elapsed++;
            setStatus(panel, 'Build running (' + formatElapsed(elapsed) + '&#8230;)');
        }, 1000);

        fetch(ajaxUrl, {
            method: 'POST',
            body: new URLSearchParams({
                action: 'abcnorio_trigger_build',
                nonce: triggerNonce,
                target: target,
            }),
        })
            .then((r) => r.json())
            .then((data) => {
                if (!data.success) {
                    stopTimer();
                    setButtonIdle(btn);
                    setStatus(panel, 'Request failed.');
                    redirectToDeploymentNotice(null, 'error', 'Request failed while starting deployment.');
                    return;
                }

                const pollTicket = data.data && data.data.pollTicket ? data.data.pollTicket : '';
                pollTimer = setInterval(() => {
                    fetch(ajaxUrl, {
                        method: 'POST',
                        body: new URLSearchParams({
                            action: 'abcnorio_poll_build_status',
                            nonce: pollNonce,
                            pollTicket: pollTicket,
                        }),
                    })
                        .then((r) => r.json())
                        .then((pollData) => {
                            if (!pollData || !pollData.success) {
                                stopPolling();
                                setButtonIdle(btn);
                                if (statusEl) statusEl.textContent = '';
                                return;
                            }

                            const st = pollData.data;
                            if (!st || typeof st !== 'object') return;

                            if (st.status === 'done') {
                                stopPolling();
                                setButtonIdle(btn);
                                if (statusEl) statusEl.textContent = '';
                                showAdminNotice(st.message || 'Deployment complete.', 'success');
                                refreshMediaBackupList(target).catch((error) => {
                                    showAdminNotice(error.message || 'Could not refresh media backups.', 'error');
                                });
                                refreshDatabaseBackupList(target).catch((error) => {
                                    showAdminNotice(error.message || 'Could not refresh database backups.', 'error');
                                });
                                return;
                            }

                            if (st.status === 'failed') {
                                stopPolling();
                                setButtonIdle(btn);
                                if (statusEl) statusEl.textContent = st.message || 'Check server logs';
                                showAdminNotice(st.message || 'Deployment failed.', 'error');
                                return;
                            }

                            if (st.status === 'in_progress' || st.status === 'pending') {
                                setStatus(panel, st.message || 'Deployment in progress');
                                return;
                            }

                            stopPolling();
                            setButtonIdle(btn);
                            if (statusEl) statusEl.textContent = '';
                        })
                        .catch((error) => {
                            stopPolling();
                            setButtonIdle(btn);
                            if (statusEl) statusEl.textContent = '';
                        });
                }, 2000);
            })
            .catch((error) => {
                stopTimer();
                setButtonIdle(btn);
                setStatus(panel, 'Request failed.');
                redirectToDeploymentNotice(null, 'error', 'Request failed while starting deployment.');
            });
    }

    function stopPolling() {
        if (timerInterval) {
            clearInterval(timerInterval);
            timerInterval = null;
        }
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        buildStartTime = null;
    }

    // --- Initialize ---
    // Set up tab switching from URL param
    const urlParams = new URLSearchParams(window.location.search);
    const urlTab = urlParams.get('tab');
    const defaultTab = document.querySelector('#deployment-tabs .nav-tab') ? document.querySelector('#deployment-tabs .nav-tab').dataset.tab : 'staging';
    const initialTab = urlTab || defaultTab;

    if (document.querySelector('#deployment-tabs .nav-tab[data-tab="' + initialTab + '"]')) {
        showTab(initialTab);
    }

    // Initial status poll
    initFromOrchestratorStatus();

    // Refresh backup lists for staging
    refreshMediaBackupList('staging').catch(() => {});
    refreshDatabaseBackupList('staging').catch(() => {});
}());