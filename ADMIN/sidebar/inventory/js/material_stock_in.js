(function () {
    'use strict';

    const form = document.querySelector('[data-stock-in-form]');
    const modal = document.querySelector('[data-stock-in-confirm-modal]');
    const rowsContainer = form?.querySelector('[data-stock-in-rows]');
    const rowTemplate = form?.querySelector('[data-stock-in-row-template]');
    const addButton = form?.querySelector('[data-stock-in-add]');
    const formSubmitButton = form?.querySelector('[data-stock-in-submit]');
    const clearButton = form?.querySelector('[data-stock-in-clear]');
    const closeButton = modal?.querySelector('[data-stock-in-confirm-close]');
    const submitButton = modal?.querySelector('[data-stock-in-confirm-submit]');
    const clearModal = document.querySelector('[data-stock-in-clear-modal]');
    const clearCloseButton = clearModal?.querySelector('[data-stock-in-clear-close]');
    const clearConfirmButton = clearModal?.querySelector('[data-stock-in-clear-confirm]');
    const detailsModal = document.querySelector('[data-delivery-details-modal]');
    const detailsCloseButton = detailsModal?.querySelector('[data-delivery-details-close]');
    const detailsContent = detailsModal?.querySelector('[data-delivery-details-content]');
    const detailsTitle = detailsModal?.querySelector('[data-delivery-details-title]');
    const actionModal = document.querySelector('[data-delivery-action-modal]');
    const actionModalTitle = actionModal?.querySelector('[data-delivery-action-title]');
    const actionModalMessage = actionModal?.querySelector('[data-delivery-action-message]');
    const actionModalClose = actionModal?.querySelector('[data-delivery-action-close]');
    const actionModalConfirm = actionModal?.querySelector('[data-delivery-action-confirm]');
    const draftStatus = form?.querySelector('[data-stock-in-draft-status]');
    const maximumRows = 50;
    const draftStorageKey = 'admin_material_delivery_draft:' + (form?.dataset.draftScope || 'guest');
    let confirmed = false;
    let submitAttempted = false;
    let allowPageLeave = false;
    let receiptValidator = null;
    let pendingDeliveryActionForm = null;
    let pendingDeliveryActionCallback = null;

    if (!form || !modal || !rowsContainer || !rowTemplate || !addButton || !formSubmitButton || !clearButton || !closeButton || !submitButton || !clearModal || !clearCloseButton || !clearConfirmButton || !detailsModal || !detailsCloseButton || !detailsContent || !detailsTitle || !actionModal || !actionModalTitle || !actionModalMessage || !actionModalClose || !actionModalConfirm) return;

    const modalController = window.SharedModalController?.create({
        modal: modal,
        onOpen: function () { document.body.classList.add('material-create-modal-open'); },
        onClose: function () { document.body.classList.remove('material-create-modal-open'); },
    });
    const clearModalController = window.SharedModalController?.create({
        modal: clearModal,
        onOpen: function () { document.body.classList.add('material-create-modal-open'); },
        onClose: function () { document.body.classList.remove('material-create-modal-open'); },
    });
    const detailsModalController = window.SharedModalController?.create({
        modal: detailsModal,
        onOpen: function () { document.body.classList.add('material-create-modal-open'); },
        onClose: function () {
            document.body.classList.remove('material-create-modal-open');
            detailsTitle.textContent = 'Receipt Details';
            detailsModal.querySelector('.material-delivery-details-modal__panel')?.classList.remove('is-editing');
            detailsContent.replaceChildren();
        },
    });
    const actionModalController = window.SharedModalController?.create({
        modal: actionModal,
        onOpen: function () { document.body.classList.add('material-create-modal-open'); },
        onClose: function () {
            document.body.classList.remove('material-create-modal-open');
            pendingDeliveryActionForm = null;
            pendingDeliveryActionCallback = null;
        },
    });

    function shouldShowValidation(field) {
        return submitAttempted || window.EdgeValidationTiming.shouldShow(field);
    }

    function hasValue(field) {
        return String(field?.value || '').trim() !== '';
    }

    function bindStaticValidation() {
        receiptValidator = window.EdgeDeliveryReceiptValidation?.create({
            form: form,
            endpoint: '/codesamplecaps/ADMIN/sidebar/inventory/php/check_delivery_receipt.php',
            submitAttempted: function () { return submitAttempted; },
            onChange: updateSubmitState,
        });
    }

    function bindRowValidation(row) {
        const select = row.querySelector('[data-stock-in-material]');
        const materialInput = row.querySelector('[data-material-combobox-input]');
        const quantity = row.querySelector('[data-stock-in-quantity]');
        window.EdgeValidationTiming.bind(quantity, updateSubmitState);
        if (materialInput && materialInput.dataset.validationTimingBound !== 'true') {
            materialInput.dataset.validationTimingBound = 'true';
            materialInput.addEventListener('blur', function () {
                window.EdgeValidationTiming.mark(select);
                updateSubmitState();
            });
        }
    }

    function hasEnteredDetails() {
        const rows = Array.from(rowsContainer.querySelectorAll('[data-stock-in-row]'));
        return form.elements.receipt_no.value.trim() !== ''
            || form.elements.supplier_name.value.trim() !== ''
            || form.elements.remarks.value.trim() !== ''
            || rows.length > 1
            || rows.some(function (row) {
                return row.querySelector('[data-stock-in-material]')?.value !== ''
                    || row.querySelector('[data-stock-in-quantity]')?.value.trim() !== '';
            });
    }

    function validateStaticFields() {
        receiptValidator?.validate();
    }

    function validateRows() {
        const rows = Array.from(rowsContainer.querySelectorAll('[data-stock-in-row]'));
        const counts = new Map();
        rows.forEach(function (row) {
            const select = row.querySelector('[data-stock-in-material]');
            if (select?.value) counts.set(select.value, (counts.get(select.value) || 0) + 1);
        });

        rows.forEach(function (row) {
            const select = row.querySelector('[data-stock-in-material]');
            const quantity = row.querySelector('[data-stock-in-quantity]');
            const quantityControl = row.querySelector('.material-quantity-control');
            const option = select?.options[select.selectedIndex];
            const pendingMaterial = option?.dataset.pendingVerification === 'true';
            const wholeNumber = option?.dataset.wholeNumber === 'true';
            const quantityValue = Number(quantity?.value || 0);
            const materialError = !select?.value
                ? 'Select a material.'
                : (pendingMaterial
                    ? 'This material is pending Clerk verification.'
                    : (counts.get(select.value) > 1 ? 'Do not add the same material twice.' : ''));
            select?.setCustomValidity(materialError);
            const materialErrorBox = row.querySelector('[data-stock-in-material-error]');
            const materialInput = row.querySelector('[data-material-combobox-input]');
            const showMaterialState = shouldShowValidation(select);
            const showMaterialError = showMaterialState && materialError !== '';
            const showMaterialValid = showMaterialState && materialError === '' && Boolean(select?.value);
            materialInput?.classList.toggle('shared-field-invalid', showMaterialError);
            materialInput?.classList.toggle('shared-field-valid', showMaterialValid);
            if (materialInput) materialInput.setAttribute('aria-invalid', showMaterialError ? 'true' : 'false');
            if (materialErrorBox) {
                materialErrorBox.textContent = showMaterialError ? materialError : '';
                materialErrorBox.hidden = !showMaterialError;
            }
            let quantityError = '';
            if (quantity) {
                if (quantity.value === '' && !quantity.validity.badInput) {
                    quantityError = 'Enter the expected quantity.';
                } else if (quantity.validity.badInput || !Number.isFinite(quantityValue) || quantityValue <= 0) {
                    quantityError = 'Enter a valid quantity greater than zero.';
                } else if (quantityValue > Number(quantity.max)) {
                    quantityError = 'Quantity is above the allowed limit.';
                } else if (wholeNumber && !Number.isInteger(quantityValue)) {
                    quantityError = 'Use a whole number for ' + (option?.dataset.materialUnit || 'this unit') + '.';
                } else if (!wholeNumber && quantity.validity.stepMismatch) {
                    quantityError = 'Use up to 2 decimal places.';
                }
            }
            quantity?.setCustomValidity(quantityError);
            const feedback = row.querySelector('[data-stock-limit-warning]');
            const showQuantityState = shouldShowValidation(quantity);
            const showQuantityError = showQuantityState && quantityError !== '';
            const showQuantityValid = showQuantityState && quantityError === '' && hasValue(quantity);
            if (feedback) {
                feedback.classList.toggle('is-error', showQuantityError);
                if (showQuantityError) feedback.textContent = quantityError;
            }
            quantity?.classList.remove('shared-field-invalid', 'shared-field-valid');
            quantityControl?.classList.toggle('shared-field-invalid', showQuantityError);
            quantityControl?.classList.toggle('shared-field-valid', showQuantityValid);
            if (quantity) quantity.setAttribute('aria-invalid', showQuantityError ? 'true' : 'false');
        });

        addButton.disabled = rows.length >= maximumRows;
        addButton.title = rows.length >= maximumRows ? 'Maximum of 50 materials reached.' : '';
        return rows;
    }

    function updateSubmitState() {
        validateStaticFields();
        validateRows();
        formSubmitButton.disabled = form.dataset.deliveryReady !== 'true';
        const hasDraft = hasEnteredDetails();
        clearButton.disabled = !hasDraft;
        clearButton.classList.toggle('btn-danger-soft', hasDraft);
    }

    function saveDraft() {
        const rows = Array.from(rowsContainer.querySelectorAll('[data-stock-in-row]')).map(function (row) {
            return {
                materialId: row.querySelector('[data-stock-in-material]')?.value || '',
                quantity: row.querySelector('[data-stock-in-quantity]')?.value || '',
            };
        });
        const draft = {
            receiptNo: form.elements.receipt_no.value,
            supplierName: form.elements.supplier_name.value,
            deliveryDate: form.elements.delivery_date.value,
            remarks: form.elements.remarks.value,
            rows: rows,
        };
        try {
            sessionStorage.setItem(draftStorageKey, JSON.stringify(draft));
        } catch (error) {
            // Tuloy pa rin ang form kapag bawal ang browser storage.
        }
    }

    function restoreDraft() {
        let draft;
        try {
            draft = JSON.parse(sessionStorage.getItem(draftStorageKey) || 'null');
        } catch (error) {
            sessionStorage.removeItem(draftStorageKey);
            return false;
        }
        if (!draft || !Array.isArray(draft.rows)) return false;

        form.elements.receipt_no.value = draft.receiptNo || '';
        form.elements.supplier_name.value = draft.supplierName || '';
        form.elements.delivery_date.value = draft.deliveryDate || form.elements.delivery_date.value;
        form.elements.remarks.value = draft.remarks || '';

        const wantedRows = Math.min(Math.max(draft.rows.length, 1), maximumRows);
        while (rowsContainer.querySelectorAll('[data-stock-in-row]').length < wantedRows) {
            rowsContainer.appendChild(rowTemplate.content.cloneNode(true));
        }
        while (rowsContainer.querySelectorAll('[data-stock-in-row]').length > wantedRows) {
            rowsContainer.lastElementChild?.remove();
        }

        rowsContainer.querySelectorAll('[data-stock-in-row]').forEach(function (row, index) {
            const savedRow = draft.rows[index] || {};
            window.EdgeMaterialSuggestions?.bind(row);
            const material = row.querySelector('[data-stock-in-material]');
            material.value = savedRow.materialId || '';
            material.dispatchEvent(new Event('change', { bubbles: true }));
            row.querySelector('[data-stock-in-quantity]').value = savedRow.quantity || '';
            updateRow(row);
        });
        return hasEnteredDetails();
    }

    function updateRow(row) {
        window.EdgeMaterialDeliveryRows?.updateRow(row);
    }

    function refreshRemoveButtons() {
        window.EdgeMaterialDeliveryRows?.refreshRemoveButtons(rowsContainer);
    }

    bindStaticValidation();
    if (restoreDraft() && draftStatus) {
        draftStatus.textContent = 'Draft restored.';
        draftStatus.hidden = false;
    }
    receiptValidator?.checkDuplicate(false);
    rowsContainer.querySelectorAll('[data-stock-in-row]').forEach(function (row) {
        bindRowValidation(row);
        updateRow(row);
    });
    refreshRemoveButtons();
    updateSubmitState();

    addButton.addEventListener('click', function () {
        if (rowsContainer.querySelectorAll('[data-stock-in-row]').length >= maximumRows) return;
        const fragment = rowTemplate.content.cloneNode(true);
        const row = fragment.querySelector('[data-stock-in-row]');
        rowsContainer.appendChild(fragment);
        window.EdgeMaterialSuggestions?.bind(row);
        bindRowValidation(row);
        updateRow(row);
        refreshRemoveButtons();
        updateSubmitState();
        saveDraft();
        row.querySelector('[data-stock-in-material]')?.focus();
    });

    rowsContainer.addEventListener('change', function (event) {
        if (!event.target.matches('[data-stock-in-material]')) return;
        window.EdgeValidationTiming.mark(event.target);
        updateRow(event.target.closest('[data-stock-in-row]'));
        updateSubmitState();
        saveDraft();
    });

    rowsContainer.addEventListener('click', function (event) {
        const removeButton = event.target.closest('[data-stock-in-row-remove]');
        if (!removeButton || removeButton.disabled) return;
        window.EdgeMaterialDeliveryRows?.removeRow({
            row: removeButton.closest('[data-stock-in-row]'),
            scope: rowsContainer,
            button: removeButton,
            confirmRemove: function (row, remove, button) {
                pendingDeliveryActionCallback = remove;
                actionModalTitle.textContent = 'Remove this material?';
                actionModalMessage.textContent = 'The entered material details will be removed.';
                actionModalConfirm.textContent = 'Remove Material';
                actionModalConfirm.classList.add('btn-danger');
                actionModalController?.open({ trigger: button, focus: actionModalClose });
            },
            afterRemove: function () {
                refreshRemoveButtons();
                updateSubmitState();
                saveDraft();
            },
        });
    });

    form.addEventListener('input', function (event) {
        const row = event.target.closest('[data-stock-in-row]');
        if (row) updateRow(row);
        updateSubmitState();
        saveDraft();
    });
    form.addEventListener('change', function () {
        updateSubmitState();
        saveDraft();
    });
    window.addEventListener('pageshow', updateSubmitState);

    function closeModal() {
        modalController?.close();
    }

    form.addEventListener('submit', function (event) {
        if (confirmed) {
            confirmed = false;
            allowPageLeave = true;
            return;
        }
        updateSubmitState();
        if (!form.checkValidity()) {
            event.preventDefault();
            submitAttempted = true;
            updateSubmitState();
            window.EdgeFormValidation.focusFirstInvalid(form);
            return;
        }

        event.preventDefault();
        modalController?.open({
            trigger: form.querySelector('button[type="submit"]'),
            focus: closeButton,
        });
    });

    closeButton.addEventListener('click', closeModal);
    submitButton.addEventListener('click', function () {
        confirmed = true;
        allowPageLeave = true;
        sessionStorage.removeItem(draftStorageKey);
        form.requestSubmit();
    });

    clearButton.addEventListener('click', function () {
        if (!hasEnteredDetails()) return;
        clearModalController?.open({ trigger: clearButton, focus: clearCloseButton });
    });
    clearCloseButton.addEventListener('click', function () {
        clearModalController?.close();
    });
    clearConfirmButton.addEventListener('click', function () {
        sessionStorage.removeItem(draftStorageKey);
        form.elements.receipt_no.value = '';
        form.elements.supplier_name.value = '';
        form.elements.delivery_date.value = form.elements.delivery_date.max;
        form.elements.remarks.value = '';
        rowsContainer.replaceChildren(rowTemplate.content.cloneNode(true));
        const row = rowsContainer.querySelector('[data-stock-in-row]');
        window.EdgeMaterialSuggestions?.bind(row);
        bindRowValidation(row);
        submitAttempted = false;
        ['receipt_no', 'supplier_name', 'delivery_date', 'remarks'].forEach(function (name) {
            window.EdgeValidationTiming.clear(form.elements[name]);
        });
        updateRow(row);
        refreshRemoveButtons();
        updateSubmitState();
        clearModalController?.close();
        form.elements.receipt_no.focus();
    });

    window.addEventListener('click', function (event) {
        const link = event.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download') || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        try {
            const destination = new URL(link.href, window.location.href);
            if (destination.origin === window.location.origin && destination.pathname !== '/codesamplecaps/LOGIN/php/logout.php') {
                saveDraft();
                allowPageLeave = true;
            }
        } catch (error) {
            // Huwag pigilan ang link kapag hindi mabasa ang address.
        }
    }, true);

    window.addEventListener('beforeunload', function (event) {
        if (allowPageLeave || !hasEnteredDetails()) return;
        saveDraft();
        event.preventDefault();
        event.returnValue = '';
    });

    window.addEventListener('edge:logout-complete', function () {
        allowPageLeave = true;
    });

    window.addEventListener('edge:logout-confirm-open', function (event) {
        if (!hasEnteredDetails() || !event.detail) return;
        saveDraft();
        event.detail.message = 'Your unsent delivery form is saved as draft. Continue to log out?';
    });

    document.addEventListener('click', function (event) {
        const toggle = event.target.closest('[data-delivery-details-toggle]');
        if (!toggle) return;
        const template = document.getElementById(toggle.dataset.deliveryDetailsTemplate || '');
        if (!(template instanceof HTMLTemplateElement)) return;
        detailsContent.replaceChildren(template.content.cloneNode(true));
        detailsTitle.textContent = 'Receipt Details';
        detailsModalController?.open({ trigger: toggle, focus: detailsCloseButton });
    });
    detailsContent.addEventListener('click', function (event) {
        const editToggle = event.target.closest('[data-delivery-edit-toggle]');
        if (editToggle) {
            const editForm = detailsContent.querySelector('[data-delivery-edit-form]');
            const detailsView = detailsContent.querySelector('[data-delivery-details-view]');
            if (!editForm || !detailsView) return;
            detailsView.hidden = true;
            editForm.hidden = false;
            detailsTitle.textContent = 'Edit Receipt';
            detailsModal.querySelector('.material-delivery-details-modal__panel')?.classList.add('is-editing');
            editForm.querySelectorAll('[data-text-suggestion]').forEach(function (component) {
                window.EdgeTextSuggestions?.bind(component);
            });
            if (editForm.dataset.deliveryRowsBound !== 'true') {
                editForm.dataset.deliveryRowsBound = 'true';
                editForm.deliveryReceiptValidator = window.EdgeDeliveryReceiptValidation?.create({
                    form: editForm,
                    endpoint: '/codesamplecaps/ADMIN/sidebar/inventory/php/check_delivery_receipt.php',
                    originalReceiptNo: editForm.elements.original_receipt_no.value,
                    submitAttempted: function () { return editForm.dataset.submitAttempted === 'true'; },
                });
                editForm.deliveryRowsController = window.EdgeMaterialDeliveryRows?.bind({
                    scope: editForm,
                    container: editForm.querySelector('[data-delivery-edit-rows]'),
                    template: editForm.querySelector('[data-delivery-edit-row-template]'),
                    addButton: editForm.querySelector('[data-delivery-edit-add]'),
                    maximumRows: 50,
                    confirmRemove: function (row, remove, button) {
                        pendingDeliveryActionCallback = remove;
                        actionModalTitle.textContent = 'Remove this material?';
                        actionModalMessage.textContent = 'This material will be removed from the pending receipt.';
                        actionModalConfirm.textContent = 'Remove Material';
                        actionModalConfirm.classList.add('btn-danger');
                        actionModalController?.open({ trigger: button, focus: actionModalClose });
                    },
                });
            }
            editForm.querySelector('input:not([type="hidden"])')?.focus();
            return;
        }

        const editCancel = event.target.closest('[data-delivery-edit-cancel]');
        if (editCancel) {
            const editForm = detailsContent.querySelector('[data-delivery-edit-form]');
            const detailsView = detailsContent.querySelector('[data-delivery-details-view]');
            if (!editForm || !detailsView) return;
            editForm.hidden = true;
            detailsView.hidden = false;
            detailsTitle.textContent = 'Receipt Details';
            detailsModal.querySelector('.material-delivery-details-modal__panel')?.classList.remove('is-editing');
            detailsContent.querySelector('[data-delivery-edit-toggle]')?.focus();
            return;
        }

        const cancelButton = event.target.closest('[data-delivery-cancel-open]');
        if (!cancelButton || cancelButton.disabled) return;
        pendingDeliveryActionForm = detailsContent.querySelector('[data-delivery-cancel-form]');
        pendingDeliveryActionCallback = null;
        actionModalTitle.textContent = 'Void this receipt entry?';
        actionModalMessage.textContent = 'Use this only if the receipt was entered by mistake. The record will remain in history.';
        actionModalConfirm.textContent = 'Void Receipt';
        actionModalConfirm.classList.add('btn-danger');
        actionModalController?.open({ trigger: cancelButton, focus: actionModalClose });
    });
    detailsContent.addEventListener('submit', function (event) {
        const editForm = event.target.closest('[data-delivery-edit-form]');
        if (!editForm) return;
        event.preventDefault();
        editForm.dataset.submitAttempted = 'true';
        ['receipt_no', 'supplier_name', 'delivery_date', 'remarks'].forEach(function (name) {
            window.EdgeValidationTiming.mark(editForm.elements[name]);
        });
        editForm.deliveryReceiptValidator?.validate();
        editForm.deliveryRowsController?.validate(true);
        if (!editForm.reportValidity()) return;
        pendingDeliveryActionForm = editForm;
        pendingDeliveryActionCallback = null;
        actionModalTitle.textContent = 'Save receipt changes?';
        actionModalMessage.textContent = 'The Clerk will see the updated pending details.';
        actionModalConfirm.textContent = 'Save Changes';
        actionModalConfirm.classList.remove('btn-danger');
        actionModalController?.open({ trigger: editForm.querySelector('button[type="submit"]'), focus: actionModalClose });
    });
    actionModalClose.addEventListener('click', function () { actionModalController?.close(); });
    actionModalConfirm.addEventListener('click', function () {
        if (pendingDeliveryActionCallback) {
            const callback = pendingDeliveryActionCallback;
            actionModalController?.close();
            callback();
            return;
        }
        if (!pendingDeliveryActionForm) return;
        allowPageLeave = true;
        HTMLFormElement.prototype.submit.call(pendingDeliveryActionForm);
    });
    detailsCloseButton.addEventListener('click', function () { detailsModalController?.close(); });
}());
