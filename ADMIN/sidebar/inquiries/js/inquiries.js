// Inquiry modal controls para malinis at walang inline JavaScript.
document.addEventListener('DOMContentLoaded', function () {
    const pageParams = new URLSearchParams(window.location.search);
    if (pageParams.get('walk_in_saved') === '1') {
        try {
            window.sessionStorage.removeItem('codesamplecaps.admin.walkInInquiryDraft');
            window.localStorage.removeItem('codesamplecaps.admin.walkInInquiryDraft');
        } catch (error) {
        }
        pageParams.delete('walk_in_saved');
        const cleanQuery = pageParams.toString();
        window.history.replaceState(window.history.state, '', window.location.pathname + (cleanQuery ? '?' + cleanQuery : '') + window.location.hash);
    }
    const inquiryShell = document.querySelector('.inquiries-shell');
    const listStartAtTopKey = 'edgeInquiryListStartAtTop';
    let latestRevisionId = Number.parseInt(inquiryShell?.dataset.latestRevisionId || '0', 10);
    let latestRevisionUpdatedAt = inquiryShell?.dataset.latestRevisionUpdatedAt || '';
    let latestRejectedId = Number.parseInt(inquiryShell?.dataset.latestRejectedId || '0', 10);
    let latestRejectedAt = inquiryShell?.dataset.latestRejectedAt || '';
    let lastOpenButton = null;
    let pendingConfirmForm = null;
    let pendingDiscardModal = null;
    let pendingDiscardAction = null;
    let pendingDiscardKeepAction = null;
    let pendingQuotationDraftSave = null;
    let pendingQuotationDraftDiscard = null;
    let quotationDraftLeaveTrigger = null;
    let pendingQuotationItemRemoval = null;
    let inquiryModalIsScrolling = false;
    let inquiryModalScrollTimer = null;
    const backToTopButton = document.querySelector('[data-inquiry-back-to-top]');
    let approvalHighlightPending = false;

    try {
        const approvedInquiryId = sessionStorage.getItem('edgeApprovedCostingInquiry');
        sessionStorage.removeItem('edgeApprovedCostingInquiry');
        if (approvedInquiryId && /^\d+$/.test(approvedInquiryId)) {
            const form = document.getElementById('createInspectionQuotation' + approvedInquiryId);
            const button = form?.hasAttribute('data-approval-success') ? form.querySelector('[data-create-quotation-action]') : null;
            if (button && !button.disabled) {
                approvalHighlightPending = true;
                window.requestAnimationFrame(function () {
                    if (!button.isConnected || button.getClientRects().length === 0) return;
                    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                    button.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'center' });
                    button.classList.add('is-next-action-highlight');
                    window.setTimeout(function () { button.classList.remove('is-next-action-highlight'); }, 1800);
                });
            }
        }
    } catch (error) {
        // Walang auto-scroll kapag hindi available ang session storage.
    }

    if (!approvalHighlightPending && pageParams.get('focus') === 'submitted-costing') {
        const submittedCosting = document.querySelector('.inquiry-modal--page [data-submitted-inspection-costing]');
        if (submittedCosting) {
            window.requestAnimationFrame(function () {
                submittedCosting.scrollIntoView({ behavior: 'smooth', block: 'start' });
                submittedCosting.classList.add('is-notification-target');
                window.setTimeout(function () {
                    submittedCosting.classList.remove('is-notification-target');
                }, 1600);
            });
        }
    }

    function updateBackToTopButton() {
        if (!backToTopButton) {
            return;
        }
        backToTopButton.hidden = window.scrollY < 480;
    }

    updateBackToTopButton();
    window.addEventListener('scroll', updateBackToTopButton, { passive: true });
    backToTopButton?.addEventListener('click', function () {
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    document.addEventListener('scroll', function (event) {
        if (!(event.target instanceof Element) || !event.target.matches('.inquiry-modal-panels')) {
            return;
        }

        inquiryModalIsScrolling = true;
        window.clearTimeout(inquiryModalScrollTimer);
        inquiryModalScrollTimer = window.setTimeout(function () {
            inquiryModalIsScrolling = false;
        }, 300);
    }, { capture: true, passive: true });

    if ('scrollRestoration' in window.history) {
        window.history.scrollRestoration = 'manual';
    }

    const startInquiryListAtTop = function () {
        window.scrollTo(0, 0);
        window.requestAnimationFrame(function () {
            window.scrollTo(0, 0);
        });
    };

    const showPageLoading = function () {
        if (!inquiryShell) {
            return;
        }

        inquiryShell.classList.add('is-loading');

        const inquiryList = inquiryShell.querySelector(':scope > .inquiry-list');
        const currentEmptyState = inquiryShell.querySelector(':scope > .inquiry-empty');
        const loadingState = document.createElement('div');
        const loadingIndicator = document.createElement('div');
        const spinner = document.createElement('span');
        const loadingText = document.createElement('span');

        loadingState.className = 'inquiry-empty';
        loadingState.setAttribute('role', 'status');
        loadingState.setAttribute('aria-live', 'polite');
        loadingIndicator.className = 'btn-primary inquiry-send-button--loading';
        spinner.className = 'inquiry-send-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        loadingText.textContent = 'Loading inquiries...';
        loadingIndicator.append(spinner, loadingText);
        loadingState.appendChild(loadingIndicator);

        if (inquiryList) {
            inquiryList.replaceChildren(loadingState);
        } else if (currentEmptyState) {
            currentEmptyState.replaceWith(loadingState);
        }
    };

    const playToastSound = function () {
        try {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) return;

            const audioContext = new AudioContextClass();
            const oscillator = audioContext.createOscillator();
            const gain = audioContext.createGain();

            oscillator.type = 'sine';
            oscillator.frequency.value = 880;
            gain.gain.value = 0.05;
            oscillator.connect(gain);
            gain.connect(audioContext.destination);
            oscillator.start();
            oscillator.stop(audioContext.currentTime + 0.12);
        } catch (error) {
            // Tahimik lang kapag bawal ng browser ang auto sound.
        }
    };

    const showLiveInquiryToast = function (message, inquiryId, targetTab, type, fallbackStatus) {
        const openToastInquiry = function () {
            const targetId = Number.parseInt(inquiryId || '0', 10);
            if (targetId <= 0) {
                return;
            }
            const targetUrl = new URL('/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php', window.location.origin);
            targetUrl.searchParams.set('details', String(targetId));
            targetUrl.searchParams.set('tab', targetTab || 'client');
            if (fallbackStatus) {
                targetUrl.searchParams.set('status', fallbackStatus);
            }
            window.location.assign(targetUrl.toString());
        };

        if (typeof window.showToast === 'function') {
            window.showToast(message, type || 'success', {
                onClick: Number.parseInt(inquiryId || '0', 10) > 0 ? openToastInquiry : null,
            });
        }
        playToastSound();
    };

    const confirmBox = document.createElement('div');
    confirmBox.className = 'inquiry-confirm';
    confirmBox.hidden = true;
    confirmBox.innerHTML = [
        '<div class="inquiry-confirm__panel" role="dialog" aria-modal="true" aria-labelledby="inquiryConfirmTitle">',
        '<h3 id="inquiryConfirmTitle">Are you sure?</h3>',
        '<p data-inquiry-confirm-message>This action will update the inquiry.</p>',
        '<dl class="inquiry-confirm__details" data-inquiry-confirm-details hidden></dl>',
        '<div class="inquiry-confirm__actions">',
        '<button type="button" class="btn-secondary" data-inquiry-confirm-no>No</button>',
        '<button type="button" class="btn-primary" data-inquiry-confirm-yes>Yes</button>',
        '</div>',
        '</div>',
    ].join('');
    document.body.appendChild(confirmBox);

    const inspectionStockModal = document.createElement('div');
    inspectionStockModal.className = 'inquiry-confirm';
    inspectionStockModal.hidden = true;
    inspectionStockModal.innerHTML = [
        '<div class="inquiry-confirm__panel" role="dialog" aria-modal="true" aria-labelledby="inspectionStockTitle">',
        '<h3 id="inspectionStockTitle">Stock Check Needed</h3>',
        '<p>These materials are not available in stock. Check purchasing before the project starts.</p>',
        '<div class="inspection-stock-list" data-inspection-stock-list></div>',
        '<div class="inquiry-confirm__actions">',
        '<button type="button" class="btn-primary" data-inspection-stock-close>Close</button>',
        '</div>',
        '</div>',
    ].join('');
    document.body.appendChild(inspectionStockModal);

    const openInspectionStockModal = function (button) {
        const list = inspectionStockModal.querySelector('[data-inspection-stock-list]');
        let items = [];
        try {
            items = JSON.parse(button.dataset.stockItems || '[]');
        } catch (error) {
            items = [];
        }
        list?.replaceChildren();
        items.forEach(function (item) {
            const row = document.createElement('div');
            row.className = 'inspection-stock-list__item';
            const name = document.createElement('strong');
            const detail = document.createElement('span');
            name.textContent = item.name || 'Material';
            detail.textContent = 'Needed: ' + (item.needed || '0') + ' ' + (item.unit || '') + ' | Available: ' + (item.available || '0') + ' ' + (item.unit || '');
            row.append(name, detail);
            list?.appendChild(row);
        });
        inspectionStockModal.hidden = false;
        inspectionStockModal.querySelector('[data-inspection-stock-close]')?.focus();
    };

    const closeInspectionStockModal = function () {
        inspectionStockModal.hidden = true;
    };

    const inspectionEvidenceModal = document.createElement('div');
    inspectionEvidenceModal.className = 'inquiry-confirm';
    inspectionEvidenceModal.hidden = true;
    inspectionEvidenceModal.innerHTML = [
        '<div class="inquiry-confirm__panel inspection-evidence-modal__panel" role="dialog" aria-modal="true" aria-labelledby="inspectionEvidenceTitle">',
        '<h3 id="inspectionEvidenceTitle">Inspection Evidence</h3>',
        '<p>Photos and Google Drive evidence submitted by the Engineer.</p>',
        '<div class="inspection-evidence-grid" data-inspection-evidence-grid data-inspection-evidence-gallery></div>',
        '<div class="inspection-evidence-empty" data-inspection-evidence-empty hidden>No uploaded photos.</div>',
        '<a class="inspection-evidence-drive" data-inspection-evidence-drive target="_blank" rel="noopener noreferrer" hidden>Open Google Drive</a>',
        '<div class="inquiry-confirm__actions">',
        '<button type="button" class="btn-primary" data-inspection-evidence-close>Close</button>',
        '</div>',
        '</div>',
    ].join('');
    document.body.appendChild(inspectionEvidenceModal);
    let inspectionEvidenceTrigger = null;

    const openInspectionEvidenceModal = function (button) {
        const grid = inspectionEvidenceModal.querySelector('[data-inspection-evidence-grid]');
        const empty = inspectionEvidenceModal.querySelector('[data-inspection-evidence-empty]');
        const drive = inspectionEvidenceModal.querySelector('[data-inspection-evidence-drive]');
        let photos = [];
        try {
            photos = JSON.parse(button.dataset.evidencePhotos || '[]');
        } catch (error) {
            photos = [];
        }

        grid?.replaceChildren();
        photos.forEach(function (photo) {
            const figure = document.createElement('figure');
            const image = document.createElement('img');
            const caption = document.createElement('figcaption');
            image.src = photo.url || '';
            image.alt = photo.name || 'Inspection photo';
            image.loading = 'lazy';
            image.dataset.inspectionPhotoLightbox = '';
            image.dataset.photoName = photo.name || 'Inspection photo';
            image.setAttribute('role', 'button');
            image.tabIndex = 0;
            caption.textContent = photo.name || 'Inspection photo';
            figure.append(image, caption);
            grid?.appendChild(figure);
        });

        if (empty) empty.hidden = photos.length > 0;
        const driveUrl = String(button.dataset.evidenceDrive || '').trim();
        if (drive) {
            drive.hidden = driveUrl === '';
            if (driveUrl !== '') drive.href = driveUrl;
            else drive.removeAttribute('href');
        }

        inspectionEvidenceTrigger = button;
        inspectionEvidenceModal.hidden = false;
        inspectionEvidenceModal.querySelector('[data-inspection-evidence-close]')?.focus();
    };

    const closeInspectionEvidenceModal = function () {
        inspectionEvidenceModal.hidden = true;
        inspectionEvidenceTrigger?.focus();
        inspectionEvidenceTrigger = null;
    };

    const discardConfirmBox = document.createElement('div');
    discardConfirmBox.className = 'inquiry-confirm';
    discardConfirmBox.hidden = true;
    discardConfirmBox.innerHTML = [
        '<div class="inquiry-confirm__panel" role="dialog" aria-modal="true" aria-labelledby="inquiryDiscardTitle">',
        '<h3 id="inquiryDiscardTitle">Unsaved changes</h3>',
        '<p>You have unsaved changes. Discard them?</p>',
        '<div class="inquiry-confirm__actions">',
        '<button type="button" class="btn-secondary" data-inquiry-discard-keep>Keep Editing</button>',
        '<button type="button" class="btn-primary" data-inquiry-discard-yes>Discard Changes</button>',
        '</div>',
        '</div>',
    ].join('');
    document.body.appendChild(discardConfirmBox);

    const quotationDraftDiscardBox = document.createElement('div');
    quotationDraftDiscardBox.className = 'inquiry-confirm';
    quotationDraftDiscardBox.hidden = true;
    quotationDraftDiscardBox.innerHTML = [
        '<div class="inquiry-confirm__panel" role="dialog" aria-modal="true" aria-labelledby="quotationDraftDiscardTitle">',
        '<div class="quotation-draft-confirm__head">',
        '<h3 id="quotationDraftDiscardTitle" data-quotation-draft-leave-title>Save quotation draft?</h3>',
        '<button type="button" class="inquiry-modal__close" data-quotation-draft-keep-editing aria-label="Keep editing">&times;</button>',
        '</div>',
        '<p data-quotation-draft-leave-message>Save your latest changes before leaving, or discard them.</p>',
        '<div class="inquiry-confirm__actions">',
        '<button type="button" class="btn-primary" data-quotation-draft-save-leave>Save Draft &amp; Leave</button>',
        '<button type="button" class="btn-danger" data-quotation-draft-discard-yes>Discard Changes &amp; Leave</button>',
        '</div>',
        '</div>',
    ].join('');
    document.body.appendChild(quotationDraftDiscardBox);

    // Ikabit agad para gumana kahit quotation editor lang ang page.
    quotationDraftDiscardBox.querySelector('[data-quotation-draft-keep-editing]')?.addEventListener('click', function () {
        closeQuotationDraftDiscardConfirm();
    });
    quotationDraftDiscardBox.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            event.stopPropagation();
            closeQuotationDraftDiscardConfirm();
        }
    });
    quotationDraftDiscardBox.querySelector('[data-quotation-draft-save-leave]')?.addEventListener('click', function () {
        const saveAction = pendingQuotationDraftSave;
        pendingQuotationDraftSave = null;
        pendingQuotationDraftDiscard = null;
        quotationDraftDiscardBox.hidden = true;
        saveAction?.();
    });
    quotationDraftDiscardBox.querySelector('[data-quotation-draft-discard-yes]')?.addEventListener('click', function () {
        const discardAction = pendingQuotationDraftDiscard;
        pendingQuotationDraftSave = null;
        pendingQuotationDraftDiscard = null;
        quotationDraftDiscardBox.hidden = true;
        discardAction?.();
    });
    quotationDraftDiscardBox.addEventListener('click', function (event) {
        if (event.target === quotationDraftDiscardBox) {
            closeQuotationDraftDiscardConfirm();
        }
    });

    const prerequisiteNotice = document.createElement('div');
    prerequisiteNotice.className = 'inquiry-confirm inquiry-prerequisite-modal';
    prerequisiteNotice.hidden = true;
    prerequisiteNotice.innerHTML = [
        '<div class="inquiry-confirm__panel" role="dialog" aria-modal="true" aria-labelledby="inquiryPrerequisiteTitle">',
        '<h3 id="inquiryPrerequisiteTitle">Required First Step</h3>',
        '<p data-prerequisite-notice-message></p>',
        '<div class="inquiry-confirm__actions">',
        '<button type="button" class="btn-primary" data-prerequisite-notice-ok>OK</button>',
        '</div>',
        '</div>',
    ].join('');
    document.body.appendChild(prerequisiteNotice);

    const inspectionMonitorModal = document.createElement('div');
    inspectionMonitorModal.className = 'inspection-monitor-modal admin-modal-backdrop';
    inspectionMonitorModal.hidden = true;
    inspectionMonitorModal.innerHTML = [
        '<div class="inspection-monitor-modal__panel" role="dialog" aria-modal="true" aria-labelledby="inspectionMonitorTitle">',
        '<div class="inspection-monitor-modal__head">',
        '<h3 id="inspectionMonitorTitle">Inspection Monitoring</h3>',
        '<button type="button" class="inquiry-modal__close" data-inspection-monitor-close aria-label="Close inspection monitoring">&times;</button>',
        '</div>',
        '<p class="inspection-monitor-modal__feedback" data-inspection-monitor-feedback hidden aria-live="polite"></p>',
        '<div class="inspection-monitor-modal__content" data-inspection-monitor-content></div>',
        '</div>',
    ].join('');
    document.body.appendChild(inspectionMonitorModal);

    const inspectionMonitorContent = inspectionMonitorModal.querySelector('[data-inspection-monitor-content]');
    const inspectionMonitorFeedback = inspectionMonitorModal.querySelector('[data-inspection-monitor-feedback]');
    let inspectionMonitorId = 0;
    let inspectionMonitorTrigger = null;
    let inspectionMonitorRefreshing = false;
    let inspectionMonitorRequest = 0;
    let inspectionMonitorSnapshot = '';

    const appendMonitorDetail = function (grid, label, value, stateClass) {
        const item = document.createElement('div');
        item.className = 'inspection-monitor-modal__detail';
        if (stateClass) item.classList.add(stateClass);
        const title = document.createElement('span');
        const text = document.createElement('strong');
        title.textContent = label;
        text.textContent = value || 'Not set';
        item.append(title, text);
        grid.appendChild(item);
    };

    const renderInspectionMonitor = function (inspection) {
        if (!inspectionMonitorContent) return;
        inspectionMonitorContent.replaceChildren();
        const summary = document.createElement('div');
        summary.className = 'inspection-monitor-modal__grid';
        appendMonitorDetail(summary, 'Assigned Engineer', inspection.engineer);
        appendMonitorDetail(summary, 'Inspection Schedule', inspection.scheduled_at);
        if (inspection.status === 'Submitted') {
            appendMonitorDetail(summary, 'Current Status', 'Submitted — Waiting for Admin Review', 'is-pending-review');
        }
        inspectionMonitorContent.appendChild(summary);

        const inquiryModal = inspectionMonitorTrigger?.closest('.inquiry-modal');
        const inquiryCard = inspectionMonitorTrigger?.closest('.inquiry-card');
        const visibleStatus = inspection.display_status;
        [
            inquiryModal?.querySelector('[data-modal-status-chip]'),
            inquiryCard?.querySelector('.inquiry-card__head .inquiry-status'),
        ].forEach(function (statusChip) {
            if (!statusChip || !visibleStatus || ['Archived', 'Converted to Project', 'Needs Information'].includes(statusChip.dataset.status)) return;
            statusChip.dataset.status = visibleStatus;
            statusChip.textContent = visibleStatus;
        });

        if (inspection.hold_reason) {
            const hold = document.createElement('section');
            hold.className = 'inspection-monitor-modal__hold';
            const title = document.createElement('strong');
            const reason = document.createElement('p');
            const when = document.createElement('span');
            title.textContent = 'Hold Reason';
            reason.textContent = inspection.hold_reason;
            when.textContent = 'Put on hold: ' + (inspection.held_at || 'Not set');
            hold.append(title, reason, when);
            inspectionMonitorContent.appendChild(hold);
        }

        const timeline = document.createElement('section');
        timeline.className = 'inspection-monitor-modal__timeline';
        const timelineTitle = document.createElement('strong');
        timelineTitle.textContent = 'Progress Timeline';
        const timelineList = document.createElement('div');
        const isOnHold = inspection.display_status === 'Inspection On Hold';
        (inspection.timeline || []).forEach(function (step) {
            const row = document.createElement('div');
            const hasTime = step.at && step.at !== 'Not set';
            row.dataset.phase = step.label;
            const isCurrent = step.label === inspection.status && !(isOnHold && step.label === 'Ongoing')
                && (step.label !== 'Submitted' || hasTime);
            row.classList.toggle('is-current', isCurrent);
            row.classList.toggle('is-complete', hasTime && !isCurrent && !(isOnHold && step.label === 'Ongoing'));
            const label = document.createElement('strong');
            const time = document.createElement('span');
            label.textContent = step.label;
            time.textContent = hasTime ? step.at : '';
            row.append(label, time);
            timelineList.appendChild(row);
        });
        timeline.append(timelineTitle, timelineList);
        inspectionMonitorContent.appendChild(timeline);

    };

    const setInspectionMonitorFeedback = function (message, isError) {
        if (!inspectionMonitorFeedback) return;
        inspectionMonitorFeedback.textContent = message || '';
        inspectionMonitorFeedback.hidden = !message;
        inspectionMonitorFeedback.classList.toggle('is-error', Boolean(isError));
    };

    const refreshInspectionMonitor = function () {
        if (!inspectionMonitorId || inspectionMonitorRefreshing) return;
        inspectionMonitorRefreshing = true;
        const requestId = ++inspectionMonitorRequest;
        const url = new URL(window.location.href);
        url.searchParams.set('action', 'monitor_inspection');
        url.searchParams.set('inspection_id', String(inspectionMonitorId));
        fetch(url.toString(), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) { return response.json().then(function (data) { return { response: response, data: data }; }); })
            .then(function (result) {
                if (requestId !== inspectionMonitorRequest || inspectionMonitorModal.hidden) return;
                if (!result.response.ok || result.data.success !== true || !result.data.inspection) throw new Error('Unable to update inspection.');
                const snapshot = JSON.stringify(result.data.inspection);
                if (snapshot !== inspectionMonitorSnapshot) {
                    renderInspectionMonitor(result.data.inspection);
                    inspectionMonitorSnapshot = snapshot;
                }
                setInspectionMonitorFeedback('', false);
            })
            .catch(function () {
                if (requestId === inspectionMonitorRequest && !inspectionMonitorModal.hidden) {
                    setInspectionMonitorFeedback('Unable to update. Retrying automatically.', true);
                }
            })
            .finally(function () {
                if (requestId === inspectionMonitorRequest) inspectionMonitorRefreshing = false;
            });
    };

    const closeInspectionMonitor = function () {
        inspectionMonitorModal.hidden = true;
        inspectionMonitorRequest++;
        inspectionMonitorRefreshing = false;
        inspectionMonitorTrigger?.focus();
    };

    document.addEventListener('click', function (event) {
        const evidenceButton = event.target.closest('[data-inspection-evidence-open]');
        if (evidenceButton) {
            openInspectionEvidenceModal(evidenceButton);
            return;
        }
        if (event.target === inspectionEvidenceModal || event.target.closest('[data-inspection-evidence-close]')) {
            closeInspectionEvidenceModal();
            return;
        }
        const stockButton = event.target.closest('[data-inspection-stock-open]');
        if (stockButton) {
            openInspectionStockModal(stockButton);
            return;
        }
        if (event.target === inspectionStockModal || event.target.closest('[data-inspection-stock-close]')) {
            closeInspectionStockModal();
            return;
        }
        const openButton = event.target.closest('[data-inspection-monitor-open]');
        if (openButton) {
            inspectionMonitorId = Number.parseInt(openButton.dataset.inspectionId || '0', 10);
            if (!inspectionMonitorId) return;
            inspectionMonitorTrigger = openButton;
            inspectionMonitorSnapshot = '';
            inspectionMonitorContent.replaceChildren();
            setInspectionMonitorFeedback('Loading inspection...', false);
            inspectionMonitorModal.hidden = false;
            inspectionMonitorModal.querySelector('[data-inspection-monitor-close]')?.focus();
            refreshInspectionMonitor();
            return;
        }
        if (event.target === inspectionMonitorModal || event.target.closest('[data-inspection-monitor-close]')) {
            closeInspectionMonitor();
        }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !inspectionEvidenceModal.hidden) {
            event.preventDefault();
            closeInspectionEvidenceModal();
            return;
        }
        if (event.key === 'Escape' && !inspectionStockModal.hidden) {
            event.preventDefault();
            closeInspectionStockModal();
            return;
        }
        if (event.key === 'Escape' && !inspectionMonitorModal.hidden) {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeInspectionMonitor();
            return;
        }
        if (event.key === 'Tab' && !inspectionMonitorModal.hidden) {
            const controls = Array.from(inspectionMonitorModal.querySelectorAll('button:not([disabled])'));
            if (!controls.length) return;
            const first = controls[0];
            const last = controls[controls.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    const showConfirm = function (form, message, details, labels = {}) {
        pendingConfirmForm = form;
        form.dataset.confirmationMode = labels.mode || 'submit';
        delete confirmBox.dataset.submitting;
        const titleBox = confirmBox.querySelector('#inquiryConfirmTitle');
        const messageBox = confirmBox.querySelector('[data-inquiry-confirm-message]');
        const detailsBox = confirmBox.querySelector('[data-inquiry-confirm-details]');
        const cancelButton = confirmBox.querySelector('[data-inquiry-confirm-no]');
        const confirmButton = confirmBox.querySelector('[data-inquiry-confirm-yes]');
        if (cancelButton) cancelButton.disabled = false;
        if (confirmButton) confirmButton.disabled = false;
        if (titleBox) {
            titleBox.textContent = labels.title || 'Are you sure?';
        }

        if (messageBox) {
            messageBox.textContent = message;
        }

        if (messageBox && detailsBox) {
            if (labels.detailsBeforeMessage) {
                messageBox.before(detailsBox);
            } else {
                messageBox.after(detailsBox);
            }
        }

        if (cancelButton) {
            cancelButton.textContent = labels.cancel || 'No';
        }

        if (confirmButton) {
            confirmButton.textContent = labels.confirm || 'Yes';
        }

        if (detailsBox) {
            detailsBox.replaceChildren();
            if (details && details.length) {
                details.forEach(function (detail) {
                    const row = document.createElement('div');
                    const term = document.createElement('dt');
                    const description = document.createElement('dd');
                    row.className = 'inquiry-confirm__detail-row';
                    if (detail.warning) row.classList.add('inquiry-confirm__detail-row--warning');
                    term.textContent = detail.label;
                    description.textContent = detail.value || 'Not set';
                    row.append(term, description);
                    detailsBox.append(row);
                });
                detailsBox.hidden = false;
                confirmBox.querySelector('.inquiry-confirm__panel')?.classList.add('has-details');
            } else {
                detailsBox.hidden = true;
                confirmBox.querySelector('.inquiry-confirm__panel')?.classList.remove('has-details');
            }
        }

        confirmBox.hidden = false;
        confirmBox.querySelector('[data-inquiry-confirm-no]')?.focus();
    };

    const closeConfirm = function () {
        if (confirmBox.dataset.submitting === '1') {
            return;
        }
        if (pendingConfirmForm?.dataset.confirmationMode === 'quotation-item-remove') {
            pendingQuotationItemRemoval = null;
        }
        if (pendingConfirmForm) {
            delete pendingConfirmForm.dataset.confirmationMode;
        }
        pendingConfirmForm = null;
        confirmBox.hidden = true;
    };

    const inquiryReviewHasChanges = function (modal) {
        return false;
    };

    const discardInquiryReviewChanges = function (modal) {
        return modal;
    };

    const closeDiscardConfirm = function (keepEditing = false) {
        const modal = pendingDiscardModal;
        const keepAction = pendingDiscardKeepAction;
        pendingDiscardModal = null;
        pendingDiscardAction = null;
        pendingDiscardKeepAction = null;
        discardConfirmBox.hidden = true;

        if (keepEditing && modal) {
            if (keepAction) {
                keepAction();
            } else {
                modal.querySelector('select[name="engineer_id"], input[name="inspection_date"]')?.focus();
            }
        }
    };

    const showDiscardConfirm = function (modal, onDiscard, onKeepEditing) {
        pendingDiscardModal = modal;
        pendingDiscardAction = onDiscard;
        pendingDiscardKeepAction = onKeepEditing;
        discardConfirmBox.hidden = false;
        discardConfirmBox.querySelector('[data-inquiry-discard-keep]')?.focus();
    };

    const closeQuotationDraftDiscardConfirm = function () {
        pendingQuotationDraftSave = null;
        pendingQuotationDraftDiscard = null;
        quotationDraftDiscardBox.hidden = true;
        quotationDraftLeaveTrigger?.focus({ preventScroll: true });
        quotationDraftLeaveTrigger = null;
    };

    const showQuotationDraftDiscardConfirm = function (onSave, onDiscard, isLogout) {
        quotationDraftLeaveTrigger = document.activeElement;
        const title = quotationDraftDiscardBox.querySelector('[data-quotation-draft-leave-title]');
        const message = quotationDraftDiscardBox.querySelector('[data-quotation-draft-leave-message]');
        const saveButton = quotationDraftDiscardBox.querySelector('[data-quotation-draft-save-leave]');
        const discardButton = quotationDraftDiscardBox.querySelector('[data-quotation-draft-discard-yes]');
        if (title) title.textContent = isLogout ? 'Save quotation draft before logout?' : 'Save quotation draft?';
        if (message) message.textContent = isLogout
            ? 'Save your latest changes before logging out, or discard them.'
            : 'Save your latest changes before leaving, or discard them.';
        if (saveButton) saveButton.textContent = isLogout ? 'Save Draft & Logout' : 'Save Draft & Leave';
        if (discardButton) discardButton.textContent = isLogout ? 'Discard Changes & Logout' : 'Discard Changes & Leave';
        pendingQuotationDraftSave = onSave;
        pendingQuotationDraftDiscard = onDiscard;
        quotationDraftDiscardBox.hidden = false;
        saveButton?.focus();
    };

    const closePrerequisiteNotice = function () {
        prerequisiteNotice.hidden = true;
    };

    const showPrerequisiteNotice = function (message) {
        const messageBox = prerequisiteNotice.querySelector('[data-prerequisite-notice-message]');
        if (messageBox) {
            messageBox.textContent = message;
        }

        prerequisiteNotice.hidden = false;
        prerequisiteNotice.querySelector('[data-prerequisite-notice-ok]')?.focus();
    };

    const inquiryDetailsEditForm = document.querySelector('.inquiry-details-edit-form');
    const inquiryDetailsSaveButton = inquiryDetailsEditForm?.querySelector('[data-inquiry-details-save]');
    const inquiryEditOpenButton = document.querySelector('[data-inquiry-details-edit-open]');
    const inquiryDetailsView = inquiryDetailsEditForm?.closest('[data-inquiry-panel="client"]')?.querySelector('[data-inquiry-details-view]');
    const inquiryEditCancelButton = inquiryDetailsEditForm?.querySelector('[data-inquiry-details-cancel]');
    const inquiryEditDate = inquiryDetailsEditForm?.querySelector('[data-inquiry-edit-date]');
    const inquiryEditPhone = inquiryDetailsEditForm?.querySelector('[name="contact_no"]');
    const inquiryEditDateError = inquiryDetailsEditForm?.querySelector('[data-inquiry-edit-date-error]');
    const inquiryEditPhoneError = inquiryDetailsEditForm?.querySelector('[data-inquiry-edit-phone-error]');
    const detailsServiceCategory = inquiryDetailsEditForm?.querySelector('[data-inquiry-service-category]');
    const otherServiceField = inquiryDetailsEditForm?.querySelector('[data-inquiry-other-service-field]');
    const otherServiceInput = otherServiceField?.querySelector('input[name="other_service_details"]');
    let inquiryDetailsSaveAccepted = false;
    let inquiryDetailsSaving = false;

    const editableFormValue = function (form) {
        return Array.from(new FormData(form).entries())
            .filter(function (entry) {
                return !['csrf_token', 'action', 'inquiry_id'].includes(entry[0]);
            })
            .map(function (entry) {
                return entry[0] + '=' + String(entry[1]).trim();
            })
            .join('&');
    };

    if (inquiryDetailsEditForm && inquiryDetailsSaveButton) {
        const initialDate = inquiryEditDate?.value || '';
        inquiryDetailsEditForm.noValidate = true;
        inquiryEditOpenButton?.addEventListener('click', function () {
            if (inquiryDetailsView) inquiryDetailsView.hidden = true;
            inquiryDetailsEditForm.hidden = false;
            inquiryEditOpenButton.setAttribute('aria-expanded', 'true');
            inquiryEditOpenButton.disabled = true;
        });
        const cancelDetailsEdit = function () {
            inquiryDetailsEditForm.reset();
            if (inquiryEditDateError) inquiryEditDateError.textContent = '';
            if (inquiryEditPhoneError) inquiryEditPhoneError.textContent = '';
            syncOtherServiceField();
            inquiryDetailsEditForm.hidden = true;
            if (inquiryDetailsView) inquiryDetailsView.hidden = false;
            inquiryEditOpenButton?.setAttribute('aria-expanded', 'false');
            if (inquiryEditOpenButton) inquiryEditOpenButton.disabled = false;
            inquiryEditOpenButton?.focus();
            updateDetailsSaveState();
        };
        inquiryEditCancelButton?.addEventListener('click', function () {
            if (inquiryDetailsEditForm.dataset.dirty === '1') {
                showDiscardConfirm(inquiryDetailsEditForm.closest('.inquiry-modal'), cancelDetailsEdit, function () { inquiryEditCancelButton.focus(); });
            } else {
                cancelDetailsEdit();
            }
        });
        const initialDetailsValue = editableFormValue(inquiryDetailsEditForm);
        const updateDetailsSaveState = function () {
            let unchangedDate = false;
            if (inquiryEditDate) {
                window.EdgeInspectionDate.sync(inquiryEditDate);
                const dateState = window.EdgeInspectionDate.state(inquiryEditDate, window.EdgeInspectionDate.range());
                unchangedDate = inquiryEditDate.value !== '' && inquiryEditDate.value === initialDate && dateState !== 'invalid';
                const dateInvalid = !unchangedDate && dateState !== 'valid';
                inquiryEditDate.setCustomValidity(dateInvalid ? window.EdgeInquiryName.messages.date : '');
            }
            if (inquiryEditPhone) inquiryEditPhone.setCustomValidity(window.EdgeInquiryName.validPhone(inquiryEditPhone.value) ? '' : window.EdgeInquiryName.messages.phone);
            const hasChanges = editableFormValue(inquiryDetailsEditForm) !== initialDetailsValue;
            const isValid = Array.from(inquiryDetailsEditForm.elements).every(function (field) {
                return (field === inquiryEditDate && unchangedDate) || !field.willValidate || field.checkValidity();
            });
            inquiryDetailsEditForm.dataset.dirty = hasChanges ? '1' : '0';
            inquiryDetailsSaveButton.disabled = inquiryDetailsSaving || !hasChanges || !isValid;
        };

        inquiryEditPhone?.addEventListener('input', function () {
            inquiryEditPhone.value = window.EdgeInquiryName.normalizePhone(inquiryEditPhone.value);
        });
        inquiryDetailsEditForm.addEventListener('input', updateDetailsSaveState);
        inquiryDetailsEditForm.addEventListener('change', updateDetailsSaveState);
        inquiryEditDate?.addEventListener('focus', updateDetailsSaveState);
        inquiryEditDate?.addEventListener('blur', function () {
            if (inquiryEditDateError) inquiryEditDateError.textContent = inquiryEditDate.value === initialDate ? '' : inquiryEditDate.validationMessage;
        });
        inquiryEditPhone?.addEventListener('blur', function () {
            if (inquiryEditPhoneError) inquiryEditPhoneError.textContent = inquiryEditPhone.validationMessage;
        });
        inquiryEditDate?.addEventListener('input', function () { if (inquiryEditDateError) inquiryEditDateError.textContent = ''; });
        inquiryEditPhone?.addEventListener('input', function () { if (inquiryEditPhoneError) inquiryEditPhoneError.textContent = ''; });
        inquiryDetailsEditForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            updateDetailsSaveState();
            if (inquiryDetailsSaving || inquiryDetailsSaveButton.disabled) return;
            if (!navigator.onLine) {
                showPrerequisiteNotice('No internet connection. Your changes are not saved yet. Keep this page open and try again when online.');
                return;
            }
            inquiryDetailsSaving = true;
            updateDetailsSaveState();
            const detailsData = new FormData(inquiryDetailsEditForm);
            inquiryDetailsEditForm.inert = true;
            try {
                const response = await fetch(inquiryDetailsEditForm.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: detailsData,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const result = await response.json();
                if (!result.success) {
                    showPrerequisiteNotice(result.message || 'Could not save your changes. Please try again.');
                    return;
                }
                inquiryDetailsSaveAccepted = true;
                window.location.href = result.redirect;
            } catch (error) {
                showPrerequisiteNotice('Could not confirm if changes were saved. Keep this page open and check the inquiry before trying again.');
            } finally {
                inquiryDetailsEditForm.inert = false;
                inquiryDetailsSaving = false;
                updateDetailsSaveState();
            }
        });

        const syncOtherServiceField = function () {
            const showOtherService = detailsServiceCategory?.value === 'Other / Not sure yet';
            if (otherServiceField) otherServiceField.hidden = !showOtherService;
            if (otherServiceInput) {
                otherServiceInput.disabled = !showOtherService;
                otherServiceInput.required = showOtherService;
            }
            updateDetailsSaveState();
        };

        detailsServiceCategory?.addEventListener('change', function (event) {
            syncOtherServiceField();
            if (event.isTrusted && detailsServiceCategory.value === 'Other / Not sure yet') otherServiceInput?.focus();
        });
        syncOtherServiceField();
        updateDetailsSaveState();
    }

    document.addEventListener('click', function (event) {
        const link = event.target.closest('a[href]');
        if (
            !link
            || inquiryDetailsSaveAccepted
            || inquiryDetailsEditForm?.dataset.dirty !== '1'
            || link.target === '_blank'
            || link.hasAttribute('download')
        ) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        showDiscardConfirm(
            inquiryDetailsEditForm.closest('.inquiry-modal'),
            function () {
                inquiryDetailsSaveAccepted = true;
                window.location.href = link.href;
            },
            function () {
                inquiryDetailsEditForm.querySelector('input:not([type="hidden"]), select, textarea')?.focus();
            }
        );
    }, true);

    window.addEventListener('offline', function () {
        if (inquiryDetailsEditForm?.dataset.dirty === '1') {
            showPrerequisiteNotice(inquiryDetailsSaving
                ? 'Connection lost while saving. The save is not yet confirmed. Keep this page open.'
                : 'Connection lost. Your changes are not saved yet. Keep this page open and save after the connection returns.');
        }
    });

    const closeModal = function (modal) {
        if (!modal || modal.dataset.quotationSending === '1' || modal.dataset.reviewSaving === '1') {
            return;
        }

        modal.hidden = true;
        document.body.classList.remove('inquiry-modal-open');
        sessionStorage.removeItem('edgeLastInquiryModal');

        if (lastOpenButton) {
            lastOpenButton.focus();
            lastOpenButton = null;
        }

        document.dispatchEvent(new CustomEvent('edge:inquiry-modal-closed'));
    };

    const setQuotationSendingState = function (modal, isSending) {
        if (!modal) {
            return;
        }

        if (isSending) {
            modal.dataset.quotationSending = '1';
            modal.classList.add('is-quotation-sending');
            modal.setAttribute('aria-busy', 'true');
            modal.inert = true;
            modal.querySelectorAll('button').forEach(function (button) {
                button.dataset.sendLockWasDisabled = button.disabled ? '1' : '0';
                button.disabled = true;
            });
            modal.querySelectorAll('.inquiry-quote-edit-link, .inquiry-quote-pdf-link').forEach(function (link) {
                link.dataset.sendLockTabindex = link.getAttribute('tabindex') ?? '__none__';
                link.setAttribute('tabindex', '-1');
                link.setAttribute('aria-disabled', 'true');
            });
            return;
        }

        delete modal.dataset.quotationSending;
        modal.classList.remove('is-quotation-sending');
        modal.removeAttribute('aria-busy');
        modal.inert = false;
        modal.querySelectorAll('[data-send-lock-was-disabled]').forEach(function (button) {
            button.disabled = button.dataset.sendLockWasDisabled === '1';
            delete button.dataset.sendLockWasDisabled;
        });
        modal.querySelectorAll('[data-send-lock-tabindex]').forEach(function (link) {
            const previousTabindex = link.dataset.sendLockTabindex;
            if (previousTabindex === '__none__') {
                link.removeAttribute('tabindex');
            } else {
                link.setAttribute('tabindex', previousTabindex);
            }
            link.removeAttribute('aria-disabled');
            delete link.dataset.sendLockTabindex;
        });
    };

    const setReviewSavingState = function (modal, isSaving) {
        if (!modal) {
            return;
        }

        if (isSaving) {
            modal.dataset.reviewSaving = '1';
            modal.classList.add('is-review-saving');
            modal.setAttribute('aria-busy', 'true');
            modal.querySelectorAll('button, select, textarea, input:not([type="hidden"])').forEach(function (control) {
                control.dataset.reviewLockWasDisabled = control.disabled ? '1' : '0';
                control.disabled = true;
            });
            modal.querySelectorAll('a').forEach(function (link) {
                link.dataset.reviewLockTabindex = link.getAttribute('tabindex') ?? '__none__';
                link.setAttribute('tabindex', '-1');
                link.setAttribute('aria-disabled', 'true');
            });
            return;
        }

        delete modal.dataset.reviewSaving;
        modal.classList.remove('is-review-saving');
        modal.removeAttribute('aria-busy');
        modal.querySelectorAll('[data-review-lock-was-disabled]').forEach(function (control) {
            control.disabled = control.dataset.reviewLockWasDisabled === '1';
            delete control.dataset.reviewLockWasDisabled;
        });
        modal.querySelectorAll('[data-review-lock-tabindex]').forEach(function (link) {
            const previousTabindex = link.dataset.reviewLockTabindex;
            if (previousTabindex === '__none__') {
                link.removeAttribute('tabindex');
            } else {
                link.setAttribute('tabindex', previousTabindex);
            }
            link.removeAttribute('aria-disabled');
            delete link.dataset.reviewLockTabindex;
        });
    };

    const setInspectionSchedulingState = function (modal, isScheduling, loadingText) {
        if (!modal) {
            return;
        }

        if (isScheduling) {
            window.edgeActionLoading?.show({
                title: loadingText || 'Saving inspection schedule...',
                message: 'Please wait. Do not close this page.',
            });
        } else {
            window.edgeActionLoading?.hide();
        }

        if (isScheduling) {
            modal.dataset.inspectionScheduling = '1';
            modal.classList.add('is-inspection-scheduling');
            modal.setAttribute('aria-busy', 'true');
            // I-lock ang modal para hindi mabago ang schedule habang nagsa-save.
            modal.inert = true;
            modal.querySelectorAll('button, select, textarea, input:not([type="hidden"])').forEach(function (control) {
                control.dataset.scheduleLockWasDisabled = control.disabled ? '1' : '0';
                control.disabled = true;
            });
            modal.querySelectorAll('a').forEach(function (link) {
                link.dataset.scheduleLockTabindex = link.getAttribute('tabindex') ?? '__none__';
                link.setAttribute('tabindex', '-1');
                link.setAttribute('aria-disabled', 'true');
            });
            return;
        }

        delete modal.dataset.inspectionScheduling;
        modal.classList.remove('is-inspection-scheduling');
        modal.removeAttribute('aria-busy');
        modal.inert = false;
        modal.querySelectorAll('[data-schedule-lock-was-disabled]').forEach(function (button) {
            button.disabled = button.dataset.scheduleLockWasDisabled === '1';
            delete button.dataset.scheduleLockWasDisabled;
        });
        modal.querySelectorAll('[data-schedule-lock-tabindex]').forEach(function (link) {
            const previousTabindex = link.dataset.scheduleLockTabindex;
            if (previousTabindex === '__none__') {
                link.removeAttribute('tabindex');
            } else {
                link.setAttribute('tabindex', previousTabindex);
            }
            link.removeAttribute('aria-disabled');
            delete link.dataset.scheduleLockTabindex;
        });
    };

    const applyArchivedReadOnly = function (container) {
        if (!container || container.dataset.readonlyApplied === '1') return;
        container.dataset.readonlyApplied = '1';
        container.querySelectorAll('input:not([type="hidden"]), textarea').forEach(function (field) {
            field.readOnly = true;
            field.setAttribute('aria-readonly', 'true');
            if (field.matches('[type="checkbox"], [type="radio"], [type="file"]')) {
                field.disabled = true;
            }
        });
        container.querySelectorAll('select, button').forEach(function (control) {
            control.disabled = true;
        });
        container.querySelectorAll('form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
            });
        });
    };

    const openModal = function (modal) {
        if (!modal) {
            return;
        }

        applyArchivedReadOnly(modal.querySelector('[data-archived-readonly="true"]'));
        modal.hidden = false;
        if (modal.classList.contains('inquiry-modal--page')) {
            document.body.classList.remove('inquiry-modal-open');
        } else {
            document.body.classList.add('inquiry-modal-open');
        }
        sessionStorage.setItem('edgeLastInquiryModal', modal.id);

        const inquiryId = Number.parseInt(modal.dataset.inquiryId || '0', 10);
        if (inquiryId > 0) {
            document.dispatchEvent(new CustomEvent('edge:inquiry-opened', {
                detail: { inquiryId: inquiryId },
            }));
        }

        const closeButton = modal.querySelector('[data-inquiry-modal-close]');
        if (closeButton) {
            closeButton.focus();
        }
    };

    document.querySelectorAll('[data-archived-readonly="true"]').forEach(applyArchivedReadOnly);

    const activateModalTab = function (modal, target) {
        if (!modal || !target || modal.dataset.quotationSending === '1' || modal.dataset.reviewSaving === '1' || modal.dataset.inspectionScheduling === '1') {
            return false;
        }

        const tabs = Array.from(modal.querySelectorAll('[data-inquiry-tab]'));
        const panels = Array.from(modal.querySelectorAll('[data-inquiry-panel]'));
        const targetTab = tabs.find(function (tab) {
            return tab.getAttribute('data-inquiry-tab') === target;
        });
        if (!targetTab || targetTab.disabled || targetTab.classList.contains('chip-disabled')) {
            return false;
        }

        tabs.forEach(function (tab) {
            const isSelected = tab === targetTab;
            tab.classList.toggle('is-active', isSelected);
            tab.classList.toggle('is-current', isSelected);
            tab.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            tab.setAttribute('aria-current', isSelected ? 'step' : 'false');
        });
        panels.forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-inquiry-panel') !== target;
            panel.classList.toggle('is-active', !panel.hidden);
        });
        return true;
    };

    const pushModalHistory = function (modal, target) {
        const url = new URL(window.location.href);
        const currentDepth = window.history.state?.inquiryModalId === modal.id
            ? Number.parseInt(window.history.state.inquiryDepth || '0', 10)
            : 0;
        if (modal.classList.contains('inquiry-modal--page')) {
            url.searchParams.delete('open');
            url.searchParams.set('details', modal.dataset.inquiryId || '');
        } else {
            url.searchParams.set('open', modal.id);
        }
        url.searchParams.set('tab', target);
        window.history.pushState({
            inquiryModalId: modal.id,
            inquiryTab: target,
            inquiryDepth: currentDepth + 1,
        }, '', url);
    };

    // Shared opener ito para sa Admin bell at ibang inquiry links sa parehong page.
    window.edgeOpenInquiryModalAtTab = function (modalId, targetTab) {
        const modal = document.getElementById(String(modalId || ''));
        if (!modal) {
            return false;
        }

        document.querySelectorAll('.inquiry-modal:not([hidden])').forEach(function (openInquiryModal) {
            if (openInquiryModal !== modal) {
                closeModal(openInquiryModal);
            }
        });

        openModal(modal);
        const requestedTab = String(targetTab || 'client');
        const activeTab = activateModalTab(modal, requestedTab) ? requestedTab : 'client';
        pushModalHistory(modal, activeTab);
        return true;
    };

    const requestCloseModal = function (modal) {
        if (modal?.dataset.quotationSending === '1' || modal?.dataset.reviewSaving === '1' || modal?.dataset.inspectionScheduling === '1') {
            return;
        }

        if (inquiryReviewHasChanges(modal)) {
            showDiscardConfirm(modal, function () {
                discardInquiryReviewChanges(modal);
                closeModal(modal);
                window.history.replaceState({}, document.title, 'inquiries.php');
            });
            return;
        }

        closeModal(modal);
        window.history.replaceState({}, document.title, 'inquiries.php');
    };

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-inquiry-modal-open]');
        if (!button) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const modalId = button.getAttribute('data-inquiry-modal-open');
        lastOpenButton = button;
        const modal = document.getElementById(modalId);
        openModal(modal);

        if (modal) {
            const requestedTab = button.getAttribute('data-inquiry-open-tab') || 'client';
            let activeTab = requestedTab;
            if (!activateModalTab(modal, activeTab)) {
                activeTab = 'client';
                activateModalTab(modal, activeTab);
            }
            pushModalHistory(modal, activeTab);
        }
    });

    document.querySelectorAll('.inquiry-status-link, .inquiry-view-link').forEach(function (link) {
        link.addEventListener('click', function (event) {
            // Bagong filter view ito, kaya mula sa taas magsisimula ang listahan.
            sessionStorage.removeItem('edgeLastInquiryModal');
            sessionStorage.setItem(listStartAtTopKey, '1');
            showPageLoading();
            event.preventDefault();

            window.requestAnimationFrame(function () {
                window.requestAnimationFrame(function () {
                    window.location.assign(link.href);
                });
            });
        });
    });

    const filterForm = document.querySelector('.inquiry-filter-bar');
    filterForm?.addEventListener('submit', showPageLoading);

    document.addEventListener('click', function (event) {
        const modal = event.target.closest('.inquiry-modal');
        if (modal && !modal.classList.contains('inquiry-modal--page') && (event.target === modal || event.target.closest('[data-inquiry-modal-close]'))) {
            if (event.target.closest('[data-inquiry-modal-close]')) {
                event.preventDefault();
            }
            requestCloseModal(modal);
        }
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('.inquiry-modal.is-quotation-sending, .inquiry-modal.is-review-saving, .inquiry-modal.is-inspection-scheduling')) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);

    const closeArchiveModal = function (modal) {
        if (modal) {
            modal.hidden = true;
            document.dispatchEvent(new CustomEvent('edge:inquiry-modal-closed'));
        }
    };

    document.addEventListener('click', function (event) {
        const openButton = event.target.closest('[data-archive-modal-open]');
        if (openButton) {
            const modal = document.getElementById(openButton.getAttribute('data-archive-modal-open'));
            if (modal) {
                modal.hidden = false;
                modal.querySelector('textarea')?.focus();
            }
            return;
        }

        const modal = event.target.closest('.inquiry-archive-modal');
        if (modal && (event.target === modal || event.target.closest('[data-archive-modal-close]'))) {
            closeArchiveModal(modal);
        }
    });

    document.querySelectorAll('.inquiry-schedule-form').forEach(function (form) {
        const dateInput = form.querySelector('.js-admin-inspection-date');
        const dateButton = form.querySelector('.js-admin-date-picker-button');
        const modal = form.closest('.inquiry-modal');
        const draftKey = modal?.dataset.inquiryId ? 'edgeInquiryScheduleDraft:' + modal.dataset.inquiryId : '';
        const submitButton = form.querySelector('[data-schedule-submit]');
        const engineerInput = form.querySelector('select[name="engineer_id"]');
        const reasonWrap = form.querySelector('[data-admin-reschedule-reason]');
        const reasonInput = form.querySelector('textarea[name="reschedule_reason"]');
        const reasonFeedback = form.querySelector('[data-admin-reschedule-reason-feedback]');
        const scheduleFeedback = form.querySelector('[data-admin-schedule-feedback]');
        const scheduleConflictFeedback = form.querySelector('[data-admin-schedule-conflict-feedback]');
        const dateCutoffFeedback = form.querySelector('[data-admin-date-cutoff-feedback]');
        const rescheduleGuidance = form.querySelector('[data-admin-reschedule-guidance]');
        const hasExistingSchedule = form.dataset.hasExistingSchedule === '1';
        const defaultSubmitLabel = submitButton?.textContent || 'Confirm Schedule & Notify Client and Engineer';

        const hasAssignmentChanges = function () {
            return (engineerInput?.value || '') !== (form.dataset.originalEngineer || '')
                || dateInput.value !== (form.dataset.originalDate || '');
        };

        const syncInvalidUi = function () {
            if (form.dataset.submitAttempted !== '1') {
                return;
            }

            form.querySelectorAll('input, select, textarea').forEach(function (field) {
                field.classList.toggle('is-invalid', !field.checkValidity());
            });
        };

        if (!dateInput) {
            return;
        }

        form.noValidate = true;
        window.EdgeValidationTiming?.trackEdits(form);

        if (draftKey && !hasExistingSchedule) {
            try {
                const draft = JSON.parse(sessionStorage.getItem(draftKey) || '{}');
                if (draft.engineer_id) form.querySelector('select[name="engineer_id"]').value = draft.engineer_id;
                if (draft.inspection_date) dateInput.value = draft.inspection_date;
                if (draft.site_notes) form.querySelector('textarea[name="site_notes"]').value = draft.site_notes;
                if (draft.reschedule_reason && reasonInput) reasonInput.value = draft.reschedule_reason;
            } catch (error) {
                sessionStorage.removeItem(draftKey);
            }
        } else if (draftKey && hasExistingSchedule) {
            // Lumang reschedule draft ay hindi dapat magmukhang bagong change.
            sessionStorage.removeItem(draftKey);
        }

        const manilaDateFormatter = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            hourCycle: 'h23',
        });
        let engineerBusyOnDate = false;
        let engineerAvailabilityPending = false;
        let availabilityRequestId = 0;
        let dateCutoffMessage = '';
        let initialDateCheck = true;

        const getManilaNow = function () {
            const parts = manilaDateFormatter.formatToParts(new Date()).reduce(function (values, part) {
                if (part.type !== 'literal') {
                    values[part.type] = part.value;
                }
                return values;
            }, {});

            return {
                date: parts.year + '-' + parts.month + '-' + parts.day,
                hour: Number.parseInt(parts.hour || '0', 10),
            };
        };

        const addDaysToDate = function (dateValue, days) {
            const parts = dateValue.split('-').map(Number);
            const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + days));
            return date.toISOString().slice(0, 10);
        };

        const getEarliestScheduleDate = function () {
            const manilaNow = getManilaNow();
            return manilaNow.hour >= 17
                ? addDaysToDate(manilaNow.date, 1)
                : manilaNow.date;
        };

        const syncDateAvailability = function () {
            const manilaNow = getManilaNow();
            const earliestDate = getEarliestScheduleDate();
            const latestDate = addDaysToDate(manilaNow.date, 30);
            const originalDate = form.dataset.originalDate || '';
            const keepExistingDate = originalDate !== ''
                && dateInput.value === originalDate
                && (originalDate < earliestDate || originalDate > latestDate);
            dateInput.min = keepExistingDate ? '' : earliestDate;
            dateInput.max = keepExistingDate ? '' : latestDate;

            if (!keepExistingDate && dateInput.value && (dateInput.value < earliestDate || dateInput.value > latestDate)) {
                const removedDate = dateInput.value;
                dateInput.value = '';
                const pastDateAlreadyShown = initialDateCheck && !hasExistingSchedule
                    && Boolean(form.querySelector('.inquiry-tentative-date--past'));
                dateCutoffMessage = pastDateAlreadyShown ? '' : removedDate === manilaNow.date && manilaNow.hour >= 17
                    ? 'Today is no longer available. Choose tomorrow onward.'
                    : 'The tentative date is no longer available. Choose an allowed date.';
            } else if (dateInput.value) {
                dateCutoffMessage = '';
            }

            if (dateCutoffFeedback) {
                dateCutoffFeedback.textContent = dateCutoffMessage;
                dateCutoffFeedback.hidden = dateCutoffMessage === '';
            }
            initialDateCheck = false;
        };

        const loadEngineerAvailability = function () {
            const engineerId = Number.parseInt(engineerInput?.value || '0', 10);
            const selectedDate = dateInput.value;
            const requestId = ++availabilityRequestId;

            if (engineerId <= 0 || selectedDate === '') {
                engineerBusyOnDate = false;
                engineerAvailabilityPending = false;
                syncRescheduleControls(false);
                return;
            }

            engineerBusyOnDate = false;
            engineerAvailabilityPending = true;
            syncRescheduleControls(false);

            const url = new URL('/codesamplecaps/ADMIN/sidebar/inquiries/php/engineer_schedule_availability.php', window.location.origin);
            url.searchParams.set('engineer_id', String(engineerId));
            url.searchParams.set('date', selectedDate);
            url.searchParams.set('exclude_inspection_id', modal?.dataset.inspectionId || '0');

            fetch(url.toString(), { headers: { Accept: 'application/json' }, cache: 'no-store' })
                .then(function (response) {
                    if (!response.ok) throw new Error('Schedule check failed.');
                    return response.json();
                })
                .then(function (data) {
                    if (requestId !== availabilityRequestId) return;
                    engineerAvailabilityPending = false;
                    if (!data.success) {
                        syncRescheduleControls(false);
                        return;
                    }
                    engineerBusyOnDate = data.engineer_busy === true;
                    syncRescheduleControls(false);
                })
                .catch(function () {
                    if (requestId !== availabilityRequestId) return;
                    // Server validation ang huling safety kapag may temporary connection problem.
                    engineerAvailabilityPending = false;
                    engineerBusyOnDate = false;
                    syncRescheduleControls(false);
                });
        };

        const scheduleValidationMessage = function () {
            if (!engineerInput?.value) return 'Select an Engineer.';
            if (!dateInput.value) return 'Choose an inspection date.';
            if (!dateInput.checkValidity()) return 'Choose a valid inspection date.';
            if (engineerAvailabilityPending) return 'Checking Engineer availability.';
            if (engineerBusyOnDate) return 'This Engineer already has an inspection on this date.';
            return '';
        };

        const scheduleConflictMessage = function () {
            const engineerName = engineerInput?.selectedOptions?.[0]?.textContent?.trim() || 'This Engineer';
            const parts = dateInput.value.split('-').map(Number);
            let dateLabel = dateInput.value;
            if (parts.length === 3 && parts.every(Number.isFinite)) {
                dateLabel = new Intl.DateTimeFormat('en-US', {
                    month: 'short',
                    day: 'numeric',
                    year: 'numeric',
                    timeZone: 'UTC',
                }).format(new Date(Date.UTC(parts[0], parts[1] - 1, parts[2])));
            }
            return engineerName + ' already has an inspection on ' + dateLabel + '. Choose another Engineer or date.';
        };

        const syncScheduleConflictUi = function (hasConflict) {
            dateInput.classList.toggle('is-conflict', hasConflict);
        };

        const setFeedback = function (element, message) {
            if (!element) return;
            element.textContent = message;
            element.hidden = message === '';
        };

        const setScheduleFeedback = function (message, state) {
            if (!scheduleFeedback) return;
            scheduleFeedback.dataset.state = state;
            setFeedback(scheduleFeedback, message);
        };

        const setRescheduleGuidance = function (message, state) {
            if (!rescheduleGuidance || rescheduleGuidance.textContent === message) return;
            rescheduleGuidance.textContent = message;
            rescheduleGuidance.dataset.state = state;
            rescheduleGuidance.hidden = message === '';
        };

        const wasScheduleFieldEdited = function () {
            return engineerInput?.dataset.touched === '1'
                || dateInput.dataset.touched === '1';
        };

        const validRescheduleReason = function () {
            const value = (reasonInput?.value || '').trim();
            if (value.length < 5) {
                return 'Enter a short reason for rescheduling.';
            }
            if (value.length > 1000) {
                return 'Reschedule note must not exceed 1000 characters.';
            }
            return '';
        };

        const syncRescheduleControls = function (forceFeedback) {
            if (!submitButton || form.dataset.submitting === '1') {
                return;
            }

            syncDateAvailability();
            if (!hasExistingSchedule) {
                const scheduleMessage = scheduleValidationMessage();
                submitButton.disabled = scheduleMessage !== '';
                const conflictMessage = engineerBusyOnDate ? scheduleConflictMessage() : '';
                syncScheduleConflictUi(conflictMessage !== '');
                setFeedback(scheduleConflictFeedback, conflictMessage);
                const engineerWasTouched = engineerInput?.dataset.touched === '1';
                const dateWasTouched = dateInput.dataset.touched === '1';
                engineerInput?.classList.toggle('is-invalid', engineerWasTouched && !engineerInput.value);
                dateInput.classList.toggle(
                    'is-invalid',
                    !engineerBusyOnDate && dateWasTouched && (!dateInput.value || !dateInput.checkValidity())
                );

                if (scheduleMessage === '') {
                    setScheduleFeedback('Ready to confirm and notify.', 'ready');
                } else if (engineerBusyOnDate) {
                    setScheduleFeedback('Choose another Engineer or date.', 'error');
                } else if (!engineerInput?.value) {
                    setScheduleFeedback('Select an Engineer.', 'neutral');
                } else if (engineerAvailabilityPending) {
                    setScheduleFeedback('Checking Engineer availability.', 'neutral');
                } else if (!dateInput.value) {
                    setScheduleFeedback('Choose an inspection date.', 'neutral');
                } else {
                    setScheduleFeedback('Choose a valid inspection date.', 'error');
                }
                return;
            }

            const changed = hasAssignmentChanges();
            const scheduleMessage = changed ? scheduleValidationMessage() : '';
            const hasValidScheduleChange = changed && scheduleMessage === '';
            const conflictMessage = changed && engineerBusyOnDate ? scheduleConflictMessage() : '';
            syncScheduleConflictUi(conflictMessage !== '');
            setFeedback(scheduleConflictFeedback, conflictMessage);
            if (reasonWrap && reasonInput) {
                reasonWrap.hidden = !hasValidScheduleChange;
                reasonInput.disabled = !hasValidScheduleChange;
                reasonInput.required = hasValidScheduleChange;

                if (!hasValidScheduleChange) {
                    reasonInput.setCustomValidity('');
                    reasonInput.classList.remove('is-invalid');
                    setFeedback(reasonFeedback, '');
                } else {
                    const reasonMessage = validRescheduleReason();
                    reasonInput.setCustomValidity(reasonMessage);
                    const showReasonMessage = reasonMessage !== ''
                        && (forceFeedback || reasonInput.dataset.touched === '1');
                    reasonInput.classList.toggle('is-invalid', showReasonMessage);
                    setFeedback(reasonFeedback, showReasonMessage ? reasonMessage : '');
                }
            }

            const reasonMessage = hasValidScheduleChange && reasonInput ? validRescheduleReason() : '';
            submitButton.disabled = !hasValidScheduleChange || reasonMessage !== '';

            if (!changed) {
                setRescheduleGuidance('Change engineer or date.', 'neutral');
                setScheduleFeedback('', 'neutral');
            } else if (!hasValidScheduleChange) {
                setRescheduleGuidance('', 'neutral');
                setScheduleFeedback(
                    engineerAvailabilityPending ? 'Checking Engineer availability.' : scheduleMessage,
                    engineerAvailabilityPending ? 'neutral' : 'error'
                );
            } else if (reasonMessage !== '') {
                setRescheduleGuidance('', 'neutral');
                setScheduleFeedback('', 'neutral');
            } else {
                setRescheduleGuidance('', 'neutral');
                setScheduleFeedback('', 'neutral');
            }
        };

        const hideDatePickerState = function () {
            dateInput.dataset.pickerOpen = '0';
            dateButton?.classList.remove('is-active');
        };

        dateButton?.addEventListener('click', function () {
            const isOpen = dateInput.dataset.pickerOpen === '1';

            if (isOpen) {
                hideDatePickerState();
                dateInput.blur();
                return;
            }

            dateInput.dataset.pickerOpen = '1';
            dateButton.classList.add('is-active');

            if (typeof dateInput.showPicker === 'function') {
                dateInput.showPicker();
            } else {
                dateInput.focus();
            }
        });

        dateInput.addEventListener('change', function () {
            hideDatePickerState();
            dateCutoffMessage = '';
            syncDateAvailability();
        });
        dateInput.addEventListener('blur', function () {
            dateInput.dataset.pickerOpen = '0';
            dateButton?.classList.remove('is-active');
        });
        syncDateAvailability();

        const saveDraft = function () {
            if (!draftKey) {
                return;
            }

            const draft = {
                engineer_id: form.querySelector('select[name="engineer_id"]')?.value || '',
                inspection_date: dateInput.value,
                site_notes: form.querySelector('textarea[name="site_notes"]')?.value || '',
                reschedule_reason: reasonInput?.value || '',
            };
            sessionStorage.setItem(draftKey, JSON.stringify(draft));
        };

        form.querySelectorAll('select, input, textarea').forEach(function (field) {
            field.addEventListener('input', saveDraft);
            field.addEventListener('change', saveDraft);
            field.addEventListener('input', function () {
                if (field !== reasonInput) field.dataset.touched = '1';
                syncRescheduleControls(false);
            });
            field.addEventListener('change', function () {
                if (field !== reasonInput) field.dataset.touched = '1';
                syncRescheduleControls(false);
            });
            field.addEventListener('input', function () {
                if (form.dataset.submitAttempted === '1') syncInvalidUi();
            });
            field.addEventListener('change', function () {
                if (form.dataset.submitAttempted === '1') syncInvalidUi();
            });
            field.addEventListener('invalid', function () {
                if (form.dataset.submitAttempted === '1') field.classList.add('is-invalid');
            });
        });

        reasonInput?.addEventListener('blur', function () {
            if (!(window.EdgeValidationTiming?.shouldValidateOnBlur(reasonInput) ?? Boolean(reasonInput.value.trim()))) return;
            reasonInput.dataset.touched = '1';
            syncRescheduleControls(false);
        });

        form.addEventListener('submit', function (event) {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }

            form.dataset.submitAttempted = '1';
            syncRescheduleControls(true);
            if (hasExistingSchedule) {
                const changed = hasAssignmentChanges();
                const scheduleMessage = changed ? scheduleValidationMessage() : '';
                const reasonMessage = changed && scheduleMessage === '' ? validRescheduleReason() : '';
                if (!changed || scheduleMessage !== '' || reasonMessage !== '') {
                    event.preventDefault();
                    if (scheduleMessage !== '') {
                        (engineerInput?.value ? dateInput : engineerInput)?.focus();
                    } else if (changed && reasonMessage !== '') {
                        reasonInput?.focus();
                    } else {
                        engineerInput?.focus();
                    }
                    return;
                }
            }
            if (!form.checkValidity()) {
                event.preventDefault();
                syncInvalidUi();
                form.reportValidity();
                return;
            }

            if (form.dataset.confirmed === '1') {
                const scheduleRequestData = new FormData(form);
                form.dataset.submitting = '1';
                if (submitButton) {
                    submitButton.disabled = true;
                }
                setInspectionSchedulingState(
                    modal,
                    true,
                    hasExistingSchedule ? 'Updating schedule...' : 'Sending schedule...'
                );
                delete form.dataset.confirmed;
                event.preventDefault();

                fetch(form.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: scheduleRequestData,
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                })
                    .then(function (response) {
                        return response.json().then(function (data) {
                            return { ok: response.ok, data: data };
                        });
                    })
                    .then(function (result) {
                        if (!result.ok || !result.data.success) {
                            throw new Error(result.data.message || 'Unable to save the inspection schedule.');
                        }

                        setInspectionSchedulingState(modal, false);
                        if (draftKey) sessionStorage.removeItem(draftKey);
                        // Tapos na ang update, kaya huwag nang ibalik ang reschedule popup.
                        sessionStorage.removeItem('edgeOpenRescheduleModal');
                        const scheduleEditor = form.closest('[data-inspection-schedule-editor]');
                        if (scheduleEditor) scheduleEditor.hidden = true;

                        // Ibalik si Admin sa Inspection tab para makita ang bagong schedule.
                        const redirectUrl = new URL(result.data.redirect || window.location.href, window.location.origin);
                        redirectUrl.searchParams.set('open', modal.id);
                        redirectUrl.searchParams.set('tab', 'inspection');
                        window.location.assign(redirectUrl.toString());
                    })
                    .catch(function (error) {
                        form.dataset.submitting = '0';
                        setInspectionSchedulingState(modal, false);
                        if (submitButton) {
                            submitButton.disabled = false;
                            submitButton.classList.remove('inquiry-send-button--loading');
                            submitButton.textContent = defaultSubmitLabel;
                        }
                        syncRescheduleControls(true);
                        if (typeof window.showToast === 'function') {
                            window.showToast(error.message || 'Unable to save the inspection schedule.', 'error');
                        } else {
                            window.alert(error.message || 'Unable to save the inspection schedule.');
                        }
                    });
                return;
            }

            event.preventDefault();
            const isReschedule = hasExistingSchedule;
            const selectedEngineer = engineerInput?.selectedOptions?.[0]?.textContent.trim() || 'Not selected';
            const selectedDate = dateInput.value
                ? new Intl.DateTimeFormat('en-US', {
                    month: 'short',
                    day: 'numeric',
                    year: 'numeric',
                    timeZone: 'UTC',
                }).format(new Date(dateInput.value + 'T00:00:00Z'))
                : 'Not selected';
            showConfirm(
                form,
                isReschedule
                    ? 'The updated schedule will be emailed to the Client and Engineer.'
                    : 'The schedule will be emailed to the Client and Engineer.',
                [
                    { label: 'Engineer', value: selectedEngineer },
                    { label: 'Date', value: selectedDate },
                ],
                {
                    title: isReschedule ? 'Update inspection?' : 'Confirm inspection?',
                    cancel: 'Back',
                    confirm: isReschedule ? 'Update Schedule' : 'Confirm & Notify',
                    detailsBeforeMessage: true,
                }
            );
        });
        engineerInput?.addEventListener('change', loadEngineerAvailability);
        dateInput.addEventListener('change', loadEngineerAvailability);
        loadEngineerAvailability();
        syncRescheduleControls(false);
    });

    const bindInquiryArchiveForm = function (form) {
        if (!form || form.dataset.archiveHandlersBound === '1') {
            return;
        }
        form.dataset.archiveHandlersBound = '1';

        const reasonSelect = form.querySelector('select[name="archive_reason"]');
        const manualReason = form.querySelector('textarea[name="archive_reason_other"]');
        const manualReasonHolder = form.querySelector('[data-archive-manual-reason]');

        const syncArchiveReasonRequirement = function () {
            if (!reasonSelect || !manualReason) {
                return;
            }

            const isOther = reasonSelect.value === 'Other';
            manualReason.required = isOther;
            manualReason.disabled = !isOther;
            if (manualReasonHolder) manualReasonHolder.hidden = !isOther;
            if (!isOther) {
                manualReason.classList.remove('is-invalid');
                manualReason.setCustomValidity('');
            }
        };

        reasonSelect?.addEventListener('change', syncArchiveReasonRequirement);
        syncArchiveReasonRequirement();

        manualReason?.addEventListener('input', function () {
            manualReason.setCustomValidity('');
        });

        form.querySelectorAll('textarea, input, select').forEach(function (field) {
            field.addEventListener('invalid', function () {
                field.classList.add('is-invalid');
            });
            field.addEventListener('input', function () {
                field.classList.toggle('is-invalid', !field.checkValidity());
            });
        });

        form.addEventListener('submit', function (event) {
            const compactOtherReason = manualReason?.value.replace(/\s+/g, '') || '';
            const hasOtherLetter = /[A-Za-z]/.test(manualReason?.value || '');
            const manualNoteIsRequired = reasonSelect?.value === 'Other';
            if (manualNoteIsRequired && (!hasOtherLetter || compactOtherReason.length < 5)) {
                event.preventDefault();
                manualReason.setCustomValidity('Enter a clear manual reason with at least 5 characters.');
                manualReason.reportValidity();
                manualReason.focus();
                return;
            }
            if (!form.checkValidity()) {
                form.reportValidity();
                return;
            }

            if (form.dataset.confirmed === '1') {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }
                form.dataset.submitting = '1';
                form.setAttribute('aria-busy', 'true');
                form.querySelectorAll('button').forEach(function (button) { button.disabled = true; });
                window.edgeActionLoading?.show({
                    title: 'Closing inquiry...',
                    message: 'Please wait while we process the request.',
                });
                return;
            }

            event.preventDefault();
            showConfirm(form, 'Close this inquiry? It will move to the Archived list.');
        });
    };

    const bindInquiryArchiveForms = function (root) {
        root.querySelectorAll('.inquiry-archive-form').forEach(bindInquiryArchiveForm);
    };

    bindInquiryArchiveForms(document);

    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        document.querySelectorAll('.inquiry-archive-form[data-submitting="1"]').forEach(function (form) {
            delete form.dataset.submitting;
            delete form.dataset.confirmed;
            form.removeAttribute('aria-busy');
            form.querySelectorAll('button').forEach(function (button) { button.disabled = false; });
            window.edgeActionLoading?.hide();
        });
    });

    document.querySelectorAll('.inquiry-restore-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1') {
                return;
            }

            event.preventDefault();
            showConfirm(form, 'Restore this inquiry to active list?');
        });
    });

    document.addEventListener('click', function (event) {
        const tab = event.target.closest('[data-inquiry-tab]');
        const modal = tab?.closest('.inquiry-modal');
        if (!tab || !modal) {
            return;
        }

        event.preventDefault();
        const target = tab.getAttribute('data-inquiry-tab');
        if (tab.classList.contains('chip-disabled')) {
            if (target === 'quotation') {
                showPrerequisiteNotice('Quotation is handled by the Engineer after site inspection.');
            } else if (target === 'inspection') {
                const prerequisite = modal.querySelector('[data-prerequisite-check="client-quotation-approval"]');
                showPrerequisiteNotice(
                    prerequisite?.dataset.prerequisiteMessage
                    || 'Complete the quotation and wait for client approval before assigning an Engineer.'
                );
            }
            return;
        }

        if (tab.classList.contains('is-active')) {
            return;
        }

        activateModalTab(modal, target);
        pushModalHistory(modal, target);
    });

    const inquiryRefreshUrl = new URL(window.location.href);
    ['action', 'open', 'tab', 'viewed_inquiry'].forEach(function (key) {
        inquiryRefreshUrl.searchParams.delete(key);
    });
    let inquiryListRefreshInProgress = false;
    let inquiryListRefreshDeferred = false;
    let inquiryListRefreshSerial = 0;
    let requestedInquiryLatestId = 0;
    let appliedInquiryLatestId = Array.from(document.querySelectorAll('[data-inquiry-card-id]')).reduce(function (latestId, card) {
        return Math.max(latestId, Number.parseInt(card.dataset.inquiryCardId || '0', 10));
    }, 0);
    const pendingInquiryCardIds = new Set();

    const inquiryRefreshIsBlocked = function () {
        return Boolean(document.querySelector('.inquiry-modal:not([hidden]), .inquiry-archive-modal:not([hidden])'));
    };

    const updateInquiryCounts = function (nextDocument) {
        nextDocument.querySelectorAll('[data-inquiry-count-key]').forEach(function (nextCount) {
            const key = nextCount.getAttribute('data-inquiry-count-key');
            const currentCount = key
                ? document.querySelector('[data-inquiry-count-key="' + CSS.escape(key) + '"]')
                : null;
            if (currentCount) {
                currentCount.textContent = nextCount.textContent;
            }
        });
    };

    const currentFiltersExpectNewInquiry = function () {
        const view = inquiryRefreshUrl.searchParams.get('view') || 'active';
        const status = inquiryRefreshUrl.searchParams.get('status') || '';
        const search = (inquiryRefreshUrl.searchParams.get('search') || '').trim();
        const quotationFilter = inquiryRefreshUrl.searchParams.get('quotation_filter') || '';

        return view === 'active'
            && search === ''
            && quotationFilter === ''
            && (status === '' || status === 'Pending Review');
    };

    const mergeNewInquiryCards = function (nextDocument) {
        const result = {
            success: false,
            insertedIds: [],
            missingIds: [],
        };
        if (!inquiryShell) {
            return result;
        }

        updateInquiryCounts(nextDocument);
        const nextShell = nextDocument.querySelector('.inquiries-shell');
        const nextList = nextShell?.querySelector(':scope > .inquiry-list');
        const nextEmptyState = nextShell?.querySelector(':scope > .inquiry-empty');
        if (!nextShell || (!nextList && !nextEmptyState)) {
            return result;
        }

        let currentList = inquiryShell.querySelector(':scope > .inquiry-list');
        const nextCards = nextList
            ? Array.from(nextList.querySelectorAll(':scope > [data-inquiry-card-id]'))
            : [];
        const nextCardsById = new Map(nextCards.map(function (card) {
            return [card.dataset.inquiryCardId || '', card];
        }));

        if (!currentList && nextCards.length > 0) {
            currentList = document.createElement('div');
            currentList.className = 'inquiry-list';
            const emptyState = inquiryShell.querySelector(':scope > .inquiry-empty');
            if (emptyState) {
                emptyState.replaceWith(currentList);
            } else {
                inquiryShell.appendChild(currentList);
            }
        }

        const scrollX = window.scrollX;
        const scrollY = window.scrollY;
        const currentIds = new Set(Array.from(inquiryShell.querySelectorAll(':scope > .inquiry-list > [data-inquiry-card-id]')).map(function (card) {
            return card.dataset.inquiryCardId || '';
        }));

        const oldestFirst = (inquiryRefreshUrl.searchParams.get('sort') || 'newest') === 'oldest';
        const cardsToMerge = oldestFirst ? nextCards : nextCards.slice().reverse();
        cardsToMerge.forEach(function (nextCard) {
            const inquiryId = nextCard.dataset.inquiryCardId || '';
            if (!currentList || inquiryId === '' || currentIds.has(inquiryId)) {
                return;
            }

            const importedCard = document.importNode(nextCard, true);
            if (oldestFirst) {
                currentList.append(importedCard);
            } else {
                currentList.prepend(importedCard);
            }
            currentIds.add(inquiryId);
            result.insertedIds.push(inquiryId);
            bindInquiryArchiveForms(importedCard);
        });

        pendingInquiryCardIds.forEach(function (inquiryId) {
            if (currentIds.has(inquiryId)) {
                pendingInquiryCardIds.delete(inquiryId);
                return;
            }

            if (nextCardsById.has(inquiryId)) {
                result.missingIds.push(inquiryId);
                return;
            }

            if (currentFiltersExpectNewInquiry()) {
                result.missingIds.push(inquiryId);
                return;
            }

            // Tama ang response, pero hindi pasok ang card sa kasalukuyang filter.
            pendingInquiryCardIds.delete(inquiryId);
        });

        result.success = result.missingIds.length === 0;

        window.requestAnimationFrame(function () {
            window.scrollTo(scrollX, scrollY);
        });

        return result;
    };

    const refreshInquiryListFromCurrentFilters = function (latestId) {
        requestedInquiryLatestId = Math.max(requestedInquiryLatestId, Number.parseInt(latestId || '0', 10));
        if (!inquiryShell || (requestedInquiryLatestId <= appliedInquiryLatestId && pendingInquiryCardIds.size === 0)) {
            return;
        }

        if (inquiryRefreshIsBlocked()) {
            inquiryListRefreshDeferred = true;
            return;
        }

        if (inquiryListRefreshInProgress) {
            return;
        }

        inquiryListRefreshInProgress = true;
        inquiryListRefreshDeferred = false;
        const refreshSerial = ++inquiryListRefreshSerial;
        const refreshThroughId = requestedInquiryLatestId;
        let refreshSucceeded = false;

        fetch(inquiryRefreshUrl.toString(), {
            headers: {
                Accept: 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Inquiry list refresh failed.');
                }
                return response.text();
            })
            .then(function (html) {
                if (refreshSerial !== inquiryListRefreshSerial || inquiryRefreshIsBlocked()) {
                    inquiryListRefreshDeferred = true;
                    return;
                }

                const nextDocument = new DOMParser().parseFromString(html, 'text/html');
                if (!nextDocument.querySelector('.inquiries-shell')) {
                    throw new Error('Inquiry list response is invalid.');
                }

                const mergeResult = mergeNewInquiryCards(nextDocument);
                if (!mergeResult.success) {
                    return;
                }
                appliedInquiryLatestId = Math.max(appliedInquiryLatestId, refreshThroughId);
                refreshSucceeded = true;
            })
            .catch(function () {
                // Panatilihin ang kasalukuyang listahan. Susubok ulit sa susunod na bell check.
            })
            .finally(function () {
                inquiryListRefreshInProgress = false;
                if (refreshSucceeded && requestedInquiryLatestId > appliedInquiryLatestId) {
                    refreshInquiryListFromCurrentFilters(requestedInquiryLatestId);
                }
            });
    };

    document.addEventListener('edge:admin-inquiry-notifications-updated', function (event) {
        const latestId = Number.parseInt(event.detail?.latest_id || '0', 10);
        const newItems = Array.isArray(event.detail?.new_items) ? event.detail.new_items : [];
        newItems.forEach(function (item) {
            const inquiryId = String(Number.parseInt(item?.id || '0', 10));
            if (inquiryId !== '0' && !document.querySelector('[data-inquiry-card-id="' + CSS.escape(inquiryId) + '"]')) {
                pendingInquiryCardIds.add(inquiryId);
            }
        });

        if (latestId > appliedInquiryLatestId || pendingInquiryCardIds.size > 0) {
            refreshInquiryListFromCurrentFilters(latestId);
        }
    });

    document.addEventListener('edge:inquiry-modal-closed', function () {
        if (inquiryListRefreshDeferred && !inquiryRefreshIsBlocked()) {
            refreshInquiryListFromCurrentFilters(requestedInquiryLatestId);
        }
    });

    let quotationPollInProgress = false;
    let inspectionResponsePollInProgress = false;

    const updateInquiryCostingAction = function (card, label) {
        if (!card) return;

        const row = card.querySelector('.shared-workflow-action-row');
        const chip = card.querySelector('.inquiry-card__head .inquiry-status');
        if (!row || !chip) return;
        const existingAction = row.querySelector('.inquiry-next-action--review');
        if (!['For Inspection', 'Engineer Inspection Scheduled', 'Inspection Scheduled', 'Inspection Ongoing', 'Inspection On Hold', 'Inspection Completed', 'Returned for Revision', 'Inspection Submitted'].includes(chip.dataset.status) && !(existingAction && chip.dataset.status === 'For Quotation')) return;
        const isSubmitted = label === 'Inspection Submitted';
        if (isSubmitted && !existingAction) {
            const detailsAction = row.querySelector('a.inquiry-next-action');
            if (!detailsAction) return;
            const url = new URL(detailsAction.href, window.location.href);
            url.searchParams.set('tab', 'inspection');
            url.searchParams.set('focus', 'submitted-costing');
            const action = document.createElement('a');
            action.className = 'inquiry-next-action inquiry-next-action--review shared-workflow-action';
            action.href = url.toString();
            action.textContent = 'Review Costing';
            detailsAction.insertAdjacentElement('afterend', action);
        } else if (!isSubmitted && existingAction) {
            existingAction.remove();
        }

        row.querySelectorAll('.inquiry-card__monitor, .shared-workflow-assignment').forEach(function (element) {
            element.hidden = isSubmitted;
        });
    };

    document.addEventListener('edge:inquiry-opened', function (event) {
        const inquiryId = Number.parseInt(event.detail?.inquiryId || '0', 10);
        const modal = document.querySelector('.inquiry-modal[data-inquiry-id="' + String(inquiryId) + '"]');
        if (modal) {
            delete modal.dataset.inspectionResponsePollReady;
        }
    });

    const updateInspectionResponseNote = function (modal, party, note) {
        const responseGrid = modal.querySelector('.inquiry-schedule-responses');
        if (!responseGrid) return;
        let card = responseGrid.querySelector('[data-schedule-response-note-card="' + party + '"]');
        if (!note) {
            card?.remove();
            return;
        }
        if (!card) {
            card = document.createElement('div');
            card.className = 'inquiry-detail inquiry-detail--wide';
            card.dataset.scheduleResponseNoteCard = party;
            const label = document.createElement('span');
            const value = document.createElement('strong');
            label.textContent = party === 'client' ? 'Client Request' : 'Engineer Request';
            value.dataset.scheduleResponseNote = party;
            card.append(label, value);
            responseGrid.append(card);
        }
        const value = card.querySelector('[data-schedule-response-note]');
        if (value) value.textContent = note;
    };

    const moveInspectionMonitorToTools = function (modal) {
        const monitorButton = modal?.querySelector('[data-inspection-monitor-open]');
        const tools = modal?.querySelector('.inquiry-modal__tools');
        if (!monitorButton || !tools || monitorButton.hidden) return;
        monitorButton.classList.add('inquiry-modal__monitor');
        monitorButton.setAttribute('aria-label', 'Monitor Inspection');
        const archiveButton = tools.querySelector('[data-archive-modal-open]');
        if (archiveButton) {
            archiveButton.insertAdjacentElement('beforebegin', monitorButton);
        } else {
            tools.prepend(monitorButton);
        }
        modal.querySelector('.inquiry-modal__head')?.classList.add('has-inspection-monitor');
    };

    const applyFinalScheduleLock = function (modal, isFinal, phase, isLocked) {
        if (!modal) return;
        const inspectionStarted = isLocked === true
            || ['Ongoing', 'On Hold', 'Completed', 'Submitted'].includes(phase || 'Assigned');
        const scheduleForm = modal.querySelector('[data-inquiry-inspection-form]');
        const responseGrid = modal.querySelector('.inquiry-schedule-responses');
        if (isFinal) {
            if (responseGrid) responseGrid.hidden = true;
        }

        if (inspectionStarted) {
            const scheduleEditor = modal.querySelector('[data-inspection-schedule-editor]');
            const rescheduleButton = modal.querySelector('[data-reschedule-inspection-open]');
            if (scheduleForm) scheduleForm.hidden = true;
            if (scheduleEditor) scheduleEditor.hidden = true;
            if (rescheduleButton) rescheduleButton.hidden = true;
            sessionStorage.removeItem('edgeOpenRescheduleModal');
        }

        const monitorButton = modal.querySelector('[data-inspection-monitor-open]');
        const canMonitor = inspectionStarted && phase !== 'Submitted';
        if (monitorButton && canMonitor && Number.parseInt(monitorButton.dataset.inspectionId || '0', 10) > 0) {
            monitorButton.removeAttribute('hidden');
        } else if (monitorButton) {
            monitorButton.hidden = true;
        }
        if (canMonitor) {
            moveInspectionMonitorToTools(modal);
        } else {
            modal.querySelector('.inquiry-modal__head')?.classList.remove('has-inspection-monitor');
        }
    };

    document.querySelectorAll('.inquiry-modal').forEach(moveInspectionMonitorToTools);

    // Ilagay sa buong page ang reschedule popup para hindi ito makulong sa inquiry modal.
    const rescheduleModalHomes = new WeakMap();

    const showRescheduleModal = function (rescheduleModal) {
        if (!rescheduleModal) return;

        if (!rescheduleModalHomes.has(rescheduleModal)) {
            const placeholder = document.createComment('reschedule-modal-home');
            rescheduleModal.parentNode?.insertBefore(placeholder, rescheduleModal);
            rescheduleModalHomes.set(rescheduleModal, placeholder);
        }

        document.body.appendChild(rescheduleModal);
        rescheduleModal.hidden = false;
    };

    const hideRescheduleModal = function (rescheduleModal) {
        if (!rescheduleModal) return;

        rescheduleModal.hidden = true;
        const placeholder = rescheduleModalHomes.get(rescheduleModal);
        if (placeholder?.parentNode) {
            placeholder.parentNode.insertBefore(rescheduleModal, placeholder.nextSibling);
            placeholder.remove();
        }
        rescheduleModalHomes.delete(rescheduleModal);
    };

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-reschedule-inspection-open]');
        if (!button) return;

        const modal = button.closest('.inquiry-modal');
        const scheduleForm = modal?.querySelector('[data-inquiry-inspection-form]');
        const scheduleEditor = scheduleForm?.closest('[data-inspection-schedule-editor]');
        if (!scheduleForm || scheduleForm.hidden) return;

        if (scheduleEditor) {
            showRescheduleModal(scheduleEditor);
            sessionStorage.setItem('edgeOpenRescheduleModal', modal.id);
        }
        window.setTimeout(function () {
            scheduleEditor?.querySelector('[data-reschedule-inspection-close]')?.focus({ preventScroll: true });
        }, 100);
    });

    document.addEventListener('click', function (event) {
        const closeButton = event.target.closest('[data-reschedule-inspection-close]');
        const rescheduleModal = event.target.closest('[data-inspection-schedule-editor]');
        if (closeButton && rescheduleModal) {
            hideRescheduleModal(rescheduleModal);
            sessionStorage.removeItem('edgeOpenRescheduleModal');
            return;
        }

        if (rescheduleModal && event.target === rescheduleModal) {
            hideRescheduleModal(rescheduleModal);
            sessionStorage.removeItem('edgeOpenRescheduleModal');
        }
    });

    // Ibalik ang reschedule popup kapag nag-refresh si Admin habang bukas ito.
    window.setTimeout(function () {
        const modalId = sessionStorage.getItem('edgeOpenRescheduleModal');
        const inquiryModal = modalId ? document.getElementById(modalId) : null;
        const rescheduleModal = inquiryModal?.querySelector('[data-inspection-schedule-editor]');
        if (inquiryModal && rescheduleModal && !inquiryModal.hidden) {
            showRescheduleModal(rescheduleModal);
        }
    }, 100);

    const pollInspectionScheduleResponse = function () {
        if (inspectionResponsePollInProgress || document.hidden || inquiryModalIsScrolling) return;
        const modal = document.querySelector('.inquiry-modal:not([hidden])[data-inquiry-id]');
        const inspectionPanel = modal?.querySelector('[data-inquiry-panel="inspection"].is-active:not([hidden])');
        const inquiryId = Number.parseInt(modal?.dataset.inquiryId || '0', 10);
        if (!modal || !inspectionPanel || inquiryId <= 0) return;

        const pollUrl = new URL('/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php', window.location.origin);
        pollUrl.searchParams.set('action', 'poll_inspection_schedule_response');
        pollUrl.searchParams.set('inquiry_id', String(inquiryId));
        inspectionResponsePollInProgress = true;

        fetch(pollUrl.toString(), {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            cache: 'no-store',
        })
            .then(function (response) {
                if (!response.ok) throw new Error('Unable to check inspection responses.');
                return response.json();
            })
            .then(function (data) {
                if (inquiryModalIsScrolling) return;
                if (!data.success || !data.inspection) return;
                const isInitialLoad = modal.dataset.inspectionResponsePollReady !== '1';
                const isFinal = data.inspection.final === true;
                const previousSubmittedAt = String(modal.dataset.inspectionSubmittedAt || '');
                const submittedAt = String(data.inspection.submitted_at || '');
                modal.dataset.inspectionStatus = String(data.inspection.phase || 'Assigned');
                modal.dataset.inspectionSubmittedAt = submittedAt;

                if (submittedAt !== '' && submittedAt !== previousSubmittedAt) {
                    try {
                        sessionStorage.setItem('edgePendingEngineerReportToast', JSON.stringify({
                            inquiryId: inquiryId,
                            submittedAt: submittedAt,
                        }));
                    } catch (error) {
                        // Tuloy pa rin ang live refresh kahit blocked ang storage.
                    }

                    const reloadUrl = new URL(window.location.href);
                    reloadUrl.searchParams.set('open', modal.id);
                    reloadUrl.searchParams.set('tab', 'inspection');
                    window.location.replace(reloadUrl.toString());
                    return;
                }
                const previousResponses = {};
                ['client', 'engineer'].forEach(function (party) {
                    previousResponses[party] = modal.querySelector('[data-schedule-response-party="' + party + '"]')?.dataset.scheduleResponse || '';
                });
                applyFinalScheduleLock(
                    modal,
                    isFinal,
                    String(data.inspection.phase || 'Assigned'),
                    data.inspection.locked === true
                );
                ['client', 'engineer'].forEach(function (party) {
                    const response = data.inspection[party] || {};
                    const badge = modal.querySelector('[data-schedule-response-party="' + party + '"]');
                    const previousResponse = previousResponses[party];
                    if (badge) {
                        badge.dataset.scheduleResponse = String(response.response || 'not_scheduled');
                        badge.textContent = response.label || 'Not Scheduled';
                    }
                    if (!isFinal) {
                        updateInspectionResponseNote(modal, party, data.inspection.scheduled ? String(response.note || '') : '');
                    }
                    if (!isInitialLoad && previousResponse !== '' && previousResponse !== String(response.response || 'not_scheduled')) {
                        showLiveInquiryToast(
                            (party === 'client' ? 'Client' : 'Engineer') + ' schedule response: ' + (response.label || 'Not Scheduled') + '.',
                            inquiryId,
                            'inspection',
                            response.response === 'reschedule_requested' ? 'warning' : 'success'
                        );
                    }
                });
                modal.dataset.inspectionResponsePollReady = '1';
            })
            .catch(function () {
                // Tahimik lang. Susubok ulit sa next poll.
            })
            .finally(function () {
                inspectionResponsePollInProgress = false;
            });
    };

    const pollQuotationStatuses = function () {
        const quotationStatusModals = Array.from(document.querySelectorAll('.inquiry-modal[data-inquiry-id]'));
        if (quotationPollInProgress || document.hidden || inquiryModalIsScrolling || quotationStatusModals.length === 0) {
            return;
        }

        const inquiryIds = quotationStatusModals
            .map(function (modal) { return modal.dataset.inquiryId || ''; })
            .filter(Boolean);
        const pollUrl = new URL('/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php', window.location.origin);
        pollUrl.searchParams.set('action', 'poll_quotation_status');
        pollUrl.searchParams.set('inquiry_ids', inquiryIds.join(','));
        quotationPollInProgress = true;

        fetch(pollUrl.toString(), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Unable to check quotation status.');
                }
                return response.json();
            })
            .then(function (data) {
                if (document.hidden || inquiryModalIsScrolling) return;
                if (!data.success || !Array.isArray(data.quotations)) {
                    return;
                }

                (data.inspections || []).forEach(function (inspection) {
                    const inquiryId = String(inspection.inquiry_id);
                    const modal = document.querySelector('.inquiry-modal[data-inquiry-id="' + inquiryId + '"]');
                    if (!modal || Number(modal.dataset.inspectionId) !== Number(inspection.inspection_id)) return;

                    const card = document.querySelector('[data-inquiry-card-id="' + inquiryId + '"]');
                    if (modal.hidden && !inquiryRefreshIsBlocked()) {
                        updateInquiryCostingAction(card, inspection.label);
                    }
                    [card?.querySelector('.inquiry-card__head .inquiry-status'), modal.querySelector('[data-modal-status-chip]')]
                        .forEach(function (chip) {
                            if (!chip || !['For Inspection', 'Engineer Inspection Scheduled', 'Inspection Scheduled', 'Inspection Ongoing', 'Inspection On Hold', 'Inspection Completed', 'Returned for Revision', 'Inspection Submitted'].includes(chip.dataset.status)) return;
                            chip.dataset.status = inspection.label;
                            chip.textContent = inspection.label;
                        });

                });

                const currentRevisionId = Number.parseInt(data.latest_revision_id || '0', 10);
                const currentRevisionUpdatedAt = String(data.latest_revision_updated_at || '');
                const hasNewRevision = currentRevisionUpdatedAt > latestRevisionUpdatedAt
                    || (currentRevisionUpdatedAt === latestRevisionUpdatedAt && currentRevisionId > latestRevisionId);

                if (currentRevisionId > 0 && hasNewRevision) {
                    showLiveInquiryToast(
                        'Notification: A client has requested a revision on their quotation!',
                        Number.parseInt(data.latest_revision_inquiry_id || '0', 10),
                        'quotation'
                    );
                    latestRevisionId = currentRevisionId;
                    latestRevisionUpdatedAt = currentRevisionUpdatedAt;
                    inquiryShell.dataset.latestRevisionId = String(currentRevisionId);
                    inquiryShell.dataset.latestRevisionUpdatedAt = currentRevisionUpdatedAt;
                }

                const currentRejectedId = Number.parseInt(data.latest_rejected_id || '0', 10);
                const currentRejectedAt = String(data.latest_rejected_at || '');
                const hasNewRejection = currentRejectedAt > latestRejectedAt
                    || (currentRejectedAt === latestRejectedAt && currentRejectedId > latestRejectedId);

                if (currentRejectedId > 0 && hasNewRejection) {
                    const rejectionNote = String(data.latest_rejected_note || 'No note provided.');
                    showLiveInquiryToast(
                        'Notification: Client rejected the quotation. Note: ' + rejectionNote,
                        Number.parseInt(data.latest_rejected_inquiry_id || '0', 10),
                        'quotation',
                        'warning',
                        'Rejected'
                    );
                    latestRejectedId = currentRejectedId;
                    latestRejectedAt = currentRejectedAt;
                    inquiryShell.dataset.latestRejectedId = String(currentRejectedId);
                    inquiryShell.dataset.latestRejectedAt = currentRejectedAt;
                }

                data.quotations.forEach(function (quotation) {
                    const modal = document.querySelector('.inquiry-modal[data-inquiry-id="' + String(quotation.inquiry_id) + '"]');
                    if (!modal) {
                        return;
                    }

                    const previousStatus = modal.dataset.quotationStatus || '';
                    const currentStatus = String(quotation.status || '');
                    modal.dataset.quotationStatus = currentStatus;

                    if (!['revision_requested', 'for_revision'].includes(previousStatus)
                        && ['revision_requested', 'for_revision'].includes(currentStatus)) {
                        const statusLabel = modal.querySelector('[data-quotation-status-label]');
                        if (statusLabel) {
                            statusLabel.textContent = quotation.label || 'For Revision';
                            statusLabel.classList.remove('status-draft', 'status-sent', 'status-accepted');
                            statusLabel.classList.add('status-revision');
                        }

                        const revisionNote = modal.querySelector('[data-quotation-revision-note]');
                        if (revisionNote) {
                            revisionNote.textContent = quotation.client_decision_note || 'The client requested changes to this quotation.';
                        }

                        modal.querySelector('[data-quotation-revision-alert]')?.removeAttribute('hidden');
                        modal.querySelector('[data-quotation-revision-action]')?.removeAttribute('hidden');
                    }

                    if (previousStatus !== 'rejected' && currentStatus === 'rejected') {
                        const statusLabel = modal.querySelector('[data-quotation-status-label]');
                        if (statusLabel) {
                            statusLabel.textContent = quotation.label || 'Rejected';
                            statusLabel.classList.remove('status-draft', 'status-sent', 'status-revision', 'status-accepted');
                            statusLabel.classList.add('status-rejected');
                        }

                        const rejectionNote = modal.querySelector('[data-quotation-rejection-note]');
                        if (rejectionNote) {
                            rejectionNote.textContent = quotation.client_decision_note || 'No note provided.';
                        }
                        modal.querySelector('[data-quotation-rejection-alert]')?.removeAttribute('hidden');
                    }

                    if (previousStatus !== 'sent' || currentStatus !== 'accepted') {
                        return;
                    }

                    const inspectionTab = modal.querySelector('[data-inquiry-stage="inspection"]');
                    if (inspectionTab) {
                        inspectionTab.disabled = false;
                        inspectionTab.setAttribute('aria-disabled', 'false');
                        inspectionTab.setAttribute('aria-current', 'step');
                        inspectionTab.classList.remove('chip-disabled');
                        inspectionTab.classList.remove('is-locked');
                        inspectionTab.classList.add('is-current');
                    }

                    const quotationTab = modal.querySelector('[data-inquiry-tab="quotation"]');
                    if (quotationTab) {
                        quotationTab.setAttribute('aria-current', 'false');
                        quotationTab.classList.remove('is-current');
                        quotationTab.classList.add('is-completed');
                    }

                    modal.querySelector('[data-inquiry-inspection-form]')?.removeAttribute('hidden');
                    const quotationPrerequisite = modal.querySelector('[data-prerequisite-check="client-quotation-approval"]');
                    if (quotationPrerequisite) {
                        quotationPrerequisite.hidden = true;
                        quotationPrerequisite.removeAttribute('data-prerequisite-check');
                    }
                    const statusLabel = modal.querySelector('[data-quotation-status-label]');
                    if (statusLabel) {
                        statusLabel.textContent = 'Accepted';
                        statusLabel.classList.remove('status-draft', 'status-sent', 'status-revision');
                        statusLabel.classList.add('status-accepted');
                    }

                    const nextAction = modal.closest('.inquiry-card')?.querySelector('.inquiry-open-modal');
                    if (nextAction) {
                        nextAction.textContent = 'View Details';
                        nextAction.setAttribute('data-inquiry-open-tab', 'client');
                    }

                    if (!modal.hidden) {
                        const activeTab = activateModalTab(modal, 'inspection') ? 'inspection' : 'quotation';
                        pushModalHistory(modal, activeTab);
                    }

                    showLiveInquiryToast(
                        'Client accepted the quotation. Set the inspection schedule next.',
                        quotation.inquiry_id,
                        'inspection'
                    );
                });
            })
            .catch(function () {
                // Susubok ulit sa next poll kapag may temporary connection problem.
            })
            .finally(function () {
                quotationPollInProgress = false;
            });
    };

    const pollInquiryUpdates = function () {
        pollQuotationStatuses();
        pollInspectionScheduleResponse();
        if (!document.hidden && !inspectionMonitorModal.hidden) refreshInspectionMonitor();
    };

    pollInquiryUpdates();
    window.setInterval(pollInquiryUpdates, 5000);

    document.querySelectorAll('[data-inquiry-history-back]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            if (!document.referrer) {
                return;
            }

            const previousUrl = new URL(document.referrer);
            if (previousUrl.origin === window.location.origin && previousUrl.pathname.endsWith('/ADMIN/sidebar/inquiries/php/inquiries.php')) {
                event.preventDefault();
                window.history.back();
            }
        });
    });

    document.querySelectorAll('.inquiry-quote-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1') {
                return;
            }

            event.preventDefault();
            showConfirm(form, 'Generate quotation draft from engineer costing?');
        });
    });

    document.querySelectorAll('.submitted-inspection-review-form').forEach(function (form) {
        const remarks = form.querySelector('textarea[name="admin_remarks"]');
        const decisionField = form.querySelector('[data-review-decision]');

        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1') {
                if (form.dataset.submitting === '1') {
                    event.preventDefault();
                    return;
                }
                form.dataset.submitting = '1';
                try {
                    const inquiryId = form.querySelector('input[name="inquiry_id"]')?.value || '';
                    if (/^\d+$/.test(inquiryId)) sessionStorage.setItem('edgeApprovedCostingInquiry', inquiryId);
                } catch (error) {
                    // Tuloy ang approval kahit hindi available ang session storage.
                }
                form.querySelector('button[type="submit"]')?.setAttribute('disabled', '');
                window.edgeActionLoading?.show({
                    title: 'Approving costing...',
                    message: 'Please wait.',
                });
                return;
            }

            const decision = event.submitter?.value || '';
            const compactReason = remarks?.value.replace(/\s+/g, '') || '';
            const hasLetter = /[A-Za-zÀ-ÖØ-öø-ÿ]/.test(remarks?.value || '');
            if (decision === 'return' && (!hasLetter || compactReason.length < 5)) {
                event.preventDefault();
                remarks.setCustomValidity('Enter a clear return reason with at least 5 letters.');
                remarks.reportValidity();
                remarks.focus();
                return;
            }

            event.preventDefault();
            remarks?.setCustomValidity('');
            if (decisionField) decisionField.value = decision;
            const isApprove = decision === 'approve';
            showConfirm(
                form,
                isApprove
                    ? 'Mark this costing as ready for quotation?'
                    : 'The Engineer can fix the findings and costing, then submit it again.',
                null,
                isApprove
                    ? { title: 'Approve Costing?', cancel: 'Cancel', confirm: 'Approve Costing', mode: 'inspection-approve' }
                    : { title: 'Return Costing to Engineer?', cancel: 'Keep Reviewing', confirm: 'Return Costing', mode: 'inspection-return' }
            );
        });

        remarks?.addEventListener('input', function () {
            remarks.setCustomValidity('');
        });

        window.addEventListener('pageshow', function (event) {
            if (!event.persisted || form.dataset.submitting !== '1') return;
            delete form.dataset.submitting;
            delete form.dataset.confirmed;
            form.querySelector('button[type="submit"]')?.removeAttribute('disabled');
            window.edgeActionLoading?.hide();
        });
    });

    document.querySelectorAll('.inquiry-quote-send-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();

            const isInitialQuotation = form.dataset.quoteKind === 'initial';
            const itemCount = Number.parseInt(form.dataset.quotationItemCount || '0', 10);
            if (isInitialQuotation && itemCount === 1 && form.dataset.completenessConfirmed !== '1') {
                showConfirm(
                    form,
                    'This quotation contains only 1 cost item. Please confirm that the quotation is complete before sending it to the client.',
                    null,
                    {
                        title: 'Confirm quotation completeness',
                        cancel: 'Review Quotation',
                        confirm: 'Continue to Send',
                        mode: 'quotation-completeness',
                    }
                );
                return;
            }

            if (form.dataset.confirmed !== '1') {
                const recipientDetails = [
                    { label: 'Client', value: form.dataset.quoteRecipientName || '' },
                    { label: isInitialQuotation ? 'Verified Email' : 'Email', value: form.dataset.quoteRecipientEmail || '' },
                    { label: 'Contact', value: form.dataset.quoteRecipientContact || '' },
                ];

                // Para sa revised quotation lang ang source details.
                if (!isInitialQuotation) {
                    recipientDetails.push({ label: 'Source', value: form.dataset.quoteRecipientSource || '' });
                }

                showConfirm(form, isInitialQuotation
                    ? 'Please confirm the client details before sending this initial quotation.'
                    : 'Send this revised quotation to the client by email?', recipientDetails, isInitialQuotation ? {
                    title: 'Confirm Recipient',
                    cancel: 'Cancel',
                    confirm: 'Send Quotation',
                } : {});
                return;
            }

            delete form.dataset.confirmed;
            if (form.dataset.submitting === '1') {
                return;
            }

            form.dataset.submitting = '1';
            const submitButton = form.querySelector('button[type="submit"]');
            const defaultText = submitButton?.textContent || 'Send Initial Quotation to Client';
            const sendingModal = form.closest('.inquiry-modal');
            if (submitButton) {
                submitButton.disabled = true;
                const spinner = document.createElement('span');
                const label = document.createElement('span');
                spinner.className = 'inquiry-send-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                label.textContent = 'Sending quotation...';
                submitButton.classList.add('inquiry-send-button--loading');
                submitButton.replaceChildren(spinner, label);
            }
            if (sendingModal) {
                setQuotationSendingState(sendingModal, true);
            }

            fetch(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: new FormData(form),
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',   
                },
            })
                .then(function (response) {
                    return response.json().then(function (data) {
                        return { response: response, data: data };
                    });
                })
                .then(function (result) {
                    if (!result.response.ok || !result.data.success) {
                        const requestError = new Error(result.data.message || 'Unable to send quotation.');
                        requestError.code = result.data.error_code || '';
                        throw requestError;
                    }
                    sendingModal?.classList.add('is-send-complete');
                    window.setTimeout(function () {
                        window.location.assign(result.data.redirect || window.location.href);
                    }, 180);
                })
                .catch(function (error) {
                    form.dataset.submitting = '0';
                    delete form.dataset.completenessConfirmed;
                    if (sendingModal) {
                        setQuotationSendingState(sendingModal, false);
                        sendingModal.classList.remove('is-send-complete');
                    }
                    if (submitButton) {
                        submitButton.disabled = false;
                        submitButton.classList.remove('inquiry-send-button--loading');
                        submitButton.textContent = error.code === 'quotation_email_send_failed'
                            ? (isInitialQuotation ? 'Retry Send Quotation' : 'Retry Send Revised Quotation')
                            : defaultText;
                    }

                    if (typeof window.showToast === 'function') {
                        window.showToast(error.message || 'Unable to send quotation.', 'error');
                    }
                });
        });
    });

    document.querySelectorAll('.submitted-inspection-create-quotation-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1' || form.dataset.quotationDraftConfirmed === '1') {
                return;
            }

            event.preventDefault();
            const message = form.dataset.stockShortage === 'true'
                ? 'Some materials have insufficient stock. You can still create a draft.'
                : 'The draft will not be sent to the client yet.';
            showConfirm(
                form,
                message,
                [],
                {
                    title: 'Create quotation draft?',
                    cancel: 'Cancel',
                    confirm: 'Create Draft',
                    mode: 'quotation-draft-create',
                }
            );
        });
    });

    document.querySelectorAll('[data-return-costing-modal]').forEach(function (modal) {
        const inquiryModal = modal.closest('.inquiry-modal');
        const openButton = inquiryModal?.querySelector('[data-return-costing-open]');
        const closeButtons = modal.querySelectorAll('[data-return-costing-close]');
        const form = modal.querySelector('.submitted-inspection-return-form');
        const remarks = form?.querySelector('textarea[name="admin_remarks"]');
        const feedback = form?.querySelector('[data-return-costing-feedback]');
        const submitButton = form?.querySelector('.inspection-return-submit');

        // Ilagay sa body para hindi makulong sa main Inquiry modal.
        document.body.appendChild(modal);

        const letterCount = function (value) {
            try {
                return (value.match(/\p{L}/gu) || []).length;
            } catch (error) {
                return (value.match(/[A-Za-z]/g) || []).length;
            }
        };

        const validateRemarks = function (showError) {
            const valid = letterCount(remarks?.value || '') >= 5;
            remarks?.classList.toggle('is-valid', valid);
            remarks?.classList.toggle('is-invalid', !valid && showError);
            feedback?.classList.toggle('is-invalid', !valid && showError);
            if (feedback) {
                feedback.textContent = valid
                    ? 'Reason is ready.'
                    : 'Enter a clear reason with at least 5 letters.';
            }
            if (submitButton) submitButton.disabled = !valid;
            return valid;
        };

        const closeModal = function () {
            modal.hidden = true;
            form?.reset();
            remarks?.classList.remove('is-valid', 'is-invalid');
            feedback?.classList.remove('is-invalid');
            validateRemarks(false);
            openButton?.focus();
        };

        openButton?.addEventListener('click', function () {
            modal.hidden = false;
            validateRemarks(false);
            window.setTimeout(function () {
                remarks?.focus();
            }, 0);
        });

        closeButtons.forEach(function (button) {
            button.addEventListener('click', closeModal);
        });

        modal.addEventListener('click', function (event) {
            if (event.target === modal) closeModal();
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) closeModal();
        });

        remarks?.addEventListener('input', function () {
            validateRemarks(remarks.value.trim() !== '');
        });

        remarks?.addEventListener('blur', function () {
            validateRemarks(true);
        });

        form?.addEventListener('submit', function (event) {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }

            if (!validateRemarks(true)) {
                event.preventDefault();
                remarks?.focus();
                return;
            }

            form.dataset.submitting = '1';
            modal.setAttribute('aria-busy', 'true');
            modal.querySelectorAll('button').forEach(function (control) {
                control.disabled = true;
            });
            window.edgeActionLoading?.show({
                title: 'Sending revision request...',
                message: 'Please wait while the Engineer is notified.',
            });
        });
    });

    const quotationCreate = document.querySelector('[data-quotation-create]');
    if (quotationCreate) {
        const form = quotationCreate.querySelector('[data-quotation-create-form]');
        const focusQuotationField = function (field) {
            if (!field) return;
            const visibleField = field.matches('select[name="material_id[]"]')
                ? field.closest('[data-quotation-item]')?.querySelector('[data-material-combobox-input]') || field
                : field;
            if (window.EdgeFormValidation?.focus) {
                window.EdgeFormValidation.focus(visibleField);
            } else {
                visibleField.scrollIntoView({ block: 'center' });
                visibleField.focus({ preventScroll: true });
            }
        };
        const items = quotationCreate.querySelector('[data-quotation-items]');
        const template = quotationCreate.querySelector('[data-quotation-item-template]');
        const addButton = quotationCreate.querySelector('[data-quotation-add-item]');
        const directCostInputs = Array.from(quotationCreate.querySelectorAll('[data-quotation-direct-cost]'));
        const subtotalOutput = quotationCreate.querySelector('[data-quotation-subtotal]');
        const profitOutput = quotationCreate.querySelector('[data-quotation-profit]');
        const totalOutput = quotationCreate.querySelector('[data-quotation-total]');
        const downPaymentOutput = quotationCreate.querySelector('[data-quotation-down-payment]');
        const balanceOutput = quotationCreate.querySelector('[data-quotation-balance]');
        const quotationNumberInput = quotationCreate.querySelector('input[name="quotation_no"]');
        const quotationNumberError = quotationCreate.querySelector('[data-quotation-number-error]');
        const marginInput = form?.querySelector('input[name="profit_margin_percent"]');
        const markupError = form?.querySelector('[data-quotation-markup-error]');
        const saveDraftButton = form?.querySelector('[data-quotation-save-draft]');
        const leaveAfterSaveInput = form?.querySelector('[data-quotation-leave-after-save]');
        const isEditMode = form?.dataset.quotationEditMode === 'true';
        const costingValues = window.SharedCostingValues;
        const rawCostingValue = costingValues.raw;
        let legacyNonStockNames = [];
        try {
            legacyNonStockNames = JSON.parse(form?.dataset.legacyNonStockNames || '[]');
            if (!Array.isArray(legacyNonStockNames)) legacyNonStockNames = [];
        } catch (error) {
            legacyNonStockNames = [];
        }
        form?.addEventListener('formdata', function (event) {
            ['quantity[]', 'unit_cost[]'].forEach(function (name) {
                const values = event.formData.getAll(name);
                event.formData.delete(name);
                values.forEach(function (value) { event.formData.append(name, rawCostingValue(value)); });
            });
        });
        const quotationInquiryId = Number.parseInt(form?.dataset.quotationInquiryId || '0', 10);
        const quotationId = Number.parseInt(form?.dataset.quotationId || '0', 10);
        const canUseLocalDraft = quotationInquiryId > 0 && (!isEditMode || quotationId > 0);
        const localDraftKey = !canUseLocalDraft
            ? ''
            : (isEditMode
                ? 'edit_quotation_draft:' + String(quotationId)
                : 'initial_quotation_draft:' + String(quotationInquiryId));
        const localRestoreNoticeKey = localDraftKey !== ''
            ? localDraftKey + ':restore_notice'
            : '';
        const localDraftLifetime = 24 * 60 * 60 * 1000;

        const findQuotationStockIssues = function () {
            return Array.from(items?.querySelectorAll('[data-quotation-item]') || []).filter(function (row) {
                const materialSelect = row.querySelector('select[name="material_id[]"]');
                const selectedOption = materialSelect?.selectedOptions[0];
                const materialId = materialSelect?.value || '';
                const quantity = Number.parseFloat(rawCostingValue(row.querySelector('input[name="quantity[]"]')?.value) || '0');
                const available = Number.parseFloat(selectedOption?.dataset.materialAvailable || '0');

                return /^[1-9]\d*$/.test(materialId)
                    && Number.isFinite(quantity)
                    && quantity > (Number.isFinite(available) ? available : 0);
            });
        };

        const unitOptionsByType = {
            material: ['unit', 'pcs', 'meter', 'roll', 'box', 'pack', 'set', 'kg', 'liter'],
            labor: ['person', 'hour', 'day', 'lot'],
            misc_safety_temp: ['unit', 'pcs', 'set', 'lot', 'day'],
            transport: ['trip', 'day', 'lot'],
            management_overhead_commission: ['lot'],
        };
        const wholeCountUnits = ['pcs', 'roll', 'box', 'pack', 'set', 'lot', 'person', 'unit', 'trip'];
        const normalizeQuotationItemType = function (type) {
            const value = String(type || '').trim().toLowerCase();
            const legacyTypes = {
                equipment: 'misc_safety_temp',
                service: 'misc_safety_temp',
                other: 'misc_safety_temp',
                custom_other: 'misc_safety_temp',
            };

            return legacyTypes[value] || value;
        };
        let quotationDirty = false;
        let quotationSavedState = '';
        let quotationSubmitAccepted = false;
        let quotationLeaveAccepted = false;
        let quotationLeaveDestination = '';
        let quotationSaveAndLeaveRequested = false;
        let localDraftTimer = null;
        let quotationNumberTouched = false;
        let duplicateQuotationNumber = '';
        let quotationNumberCheckSequence = 0;

        const validateQuotationNumber = function (requiredForSend = false) {
            if (!quotationNumberInput || quotationNumberInput.readOnly) return true;

            const validator = window.EdgeFormValidation;
            if (!validator) {
                const fallbackCount = quotationNumberInput.value.replace(/\s/g, '').length;
                return (!requiredForSend && fallbackCount === 0) || fallbackCount >= 3;
            }

            const nonSpaceCount = validator.countNonSpaceCharacters(quotationNumberInput.value);
            const isValid = validator.validateMinimumNonSpace(quotationNumberInput, quotationNumberError, {
                minimum: 3,
                message: 'Minimum of 3 characters required',
                showError: requiredForSend || (quotationNumberTouched && nonSpaceCount > 0),
            });

            if (isValid && duplicateQuotationNumber === quotationNumberInput.value.trim()) {
                quotationNumberInput.classList.add('shared-field-invalid');
                quotationNumberInput.setAttribute('aria-invalid', 'true');
                if (quotationNumberError) {
                    quotationNumberError.textContent = 'Quotation number already exists.';
                    quotationNumberError.hidden = false;
                }
                return false;
            }
            return requiredForSend || nonSpaceCount > 0 ? isValid : true;
        };

        const checkQuotationNumber = async function () {
            const number = quotationNumberInput?.value.trim() || '';
            if (!number || quotationNumberInput.readOnly || !validateQuotationNumber(false)
                || !/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/.test(number)) return;

            const sequence = ++quotationNumberCheckSequence;
            const params = new URLSearchParams({
                csrf_token: form?.querySelector('[name="csrf_token"]')?.value || '',
                quotation_no: number,
                edit_id: String(quotationId || 0),
            });
            try {
                const response = await fetch('/codesamplecaps/ADMIN/sidebar/inquiries/php/check_quotation_number.php', {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store', body: params,
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error('Check failed');
                const result = await response.json();
                if (sequence !== quotationNumberCheckSequence || quotationNumberInput.value.trim() !== number) return;
                duplicateQuotationNumber = result.exists ? number : '';
                validateQuotationNumber(false);
                scheduleLocalQuotationDraftSave();
            } catch (error) {
                if (sequence !== quotationNumberCheckSequence || quotationNumberInput.value.trim() !== number) return;
                if (quotationNumberError) {
                    quotationNumberError.textContent = 'Check failed. Retry on save.';
                    quotationNumberError.hidden = false;
                }
            }
        };

        const getQuotationFormState = function () {
            if (!form) {
                return '';
            }

            return JSON.stringify({
                quotation_number: quotationNumberInput?.value.trim() || '',
                markup_percent: marginInput?.value.trim() || '',
                rows: Array.from(items?.querySelectorAll('[data-quotation-item]') || []).map(function (row) {
                    return {
                        material_id: row.querySelector('select[name="material_id[]"]')?.value || '',
                        item_name: row.querySelector('input[name="item_name[]"]')?.value.trim() || '',
                        quantity: rawCostingValue(row.querySelector('input[name="quantity[]"]')?.value),
                        unit: row.querySelector('select[name="unit[]"]')?.value || '',
                        unit_cost: rawCostingValue(row.querySelector('input[name="unit_cost[]"]')?.value),
                        notes: row.querySelector('input[name="item_notes[]"]')?.value.trim() || '',
                    };
                }),
                direct_costs: directCostInputs.map(function (input) {
                    const value = input.value.trim();
                    return value === '' || Number(value) === 0 ? '' : value;
                }),
            });
        };

        const isQuotationDirty = function () {
            if (quotationSavedState === '') {
                return quotationDirty;
            }

            return getQuotationFormState() !== quotationSavedState;
        };

        const updateEditSubmitState = function () {
            if (!isEditMode || !saveDraftButton) {
                return;
            }

            saveDraftButton.disabled = !isQuotationDirty();
        };

        const markQuotationDirty = function () {
            quotationDirty = true;
            updateEditSubmitState();
        };

        const readLocalQuotationDraft = function () {
            if (!canUseLocalDraft || localDraftKey === '') {
                return null;
            }

            return window.SharedFormDraft?.read(localDraftKey, {
                lifetime: localDraftLifetime,
                validate: function (draft) {
                    if (!draft || !Array.isArray(draft.rows) || Number(draft.inquiry_id || 0) !== quotationInquiryId) return false;
                    if (!isEditMode && draft.version === 1) return true;
                    return draft.version === 2
                        && Number(draft.quotation_id || 0) === quotationId
                        && String(draft.base_state || '') === quotationSavedState;
                },
            }) || null;
        };

        const clearLocalQuotationDraft = function () {
            if (localDraftTimer) {
                window.clearTimeout(localDraftTimer);
                localDraftTimer = null;
            }
            if (!canUseLocalDraft || localDraftKey === '') {
                return;
            }

            window.SharedFormDraft?.remove(localDraftKey);
            if (localRestoreNoticeKey !== '') window.sessionStorage.removeItem(localRestoreNoticeKey);
        };

        const buildLocalQuotationDraft = function () {
            return {
                version: 2,
                inquiry_id: quotationInquiryId,
                quotation_id: quotationId,
                base_state: quotationSavedState,
                saved_at: Date.now(),
                quotation_number: quotationNumberInput?.value || '',
                markup_percent: marginInput?.value || '',
                visible_errors: {
                    quotation_number: Boolean(quotationNumberError && !quotationNumberError.hidden && quotationNumberError.textContent.trim()),
                    quotation_number_duplicate: quotationNumberError?.textContent.trim() === 'Quotation number already exists.',
                    markup: Boolean(markupError?.textContent.trim()),
                },
                rows: Array.from(items?.querySelectorAll('[data-quotation-item]') || []).map(function (row) {
                    const materialError = row.querySelector('[data-quotation-material-error]')?.textContent.trim() || '';
                    return {
                        type: row.querySelector('select[name="item_type[]"]')?.value || 'material',
                        material_id: row.querySelector('select[name="material_id[]"]')?.value || '',
                        item_name: row.querySelector('input[name="item_name[]"]')?.value || '',
                        quantity: rawCostingValue(row.querySelector('input[name="quantity[]"]')?.value),
                        unit: row.querySelector('select[name="unit[]"]')?.value || '',
                        unit_cost: rawCostingValue(row.querySelector('input[name="unit_cost[]"]')?.value),
                        notes: row.querySelector('input[name="item_notes[]"]')?.value || '',
                        visible_errors: {
                            material: materialError === 'Pick material.' ? 'required'
                                : (materialError === 'Already added.' || materialError === 'This material is already added. Edit the existing row instead.' ? 'duplicate' : ''),
                            name: Boolean(row.querySelector('[data-quotation-manual-error]')?.textContent.trim()),
                            quantity: Boolean(row.querySelector('[data-quotation-quantity-error]')?.textContent.trim()),
                            unit: Boolean(row.querySelector('[data-quotation-unit-error]')?.textContent.trim()),
                            cost: Boolean(row.querySelector('[data-quotation-cost-error]')?.textContent.trim()),
                        },
                    };
                }),
                direct_costs: directCostInputs.map(function (input) {
                    return input.value || '0.00';
                }),
            };
        };

        const saveLocalQuotationDraft = function (force = false) {
            if (!canUseLocalDraft || localDraftKey === '' || (!force && !isQuotationDirty())) {
                return;
            }

            window.SharedFormDraft?.save(localDraftKey, buildLocalQuotationDraft());
        };

        const scheduleLocalQuotationDraftSave = function () {
            if (!canUseLocalDraft) {
                return;
            }

            if (localDraftTimer) {
                window.clearTimeout(localDraftTimer);
            }
            localDraftTimer = window.setTimeout(function () {
                saveLocalQuotationDraft();
                localDraftTimer = null;
            }, 350);
        };

        const updateQuotationPreview = function () {
            let subtotalCents = 0;
            items?.querySelectorAll('[data-quotation-item]').forEach(function (item) {
                const quantity = Number.parseFloat(rawCostingValue(item.querySelector('input[name="quantity[]"]')?.value) || '0');
                const unitCostInput = item.querySelector('input[name="unit_cost[]"]');
                const unitCost = Number.parseFloat(rawCostingValue(unitCostInput?.value) || '0');
                const isMaterial = item.querySelector('select[name="item_type[]"]')?.value === 'material';
                const lineTotal = isValidEstimatedUnitCost(unitCostInput?.value || '', !isMaterial)
                    ? Math.max(0, quantity) * unitCost
                    : 0;
                subtotalCents += Math.round((lineTotal + Number.EPSILON) * 100);
            });
            directCostInputs.forEach(function (input) {
                const directCost = Number.parseFloat(input.value || '0');
                if (Number.isFinite(directCost) && directCost >= 0) {
                    subtotalCents += Math.round((directCost + Number.EPSILON) * 100);
                }
            });

            const margin = Number.parseFloat(marginInput?.value || '0');
            const profitCents = Math.round((subtotalCents * (Math.max(0, margin) / 100)) + 1e-8);
            const totalCents = subtotalCents + profitCents;
            const downPaymentCents = Math.round(totalCents / 2);

            if (subtotalOutput) subtotalOutput.textContent = (subtotalCents / 100).toFixed(2);
            if (profitOutput) profitOutput.textContent = (profitCents / 100).toFixed(2);
            if (totalOutput) totalOutput.textContent = (totalCents / 100).toFixed(2);
            if (downPaymentOutput) downPaymentOutput.textContent = (downPaymentCents / 100).toFixed(2);
            if (balanceOutput) balanceOutput.textContent = ((totalCents - downPaymentCents) / 100).toFixed(2);

            const rows = items?.querySelectorAll('[data-quotation-item]') || [];
            rows.forEach(function (row) {
                const removeButton = row.querySelector('[data-quotation-remove-item]');
                const materialSource = row.querySelector('select[name="material_id[]"]');
                if (!removeButton) return;
                removeButton.hidden = false;
                removeButton.disabled = rows.length === 1 && String(materialSource?.value || '').trim() === '';
            });
        };

        const setQuantityMessage = function (row, message) {
            const quantityInput = row.querySelector('input[name="quantity[]"]');
            const quantityError = row.querySelector('[data-quotation-quantity-error]');
            if (!quantityInput) {
                return;
            }

            quantityInput.setCustomValidity(message);
            quantityInput.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
            if (quantityError) {
                quantityError.textContent = message;
            }
        };

        const setUnitMessage = function (row, message) {
            const unitSelect = row.querySelector('select[name="unit[]"]');
            const unitError = row.querySelector('[data-quotation-unit-error]');
            if (!unitSelect) {
                return;
            }

            unitSelect.setCustomValidity(message);
            unitSelect.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
            if (unitError) {
                unitError.textContent = message;
            }
        };

        const isValidEstimatedUnitCost = function (rawValue, allowZero = false) {
            rawValue = rawCostingValue(rawValue);
            const value = Number.parseFloat(rawValue || '0');
            return /^\d+(?:\.\d{1,2})?$/.test((rawValue || '').trim())
                && Number.isFinite(value)
                && (allowZero ? value >= 0 : value > 0);
        };

        const validateMarkup = function (showMessage, requireValue) {
            if (!marginInput) {
                return true;
            }

            const rawValue = marginInput.value.trim();
            const value = Number(rawValue);
            let message = '';

            if (rawValue === '') {
                message = requireValue ? 'Markup is required.' : '';
            } else if (!Number.isFinite(value)) {
                message = 'Markup must be a number from 0 to 100%.';
            } else if (value < 0) {
                message = 'Markup cannot be negative.';
            } else if (value > 100) {
                message = 'Markup cannot be greater than 100%.';
            }

            marginInput.setCustomValidity(message);
            marginInput.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
            if (markupError) {
                markupError.textContent = showMessage ? message : '';
            }
            return message === '';
        };

        const validateEstimatedUnitCost = function (row, showMessage, requireValue) {
            const unitCostInput = row.querySelector('input[name="unit_cost[]"]');
            const costError = row.querySelector('[data-quotation-cost-error]');
            if (!unitCostInput) {
                return true;
            }

            const rawValue = unitCostInput.value.trim();
            const isMaterial = row.querySelector('select[name="item_type[]"]')?.value === 'material';
            let message = '';

            if (rawValue === '') {
                message = requireValue ? 'Enter cost.' : '';
            } else if (!isValidEstimatedUnitCost(rawValue, !isMaterial)) {
                message = isMaterial ? 'Use material amount above 0.' : 'Use an amount of 0 or higher.';
            }

            unitCostInput.setCustomValidity(message);
            unitCostInput.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
            if (costError) {
                costError.textContent = showMessage ? message : '';
            }
            return message === '';
        };

        const validateQuotationQuantity = function (row, requireValue, showMessage) {
            const quantityInput = row.querySelector('input[name="quantity[]"]');
            const unitSelect = row.querySelector('select[name="unit[]"]');
            if (!quantityInput || !unitSelect) {
                return true;
            }

            const rawValue = rawCostingValue(quantityInput.value);
            const quantity = Number.parseFloat(rawValue || '0');
            const unit = unitSelect.value.toLowerCase();
            let quantityMessage = '';
            let unitMessage = '';

            if (unit === '') {
                unitMessage = requireValue ? 'Pick unit.' : '';
            } else if (rawValue === '') {
                quantityMessage = requireValue ? 'Enter quantity.' : '';
            } else if (!/^\d+(?:\.\d{1,2})?$/.test(rawValue) || !Number.isFinite(quantity) || quantity <= 0) {
                quantityMessage = 'Use > 0.';
            } else if (wholeCountUnits.includes(unit) && !Number.isInteger(quantity)) {
                quantityMessage = 'Whole ' + unit + ' only.';
            }

            setQuantityMessage(row, showMessage ? quantityMessage : '');
            setUnitMessage(row, showMessage ? unitMessage : '');
            return quantityMessage === '' && unitMessage === '';
        };

        const setUnitOptions = function (row, options, preferredUnit, isLocked, allowEmpty = false) {
            const unitSelect = row.querySelector('select[name="unit[]"]');
            if (!unitSelect) {
                return;
            }

            const normalizedPreferredUnit = (preferredUnit || '').toLowerCase();
            const selectedUnit = options.find(function (option) {
                return option.toLowerCase() === normalizedPreferredUnit;
            }) || (allowEmpty ? '' : options[0] || '');

            unitSelect.replaceChildren();
            if (allowEmpty) {
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = 'Select unit';
                placeholder.selected = selectedUnit === '';
                placeholder.disabled = true;
                unitSelect.appendChild(placeholder);
            }
            options.forEach(function (option) {
                const optionElement = document.createElement('option');
                optionElement.value = option;
                optionElement.textContent = option;
                optionElement.selected = option.toLowerCase() === selectedUnit.toLowerCase();
                unitSelect.appendChild(optionElement);
            });

            unitSelect.classList.toggle('is-locked', isLocked);
            unitSelect.setAttribute('aria-readonly', isLocked ? 'true' : 'false');
            unitSelect.tabIndex = isLocked ? -1 : 0;

            const quantityInput = row.querySelector('input[name="quantity[]"]');
            const selectedUnitIsWhole = wholeCountUnits.includes(selectedUnit.toLowerCase());
            if (quantityInput) {
                quantityInput.min = selectedUnitIsWhole ? '1' : '0.01';
                quantityInput.step = selectedUnitIsWhole ? '1' : '0.01';
                quantityInput.inputMode = selectedUnitIsWhole ? 'numeric' : 'decimal';
            }
        };

        const updateMaterialStockStatus = function (row) {
            const materialSelect = row.querySelector('select[name="material_id[]"]');
            const stockStatus = row.querySelector('[data-quotation-material-feedback]');
            const materialError = row.querySelector('[data-quotation-material-error]');
            const typeSelect = row.querySelector('select[name="item_type[]"]');
            const selectedOption = materialSelect?.selectedOptions[0];
            const materialId = materialSelect?.value || '';
            if (!stockStatus) {
                return;
            }

            // Error lang ang ipakita para hindi magpatong ang dalawang mensahe.
            if ((materialError?.textContent || '').trim() !== '') {
                stockStatus.hidden = true;
                stockStatus.textContent = '';
                return;
            }

            if (typeSelect?.value !== 'material' || !/^[1-9]\d*$/.test(materialId)) {
                stockStatus.hidden = true;
                stockStatus.textContent = '';
                stockStatus.className = 'quotation-create-item__material-feedback';
                return;
            }

            const available = Number.parseFloat(selectedOption?.dataset.materialAvailable || '0');
            const reorderLevel = Number.parseFloat(selectedOption?.dataset.materialReorder || '0');
            const unit = selectedOption?.dataset.materialUnit || 'unit';
            const displayQuantity = Number.isFinite(available) ? available.toLocaleString(undefined, { maximumFractionDigits: 2 }) : '0';
            let state = 'is-available';
            let label = 'Available: ' + displayQuantity + ' ' + unit;
            if (!Number.isFinite(available) || available <= 0) {
                state = 'is-out';
                label = 'Out of stock';
            } else if (Number.isFinite(reorderLevel) && available <= reorderLevel) {
                state = 'is-low';
                label = 'Low stock: ' + displayQuantity + ' ' + unit;
            }

            stockStatus.textContent = label;
            stockStatus.className = 'quotation-create-item__material-feedback ' + state;
            stockStatus.hidden = false;
        };

        const setMaterialReferenceMessage = function (row, message) {
            const materialSelect = row.querySelector('select[name="material_id[]"]');
            const materialError = row.querySelector('[data-quotation-material-error]');
            const stockStatus = row.querySelector('[data-quotation-material-feedback]');
            if (!materialSelect) {
                return;
            }

            materialSelect.setCustomValidity(message);
            materialSelect.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
            if (materialError) {
                materialError.textContent = message;
            }
            if (message !== '') {
                if (stockStatus) {
                    stockStatus.hidden = true;
                    stockStatus.textContent = '';
                }
            } else {
                updateMaterialStockStatus(row);
            }
        };

        const validateMaterialReference = function (row, showMessage) {
            const typeSelect = row.querySelector('select[name="item_type[]"]');
            const materialSelect = row.querySelector('select[name="material_id[]"]');
            if (!materialSelect || typeSelect?.value !== 'material') {
                setMaterialReferenceMessage(row, '');
                return true;
            }

            const message = materialSelect.value === ''
                ? 'Pick material.'
                : '';
            setMaterialReferenceMessage(row, showMessage ? message : '');
            return message === '';
        };

        const syncMaterialReferenceOptionAvailability = function () {
            Array.from(items?.querySelectorAll('[data-quotation-item]') || []).forEach(function (row) {
                const materialSelect = row.querySelector('select[name="material_id[]"]');
                if (!materialSelect) return;
                Array.from(materialSelect.options).forEach(function (option) {
                    // Placeholder lang ang blank option. Duplicate check ang hahawak sa materials.
                    option.disabled = option.value === '';
                });
            });
        };

        const validateDuplicateMaterialReferences = function (showMessage, visibleRows = null) {
            const materialRows = Array.from(items?.querySelectorAll('[data-quotation-item]') || []);
            const selectedIds = new Map();
            materialRows.forEach(function (row) {
                const typeSelect = row.querySelector('select[name="item_type[]"]');
                const materialSelect = row.querySelector('select[name="material_id[]"]');
                const materialId = materialSelect?.value || '';
                if (typeSelect?.value === 'material' && /^[1-9]\d*$/.test(materialId)) {
                    selectedIds.set(materialId, (selectedIds.get(materialId) || 0) + 1);
                }
            });

            let isValid = true;
            materialRows.forEach(function (row) {
                const materialSelect = row.querySelector('select[name="material_id[]"]');
                const materialError = row.querySelector('[data-quotation-material-error]');
                const materialId = materialSelect?.value || '';
                const isDuplicate = /^[1-9]\d*$/.test(materialId) && (selectedIds.get(materialId) || 0) > 1;
                if (isDuplicate) {
                    isValid = false;
                    setMaterialReferenceMessage(row, showMessage && (!visibleRows || visibleRows.has(row)) ? 'Already added.' : '');
                } else if (['Already added.', 'This material is already added. Edit the existing row instead.'].includes(materialError?.textContent || '')) {
                    setMaterialReferenceMessage(row, '');
                }
            });
            syncMaterialReferenceOptionAvailability();
            return isValid;
        };

        const clearMaterialDependentValues = function (row, preserveQuantity = false) {
            const itemName = row.querySelector('input[name="item_name[]"]');
            const quantityInput = row.querySelector('input[name="quantity[]"]');
            const quantityError = row.querySelector('[data-quotation-quantity-error]');
            const unitCostInput = row.querySelector('input[name="unit_cost[]"]');
            const costError = row.querySelector('[data-quotation-cost-error]');
            if (itemName) {
                itemName.value = '';
            }
            if (quantityInput && !preserveQuantity) {
                quantityInput.value = '';
                quantityInput.setCustomValidity('');
                quantityInput.removeAttribute('aria-invalid');
            }
            if (quantityError && !preserveQuantity) {
                quantityError.textContent = '';
            }
            if (unitCostInput) {
                unitCostInput.value = '';
                unitCostInput.setCustomValidity('');
                unitCostInput.removeAttribute('aria-invalid');
            }
            if (costError) {
                costError.textContent = '';
            }
        };

        const syncQuotationNonStockDecision = function (row, showMessage) {
            window.EdgeMaterialSuggestions.syncInventoryMatch(row);
            const nameInput = row.querySelector('input[name="item_name[]"]');
            const materialSelect = row.querySelector('select[name="material_id[]"]');
            const normalize = window.EdgeMaterialSuggestions.normalize;
            const name = normalize(nameInput?.value || '');
            const exactOption = materialSelect?.value === 'manual'
                ? window.EdgeMaterialSuggestions.findExactOption(materialSelect, nameInput?.value || '') : null;
            const isLegacy = name !== '' && legacyNonStockNames.includes(name);
            const message = exactOption && !isLegacy
                ? window.EdgeMaterialSuggestions.inventoryMatchMessage : '';
            const nameError = row.querySelector('[data-quotation-manual-error]');
            if (nameInput) {
                nameInput.setCustomValidity(message);
                nameInput.setAttribute('aria-invalid', showMessage && message !== '' ? 'true' : 'false');
            }
            if (nameError) nameError.textContent = showMessage ? message : '';
            row.querySelectorAll('input[name="quantity[]"], select[name="unit[]"], input[name="unit_cost[]"], input[name="item_notes[]"]').forEach(function (field) {
                field.disabled = !materialSelect?.value || message !== '';
            });
            return message === '';
        };

        const syncMaterialReference = function (row, resetForMaterialChange = false) {
            const typeSelect = row.querySelector('select[name="item_type[]"]');
            const materialReference = row.querySelector('[data-quotation-material-reference]');
            const materialSelect = row.querySelector('select[name="material_id[]"]');
            const isMaterial = typeSelect?.value === 'material';
            if (!isMaterial && materialSelect) {
                materialSelect.value = '';
            }
            const materialValue = materialSelect?.value || '';
            const selectedOption = materialSelect?.options[materialSelect.selectedIndex];
            const isLinkedMaterial = isMaterial && /^[1-9]\d*$/.test(materialValue);
            const isManualMaterial = isMaterial && materialValue === 'manual';
            const currentUnit = row.querySelector('select[name="unit[]"]')?.value || '';
            const itemName = row.querySelector('input[name="item_name[]"]');
            const quantityInput = row.querySelector('input[name="quantity[]"]');
            const unitCostInput = row.querySelector('input[name="unit_cost[]"]');
            window.EdgeMaterialSuggestions?.bind(row);
            window.EdgeMaterialSuggestions?.syncMaterialSelectionState(row, {
                sourceSelector: 'select[name="material_id[]"]',
                dependentSelector: 'input[name="item_name[]"], input[name="quantity[]"], select[name="unit[]"], input[name="unit_cost[]"], input[name="item_notes[]"]',
            });

            row.classList.toggle('is-material-item', isMaterial);
            row.classList.toggle('is-awaiting-material', isMaterial && materialValue === '');
            row.classList.toggle('has-linked-material', isLinkedMaterial);

            if (unitCostInput) {
                unitCostInput.min = isMaterial ? '0.01' : '0';
            }

            if (materialReference) {
                materialReference.hidden = !isMaterial;
            }

            if (materialSelect) {
                materialSelect.required = isMaterial;
            }

            if (resetForMaterialChange && isMaterial) {
                const notesInput = row.querySelector('input[name="item_notes[]"]');
                if (notesInput) notesInput.value = '';
                const quantityRaw = rawCostingValue(quantityInput?.value);
                const materialUnit = selectedOption?.dataset.materialUnit || '';
                const quantityValue = Number.parseFloat(quantityRaw);
                const keepQuantity = isLinkedMaterial
                    && quantityRaw !== ''
                    && Number.isFinite(quantityValue)
                    && quantityValue > 0
                    && (!wholeCountUnits.includes(materialUnit.toLowerCase()) || Number.isInteger(quantityValue));
                clearMaterialDependentValues(row, keepQuantity);
            }

            if (isLinkedMaterial) {
                setUnitOptions(row, [selectedOption?.dataset.materialUnit || 'unit'], selectedOption?.dataset.materialUnit || 'unit', true);
            } else if (isMaterial) {
                const preserveManualUnit = isManualMaterial
                    && !resetForMaterialChange
                    && currentUnit !== '';
                const manualUnit = isManualMaterial && preserveManualUnit ? currentUnit : '';
                setUnitOptions(row, unitOptionsByType.material, manualUnit, false, true);
            } else {
                setUnitOptions(row, unitOptionsByType[typeSelect?.value] || ['unit', 'lot'], currentUnit, false);
            }

            updateMaterialStockStatus(row);

            if (itemName) {
                itemName.readOnly = isLinkedMaterial;
                itemName.classList.toggle('is-linked-material-name', isLinkedMaterial);
                itemName.setAttribute('aria-readonly', isLinkedMaterial ? 'true' : 'false');

                if (isLinkedMaterial && selectedOption?.dataset.materialName) {
                    itemName.value = selectedOption.dataset.materialName;
                }
            }

            if (resetForMaterialChange && isLinkedMaterial && quantityInput && quantityInput.value.trim() === '') {
                quantityInput.value = '1';
            }
            validateQuotationQuantity(row, false, false);
            validateMaterialReference(row, false);
            syncQuotationNonStockDecision(row, false);
        };

        const restoreLocalQuotationDraft = function (draft) {
            if (!draft || !items || !template) {
                return false;
            }

            const savedRows = draft.rows.slice(0, 50);
            if (savedRows.length === 0) {
                return false;
            }

            items.replaceChildren();
            savedRows.forEach(function (savedRow) {
                items.appendChild(template.content.cloneNode(true));
                const row = items.lastElementChild;
                const typeSelect = row?.querySelector('select[name="item_type[]"]');
                const materialSelect = row?.querySelector('select[name="material_id[]"]');
                const itemName = row?.querySelector('input[name="item_name[]"]');
                const quantityInput = row?.querySelector('input[name="quantity[]"]');
                const unitSelect = row?.querySelector('select[name="unit[]"]');
                const unitCostInput = row?.querySelector('input[name="unit_cost[]"]');
                const notesInput = row?.querySelector('input[name="item_notes[]"]');
                const savedType = normalizeQuotationItemType(savedRow?.type || 'material');
                const savedMaterialId = String(savedRow?.material_id || '');
                const savedUnit = String(savedRow?.unit || '').toLowerCase();

                if (typeSelect && Array.from(typeSelect.options).some(function (option) { return option.value === savedType; })) {
                    typeSelect.value = savedType;
                }
                if (materialSelect && Array.from(materialSelect.options).some(function (option) { return option.value === savedMaterialId; })) {
                    materialSelect.value = savedMaterialId;
                }
                if (savedType !== 'material') {
                    setUnitOptions(row, unitOptionsByType[savedType] || ['unit', 'lot'], savedUnit, false);
                } else if (savedMaterialId === 'manual') {
                    setUnitOptions(row, unitOptionsByType.material, savedUnit, false, savedUnit === '');
                }
                if (itemName) itemName.value = String(savedRow?.item_name || '');
                if (quantityInput) quantityInput.value = String(savedRow?.quantity || '');
                if (unitSelect && savedUnit !== '' && Array.from(unitSelect.options).some(function (option) { return option.value === savedUnit; })) {
                    unitSelect.value = savedUnit;
                }
                if (unitCostInput) unitCostInput.value = String(savedRow?.unit_cost ?? '');
                if (notesInput) notesInput.value = String(savedRow?.notes || '');
                syncMaterialReference(row);
            });

            if (marginInput) {
                marginInput.value = String(draft.markup_percent || '');
            }
            if (quotationNumberInput && draft.quotation_number && !/^IQ-\d{8}-[A-F0-9]{6}$/i.test(String(draft.quotation_number))) {
                quotationNumberInput.value = String(draft.quotation_number);
            }
            if (Array.isArray(draft.direct_costs)) {
                directCostInputs.forEach(function (input, index) {
                    const savedDirectCost = String(draft.direct_costs[index] ?? '');
                    input.value = Number(savedDirectCost) === 0 ? '' : savedDirectCost;
                });
            }
            return true;
        };

        addButton?.addEventListener('click', function () {
            if (!items || !template || items.children.length >= 50) {
                return;
            }

            items.appendChild(template.content.cloneNode(true));
            syncMaterialReference(items.lastElementChild);
            syncMaterialReferenceOptionAvailability();
            updateQuotationPreview();
            markQuotationDirty();
            scheduleLocalQuotationDraftSave();
        });

        const hasMeaningfulQuotationItemData = function (row) {
            const itemName = row.querySelector('input[name="item_name[]"]')?.value.trim() || '';
            const quantity = row.querySelector('input[name="quantity[]"]')?.value.trim() || '';
            const unitCost = row.querySelector('input[name="unit_cost[]"]')?.value.trim() || '';
            const notes = row.querySelector('input[name="item_notes[]"]')?.value.trim() || '';

            return itemName !== ''
                || quantity !== ''
                || unitCost !== ''
                || notes !== '';
        };

        const quotationItemLabel = function (row) {
            const itemName = row.querySelector('input[name="item_name[]"]')?.value.trim() || '';
            if (itemName !== '') {
                return itemName;
            }

            const materialSelect = row.querySelector('select[name="material_id[]"]');
            const materialName = materialSelect?.options[materialSelect.selectedIndex]?.textContent?.trim() || '';
            return materialName !== '' && materialSelect?.value !== '' ? materialName : 'this item';
        };

        const removeQuotationItem = function (row) {
            if (items.querySelectorAll('[data-quotation-item]').length <= 1) {
                const materialSelect = row.querySelector('select[name="material_id[]"]');
                const comboboxInput = row.querySelector('[data-material-combobox-input]');
                if (comboboxInput) comboboxInput.value = '';
                if (materialSelect) {
                    materialSelect.value = '';
                    materialSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }
                return;
            }
            row?.remove();
            validateDuplicateMaterialReferences(true);
            updateQuotationPreview();
            markQuotationDirty();
            scheduleLocalQuotationDraftSave();
        };

        items?.addEventListener('click', function (event) {
            const removeButton = event.target.closest('[data-quotation-remove-item]');
            if (!removeButton || removeButton.disabled) {
                return;
            }

            const row = removeButton.closest('[data-quotation-item]');
            if (!row) {
                return;
            }

            if (!hasMeaningfulQuotationItemData(row)) {
                removeQuotationItem(row);
                return;
            }

            pendingQuotationItemRemoval = function () {
                removeQuotationItem(row);
            };
            showConfirm(
                form,
                'Remove "' + quotationItemLabel(row) + '" from this quotation? The totals will be recalculated. This change will only be saved after you click Save Quotation Changes.',
                null,
                {
                    title: 'Remove quotation item?',
                    cancel: 'Cancel',
                    confirm: 'Remove Item',
                    mode: 'quotation-item-remove',
                }
            );
        });

        items?.addEventListener('edge:material-suggestion-selected', function (event) {
            const row = event.target.closest('[data-quotation-item]');
            const materialSelect = row?.querySelector('select[name="material_id[]"]');
            if (!row || !materialSelect || !event.detail?.value) return;
            if (materialSelect.value === 'manual') {
                const nameInput = row.querySelector('input[name="item_name[]"]');
                if (nameInput) nameInput.value = event.detail.name || '';
                syncQuotationNonStockDecision(row, true);
                nameInput?.focus();
                return;
            }
            materialSelect.value = String(event.detail.value);
            materialSelect.dispatchEvent(new Event('change', { bubbles: true }));
        });

        items?.addEventListener('edge:material-row-merged', function () {
            validateDuplicateMaterialReferences(false);
            updateQuotationPreview();
            markQuotationDirty();
            scheduleLocalQuotationDraftSave();
        });

        items?.addEventListener('input', function (event) {
            const row = event.target.closest('[data-quotation-item]');
            if (row && event.target.matches('input[name="item_name[]"]')) {
                syncQuotationNonStockDecision(row, false);
            }
        });

        items?.addEventListener('focusout', function (event) {
            const row = event.target.closest('[data-quotation-item]');
            if (row && event.target.matches('input[name="item_name[]"]')) syncQuotationNonStockDecision(row, true);
        });

        items?.addEventListener('change', function (event) {
            const row = event.target.closest('[data-quotation-item]');
            if (!row) {
                return;
            }

            if (event.target.matches('select[name="item_type[]"]')) {
                syncMaterialReference(row);
                validateDuplicateMaterialReferences(true);
            }
            if (event.target.matches('select[name="material_id[]"]')) {
                syncMaterialReference(row, true);
                validateMaterialReference(row, event.target.value !== '');
                validateDuplicateMaterialReferences(true);
            }
            if (event.target.matches('select[name="unit[]"]')) {
                if (event.target.classList.contains('is-locked')) {
                    syncMaterialReference(row);
                } else {
                    validateQuotationQuantity(row, false, true);
                }
            }
            updateQuotationPreview();
            markQuotationDirty();
            scheduleLocalQuotationDraftSave();
        });

        form?.addEventListener('submit', function (event) {
            if (quotationSubmitAccepted) {
                event.preventDefault();
                return;
            }

            const saveAndLeaveRequested = quotationSaveAndLeaveRequested;
            quotationSaveAndLeaveRequested = false;
            const submitActionInput = form.querySelector('[data-quotation-submit-action]');
            const quotationNumberInput = document.querySelector('#quotationNumber');
            const isSendAction = event.submitter?.hasAttribute('data-confirm-quotation-send')
                || form.dataset.quotationSendConfirmed === '1';
            if (submitActionInput) {
                submitActionInput.value = isSendAction ? 'send_to_client' : 'save_draft';
            }
            const invalidFields = [];
            if (!validateQuotationNumber(isSendAction)) invalidFields.push(quotationNumberInput);
            const rows = Array.from(items?.querySelectorAll('[data-quotation-item]') || []);
            rows.forEach(function (row) {
                if (!validateMaterialReference(row, true)) invalidFields.push(row.querySelector('select[name="material_id[]"]'));
                if (!syncQuotationNonStockDecision(row, true)) {
                    invalidFields.push(row.querySelector('input[name="item_name[]"]'));
                }
                if (!validateQuotationQuantity(row, true, true)) invalidFields.push(row.querySelector('input[name="quantity[]"]'));
                if (!validateEstimatedUnitCost(row, true, true)) invalidFields.push(row.querySelector('input[name="unit_cost[]"]'));
            });
            if (!validateDuplicateMaterialReferences(true)) {
                items?.querySelectorAll('[data-quotation-material-error]:not(:empty)').forEach(function (error) {
                    invalidFields.push(error.closest('[data-quotation-item]')?.querySelector('select[name="material_id[]"]'));
                });
            }
            if (!validateMarkup(true, isSendAction)) invalidFields.push(marginInput);

            const firstInvalid = invalidFields.filter(Boolean).sort(function (a, b) {
                if (a === b) return 0;
                return a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1;
            })[0];
            if (firstInvalid) {
                event.preventDefault();
                focusQuotationField(firstInvalid);
                return;
            }
            if (isSendAction && !form.checkValidity()) {
                event.preventDefault();
                focusQuotationField(form.querySelector(':invalid:not(:disabled)'));
                return;
            }

            if (form.dataset.quotationSendConfirmed === '1') {
                delete form.dataset.quotationSendConfirmed;
            } else if (event.submitter?.hasAttribute('data-confirm-quotation-send')) {
                event.preventDefault();
                const grandTotalValue = Number.parseFloat(String(totalOutput?.textContent || '0').replace(/,/g, ''));
                const grandTotalLabel = 'PHP ' + new Intl.NumberFormat('en-PH', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2,
                }).format(Number.isFinite(grandTotalValue) ? grandTotalValue : 0);
                const downPaymentValue = Number.parseFloat(String(downPaymentOutput?.textContent || '0').replace(/,/g, ''));
                const downPaymentLabel = 'PHP ' + new Intl.NumberFormat('en-PH', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2,
                }).format(Number.isFinite(downPaymentValue) ? downPaymentValue : 0);
                const stockIssues = findQuotationStockIssues();
                const stockWarningIds = form.querySelector('[data-quotation-stock-warning-ids]');
                if (stockWarningIds) {
                    stockWarningIds.value = stockIssues.map(function (row) {
                        return row.querySelector('select[name="material_id[]"]')?.value || '';
                    }).join(',');
                }
                const confirmDetails = [
                    { label: 'Quotation Number', value: quotationNumberInput?.value.trim() || '' },
                    { label: 'Client Email', value: form.dataset.quotationClientEmail || '' },
                    { label: 'Quotation Total', value: grandTotalLabel },
                    { label: '50% Down Payment', value: downPaymentLabel },
                ];
                if (stockIssues.length) {
                    confirmDetails.push({
                        label: 'Stock shortage',
                        value: stockIssues.length + (stockIssues.length === 1 ? ' material has' : ' materials have') + ' insufficient stock. Review before sending.',
                        warning: true,
                    });
                }
                showConfirm(
                    form,
                    'The latest quotation details will be saved first, then emailed to the client.',
                    confirmDetails,
                    {
                        title: 'Send quotation to client?',
                        cancel: 'Cancel',
                        confirm: 'Send to Client',
                        mode: 'quotation-send-direct',
                    }
                );
                return;
            }

            if (leaveAfterSaveInput) {
                leaveAfterSaveInput.value = saveAndLeaveRequested ? quotationLeaveDestination : '';
            }
            quotationLeaveDestination = '';
            saveLocalQuotationDraft(true);
            quotationSubmitAccepted = true;
            if (isSendAction) {
                form.setAttribute('aria-busy', 'true');
                form.querySelectorAll('button').forEach(function (control) {
                    control.disabled = true;
                });
                window.edgeActionLoading?.show({
                    title: 'Sending quotation...',
                    message: 'Please wait. Do not close this page.',
                });
            }
        });

        const normalizeQuotationLeaveDestination = function (destination) {
            try {
                const url = new URL(destination, window.location.origin);
                if (url.origin !== window.location.origin || !url.pathname.startsWith('/codesamplecaps/')) {
                    return '';
                }
                return url.pathname + url.search;
            } catch (error) {
                return '';
            }
        };

        const isQuotationLogoutLink = function (link) {
            const destination = normalizeQuotationLeaveDestination(link?.href || '');
            return destination === '/codesamplecaps/LOGIN/php/logout.php';
        };

        const leaveQuotationDraft = function (destination) {
            const safeDestination = normalizeQuotationLeaveDestination(destination);
            if (safeDestination === '') {
                return;
            }

            const isLogout = safeDestination === '/codesamplecaps/LOGIN/php/logout.php';
            showQuotationDraftDiscardConfirm(function () {
                if (!form || !form.reportValidity()) {
                    return;
                }
                quotationLeaveDestination = safeDestination;
                quotationSaveAndLeaveRequested = true;
                form.requestSubmit();
            }, function () {
                quotationLeaveAccepted = true;
                if (canUseLocalDraft) {
                    clearLocalQuotationDraft();
                }
                if (typeof window.showToast === 'function') {
                    window.showToast('Quotation changes discarded.', 'neutral', { mergeOnLogout: true });
                }
                window.location.assign(safeDestination);
            }, isLogout);
        };

        // Unahin ang quotation modal bago ang shared logout modal.
        window.addEventListener('click', function (event) {
            const link = event.target.closest('a[href]');
            if (!link || !isQuotationLogoutLink(link) || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || !isQuotationDirty()) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            leaveQuotationDraft(link.href);
        }, true);

        document.addEventListener('click', function (event) {
            const link = event.target.closest('a[href]');
            if (!link || link.target === '_blank' || link.hasAttribute('download') || !isQuotationDirty()) {
                return;
            }

            const destination = link.href || '';
            if (destination === '' || !normalizeQuotationLeaveDestination(destination)) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            leaveQuotationDraft(destination);
        }, true);

        window.addEventListener('beforeunload', function (event) {
            if (window.__edgeLogoutInProgress || quotationSubmitAccepted || quotationLeaveAccepted || !isQuotationDirty()) {
                return;
            }

            if (canUseLocalDraft && !quotationLeaveAccepted) {
                saveLocalQuotationDraft();
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        });

        window.addEventListener('pagehide', function () {
            if (quotationSubmitAccepted) {
                clearLocalQuotationDraft();
            } else if (canUseLocalDraft && !quotationLeaveAccepted) {
                saveLocalQuotationDraft();
            }
        });

        form?.addEventListener('input', function (event) {
            const row = event.target.closest('[data-quotation-item]');
            if (row && event.target.matches('input[name="quantity[]"], input[name="unit_cost[]"]')) {
                const isQuantity = event.target.name === 'quantity[]';
                costingValues.formatWhileTyping(event.target, {
                    maxRawLength: isQuantity ? 12 : 0,
                });
            }
            if (event.target.matches('input[name="quantity[]"], input[name="unit_cost[]"], input[name="profit_margin_percent"]')
                && event.target.value !== ''
                && Number(event.target.value) < 0) {
                event.target.value = '';
            }
            if (event.target === marginInput) {
                validateMarkup(true, false);
            }
            if (row && event.target.matches('input[name="quantity[]"]')) {
                validateQuotationQuantity(row, false, true);
            }
            if (row && event.target.matches('input[name="unit_cost[]"]')) {
                validateEstimatedUnitCost(row, true, false);
            }
            updateQuotationPreview();
            markQuotationDirty();
            scheduleLocalQuotationDraftSave();
        });

        quotationNumberInput?.addEventListener('input', function () {
            quotationNumberCheckSequence++;
            duplicateQuotationNumber = '';
            validateQuotationNumber(false);
            markQuotationDirty();
            scheduleLocalQuotationDraftSave();
        });
        quotationNumberInput?.addEventListener('blur', function () {
            quotationNumberTouched = true;
            validateQuotationNumber(false);
            checkQuotationNumber();
            scheduleLocalQuotationDraftSave();
        });
        form?.addEventListener('keydown', function (event) {
            if (!event.target.matches('input[name="quantity[]"], input[name="unit_cost[]"], input[name="profit_margin_percent"]')) {
                return;
            }
            if (['-', '+', 'e', 'E'].includes(event.key)) {
                event.preventDefault();
            }
        });
        marginInput?.addEventListener('blur', function () {
            validateMarkup(true, false);
        });
        items?.addEventListener('focusout', function (event) {
            const row = event.target.closest('[data-quotation-item]');
            if (!row) {
                return;
            }

            if (event.target.matches('input[name="quantity[]"]')) {
                validateQuotationQuantity(row, true, true);
                costingValues.formatQuantityField(event.target);
            }
            if (event.target.matches('input[name="unit_cost[]"]')) {
                validateEstimatedUnitCost(row, true, true);
                costingValues.formatMoneyField(event.target);
            }
        });
        form?.addEventListener('focusout', scheduleLocalQuotationDraftSave);
        form?.addEventListener('invalid', function (event) {
            scheduleLocalQuotationDraftSave();
            if (event.target === marginInput) {
                validateMarkup(true, false);
                return;
            }

            const row = event.target.closest('[data-quotation-item]');
            if (!row) {
                return;
            }

            if (event.target.matches('input[name="quantity[]"]')) {
                validateQuotationQuantity(row, true, true);
            }
            if (event.target.matches('input[name="unit_cost[]"]')) {
                validateEstimatedUnitCost(row, true, true);
            }
            if (event.target.matches('select[name="material_id[]"]')) {
                validateMaterialReference(row, true);
            }
            if (event.target.matches('input[name="item_name[]"]')) {
                syncQuotationNonStockDecision(row, true);
            }
        }, true);
        items?.querySelectorAll('[data-quotation-item]').forEach(function (row) {
            syncMaterialReference(row);
            costingValues.formatQuantityField(row.querySelector('input[name="quantity[]"]'));
            costingValues.formatMoneyField(row.querySelector('input[name="unit_cost[]"]'));
        });
        directCostInputs.forEach(function (input) {
            if (input.value !== '' && Number(input.value) === 0) {
                input.value = '';
            }
        });
        syncMaterialReferenceOptionAvailability();
        updateQuotationPreview();
        quotationSavedState = getQuotationFormState();
        const savedLocalDraft = readLocalQuotationDraft();
        if (restoreLocalQuotationDraft(savedLocalDraft)) {
            items?.querySelectorAll('[data-quotation-item]').forEach(function (row) {
                costingValues.formatQuantityField(row.querySelector('input[name="quantity[]"]'));
                costingValues.formatMoneyField(row.querySelector('input[name="unit_cost[]"]'));
            });
            quotationDirty = true;
            updateQuotationPreview();
            validateDuplicateMaterialReferences(false);
            const restoredRows = Array.from(items?.querySelectorAll('[data-quotation-item]') || []);
            const duplicateErrorRows = new Set();
            restoredRows.forEach(function (row, index) {
                if (savedLocalDraft.rows[index]?.visible_errors?.material === 'duplicate') duplicateErrorRows.add(row);
            });
            if (duplicateErrorRows.size) validateDuplicateMaterialReferences(true, duplicateErrorRows);
            restoredRows.forEach(function (row, index) {
                const savedRow = savedLocalDraft.rows[index] || {};
                const errors = savedRow.visible_errors;
                if (errors?.material === 'required') validateMaterialReference(row, true);
                // Lumang draft ay walang error flags; ibalik ang invalid na Non-stock match.
                if (errors?.name || (!errors && savedRow.material_id === 'manual' && String(savedRow.item_name || '').trim() !== '')) {
                    syncQuotationNonStockDecision(row, true);
                }
                if (errors?.quantity || errors?.unit) {
                    validateQuotationQuantity(row, true, true);
                    if (!errors.quantity) setQuantityMessage(row, '');
                    if (!errors.unit) setUnitMessage(row, '');
                }
                if (errors?.cost) validateEstimatedUnitCost(row, true, true);
            });
            if (savedLocalDraft.visible_errors?.markup) validateMarkup(true, true);
            if (savedLocalDraft.visible_errors?.quotation_number) {
                quotationNumberTouched = true;
                validateQuotationNumber(true);
                if (savedLocalDraft.visible_errors.quotation_number_duplicate) checkQuotationNumber();
            }
            let hasShownRestoreNotice = false;
            try {
                hasShownRestoreNotice = localRestoreNoticeKey !== ''
                    && window.sessionStorage.getItem(localRestoreNoticeKey) === '1';
            } catch (error) {
                hasShownRestoreNotice = false;
            }
            if (!hasShownRestoreNotice && typeof window.showToast === 'function') {
                window.showToast('Unsaved quotation draft restored.', 'info');
                try {
                    window.sessionStorage.setItem(localRestoreNoticeKey, '1');
                } catch (error) {
                    // Walang gagawin kapag hindi available ang browser storage.
                }
            }
        }
        updateEditSubmitState();
    }

    const queryParams = new URLSearchParams(window.location.search);
    const clearInitialQuotationDraftId = Number.parseInt(queryParams.get('clear_initial_quotation_draft') || '0', 10);
    if (clearInitialQuotationDraftId > 0) {
        try {
            window.localStorage.removeItem('initial_quotation_draft:' + String(clearInitialQuotationDraftId));
            window.sessionStorage.removeItem('initial_quotation_restore_notice:' + String(clearInitialQuotationDraftId));
        } catch (error) {
            // Walang gagawin kapag hindi available ang browser storage.
        }
        queryParams.delete('clear_initial_quotation_draft');
        const cleanQuery = queryParams.toString();
        window.history.replaceState({}, '', window.location.pathname + (cleanQuery ? '?' + cleanQuery : '') + window.location.hash);
    }
    const inquiryIdFromUrl = Number.parseInt(queryParams.get('inquiry_id') || '0', 10);
    const urlOpenModalId = queryParams.get('open') || (inquiryIdFromUrl > 0 ? 'inquiryModal' + inquiryIdFromUrl : '');
    const urlOpenTab = queryParams.get('tab') || 'client';
    if (urlOpenModalId) {
        sessionStorage.removeItem(listStartAtTopKey);
        const modal = document.getElementById(urlOpenModalId);
        if (modal) {
            openModal(modal);
            activateModalTab(modal, urlOpenTab);
        }
    } else {
        const shouldStartAtTop = sessionStorage.getItem(listStartAtTopKey) === '1';
        if (shouldStartAtTop) {
            sessionStorage.removeItem(listStartAtTopKey);
            sessionStorage.removeItem('edgeLastInquiryModal');
            startInquiryListAtTop();
        } else {
            const lastOpenModalId = sessionStorage.getItem('edgeLastInquiryModal');
            const lastModal = lastOpenModalId ? document.getElementById(lastOpenModalId) : null;
            const lastCard = lastModal?.closest('.inquiry-card');
            if (lastCard) {
                lastCard.scrollIntoView({ behavior: 'instant', block: 'center' });
            }
        }
    }

    try {
        const pendingReportToast = JSON.parse(sessionStorage.getItem('edgePendingEngineerReportToast') || 'null');
        if (pendingReportToast) {
            sessionStorage.removeItem('edgePendingEngineerReportToast');
            const reportModal = document.getElementById('inquiryModal' + String(pendingReportToast.inquiryId || ''));
            if (reportModal && String(reportModal.dataset.inspectionSubmittedAt || '') === String(pendingReportToast.submittedAt || '')) {
                showLiveInquiryToast(
                    'Engineer report and costing received.',
                    pendingReportToast.inquiryId,
                    'inspection',
                    'success'
                );
            }
        }
    } catch (error) {
        sessionStorage.removeItem('edgePendingEngineerReportToast');
    }

    window.addEventListener('popstate', function (event) {
        const modalId = event.state?.inquiryModalId || new URLSearchParams(window.location.search).get('open');
        const targetTab = event.state?.inquiryTab || new URLSearchParams(window.location.search).get('tab') || 'client';
        const targetModal = modalId ? document.getElementById(modalId) : null;
        const openModalBeforeHistoryChange = document.querySelector('.inquiry-modal:not([hidden])');

        if (openModalBeforeHistoryChange?.dataset.quotationSending === '1') {
            const activeTab = openModalBeforeHistoryChange.querySelector('.inquiry-modal-tab.is-active')?.getAttribute('data-inquiry-tab') || 'client';
            if (targetModal !== openModalBeforeHistoryChange || targetTab !== activeTab) {
                pushModalHistory(openModalBeforeHistoryChange, activeTab);
            }
            return;
        }

        if (openModalBeforeHistoryChange?.dataset.reviewSaving === '1') {
            const activeTab = openModalBeforeHistoryChange.querySelector('.inquiry-modal-tab.is-active')?.getAttribute('data-inquiry-tab') || 'client';
            pushModalHistory(openModalBeforeHistoryChange, activeTab);
            return;
        }

        if (openModalBeforeHistoryChange?.dataset.inspectionScheduling === '1') {
            const activeTab = openModalBeforeHistoryChange.querySelector('.inquiry-modal-tab.is-active')?.getAttribute('data-inquiry-tab') || 'inspection';
            pushModalHistory(openModalBeforeHistoryChange, activeTab);
            return;
        }

        if (!targetModal && openModalBeforeHistoryChange && inquiryReviewHasChanges(openModalBeforeHistoryChange)) {
            showDiscardConfirm(
                openModalBeforeHistoryChange,
                function () {
                    discardInquiryReviewChanges(openModalBeforeHistoryChange);
                    closeModal(openModalBeforeHistoryChange);
                },
                function () {
                    const activeTab = openModalBeforeHistoryChange.querySelector('.inquiry-modal-tab.is-active')?.getAttribute('data-inquiry-tab') || 'client';
                    pushModalHistory(openModalBeforeHistoryChange, activeTab);
                }
            );
            return;
        }

        document.querySelectorAll('.inquiry-modal:not([hidden])').forEach(function (modal) {
            if (modal !== targetModal) {
                closeModal(modal);
            }
        });

        if (targetModal) {
            openModal(targetModal);
            activateModalTab(targetModal, targetTab);
        } else {
            document.querySelectorAll('.inquiry-modal:not([hidden])').forEach(closeModal);
        }
    });

    confirmBox.querySelector('[data-inquiry-confirm-no]')?.addEventListener('click', closeConfirm);
    confirmBox.querySelector('[data-inquiry-confirm-yes]')?.addEventListener('click', function (event) {
        if (!pendingConfirmForm) {
            closeConfirm();
            return;
        }

        event.currentTarget.disabled = true;
        const form = pendingConfirmForm;
        const confirmationMode = form.dataset.confirmationMode || 'submit';

        if (confirmationMode === 'quotation-completeness') {
            closeConfirm();
            form.dataset.completenessConfirmed = '1';
            form.requestSubmit();
            return;
        }

        if (confirmationMode === 'quotation-send-direct') {
            closeConfirm();
            form.dataset.quotationSendConfirmed = '1';
            form.querySelector('[data-quotation-submit-action]').value = 'send_to_client';
            form.requestSubmit();
            return;
        }

        if (confirmationMode === 'quotation-item-remove') {
            const removeItem = pendingQuotationItemRemoval;
            pendingQuotationItemRemoval = null;
            closeConfirm();
            removeItem?.();
            return;
        }

        if (confirmationMode === 'quotation-draft-create') {
            closeConfirm();
            form.dataset.confirmed = '1';
            form.setAttribute('aria-busy', 'true');
            Array.from(form.elements).forEach(function (control) {
                if (control.tagName === 'BUTTON') control.disabled = true;
            });
            window.edgeActionLoading?.show({
                title: 'Creating quotation draft...',
                message: 'Please wait. Do not close this page.',
            });
            form.requestSubmit();
            return;
        }

        closeConfirm();
        form.dataset.confirmed = '1';
        form.requestSubmit();
    });

    confirmBox.addEventListener('click', function (event) {
        if (event.target === confirmBox) {
            closeConfirm();
        }
    });

    discardConfirmBox.querySelector('[data-inquiry-discard-keep]')?.addEventListener('click', function () {
        closeDiscardConfirm(true);
    });
    discardConfirmBox.querySelector('[data-inquiry-discard-yes]')?.addEventListener('click', function () {
        const discardAction = pendingDiscardAction;
        closeDiscardConfirm();
        discardAction?.();
    });
    discardConfirmBox.addEventListener('click', function (event) {
        if (event.target === discardConfirmBox) {
            closeDiscardConfirm(true);
        }
    });

    prerequisiteNotice.querySelector('[data-prerequisite-notice-ok]')?.addEventListener('click', closePrerequisiteNotice);
    prerequisiteNotice.addEventListener('click', function (event) {
        if (event.target === prerequisiteNotice) {
            closePrerequisiteNotice();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }

        if (!confirmBox.hidden) {
            closeConfirm();
            return;
        }

        if (!discardConfirmBox.hidden) {
            closeDiscardConfirm(true);
            return;
        }

        if (!quotationDraftDiscardBox.hidden) {
            closeQuotationDraftDiscardConfirm();
            return;
        }

        if (!prerequisiteNotice.hidden) {
            closePrerequisiteNotice();
            return;
        }

        document.querySelectorAll('.inquiry-archive-modal:not([hidden])').forEach(closeArchiveModal);
        document.querySelectorAll('.inquiry-modal:not(.inquiry-modal--page):not([hidden])').forEach(requestCloseModal);
    });

    window.addEventListener('beforeunload', function (event) {
        const hasUnsavedInquiryDetails = !inquiryDetailsSaveAccepted
            && inquiryDetailsEditForm?.dataset.dirty === '1';
        const hasSavingWorkflow = document.querySelector('.inquiry-modal[data-review-saving="1"], .inquiry-modal[data-inspection-scheduling="1"]');
        if (window.__edgeLogoutInProgress || (!hasUnsavedInquiryDetails && !hasSavingWorkflow)) {
            return;
        }
        event.preventDefault();
        event.returnValue = '';
    });
});
