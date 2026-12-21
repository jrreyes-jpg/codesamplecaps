// Load shared duplicate-window guard for Admin pages.
(function () {
    if (document.querySelector('script[src$="/assets/js/app-window-guard.js"]')) {
        return;
    }

    const guardScript = document.createElement('script');
    guardScript.src = '/codesamplecaps/assets/js/app-window-guard.js';
    guardScript.defer = true;
    document.head.appendChild(guardScript);
})();

document.addEventListener('edge:toast-action', function (event) {
    const action = String(event.detail?.action || '');
    const quotationMatch = /^admin-open-quotation:(\d+)$/.exec(action);
    if (quotationMatch && Number(quotationMatch[1]) > 0) {
        window.location.assign('/codesamplecaps/ADMIN/sidebar/quotations/php/quotation_details.php?id=' + quotationMatch[1]);
        return;
    }
    if (action !== 'admin-open-notifications') return;
    window.setTimeout(function () {
        const toggle = document.getElementById('topbarNotificationToggle');
        if (toggle && toggle.getAttribute('aria-expanded') !== 'true') toggle.click();
    }, 0);
});

// ================================
// Canvas particle animation
// ================================
const canvas = document.getElementById('particles');
if (canvas) {
    const ctx = canvas.getContext('2d');
    canvas.width = window.innerWidth;
    canvas.height = window.innerHeight;

    const particles = [];
    const particleCount = 30;

    class Particle {
        constructor() {
            this.x = Math.random() * canvas.width;
            this.y = Math.random() * canvas.height;
            this.size = Math.random() * 2 + 1;
            this.speedX = Math.random() * 1 - 0.5;
            this.speedY = Math.random() * 1 - 0.5;
            this.opacity = Math.random() * 0.5 + 0.3;
        }

        update() {
            this.x += this.speedX;
            this.y += this.speedY;
            if (this.x > canvas.width) this.x = 0;
            if (this.x < 0) this.x = canvas.width;
            if (this.y > canvas.height) this.y = 0;
            if (this.y < 0) this.y = canvas.height;
        }

        draw() {
            ctx.fillStyle = `rgba(100, 200, 255, ${this.opacity})`;
            ctx.beginPath();
            ctx.arc(this.x, this.y, this.size, 0, Math.PI * 2);
            ctx.fill();
        }
    }

    for (let i = 0; i < particleCount; i++) {
        particles.push(new Particle());
    }

    function animate() {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        particles.forEach((particle) => {
            particle.update();
            particle.draw();
        });
        requestAnimationFrame(animate);
    }

    animate();

    window.addEventListener('resize', () => {
        canvas.width = window.innerWidth;
        canvas.height = window.innerHeight;
    });
}

