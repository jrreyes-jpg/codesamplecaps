(function () {
    var escapeHtml = function (value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    };

    var readQrGalleryMap = function () {
        var dataNode = document.getElementById('assetQrGalleryData');
        if (!dataNode) {
            return {};
        }

        try {
            return JSON.parse(dataNode.textContent || '{}');
        } catch (error) {
            return {};
        }
    };

    var setupAssetFilters = function () {
        var filterTabs = Array.from(document.querySelectorAll('.asset-filter-tab'));
        var assetRows = Array.from(document.querySelectorAll('.asset-table-row'));
        var filterEmptyRow = document.querySelector('.asset-filter-empty');
        var searchInput = document.querySelector('[data-asset-search]');
        var searchControls = searchInput?.closest('[data-shared-list-controls]');
        var pagination = document.querySelector('[data-asset-pagination]');
        var activeFilter = 'all';
        var activePage = 1;
        var pageSize = 8;

        if (assetRows.length === 0) {
            return;
        }

        var applyAssetFilter = function () {
            var query = String(searchInput?.value || '').trim().toLowerCase();
            var matchingRows = assetRows.filter(function (row) {
                var rowStatuses = (row.getAttribute('data-asset-status') || '').split(/\s+/).filter(Boolean);
                var searchText = row.getAttribute('data-asset-search-text') || '';
                return (activeFilter === 'all' || rowStatuses.indexOf(activeFilter) !== -1) && (query === '' || searchText.indexOf(query) !== -1);
            });
            var totalPages = Math.max(1, Math.ceil(matchingRows.length / pageSize));
            activePage = Math.min(activePage, totalPages);

            assetRows.forEach(function (row) {
                row.hidden = true;
            });
            matchingRows.slice((activePage - 1) * pageSize, activePage * pageSize).forEach(function (row) { row.hidden = false; });

            if (filterEmptyRow) {
                filterEmptyRow.hidden = matchingRows.length !== 0;
            }
            if (pagination) {
                pagination.innerHTML = '';
                if (totalPages > 1) {
                    for (var page = 1; page <= totalPages; page += 1) {
                        var button = document.createElement('button');
                        button.type = 'button';
                        button.textContent = String(page);
                        button.className = 'asset-pagination__button' + (page === activePage ? ' is-active' : '');
                        button.dataset.page = String(page);
                        pagination.appendChild(button);
                    }
                }
            }
        };

        filterTabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                filterTabs.forEach(function (button) {
                    button.classList.remove('is-active');
                });
                tab.classList.add('is-active');
                activeFilter = tab.getAttribute('data-filter') || 'all';
                activePage = 1;
                applyAssetFilter();
            });
        });

        var handleSearchChange = function () {
            activePage = 1;
            applyAssetFilter();
        };
        if (searchControls) {
            searchControls.addEventListener('shared:list-controls-change', handleSearchChange);
        } else {
            searchInput?.addEventListener('input', handleSearchChange);
        }
        pagination?.addEventListener('click', function (event) {
            var button = event.target.closest('[data-page]');
            if (!button) return;
            activePage = Number(button.dataset.page || 1);
            applyAssetFilter();
        });
        applyAssetFilter();
    };

    var setupAddAssetModal = function () {
        var modal = document.querySelector('[data-add-asset-modal]');
        var opener = document.querySelector('[data-add-asset-open]');
        var menu = document.querySelector('[data-asset-add-menu]');
        var options = document.querySelector('[data-asset-add-options]');
        var entryType = modal?.querySelector('#asset_entry_type');
        if (!modal || !opener || !entryType) return;
        var previousFocus = null;
        var closeModal = function () {
            modal.hidden = true;
            document.body.classList.remove('asset-modal-open');
            modal.dispatchEvent(new Event('asset:add-closed'));
            previousFocus?.focus();
        };
        window.SharedAddEntryMenu?.init(menu, opener, options, function (choice) {
            entryType.value = choice === 'existing' ? 'existing' : 'new';
            entryType.dispatchEvent(new Event('change', { bubbles: true }));
            var title = modal.querySelector('#addAssetModalTitle');
            if (title) title.textContent = choice === 'existing' ? 'Add Existing Asset' : 'Add New Asset';
            previousFocus = opener;
            modal.hidden = false;
            document.body.classList.add('asset-modal-open');
            modal.querySelector('#asset_name')?.focus();
            modal.dispatchEvent(new Event('asset:add-opened'));
        });
        modal.querySelectorAll('[data-add-asset-close]').forEach(function (button) { button.addEventListener('click', closeModal); });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) closeModal();
        });
        modal.querySelector('.asset-create-modal__panel')?.addEventListener('click', function (event) { event.stopPropagation(); });
    };

    var setupAddAssetForm = function () {
        var form = document.getElementById('addAssetForm');
        if (!form) return;

        var nameField = form.querySelector('#asset_name');
        var categoryField = form.querySelector('#asset_category');
        var brandField = form.querySelector('#asset_type');
        var quantityField = form.querySelector('#quantity');
        var entryTypeField = form.querySelector('#asset_entry_type');
        var quantityGroup = quantityField?.closest('[data-asset-field]');
        var submitButton = form.querySelector('[data-add-asset-submit]');
        var modal = form.closest('[data-add-asset-modal]');
        var draftScope = modal?.getAttribute('data-draft-scope') || '';
        var draftKey = draftScope ? 'edge:admin:add-asset-draft:' + draftScope : '';
        var draftOptions = { storage: 'session' };
        var submitting = false;
        var validationTiming = window.EdgeValidationTiming;
        validationTiming?.trackEdits(form);

        var clearDraft = function () {
            window.SharedFormDraft?.remove(draftKey, draftOptions);
        };

        var saveDraft = function () {
            if (!draftKey || !modal || modal.hidden) return;
            var values = {
                name: nameField?.value || '',
                category: categoryField?.value || '',
                quantity: entryTypeField?.value === 'existing' ? (quantityField?.value || '') : '',
                brand: brandField?.value || ''
            };
            if (!Object.values(values).some(function (value) { return String(value).trim() !== ''; })) {
                clearDraft();
                return;
            }
            window.SharedFormDraft?.save(draftKey, {
                saved_at: Date.now(),
                entry_type: entryTypeField?.value === 'existing' ? 'existing' : 'new',
                values: values,
                invalid: {
                    name: nameField?.classList.contains('is-invalid') || false,
                    category: categoryField?.classList.contains('is-invalid') || false,
                    quantity: quantityField?.classList.contains('is-invalid') || false
                }
            }, draftOptions);
        };

        var showError = function (field, message) {
            var group = field?.closest('[data-asset-field]');
            var error = group?.querySelector('.asset-field-error');
            field?.classList.toggle('is-invalid', message !== '');
            field?.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
            if (error) error.textContent = message;
            return message === '';
        };

        var validateName = function () {
            var value = String(nameField?.value || '').trim().replace(/\s+/g, ' ');
            if (nameField) nameField.value = value;
            if (value === '') return showError(nameField, 'Asset name is required.');
            if (value.length > 255) return showError(nameField, 'Asset name is too long.');

            var hasLetter = false;
            try {
                hasLetter = new RegExp('\\p{L}', 'u').test(value);
            } catch (error) {
                hasLetter = /[A-Za-z]/.test(value);
            }
            return showError(nameField, hasLetter ? '' : 'Enter a valid asset name.');
        };

        var validateQuantity = function () {
            if (entryTypeField?.value !== 'existing') return showError(quantityField, '');
            var value = String(quantityField?.value || '').trim();
            if (!/^\d+$/.test(value)) {
                return showError(quantityField, 'Enter a whole number from 1 to 100.');
            }
            var quantity = Number(value);
            return showError(quantityField, quantity >= 1 && quantity <= 100 ? '' : 'Quantity must be from 1 to 100.');
        };

        var validateCategory = function () {
            return showError(categoryField, categoryField?.value ? '' : 'Select category.');
        };

        var updateEntryType = function () {
            var isExisting = entryTypeField?.value === 'existing';
            if (quantityGroup) quantityGroup.hidden = !isExisting;
            if (quantityField) {
                quantityField.disabled = !isExisting;
                quantityField.required = isExisting;
                if (!isExisting) {
                    quantityField.value = '';
                    showError(quantityField, '');
                }
            }
        };
        entryTypeField?.addEventListener('change', updateEntryType);
        updateEntryType();

        [[nameField, validateName], [categoryField, validateCategory], [quantityField, validateQuantity]].forEach(function (item) {
            item[0]?.addEventListener('blur', function () {
                if (modal?.hidden) return;
                if (validationTiming?.shouldValidateOnBlur(item[0])) item[1]();
                saveDraft();
            });
        });
        [nameField, categoryField, quantityField, brandField].forEach(function (field) {
            field?.addEventListener('input', function () {
                if (field.classList.contains('is-invalid')) {
                    if (field === nameField) validateName();
                    else if (field === categoryField) validateCategory();
                    else if (field === quantityField) validateQuantity();
                }
                saveDraft();
            });
        });
        categoryField?.addEventListener('change', function () {
            if (categoryField.classList.contains('is-invalid')) validateCategory();
            saveDraft();
        });
        modal?.addEventListener('asset:add-opened', saveDraft);
        modal?.addEventListener('asset:add-closed', function () {
            validationTiming?.resetFormFeedback(form);
            [nameField, categoryField, quantityField].forEach(function (field) { showError(field, ''); });
            clearDraft();
        });
        window.addEventListener('edge:logout-complete', clearDraft);

        form.addEventListener('submit', function (event) {
            if (submitting) {
                event.preventDefault();
                return;
            }

            var nameValid = validateName();
            var categoryValid = validateCategory();
            var quantityValid = validateQuantity();
            saveDraft();
            if (!nameValid || !categoryValid || !quantityValid) {
                event.preventDefault();
                form.querySelector('.is-invalid')?.focus();
                return;
            }

            submitting = true;
            form.setAttribute('aria-busy', 'true');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.classList.add('is-loading');
                submitButton.textContent = 'Saving Asset...';
            }
        });

        var navigation = window.performance?.getEntriesByType?.('navigation')?.[0];
        var createResult = modal?.getAttribute('data-create-result') || '';
        if (createResult === 'success') {
            clearDraft();
        } else if (createResult === 'failed' || navigation?.type === 'reload') {
            var draft = window.SharedFormDraft?.read(draftKey, draftOptions);
            if (draft && draft.values && typeof draft.values === 'object' && modal) {
                if (nameField) nameField.value = typeof draft.values.name === 'string' ? draft.values.name : '';
                if (categoryField) categoryField.value = typeof draft.values.category === 'string' ? draft.values.category : '';
                if (brandField) brandField.value = typeof draft.values.brand === 'string' ? draft.values.brand : '';
                if (entryTypeField) entryTypeField.value = draft.entry_type === 'existing' ? 'existing' : 'new';
                updateEntryType();
                if (quantityField && entryTypeField?.value === 'existing') quantityField.value = typeof draft.values.quantity === 'string' ? draft.values.quantity : '';
                var invalid = draft.invalid || {};
                if (invalid.name) validateName();
                if (invalid.category) validateCategory();
                if (invalid.quantity) validateQuantity();
                var title = modal.querySelector('#addAssetModalTitle');
                if (title) title.textContent = entryTypeField?.value === 'existing' ? 'Add Existing Asset' : 'Add New Asset';
                modal.hidden = false;
                document.body.classList.add('asset-modal-open');
            }
        } else {
            clearDraft();
        }
    };

    var setupAssetDetailsModal = function () {
        var modal = document.querySelector('[data-asset-details-modal]');
        if (!modal) return;
        var previousFocus = null;

        var setText = function (selector, value, fallback) {
            var target = modal.querySelector(selector);
            if (target) target.textContent = String(value || fallback);
        };
        var closeModal = function () {
            modal.hidden = true;
            document.body.classList.remove('asset-modal-open');
            previousFocus?.focus();
        };

        document.querySelectorAll('[data-asset-details-open]').forEach(function (button) {
            button.addEventListener('click', function () {
                previousFocus = button;
                setText('[data-asset-details-name]', button.dataset.assetName, 'Asset Details');
                setText('[data-asset-details-code]', button.dataset.assetCode, 'Not set');
                setText('[data-asset-details-category]', button.dataset.assetCategory, 'Uncategorized');
                setText('[data-asset-details-date-added]', button.dataset.assetDateAdded, 'Not available');
                setText('[data-asset-details-type]', button.dataset.assetType, 'Not provided');
                setText('[data-asset-details-description]', button.dataset.assetDescription, 'Not provided');
                setText('[data-asset-details-unit-codes]', button.dataset.assetUnitCodes, 'None');
                var typeField = modal.querySelector('[data-asset-details-type-field]');
                var descriptionField = modal.querySelector('[data-asset-details-description-field]');
                if (typeField) typeField.hidden = !String(button.dataset.assetType || '').trim();
                if (descriptionField) descriptionField.hidden = !String(button.dataset.assetDescription || '').trim();
                var qrLink = modal.querySelector('[data-asset-details-qr]');
                if (qrLink) {
                    qrLink.href = button.dataset.assetQrUrl || '#';
                    qrLink.hidden = button.dataset.assetHasUnits !== '1';
                }
                modal.hidden = false;
                document.body.classList.add('asset-modal-open');
                modal.querySelector('[data-asset-details-close]')?.focus();
            });
        });

        modal.querySelectorAll('[data-asset-details-close]').forEach(function (button) {
            button.addEventListener('click', closeModal);
        });
        modal.querySelector('.asset-create-modal__panel')?.addEventListener('click', function (event) {
            event.stopPropagation();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) closeModal();
        });
    };

    var setupAssetStockModal = function () {
        var modal = document.querySelector('[data-asset-stock-modal]');
        var form = modal?.querySelector('[data-asset-stock-form]');
        if (!modal || !form) return;

        var title = modal.querySelector('[data-asset-stock-title]');
        var assetName = modal.querySelector('[data-asset-stock-name]');
        var actionInput = modal.querySelector('[data-asset-stock-action]');
        var inventoryInput = modal.querySelector('[data-asset-stock-inventory-id]');
        var quantityInput = modal.querySelector('[data-asset-stock-quantity]');
        var currentUnits = modal.querySelector('[data-asset-stock-current]');
        var availableUnits = modal.querySelector('[data-asset-stock-available]');
        var note = modal.querySelector('[data-asset-stock-note]');
        var submitButton = modal.querySelector('[data-asset-stock-submit]');
        var closeControls = Array.from(modal.querySelectorAll('[data-asset-stock-close]'));
        var previousFocus = null;
        var submitting = false;

        var closeModal = function () {
            if (submitting) return;
            modal.hidden = true;
            document.body.classList.remove('asset-modal-open');
            previousFocus?.focus();
        };

        document.querySelectorAll('[data-asset-stock-open]').forEach(function (button) {
            button.addEventListener('click', function () {
                var action = button.getAttribute('data-stock-action') || '';
                var isStockOut = action === 'stock_out_asset';
                previousFocus = button;
                actionInput.value = action;
                inventoryInput.value = button.getAttribute('data-inventory-id') || '';
                quantityInput.value = '1';
                quantityInput.max = isStockOut ? (button.getAttribute('data-available-units') || '1') : '';
                title.textContent = isStockOut ? 'Stock Out Asset' : 'Stock In Asset';
                assetName.textContent = button.getAttribute('data-asset-name') || 'Asset';
                currentUnits.textContent = button.getAttribute('data-current-units') || '0';
                availableUnits.textContent = button.getAttribute('data-available-units') || '0';
                note.textContent = isStockOut
                    ? 'Stock Out uses available units only. In-use, maintenance, and lost units stay protected.'
                    : 'New physical unit records and QR values will use the existing asset rules.';
                submitButton.textContent = isStockOut ? 'Confirm Stock Out' : 'Confirm Stock In';
                submitButton.classList.toggle('btn-danger', isStockOut);
                submitButton.classList.toggle('btn-primary', !isStockOut);
                modal.hidden = false;
                document.body.classList.add('asset-modal-open');
                quantityInput.focus();
            });
        });

        closeControls.forEach(function (control) { control.addEventListener('click', closeModal); });
        modal.querySelector('.asset-stock-modal__panel')?.addEventListener('click', function (event) { event.stopPropagation(); });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) closeModal();
        });
        form.addEventListener('submit', function (event) {
            if (submitting) {
                event.preventDefault();
                return;
            }
            submitting = true;
            modal.setAttribute('aria-busy', 'true');
            closeControls.forEach(function (control) { control.disabled = true; });
            submitButton.disabled = true;
            submitButton.textContent = actionInput.value === 'stock_out_asset' ? 'Saving Stock Out...' : 'Saving Stock In...';
        });
    };

    var setupAssetActions = function () {
        document.querySelectorAll('.asset-inline-form[data-confirm-message]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (!window.confirm(form.getAttribute('data-confirm-message') || 'Continue?')) {
                    event.preventDefault();
                }
            });
        });

        document.querySelectorAll('.asset-action-form').forEach(function (form) {
            var actionInput = form.querySelector('.asset-action-input');
            var actionSelect = form.querySelector('.asset-action-select');

            if (!actionInput || !actionSelect) {
                return;
            }

            form.addEventListener('submit', function (event) {
                actionInput.value = actionSelect.value;

                if (actionSelect.value === 'mark_asset_lost') {
                    var lostMessage = form.getAttribute('data-confirm-lost') || 'Mark the selected quantity as lost?';
                    if (!window.confirm(lostMessage)) {
                        event.preventDefault();
                    }
                }
            });
        });

        document.querySelectorAll('.asset-recovery-form').forEach(function (form) {
            var actionInput = form.querySelector('.asset-recovery-action-input');
            var actionSelect = form.querySelector('.asset-recovery-select');
            var quantityInput = form.querySelector('.asset-action-qty');

            if (!actionInput || !actionSelect || !quantityInput) {
                return;
            }

            var syncRecoveryQuantity = function () {
                var selectedOption = actionSelect.options[actionSelect.selectedIndex];
                var maxQuantity = Number(selectedOption?.getAttribute('data-max-qty') || '1');
                quantityInput.max = String(Math.max(1, maxQuantity));
                if (Number(quantityInput.value) > maxQuantity) {
                    quantityInput.value = String(Math.max(1, maxQuantity));
                }
            };

            actionSelect.addEventListener('change', syncRecoveryQuantity);
            syncRecoveryQuantity();

            form.addEventListener('submit', function () {
                actionInput.value = actionSelect.value;
            });
        });
    };

    var setupDistributionBars = function () {
        document.querySelectorAll('[data-segment-width]').forEach(function (segment) {
            var width = Number(segment.getAttribute('data-segment-width') || 0);
            segment.style.width = Math.max(0, Math.min(100, width)) + '%';
        });
    };

    var setupQrModal = function () {
        var qrGalleryMap = readQrGalleryMap();
        var modal = document.getElementById('qrModal');
        var modalContent = document.getElementById('qrModalContent');

        if (!modal || !modalContent) {
            return;
        }

        var closeAssetQrModal = function () {
            modal.hidden = true;
            modal.classList.remove('is-open');
        };

        var showAssetQrGallery = function (assetId) {
            var galleryItems = qrGalleryMap[String(assetId)] || qrGalleryMap[assetId] || [];

            if (galleryItems.length === 0) {
                modalContent.innerHTML = '<p class="asset-qr-feedback">QR preview is currently unavailable. Please try again later.</p>';
            } else {
                modalContent.innerHTML = galleryItems.map(function (item, index) {
                    var safeLabel = escapeHtml(item.label || 'Asset QR');
                    var safeScanValue = escapeHtml(item.scan_value || '');
                    var safeSrc = String(item.src || '').replace(/"/g, '&quot;');

                    return [
                        '<article class="asset-preview-card">',
                        '<span class="asset-preview-card__count">#' + (index + 1) + '</span>',
                        safeSrc
                            ? '<img class="asset-preview-image" src="' + safeSrc + '" alt="' + safeLabel + '">'
                            : '<p class="asset-qr-feedback">QR preview is currently unavailable. Please try again later.</p>',
                        '<strong>' + safeLabel + '</strong>',
                        '<small class="asset-qr-modal__scan">' + safeScanValue + '</small>',
                        '</article>',
                    ].join('');
                }).join('');
            }

            modal.hidden = false;
            modal.classList.add('is-open');
        };

        document.querySelectorAll('[data-asset-qr-preview]').forEach(function (button) {
            button.addEventListener('click', function () {
                showAssetQrGallery(button.getAttribute('data-asset-qr-preview'));
            });
        });

        document.querySelectorAll('[data-asset-qr-close]').forEach(function (button) {
            button.addEventListener('click', closeAssetQrModal);
        });

        modal.addEventListener('click', closeAssetQrModal);
        modal.querySelector('.asset-qr-modal__panel')?.addEventListener('click', function (event) {
            event.stopPropagation();
        });
    };

    var setupPrintQrPage = function () {
        document.querySelectorAll('[data-print-asset-qrs]').forEach(function (button) {
            button.addEventListener('click', function () {
                window.print();
            });
        });
    };

    document.addEventListener('DOMContentLoaded', function () {
        setupAddAssetForm();
        setupAddAssetModal();
        setupAssetDetailsModal();
        setupAssetStockModal();
        setupAssetFilters();
        setupAssetActions();
        setupDistributionBars();
        setupQrModal();
        setupPrintQrPage();
    });
})();
