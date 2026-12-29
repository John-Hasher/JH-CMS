/* Moderation Panel interactions (extracted from report-panel.php for caching & Brotli) */
(function () {
    function reportText(value) {
        const element = document.createElement('span');
        element.textContent = String(value ?? '');
        return element.innerHTML;
    }

    function reportHtml(value) {
        const html = String(value ?? '');
        if (window.DOMPurify) {
            return DOMPurify.sanitize(html, {
                ALLOWED_TAGS: ['a', 'b', 'br', 'div', 'hr', 'i', 'p', 'small', 'span', 'strong', 'time'],
                ALLOWED_ATTR: ['class', 'datetime', 'href', 'lang', 'role', 'title']
            });
        }
        return reportText(html);
    }

    function closeModDialog(dialog) {
        if (!dialog) return;
        if (window.bootstrap && bootstrap.Dialog) {
            bootstrap.Dialog.getOrCreateInstance(dialog).hide();
        } else if (dialog.open) {
            dialog.close();
        }
    }

    function decrementActiveTabBadge(count = 1) {
        const badge = document.querySelector('.nav-tabs a.nav-link.active .badge');
        if (!badge) return;
        const current = parseInt(badge.textContent || '0', 10);
        if (!Number.isFinite(current)) return;
        const next = Math.max(0, current - count);
        if (next === 0) {
            badge.remove();
        } else {
            badge.textContent = String(next);
        }
    }

    window.reportText = reportText;
    window.reportHtml = reportHtml;

    window.r_manage = async function r_manage(itemId, itemType, trigger = null) {
        if (!await authuser()) {
            pinfo(0);
            return;
        }

        const numericId = Number(itemId);
        const allowedTypes = ['torrents', 'users', 'blog', 'comments', 'userwall', 'forum', 'forum_post', 'images'];
        if (!Number.isSafeInteger(numericId) || numericId <= 0 || !allowedTypes.includes(itemType)) {
            pinfo(1, 'Error', 'Invalid report item', 1);
            return;
        }
        itemId = String(numericId);

        const triggerBtn = trigger || document.getElementById(`cnrl_${itemId}`);
        if (!triggerBtn || triggerBtn.disabled) return;
        const originalContent = triggerBtn.innerHTML;
        triggerBtn.disabled = true;
        spinload(triggerBtn);
        const resourceTitle = triggerBtn.dataset.reportTitle || document.getElementById(`rfn_${itemId}`)?.textContent?.trim() || '';

        try {
            const data = await postJSON(`${jh_host}/report/manage/`, {
                r: 'f', i: itemId, t: itemType,
                report_manage_token: document.getElementById('report-manage-csrf')?.value || ''
            });
            if (!['o', 'a', 'c'].includes(data?.status)) {
                pinfo(1, 'Error', reportText(data?.message || 'Unable to fetch report details.'), 1);
                return;
            }
            if (data.status === 'c' && triggerBtn.dataset.history !== 'true') {
                const row = triggerBtn.closest('tr');
                if (row) {
                    row.remove();
                    decrementActiveTabBadge(1);
                }
                document.dispatchEvent(new Event('moderation-reports-changed'));
            }
            renderReportManageModal(itemId, itemType, resourceTitle, data, triggerBtn.dataset.history === 'true');
        } catch (error) {
            pinfo(2);
        } finally {
            triggerBtn.innerHTML = originalContent;
            triggerBtn.disabled = false;
        }
    };

    function renderReportManageModal(itemId, itemType, resourceTitle, data, history = false) {
        const status = data?.status;
        let reportInfo = '';
        let reportsListHtml = '<i>No reports found for this item.</i>';
        let reportsBadge = '';
        let updateSectionHtml = '';
        let footerHtml = '';
        const modCommentsHtml = reportHtml(data?.mc || '<div class="small ps-2 mb-1">No moderator updates found.</div>');
        const contentHtml = typeof data?.content === 'string'
            ? `<section class="mb-3" data-reported-content><h6>Reported ${itemType === 'forum_post' ? 'post' : 'comment'}</h6><div class="border rounded-3 p-3 text-break" style="white-space:pre-wrap; max-height:16rem; overflow:auto;">${reportText(data.content)}</div></section>`
            : (itemType === 'images' && typeof data?.image_thumb === 'string' && data.image_thumb.startsWith('/image/')
                ? `<section class="mb-3" data-reported-content><h6>Reported image</h6><a href="${reportText(typeof data?.image_url === 'string' && data.image_url.startsWith('/image/') ? data.image_url : data.image_thumb)}" target="_blank" rel="noopener"><img src="${reportText(data.image_thumb)}" alt="" class="img-thumbnail" style="max-height:180px;"></a></section>`
                : '');

        if (status === 'o' || status === 'a') {
            reportInfo = `Report is <b>${reportHtml(data?.message || '')}</b>`;
            const reportItems = Array.isArray(data?.pr?.data) ? data.pr.data : [];
            const reportCount = Number(data?.pr?.count) || reportItems.length;
            if (data?.pr?.status === '1' && reportCount > 0) {
                reportsBadge = `<span class="badge text-bg-dark">${reportCount}</span>`;
                reportsListHtml = reportItems.map(item => `
                    <div class="alert alert-secondary mb-2" role="alert">
                        <div class="fw-semibold">${reportText(item?.r)}</div>
                        <p class="small fw-normal ps-1 mb-0">added by ${reportHtml(item?.b)} on ${reportHtml(item?.o)}</p>
                    </div>
                `).join('');
            }
        } else if (status === 'c') {
            reportInfo = reportHtml(data?.message || 'Report closed.');
        } else {
            reportInfo = 'Unable to fetch report details. Please try again.';
        }

        if (status === 'a' && !history) {
            updateSectionHtml = `
                <hr>
                <h5><i class="bi bi-sliders"></i> Update request</h5>
                <div class="text-wrap pt-2 container" id="rib${itemId}">
                    <div class="mb-3">
                        <label for="srm${itemId}" class="form-label fw-bold">Staff remarks</label>
                        <div class="d-flex flex-wrap gap-1 mb-2" role="group" aria-label="Quick replies">
                            <button type="button" class="btn-outline theme-secondary btn-sm" data-canned-reply="Resolved — action taken." data-target="srm${itemId}">Action taken</button>
                            <button type="button" class="btn-outline theme-secondary btn-sm" data-canned-reply="No violation found; closing report." data-target="srm${itemId}">No violation</button>
                            <button type="button" class="btn-outline theme-secondary btn-sm" data-canned-reply="Duplicate of an existing report." data-target="srm${itemId}">Duplicate</button>
                            <button type="button" class="btn-outline theme-secondary btn-sm" data-canned-reply="Content removed per site rules." data-target="srm${itemId}">Removed</button>
                        </div>
                        <textarea class="form-control" id="srm${itemId}" name="srm${itemId}" rows="3" maxlength="1000" placeholder="Enter staff remarks..."></textarea>
                    </div>
                    <div class="alert alert-info" role="alert">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" value="yes" id="cr${itemId}"${data?.deleted === true ? ' checked' : ''}>
                            <label class="form-check-label fw-semibold" for="cr${itemId}">Close all reports</label>
                        </div>
                        <p class="mb-0 mt-1"><small>Closing reports is optional; leave the box unchecked to keep them open.</small></p>
                    </div>
                </div>`;
            footerHtml = `
                <div id="rif${itemId}" class="dialog-footer">
                    <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">Cancel</button>
                    <button type="button" id="btnUpdateReport${itemId}" class="btn-solid theme-warning">Update report</button>
                </div>`;
        } else if (status === 'o' && !history) {
            updateSectionHtml = `
                <hr>
                <h5><i class="bi bi-sliders"></i> Update request</h5>
                <div class="text-wrap pt-2 container" id="rib${itemId}">
                    <div class="pb-2">Start moderation to assign this report to yourself.</div>
                </div>`;
            footerHtml = `
                <div id="rif${itemId}" class="dialog-footer">
                    <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">Cancel</button>
                    <button type="button" id="btnStartReport${itemId}" class="btn-solid theme-warning">Start moderation</button>
                </div>`;
        } else {
            footerHtml = `
                <div id="rif${itemId}" class="dialog-footer">
                    <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">Close</button>
                </div>`;
        }

        const modalHtml = `
            <dialog class="dialog dialog-scrollable dialog-lg" id="ri${itemId}" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="ri-title-${itemId}">
                <div class="dialog-header">
                    <h5 class="dialog-title text-break" id="ri-title-${itemId}" style="min-width:0; max-height:25vh; overflow-y:auto;"><i class="bi bi-sliders"></i> Manage report of <b>${reportText(resourceTitle)}</b></h5>
                    <button type="button" class="btn-close flex-shrink-0" data-bs-dismiss="dialog" aria-label="Close"></button>
                </div>
                <div class="dialog-body text-break" style="min-width:0; min-height:0;">
                    <div class="text-wrap pt-1 pb-1 container">
                        ${contentHtml}
                        <h5><i class="bi bi-info-circle-fill"></i> More info</h5>
                        <p>${reportInfo}</p>
                        <div class="row g-3">
                            <div class="col-12 md:col-6">
                                <h6 id="moderator-updates-heading-${itemId}">Moderator updates</h6>
                                <div class="overflow-auto" style="height:220px;" tabindex="0" role="region" aria-labelledby="moderator-updates-heading-${itemId}">${modCommentsHtml}</div>
                            </div>
                            <div class="col-12 md:col-6">
                                <h6>Reports ${reportsBadge}</h6>
                                <div class="overflow-auto" style="height:200px;">${reportsListHtml}</div>
                            </div>
                        </div>
                    </div>
                    ${updateSectionHtml}
                </div>
                ${footerHtml}
            </dialog>`;

        const modalContainer = document.createElement('div');
        modalContainer.innerHTML = modalHtml;
        const modalElement = modalContainer.firstElementChild;
        if (typeof data?.source_url === 'string' && data.source_url.startsWith('/') &&
            !data.source_url.startsWith('//') && !data.source_url.includes('\\')) {
            const link = document.createElement('a');
            link.href = data.source_url;
            if (link.origin === location.origin) {
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.className = 'btn-outline theme-primary btn-sm d-inline-block mt-2';
                link.textContent = itemType === 'forum_post' ? 'View reported post' : 'View reported comment';
                modalElement.querySelector('[data-reported-content]')?.append(link);
            }
        }
        document.body.append(modalElement);
        const modalInstance = bootstrap.Dialog.getOrCreateInstance(modalElement);
        modalInstance.show();

        document.getElementById(`btnUpdateReport${itemId}`)?.addEventListener('click', () => window.r_update(itemId, itemType));
        document.getElementById(`btnStartReport${itemId}`)?.addEventListener('click', () => window.r_update(itemId, itemType, '1'));
        modalElement.querySelectorAll('[data-canned-reply]').forEach(chip => {
            chip.addEventListener('click', () => {
                const ta = document.getElementById(chip.dataset.target || '');
                if (ta) {
                    ta.value = chip.dataset.cannedReply || '';
                    ta.focus();
                }
            });
        });
        if (typeof Timeago !== 'undefined') new Timeago(`#ri${itemId} time.timeago`);

        modalElement.addEventListener('hidden.bs.dialog', () => {
            modalInstance.dispose();
            modalElement.remove();
        }, { once: true });
    }

    window.r_update = async function r_update(itemId, itemType, startAction = '') {
        if (!await authuser()) {
            pinfo(0);
            return;
        }

        let closeAll = '0';
        let comment = '';
        if (startAction !== '1') {
            comment = document.getElementById(`srm${itemId}`)?.value.trim() || '';
            const shouldClose = document.getElementById(`cr${itemId}`)?.checked || false;
            closeAll = shouldClose ? 'yes' : '0';
            if ((!shouldClose && comment.length < 3) || comment.length > 1000) {
                pinfo(1, 'Error', comment.length > 1000 ? 'Staff remarks cannot exceed 1000 characters' : 'Input cannot be less than 3 characters', 1);
                return;
            }
        }

        const button = document.getElementById(startAction === '1' ? `btnStartReport${itemId}` : `btnUpdateReport${itemId}`);
        if (!button || button.disabled) return;
        button.disabled = true;
        try {
            const data = await postJSON(`${jh_host}/report/manage/`, {
                r: 'u', i: itemId, t: itemType, us: closeAll, ci: comment,
                report_manage_token: document.getElementById('report-manage-csrf')?.value || ''
            });
            if (data?.status === '1') {
                if (closeAll === 'yes') document.dispatchEvent(new Event('moderation-reports-changed'));
                const modalElement = document.getElementById(`ri${itemId}`);
                if (modalElement) {
                    modalElement.addEventListener('hidden.bs.dialog', () => window.r_manage(itemId, itemType), { once: true });
                    bootstrap.Dialog.getInstance(modalElement)?.hide();
                }
            } else {
                pinfo(1, 'Error', reportText(data?.message || 'Unable to update report'), 1);
            }
        } catch (error) {
            pinfo(2);
        } finally {
            button.disabled = false;
        }
    };

    document.addEventListener('change', (ev) => {
        const selectAll = ev.target.closest('#modReportsSelectAll');
        if (selectAll) {
            document.querySelectorAll('.mod-report-cb').forEach(cb => { cb.checked = selectAll.checked; });
            const bulkBtn = document.getElementById('btnBulkCloseReports');
            if (bulkBtn) bulkBtn.disabled = !document.querySelector('.mod-report-cb:checked');
            return;
        }
        if (ev.target.closest('.mod-report-cb')) {
            const bulkBtn = document.getElementById('btnBulkCloseReports');
            if (bulkBtn) bulkBtn.disabled = !document.querySelector('.mod-report-cb:checked');
        }
    });

    document.addEventListener('click', (ev) => {
        const editBtn = ev.target.closest('[data-mod-alert-edit]');
        if (editBtn) {
            const editDialog = document.getElementById('modAlertEditDialog');
            if (!editDialog) return;
            document.getElementById('modAlertEditId').value = editBtn.dataset.alertId || '';
            document.getElementById('modAlertEditTitleInput').value = editBtn.dataset.alertTitle || '';
            document.getElementById('modAlertEditLevel').value = editBtn.dataset.alertLevel || 'info';
            document.getElementById('modAlertEditMessage').value = editBtn.dataset.alertMessage || '';
            document.getElementById('modAlertEditExpires').value = editBtn.dataset.alertExpires || '';
            document.getElementById('modAlertEditPinned').checked = editBtn.dataset.alertPinned === '1';
            document.getElementById('modAlertEditActive').checked = editBtn.dataset.alertActive === '1';
            if (window.bootstrap && bootstrap.Dialog) {
                bootstrap.Dialog.getOrCreateInstance(editDialog).show();
            } else {
                editDialog.showModal();
            }
            return;
        }

        const bulkBtn = ev.target.closest('#btnBulkCloseReports');
        if (!bulkBtn || bulkBtn.disabled) return;
        const checked = Array.from(document.querySelectorAll('.mod-report-cb:checked'));
        if (!checked.length) return;
        const dialog = document.getElementById('modBulkCloseDialog');
        if (!dialog) return;
        const countEl = document.getElementById('modBulkCloseCount');
        const reasonEl = document.getElementById('modBulkCloseReason');
        if (countEl) countEl.textContent = String(checked.length);
        if (reasonEl) reasonEl.value = 'Bulk closed by moderator';
        if (window.bootstrap && bootstrap.Dialog) {
            bootstrap.Dialog.getOrCreateInstance(dialog).show();
        } else {
            dialog.showModal();
        }
        reasonEl?.focus();
        reasonEl?.select();
    });

    document.addEventListener('click', async (ev) => {
        const confirmBtn = ev.target.closest('#modBulkCloseConfirm');
        if (!confirmBtn || confirmBtn.disabled) return;
        const checked = Array.from(document.querySelectorAll('.mod-report-cb:checked'));
        const dialog = document.getElementById('modBulkCloseDialog');
        if (!checked.length) {
            closeModDialog(dialog);
            return;
        }
        const type = String(checked[0]?.dataset.itemType || '');
        const ids = checked.map(cb => Number(cb.dataset.itemId || 0)).filter(n => n > 0);
        if (!type || !ids.length) {
            closeModDialog(dialog);
            return;
        }
        const reason = (document.getElementById('modBulkCloseReason')?.value || '').trim();
        const bulkBtn = document.getElementById('btnBulkCloseReports');
        confirmBtn.disabled = true;
        if (bulkBtn) bulkBtn.disabled = true;
        try {
            const data = await postJSON(`${jh_host}/report/bulk-close/`, {
                type,
                ids: ids.join(','),
                comment: reason,
                report_manage_token: document.getElementById('report-manage-csrf')?.value || ''
            });
            closeModDialog(dialog);
            if (data?.status === '1') {
                checked.forEach(cb => cb.closest('tr')?.remove());
                decrementActiveTabBadge(checked.length);
                const selectAll = document.getElementById('modReportsSelectAll');
                if (selectAll) selectAll.checked = false;
                const tbody = document.querySelector('.mod-report-cb')?.closest('tbody')
                    || document.querySelector('.tab-pane table tbody');
                if (tbody && tbody.querySelectorAll('tr').length === 0) {
                    tbody.innerHTML = '<tr><td colspan="4" class="text-center">No reported items found.</td></tr>';
                }
                document.dispatchEvent(new Event('moderation-reports-changed'));
                pinfo(1, 'Done', reportText(data.message || `Closed ${data.closed ?? ids.length} report(s).`), 1);
            } else {
                pinfo(1, 'Error', reportText(data?.message || 'Unable to bulk close reports.'), 1);
            }
        } catch (e) {
            closeModDialog(dialog);
            pinfo(2);
        } finally {
            confirmBtn.disabled = false;
            if (bulkBtn) bulkBtn.disabled = !document.querySelector('.mod-report-cb:checked');
        }
    });
})();