document.addEventListener('DOMContentLoaded', function () {
    try {
        localStorage.setItem('edge_auth_state', JSON.stringify({
            status: 'logged-in',
            at: Date.now(),
            dashboardPath: window.location.pathname + window.location.search,
        }));
    } catch (error) {
        // Okay lang kahit blocked ang localStorage; normal login flow pa rin.
    }

    document.querySelectorAll('[data-progress-width]').forEach(function (bar) {
        const rawValue = Number(bar.getAttribute('data-progress-width') || '0');
        const normalized = Math.max(0, Math.min(100, rawValue));
        bar.style.setProperty('--pulse-progress', normalized + '%');
    });

    document.querySelectorAll('[data-fill-width]').forEach(function (fill) {
        const rawValue = Number(fill.getAttribute('data-fill-width') || '0');
        const normalized = Math.max(0, Math.min(100, rawValue));
        fill.style.width = normalized + '%';
    });

    document.body.classList.add('page-loaded');

    const counters = document.querySelectorAll('.counter');
    counters.forEach((counter) => {
        const updateCount = () => {
            const target = +counter.getAttribute('data-target');
            const currentValue = +counter.innerText;
            const increment = target / 40;

            if (currentValue < target) {
                counter.innerText = Math.ceil(currentValue + increment);
                setTimeout(updateCount, 30);
            } else {
                counter.innerText = target;
            }
        };

        updateCount();
    });

    const notificationRoot = document.querySelector('[data-notification-root]');
    if (notificationRoot && !window.edgeAdminInquiryNotificationsStarted) {
        window.edgeAdminInquiryNotificationsStarted = true;

        const endpoint = notificationRoot.dataset.inquiryNotificationEndpoint || '';
        const csrfToken = notificationRoot.dataset.inquiryNotificationCsrf || '';
        const badge = notificationRoot.querySelector('[data-inquiry-notification-badge]');
        const countLabel = notificationRoot.querySelector('[data-inquiry-notification-count]');
        const list = notificationRoot.querySelector('[data-inquiry-notification-list]');
        const pendingReads = new Set();
        let pollInProgress = false;

        const formatRelativeTime = function (dateTime) {
            const timestamp = Date.parse(String(dateTime || '').replace(' ', 'T'));
            if (!Number.isFinite(timestamp)) return '';

            const seconds = Math.max(0, Math.floor((Date.now() - timestamp) / 1000));
            if (seconds < 60) return 'Just now';
            if (seconds < 3600) return Math.floor(seconds / 60) + ' min ago';
            if (seconds < 86400) return Math.floor(seconds / 3600) + ' hr ago';
            if (seconds < 604800) return Math.floor(seconds / 86400) + ' day(s) ago';
            return new Date(timestamp).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
        };

        const inquiryUrl = function (inquiryId) {
            return '/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?viewed_inquiry=' + encodeURIComponent(String(inquiryId));
        };

        const notificationUrl = function (item) {
            if (item?.source === 'user_notification' && item.target_url) {
                return String(item.target_url);
            }

            return inquiryUrl(item?.id);
        };

        const bindUserNotificationLink = function (link, source, notificationId) {
            if (!link || source !== 'user_notification' || notificationId <= 0) return;

            link.addEventListener('click', function (event) {
                event.preventDefault();
                markUserNotificationRead(notificationId, link.href);
            });
        };

        const renderNotificationList = function (items) {
            if (!list) return;
            list.replaceChildren();

            if (!Array.isArray(items) || items.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'topbar-notifications__empty';
                empty.setAttribute('data-inquiry-notification-empty', '');
                empty.textContent = 'No unread notifications.';
                list.appendChild(empty);
                return;
            }

            items.forEach(function (item) {
                const link = document.createElement('a');
                const dot = document.createElement('span');
                const copy = document.createElement('div');
                const name = document.createElement('strong');
                const details = document.createElement('span');
                const time = document.createElement('span');

                const source = String(item.source || 'inquiry');
                const notificationId = Number.parseInt(item.id || '0', 10);

                link.href = notificationUrl(item);
                link.className = 'notification-item notification-item--inquiry-unviewed';
                link.dataset.notificationSource = source;
                link.dataset.notificationId = String(notificationId || '');
                dot.className = 'notification-item__dot';
                copy.className = 'notification-item__copy';
                if (source === 'user_notification') {
                    name.textContent = String(item.title || 'Notification');
                    details.textContent = String(item.message || '');
                    bindUserNotificationLink(link, source, notificationId);
                } else if (source === 'walk_in_unassigned') {
                    name.textContent = String(item.client_name || 'Walk-in inquiry');
                    details.textContent = String(item.message || 'Walk-in inquiry needs Engineer confirmation.');
                } else {
                    name.textContent = String(item.client_name || 'Client inquiry');
                    details.textContent = String(item.service_category || 'Service request') + ' - New inquiry';
                }
                time.className = 'notification-item__time';
                time.textContent = formatRelativeTime(item.created_at);
                copy.append(name, details);
                link.append(dot, copy, time);
                list.appendChild(link);
            });
        };

        const applyNotificationState = function (data) {
            const unreadCount = Math.max(0, Number.parseInt(data.unread_count || '0', 10));
            if (badge) {
                badge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
                badge.hidden = unreadCount === 0;
            }
            if (countLabel) {
                countLabel.textContent = unreadCount + ' unread';
            }
            renderNotificationList(data.items);
        };

        const openInquiry = function (inquiryId) {
            window.location.assign(inquiryUrl(inquiryId));
        };

        const markInquiryCardAsRead = function (inquiryId) {
            const normalizedId = String(inquiryId || '');
            const card = Array.from(document.querySelectorAll('[data-inquiry-card-id]')).find(function (item) {
                return item.dataset.inquiryCardId === normalizedId;
            });

            if (!card) return;

            card.classList.remove('is-unviewed');
            card.classList.add('is-viewed');
            card.querySelector('[data-inquiry-unread-indicator]')?.remove();
        };

        const showPollingToast = function (data) {
            if (typeof window.showToast !== 'function') return;

            const newItems = Array.isArray(data.new_items) ? data.new_items : [];
            const activeInspection = document.querySelector('.inquiry-modal:not([hidden])[data-inspection-id]:has([data-inquiry-panel="inspection"].is-active:not([hidden]))');
            const activeInspectionId = Number.parseInt(activeInspection?.dataset.inspectionId || '0', 10);
            const newCostingItems = (Array.isArray(data.new_costing_items) ? data.new_costing_items : []).filter(function (item) {
                return activeInspectionId <= 0 || Number.parseInt(item.reference_id || '0', 10) !== activeInspectionId;
            });
            const acceptedQuotes = Array.isArray(data.new_accepted_quotations) ? data.new_accepted_quotations : [];
            if (acceptedQuotes.length && (newItems.length || newCostingItems.length)) {
                window.showToast('New updates received. View notifications.', 'info', { action: 'admin-open-notifications' });
                return;
            }
            if (acceptedQuotes.length === 1) {
                const quote = acceptedQuotes[0];
                const quotationId = Number.parseInt(quote.reference_id || '0', 10);
                if (quotationId > 0) {
                    window.showToast(String(quote.client_name || 'Client') + ' accepted the quotation.', 'success', {
                        action: 'admin-open-quotation:' + quotationId,
                    });
                }
                return;
            }
            if (acceptedQuotes.length > 1) {
                window.showToast(acceptedQuotes.length + ' quotations accepted. View notifications.', 'success', { action: 'admin-open-notifications' });
                return;
            }
            if (newCostingItems.length && newItems.length) {
                window.showToast('New inquiry and inspection costing received. Check notifications.', 'info', { action: 'admin-open-notifications' });
                return;
            }
            if (newCostingItems.length === 1) {
                const item = newCostingItems[0];
                const notificationId = Number.parseInt(item.id || '0', 10);
                const targetUrl = String(item.target_url || '');
                window.showToast(String(item.message || 'New inspection costing submitted.'), 'info', {
                    onClick: notificationId > 0 && targetUrl !== '' ? function () {
                        markUserNotificationRead(notificationId, targetUrl);
                    } : null,
                    action: notificationId > 0 && targetUrl !== '' ? '' : 'admin-open-notifications',
                });
                return;
            }
            if (newCostingItems.length > 1) {
                window.showToast(newCostingItems.length + ' new inspection costings submitted.', 'info', { action: 'admin-open-notifications' });
                return;
            }
            if (data.show_unread_summary) {
                const count = Number.parseInt(data.inquiry_unread_count || '0', 10);
                window.showToast('You have ' + count + ' unread ' + (count === 1 ? 'inquiry' : 'inquiries') + '. View notifications.', 'success', {
                    action: 'admin-open-notifications',
                });
                return;
            }

            if (newItems.length === 1) {
                const item = newItems[0];
                window.showToast('New inquiry received from ' + String(item.client_name || 'a client') + '.', 'success', {
                    onClick: function () { openInquiry(item.id); },
                });
            } else if (newItems.length > 1) {
                window.showToast(newItems.length + ' new inquiries received.', 'success');
            }
        };

        const pollNotifications = function () {
            if (!endpoint || pollInProgress || document.hidden) return;
            pollInProgress = true;

            fetch(endpoint, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            })
                .then(function (response) {
                    if (!response.ok) throw new Error('Notification check failed.');
                    return response.json();
                })
                .then(function (data) {
                    if (!data.success) return;
                    applyNotificationState(data);
                    showPollingToast(data);
                    document.dispatchEvent(new CustomEvent('edge:admin-inquiry-notifications-updated', {
                        detail: data,
                    }));
                })
                .catch(function () {
                    // Susubok ulit sa next poll kapag may temporary error.
                })
                .finally(function () {
                    pollInProgress = false;
                });
        };

        const markInquiryRead = function (inquiryId) {
            const normalizedId = Number.parseInt(inquiryId || '0', 10);
            if (!endpoint || !csrfToken || normalizedId <= 0 || pendingReads.has(normalizedId)) return;
            pendingReads.add(normalizedId);

            return fetch(endpoint, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ inquiry_id: normalizedId, csrf_token: csrfToken }),
            })
                .then(function (response) {
                    if (!response.ok) throw new Error('Unable to mark inquiry as read.');
                    return response.json();
                })
                .then(function (data) {
                    if (data.success) {
                        markInquiryCardAsRead(normalizedId);
                        applyNotificationState(data);
                    }
                })
                .catch(function () {
                    // Mananatiling unread kapag hindi naisave sa server.
                })
                .finally(function () {
                    pendingReads.delete(normalizedId);
                });
        };

        const markUserNotificationRead = function (notificationId, targetUrl) {
            const normalizedId = Number.parseInt(notificationId || '0', 10);
            const pendingKey = 'user_notification:' + normalizedId;
            if (!endpoint || !csrfToken || normalizedId <= 0 || pendingReads.has(pendingKey)) return;
            pendingReads.add(pendingKey);

            fetch(endpoint, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    source: 'user_notification',
                    notification_id: normalizedId,
                    csrf_token: csrfToken,
                }),
            })
                .then(function (response) {
                    if (!response.ok) throw new Error('Unable to mark notification as read.');
                    return response.json();
                })
                .then(function (data) {
                    if (data.success) {
                        applyNotificationState(data);
                    }
                })
                .catch(function () {
                    // Magbubukas pa rin ang inquiry kahit hindi agad naisave ang read state.
                })
                .finally(function () {
                    pendingReads.delete(pendingKey);
                    const notificationToggle = document.getElementById('topbarNotificationToggle');
                    const notificationDropdown = document.getElementById('topbarNotificationDropdown');
                    notificationToggle?.setAttribute('aria-expanded', 'false');
                    if (notificationDropdown) {
                        notificationDropdown.hidden = true;
                    }

                    let openedInCurrentPage = false;
                    try {
                        const target = new URL(targetUrl, window.location.origin);
                        const current = new URL(window.location.href);
                        const modalId = target.searchParams.get('open') || '';
                        const tab = target.searchParams.get('tab') || 'client';

                        if (target.pathname === current.pathname && modalId !== ''
                            && typeof window.edgeOpenInquiryModalAtTab === 'function') {
                            openedInCurrentPage = window.edgeOpenInquiryModalAtTab(modalId, tab) === true;
                        }
                    } catch (error) {
                        openedInCurrentPage = false;
                    }

                    if (!openedInCurrentPage) {
                        window.location.assign(targetUrl);
                    }
                });
        };

        list?.querySelectorAll('[data-notification-source="user_notification"]').forEach(function (link) {
            bindUserNotificationLink(
                link,
                String(link.dataset.notificationSource || ''),
                Number.parseInt(link.dataset.notificationId || '0', 10)
            );
        });

        document.addEventListener('edge:inquiry-opened', function (event) {
            markInquiryRead(event.detail?.inquiryId);
        });
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) pollNotifications();
        });

        const openedInquiry = document.querySelector('.inquiry-modal--page:not([hidden])[data-inquiry-id]');
        const initialRead = openedInquiry ? markInquiryRead(openedInquiry.dataset.inquiryId) : null;
        if (initialRead) {
            initialRead.finally(pollNotifications);
        } else {
            pollNotifications();
        }
        window.setInterval(pollNotifications, 12000);
    }

});
