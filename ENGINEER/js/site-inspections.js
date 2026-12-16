// Costing rows para mabilis magdagdag ng materials, labor, at notes.
document.addEventListener('DOMContentLoaded', function () {
    const currentUrl = new URL(window.location.href);
    if (currentUrl.searchParams.has('submitted')) {
        currentUrl.searchParams.delete('submitted');
        window.history.replaceState(window.history.state, '', currentUrl);
    }
    const currentInspectionId = Number.parseInt(new URLSearchParams(window.location.search).get('inspection_id') || '0', 10);
    const isInspectionDetailsPage = currentInspectionId > 0;
    const activeModalKey = 'engineer.siteInspection.activeModal';
    const modalScrollKey = 'engineer.siteInspection.modalScroll';
    const activeTabKey = 'engineer.siteInspection.activeTab';

    const money = new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    });

    const moneyRawText = function (value) {
        return String(value || '').replace(/,/g, '').trim();
    };

    const moneyNumber = function (value) {
        return Number(moneyRawText(value) || 0);
    };

    const formatMoneyField = function (field) {
        if (!field) return;
        const raw = moneyRawText(field.value);
        if (raw === '' || !/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/.test(raw)) return;
        field.value = new Intl.NumberFormat('en-PH', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(Number(raw));
    };

    // Lagyan agad ng comma habang nagta-type, pero panatilihin ang cursor.
    const formatMoneyFieldWhileTyping = function (field) {
        if (!field) return false;

        const originalValue = field.value;
        const originalCursor = field.selectionStart ?? originalValue.length;
        const logicalCursor = originalValue.slice(0, originalCursor).replace(/,/g, '').length;
        const cleanValue = originalValue.replace(/,/g, '').replace(/[^\d.]/g, '');
        const parts = cleanValue.split('.');
        const whole = parts.shift() || '';
        const decimal = parts.join('').slice(0, 2);
        const hasDecimalPoint = cleanValue.includes('.');
        const normalizedWhole = whole === '' && hasDecimalPoint ? '0' : whole;
        const normalizedRaw = `${normalizedWhole}${hasDecimalPoint ? `.${decimal}` : ''}`;
        const formattedWhole = normalizedWhole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const formattedValue = `${formattedWhole}${hasDecimalPoint ? `.${decimal}` : ''}`;

        field.value = formattedValue;

        let nextCursor = 0;
        let logicalCount = 0;
        while (nextCursor < formattedValue.length && logicalCount < logicalCursor) {
            if (formattedValue[nextCursor] !== ',') logicalCount += 1;
            nextCursor += 1;
        }
        field.setSelectionRange(nextCursor, nextCursor);

        return originalValue.replace(/,/g, '') !== normalizedRaw;
    };

    const normalizeCostType = function (type) {
        const value = String(type || '').trim().toLowerCase();
        const legacyTypes = {
            equipment: 'misc_safety_temp',
            service: 'misc_safety_temp',
            other: 'misc_safety_temp',
        };
        return legacyTypes[value] || value;
    };

    const syncTotal = function (form) {
        let total = 0;
        const categoryTotals = {
            material: 0,
            labor: 0,
            misc_safety_temp: 0,
            transport: 0,
            management_overhead_commission: 0,
        };
        form.querySelectorAll('.costing-row').forEach(function (row) {
            const quantityField = row.querySelector('input[name="quantity[]"]');
            const unitField = row.querySelector('select[name="unit[]"]');
            const costField = row.querySelector('input[name="unit_cost[]"]');
            if (isValidQuantityText(quantityField?.value.trim() || '', unitField?.value || '')
                && isValidCostText(costField?.value.trim() || '')) {
                const lineTotal = Number(quantityField.value) * moneyNumber(costField.value);
                const itemType = normalizeCostType(row.querySelector('[name="item_type[]"]')?.value);
                total += lineTotal;
                if (Object.prototype.hasOwnProperty.call(categoryTotals, itemType)) {
                    categoryTotals[itemType] += lineTotal;
                }
            }
        });
        form.querySelectorAll('[data-direct-cost]').forEach(function (field) {
            const amountText = field.value.trim();
            if (isValidDirectCostText(amountText) && moneyNumber(amountText) > 0) {
                const itemType = field.name.match(/^direct_cost\[([^\]]+)\]$/)?.[1] || '';
                const amount = moneyNumber(amountText);
                total += amount;
                if (Object.prototype.hasOwnProperty.call(categoryTotals, itemType)) {
                    categoryTotals[itemType] = amount;
                }
            }
        });

        form.querySelectorAll('[data-costing-category-total]').forEach(function (output) {
            output.textContent = money.format(categoryTotals[output.dataset.costingCategoryTotal] || 0);
        });

        const totalBox = form.querySelector('[data-costing-total]');
        if (totalBox) {
            totalBox.textContent = money.format(total);
        }

        return { total: total, categoryTotals: categoryTotals };
    };

    const storageKeyForForm = function (form) {
        const inspectionId = form.querySelector('input[name="inspection_id"]')?.value || 'unknown';
        return `engineer.siteInspection.costing.${inspectionId}`;
    };

    const draftSaveTimers = new WeakMap();

    const hasUserDraftContent = function (form) {
        const textFields = ['engineer_findings', 'risk_notes', 'client_requests', 'inspection_drive_url'];
        if (textFields.some(function (name) {
            return normalizeText(form.querySelector(`[name="${name}"]`)?.value) !== '';
        })) return true;
        if (Array.from(form.querySelectorAll('.costing-row')).some(function (row) {
            return normalizeText(row.querySelector('select[name="material_id[]"]')?.value) !== ''
                || normalizeText(row.querySelector('input[name="item_name[]"]')?.value) !== ''
                || normalizeText(row.querySelector('input[name="quantity[]"]')?.value) !== ''
                || normalizeText(row.querySelector('select[name="unit[]"]')?.value) !== '' && row.querySelector('select[name="unit[]"]')?.value !== 'unit'
                || normalizeText(row.querySelector('input[name="unit_cost[]"]')?.value) !== ''
                || normalizeText(row.querySelector('input[name="notes[]"]')?.value) !== '';
        })) return true;
        if (Array.from(form.querySelectorAll('[data-direct-cost]')).some(field => {
            const value = normalizeText(field.value);
            return value !== '' && Number(value.replace(/,/g, '')) > 0;
        })) return true;
        return Array.from(form.querySelectorAll('[data-asset-requirement-row]')).some(function (row) {
            return normalizeText(row.querySelector('select[name="asset_requirement_asset_id[]"]')?.value) !== ''
                || normalizeText(row.querySelector('input[name="asset_requirement_quantity[]"]')?.value) !== ''
                || normalizeText(row.querySelector('input[name="asset_requirement_notes[]"]')?.value) !== '';
        });
    };

    const persistFormDraft = function (form) {
        if (!hasUserDraftContent(form)) {
            window.SharedFormDraft?.remove(storageKeyForForm(form));
            return;
        }
        const rows = Array.from(form.querySelectorAll('.costing-row')).map(function (row) {
            return {
                item_type: row.querySelector('[name="item_type[]"]')?.value || 'material',
                inventory_id: row.querySelector('input[name="inventory_id[]"]')?.value || '',
                material_id: row.querySelector('select[name="material_id[]"]')?.value || '',
                item_name: row.querySelector('input[name="item_name[]"]')?.value || '',
                quantity: row.querySelector('input[name="quantity[]"]')?.value || '',
                unit: row.querySelector('select[name="unit[]"]')?.value || 'unit',
                unit_cost: moneyRawText(row.querySelector('input[name="unit_cost[]"]')?.value || ''),
                notes: row.querySelector('input[name="notes[]"]')?.value || '',
                non_stock_choice: row.querySelector('[data-non-stock-choice]')?.value || '',
            };
        });
        const assetRequirements = Array.from(form.querySelectorAll('[data-asset-requirement-row]')).map(function (row) {
            return {
                asset_id: row.querySelector('select[name="asset_requirement_asset_id[]"]')?.value || '',
                quantity: row.querySelector('input[name="asset_requirement_quantity[]"]')?.value || '',
                notes: row.querySelector('input[name="asset_requirement_notes[]"]')?.value || '',
            };
        });

        const payload = {
            version: 2,
            saved_at: Date.now(),
            inspection_id: Number(form.querySelector('input[name="inspection_id"]')?.value || 0),
            base_state: form.dataset.savedSnapshot || '',
            engineer_findings: form.querySelector('textarea[name="engineer_findings"]')?.value || '',
            risk_notes: form.querySelector('textarea[name="risk_notes"]')?.value || '',
            client_requests: form.querySelector('textarea[name="client_requests"]')?.value || '',
            inspection_drive_url: form.querySelector('input[name="inspection_drive_url"]')?.value || '',
            rows,
            direct_costs: Object.fromEntries(Array.from(form.querySelectorAll('[data-direct-cost]')).map(function (field) {
                return [field.name.match(/^direct_cost\[([^\]]+)\]$/)?.[1] || '', moneyRawText(field.value)];
            })),
            asset_requirements: assetRequirements,
        };

        window.SharedFormDraft?.save(storageKeyForForm(form), payload);
    };

    // Maikling hintay lang para hindi magsulat sa browser kada pindot ng key.
    const saveFormDraft = function (form) {
        const oldTimer = draftSaveTimers.get(form);
        if (oldTimer) window.clearTimeout(oldTimer);

        const timer = window.setTimeout(function () {
            persistFormDraft(form);
            draftSaveTimers.delete(form);
        }, 350);
        draftSaveTimers.set(form, timer);
    };

    const flushFormDraft = function (form) {
        const oldTimer = draftSaveTimers.get(form);
        if (oldTimer) {
            window.clearTimeout(oldTimer);
            draftSaveTimers.delete(form);
        }
        persistFormDraft(form);
    };

    const normalizeText = function (value) {
        return String(value ?? '').trim();
    };

    const normalizeNumber = function (value) {
        const text = moneyRawText(normalizeText(value));
        if (text === '') {
            return '';
        }

        const normalizedText = text.startsWith('.') ? `0${text}` : text;
        const number = Number(normalizedText);
        return Number.isFinite(number) ? String(number) : normalizedText;
    };

    const formSnapshot = function (form) {
        return JSON.stringify({
            findings: normalizeText(form.querySelector('textarea[name="engineer_findings"]')?.value),
            riskNotes: normalizeText(form.querySelector('textarea[name="risk_notes"]')?.value),
            clientRequests: normalizeText(form.querySelector('textarea[name="client_requests"]')?.value),
            driveUrl: normalizeText(form.querySelector('input[name="inspection_drive_url"]')?.value),
            newPhotos: Array.from(form.querySelector('input[name="inspection_photos[]"]')?.files || []).map(function (file) {
                return `${file.name}:${file.size}:${file.lastModified}`;
            }),
            rows: Array.from(form.querySelectorAll('.costing-row')).map(function (row) {
                return {
                    type: normalizeText(row.querySelector('[name="item_type[]"]')?.value).toLowerCase(),
                    materialId: normalizeText(row.querySelector('select[name="material_id[]"]')?.value) || '',
                    itemName: normalizeText(row.querySelector('input[name="item_name[]"]')?.value),
                    quantity: normalizeNumber(row.querySelector('input[name="quantity[]"]')?.value),
                    unit: normalizeText(row.querySelector('select[name="unit[]"]')?.value).toLowerCase(),
                    unitCost: normalizeNumber(row.querySelector('input[name="unit_cost[]"]')?.value),
                    notes: normalizeText(row.querySelector('input[name="notes[]"]')?.value),
                    nonStockChoice: normalizeText(row.querySelector('[data-non-stock-choice]')?.value),
                };
            }),
            directCosts: Object.fromEntries(Array.from(form.querySelectorAll('[data-direct-cost]')).map(function (field) {
                return [field.name.match(/^direct_cost\[([^\]]+)\]$/)?.[1] || '', normalizeNumber(field.value)];
            })),
            assetRequirements: Array.from(form.querySelectorAll('[data-asset-requirement-row]')).map(function (row) {
                return {
                    assetId: normalizeText(row.querySelector('select[name="asset_requirement_asset_id[]"]')?.value),
                    quantity: normalizeNumber(row.querySelector('input[name="asset_requirement_quantity[]"]')?.value),
                    notes: normalizeText(row.querySelector('input[name="asset_requirement_notes[]"]')?.value),
                };
            }),
        });
    };

    const updateSaveDraftState = function (form) {
        const saveButton = form.querySelector('[data-save-draft]');
        if (!saveButton || form.dataset.isSaving === 'true') {
            return;
        }

        const isDirty = isFormDirty(form);
        saveButton.disabled = !isDirty;
        saveButton.classList.toggle('is-disabled', !isDirty);
        saveButton.setAttribute('aria-disabled', isDirty ? 'false' : 'true');

        const submitButton = form.querySelector('[data-submit-costing]');
        if (submitButton) {
            const canSubmit = isCostingReadyForSubmit(form);
            const isReturnedRevision = form.dataset.returnedRevision === 'true';
            const hasRevisionChange = !isReturnedRevision
                || isDirty
                || form.dataset.revisionHasSavedChanges === 'true';
            // Laging clickable para maituro agad ang unang field na dapat ayusin.
            submitButton.disabled = false;
            submitButton.classList.remove('is-locked');
            submitButton.setAttribute('aria-disabled', 'false');
            submitButton.title = !hasRevisionChange
                ? 'Change the returned report, costing, or evidence before resubmitting.'
                : (canSubmit ? '' : 'Click to see the missing or invalid fields.');

        }

        if (new URLSearchParams(window.location.search).has('debug_inspection_dirty')) {
            console.debug('Inspection draft snapshots', {
                baseline: form.dataset.savedSnapshot || '',
                current: formSnapshot(form),
            });
        }
    };

    const isFormDirty = function (form) {
        return formSnapshot(form) !== (form.dataset.draftBaselineSnapshot || form.dataset.savedSnapshot || '');
    };

    const fillRow = function (row, data) {
        row.querySelector('[name="item_type[]"]').value = 'material';
        const materialPicker = row.querySelector('select[name="material_id[]"]');
        if (materialPicker) {
            materialPicker.value = data.material_id || '';
        }
        row.querySelector('input[name="item_name[]"]').value = data.item_name || '';
        row.querySelector('input[name="quantity[]"]').value = data.quantity || '';
        row.querySelector('select[name="unit[]"]').value = data.unit || '';
        row.querySelector('input[name="unit_cost[]"]').value = data.unit_cost === '' || data.unit_cost === null || data.unit_cost === undefined
            ? ''
            : window.SharedCostingValues.editableUnitCost(data.unit_cost);
        row.querySelector('input[name="notes[]"]').value = data.notes || '';
        const nonStockChoice = row.querySelector('[data-non-stock-choice]');
        if (nonStockChoice) nonStockChoice.value = data.non_stock_choice || '';
    };

    const updateAssetRequirementAvailability = function (row) {
        const picker = row.querySelector('[data-asset-requirement-picker]');
        const output = row.querySelector('[data-asset-requirement-available]');
        const shortage = row.querySelector('[data-asset-requirement-shortage]');
        const quantity = row.querySelector('input[name="asset_requirement_quantity[]"]');
        const selected = picker?.selectedOptions[0];
        const available = selected?.getAttribute('data-available');
        if (output) {
            output.textContent = available === null || available === undefined || available === ''
                ? 'Select an asset'
                : `${available} available`;
        }

        const quantityNeeded = Number(quantity?.value.trim() || 0);
        const availableCount = Number(available || 0);
        const hasShortage = picker?.value !== ''
            && /^[1-9]\d*$/.test(quantity?.value.trim() || '')
            && quantityNeeded > availableCount;
        if (shortage) {
            shortage.hidden = !hasShortage;
            shortage.textContent = hasShortage ? `Short by ${quantityNeeded - availableCount}` : '';
        }
    };

    const formatMaterialQuantity = function (value) {
        const number = Number(value);
        if (!Number.isFinite(number)) return '0';

        return new Intl.NumberFormat('en-PH', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        }).format(number);
    };

    const updateMaterialAvailability = function (row) {
        const type = row.querySelector('[name="item_type[]"]')?.value || '';
        const picker = row.querySelector('[data-material-picker]');
        const quantityField = row.querySelector('input[name="quantity[]"]');
        const feedback = row.querySelector('[data-material-stock-feedback]');
        const selected = picker?.selectedOptions[0];

        if (!feedback) return;

        const availableText = selected?.getAttribute('data-available');
        const unit = selected?.getAttribute('data-unit') || '';
        const required = Number(quantityField?.value.trim() || '');
        const available = Number(availableText);
        const hasLinkedMaterial = type === 'material'
            && picker?.value !== ''
            && availableText !== null
            && availableText !== undefined
            && unit !== '';
        const hasValidRequiredQuantity = Number.isFinite(required) && required > 0;

        feedback.hidden = !hasLinkedMaterial || !hasValidRequiredQuantity;
        feedback.classList.remove('is-available', 'is-shortage');
        feedback.textContent = '';
        feedback.removeAttribute('title');

        if (feedback.hidden) return;

        const availableLabel = `${formatMaterialQuantity(available)} ${unit}`;
        const requiredLabel = `${formatMaterialQuantity(required)} ${unit}`;
        if (required <= available) {
            feedback.classList.add('is-available');
            feedback.textContent = `Existing material selected. Available: ${availableLabel}`;
            return;
        }

        feedback.classList.add('is-shortage');
        feedback.textContent = available <= 0
            ? 'Out of stock — Purchase required.'
            : `Stock shortage: ${availableLabel} available, ${requiredLabel} needed.`;
        feedback.title = feedback.textContent;
    };

    const assetRequirementHasMeaningfulData = function (row) {
        const assetId = row.querySelector('select[name="asset_requirement_asset_id[]"]')?.value || '';
        const quantity = row.querySelector('input[name="asset_requirement_quantity[]"]')?.value.trim() || '';
        const notes = row.querySelector('input[name="asset_requirement_notes[]"]')?.value.trim() || '';
        return assetId !== '' || !['', '1'].includes(quantity) || notes !== '';
    };

    const bindAssetRequirementRow = function (form, row) {
        const picker = row.querySelector('[data-asset-requirement-picker]');
        const quantity = row.querySelector('input[name="asset_requirement_quantity[]"]');
        const notes = row.querySelector('input[name="asset_requirement_notes[]"]');
        window.EdgeValidationTiming?.bind(quantity);

        updateAssetRequirementAvailability(row);

        picker?.addEventListener('change', function () {
            const selectedId = picker.value;
            const duplicate = selectedId !== '' && Array.from(form.querySelectorAll('[data-asset-requirement-picker]'))
                .some((otherPicker) => otherPicker !== picker && otherPicker.value === selectedId);
            if (duplicate) {
                picker.value = '';
                setFieldError(picker, 'This asset is already added.');
            } else {
                clearFieldError(picker);
            }
            updateAssetRequirementAvailability(row);
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        [quantity, notes].forEach(function (field) {
            field?.addEventListener('input', function () {
                if (field === quantity && window.EdgeValidationTiming?.shouldShow(field) && !/^[1-9]\d*$/.test(field.value.trim())) {
                    setFieldError(field, 'Enter 1 or more.');
                } else {
                    clearFieldError(field);
                    if (field === quantity) field.classList.toggle('is-valid', /^[1-9]\d*$/.test(field.value.trim()));
                }
                clearCostingErrorWhenResolved(form);
                updateAssetRequirementAvailability(row);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });
        });

        quantity?.addEventListener('blur', function () {
            const value = quantity.value.trim();
            if (!/^[1-9]\d*$/.test(value)) {
                setFieldError(quantity, 'Enter 1 or more.');
            } else {
                clearFieldError(quantity);
                clearCostingErrorWhenResolved(form);
            }
            updateAssetRequirementAvailability(row);
        });

        row.querySelector('[data-remove-asset-requirement]')?.addEventListener('click', function () {
            const removeRow = function () {
                row.remove();
                saveFormDraft(form);
                updateSaveDraftState(form);
            };
            if (assetRequirementHasMeaningfulData(row)) {
                openInspectionActionConfirm({
                    trigger: this,
                    title: 'Remove Asset Requirement?',
                    message: 'This will remove the selected asset requirement.',
                    confirm: 'Remove',
                    onConfirm: removeRow,
                });
                return;
            }
            removeRow();
        });
    };

    const addAssetRequirementRow = function (form, data = null) {
        const rowsBox = form.querySelector('[data-asset-requirement-rows]');
        const template = form.querySelector('[data-asset-requirement-template]');
        if (!rowsBox || !template) {
            return null;
        }

        rowsBox.closest('details')?.setAttribute('open', '');

        const row = template.content.firstElementChild.cloneNode(true);
        if (data) {
            row.querySelector('select[name="asset_requirement_asset_id[]"]').value = data.asset_id || '';
            row.querySelector('input[name="asset_requirement_quantity[]"]').value = data.quantity || '1';
            row.querySelector('input[name="asset_requirement_notes[]"]').value = data.notes || '';
        }
        rowsBox.appendChild(row);
        bindAssetRequirementRow(form, row);
        return row;
    };

    const setLinkedMaterialState = function (row) {
        const type = row.querySelector('[name="item_type[]"]')?.value || '';
        const materialField = row.querySelector('[data-material-field]');
        const picker = row.querySelector('[data-material-picker]');
        const itemNameField = row.querySelector('[data-item-name-field]');
        const itemNameLabel = row.querySelector('[data-item-name-label]');
        const itemName = row.querySelector('input[name="item_name[]"]');
        const unit = row.querySelector('select[name="unit[]"]');
        const inventoryId = row.querySelector('input[name="inventory_id[]"]');
        const isMaterial = type === 'material';

        window.EdgeMaterialSuggestions?.syncMaterialSelectionState(row, {
            sourceSelector: '[data-material-picker]',
            dependentSelector: 'input[name="item_name[]"], input[name="quantity[]"], select[name="unit[]"], input[name="unit_cost[]"], input[name="notes[]"]',
        });
        const removeButton = row.querySelector('[data-remove-costing-row]');
        if (removeButton) {
            removeButton.disabled = false;
        }

        const fieldDetails = {
            material: ['Material Name', 'Enter material name'],
            labor: ['Labor Description', 'Enter labor description'],
            misc_safety_temp: ['Miscellaneous / Facility Item', 'Enter safety, facility, or miscellaneous item'],
            transport: ['Transport Description', 'Enter transport details'],
            management_overhead_commission: ['Management / Overhead Item', 'Enter management, overhead, or commission detail'],
        };
        const [label, placeholder] = fieldDetails[type] || ['Item Description', 'Enter item description'];
        if (itemNameLabel) {
            itemNameLabel.childNodes[0].nodeValue = `${label} `;
        }
        if (itemName) {
            itemName.placeholder = placeholder;
        }

        materialField?.toggleAttribute('hidden', !isMaterial);
        if (!isMaterial) {
            if (picker) picker.value = '';
            if (inventoryId) inventoryId.value = '';
            itemNameField?.removeAttribute('hidden');
            itemName?.removeAttribute('readonly');
            unit?.removeAttribute('data-locked');
            unit?.removeAttribute('aria-disabled');
            updateMaterialAvailability(row);
            return;
        }

        const option = picker?.selectedOptions[0];
        const linkedName = option?.getAttribute('data-name') || '';
        const linkedUnit = option?.getAttribute('data-unit') || '';
        row.classList.toggle('has-linked-material', Boolean(linkedName && linkedUnit));
        if (linkedName && linkedUnit) {
            itemName.value = linkedName;
            itemNameField?.setAttribute('hidden', '');
            itemName.setAttribute('readonly', 'readonly');
            unit.value = linkedUnit;
            unit.setAttribute('data-locked', 'true');
            unit.setAttribute('aria-disabled', 'true');
        } else {
            itemNameField?.removeAttribute('hidden');
            itemName?.removeAttribute('readonly');
            unit?.removeAttribute('data-locked');
            unit?.removeAttribute('aria-disabled');
        }

        updateMaterialAvailability(row);
    };

    const rowHasMeaningfulData = function (row) {
        return (row.querySelector('select[name="material_id[]"]')?.value || '') !== ''
            || (row.querySelector('input[name="item_name[]"]')?.value.trim() || '') !== ''
            || (row.querySelector('input[name="quantity[]"]')?.value.trim() || '') !== ''
            || (row.querySelector('select[name="unit[]"]')?.value || '') !== ''
            || (row.querySelector('input[name="unit_cost[]"]')?.value.trim() || '') !== ''
            || (row.querySelector('input[name="notes[]"]')?.value.trim() || '') !== ''
            || (row.querySelector('[data-non-stock-choice]')?.value || '') !== '';
    };

    // Magtanong lang kapag may kumpletong cost item na mabubura.
    const costingRowHasCompletedData = function (row) {
        const name = row.querySelector('input[name="item_name[]"]')?.value.trim() || '';
        const quantity = row.querySelector('input[name="quantity[]"]')?.value.trim() || '';
        const unit = row.querySelector('select[name="unit[]"]')?.value || '';
        const unitCost = row.querySelector('input[name="unit_cost[]"]')?.value.trim() || '';

        return name !== ''
            && isValidQuantityText(quantity, unit)
            && isValidCostText(unitCost);
    };

    const resetRowForType = function (row) {
        delete row.dataset.costingValidationAttempted;
        row.querySelector('input[name="inventory_id[]"]').value = '';
        row.querySelector('select[name="material_id[]"]').value = '';
        const materialComboboxInput = row.querySelector('[data-material-combobox-input]');
        if (materialComboboxInput) {
            materialComboboxInput.value = '';
            materialComboboxInput.placeholder = 'Select Material';
        }
        const materialCombobox = row.querySelector('[data-material-combobox]');
        materialCombobox?.classList.remove('is-open');
        const materialComboboxList = materialCombobox?.querySelector('[data-material-combobox-list]');
        if (materialComboboxList) {
            materialComboboxList.hidden = true;
            materialComboboxList.replaceChildren();
        }
        const nonStockChoice = row.querySelector('[data-non-stock-choice]');
        if (nonStockChoice) nonStockChoice.value = '';
        row.querySelector('input[name="item_name[]"]').value = '';
        row.querySelector('input[name="quantity[]"]').value = '';
        row.querySelector('select[name="unit[]"]').selectedIndex = 0;
        row.querySelector('input[name="unit_cost[]"]').value = '';
        row.querySelector('input[name="notes[]"]').value = '';
        row.querySelectorAll('.costing-field-error').forEach((error) => error.remove());
        row.querySelectorAll('.is-invalid').forEach((field) => field.classList.remove('is-invalid'));
        row.querySelectorAll('.is-valid').forEach((field) => field.classList.remove('is-valid'));
        row.querySelectorAll('[data-validation-touched]').forEach((field) => delete field.dataset.validationTouched);
        window.EdgeMaterialSuggestions?.close(row.querySelector('[data-material-suggestion-field]'));
        window.EdgeMaterialSuggestions?.syncNonStockDecision(row, { manualValues: ['manual'] });
        setLinkedMaterialState(row);
        updateMaterialAvailability(row);
    };

    const restoreFormDraft = function (form) {
        const inspectionId = Number(form.querySelector('input[name="inspection_id"]')?.value || 0);
        const inspectionStartedAt = Number(form.dataset.inspectionStartedAt || 0);
        const payload = window.SharedFormDraft?.read(storageKeyForForm(form), {
            lifetime: 24 * 60 * 60 * 1000,
            validate: function (draft) {
                if (!draft || !Array.isArray(draft.rows)) return false;
                if (inspectionStartedAt > 0 && Number(draft.saved_at || 0) < inspectionStartedAt) return false;
                if (draft.version === undefined) return true;
                return draft.version === 2
                    && Number(draft.inspection_id || 0) === inspectionId
                    && String(draft.base_state || '') === String(form.dataset.savedSnapshot || '');
            },
        });
        if (!payload) return false;
        form.querySelector('textarea[name="engineer_findings"]').value = payload.engineer_findings || '';
        form.querySelector('textarea[name="risk_notes"]').value = payload.risk_notes || '';
        form.querySelector('textarea[name="client_requests"]').value = payload.client_requests || '';
        const driveUrl = form.querySelector('input[name="inspection_drive_url"]');
        if (driveUrl) driveUrl.value = payload.inspection_drive_url || driveUrl.value;

        const rowsBox = form.querySelector('[data-costing-rows]');
        const firstRow = rowsBox?.querySelector('.costing-row');
        if (!rowsBox || !firstRow || !Array.isArray(payload.rows)) {
            return false;
        }

        rowsBox.innerHTML = '';
        payload.rows.forEach(function (rowData) {
            if (normalizeCostType(rowData.item_type) !== 'material') return;
            const row = firstRow.cloneNode(true);
            fillRow(row, rowData);
            rowsBox.appendChild(row);
            bindRow(form, row);
        });
        if (!rowsBox.querySelector('.costing-row')) {
            const row = firstRow.cloneNode(true);
            fillRow(row, {});
            rowsBox.appendChild(row);
            bindRow(form, row);
        }

        const restoredDirectCosts = { ...(payload.direct_costs || {}) };
        (payload.rows || []).forEach(function (rowData) {
            const type = normalizeCostType(rowData.item_type);
            if (type !== 'material' && restoredDirectCosts[type] === undefined) {
                restoredDirectCosts[type] = String(Number(rowData.quantity || 0) * moneyNumber(rowData.unit_cost || 0) || '');
            }
        });
        form.querySelectorAll('[data-direct-cost]').forEach(function (field) {
            const type = field.name.match(/^direct_cost\[([^\]]+)\]$/)?.[1] || '';
            if (Object.prototype.hasOwnProperty.call(restoredDirectCosts, type)) {
                field.value = restoredDirectCosts[type] || '';
            }
        });

        const assetRowsBox = form.querySelector('[data-asset-requirement-rows]');
        if (assetRowsBox && Array.isArray(payload.asset_requirements)) {
            assetRowsBox.innerHTML = '';
            payload.asset_requirements.forEach(function (assetRequirement) {
                addAssetRequirementRow(form, assetRequirement);
            });
        }
        return true;
    };

    const setFieldState = function (field, isInvalid) {
        if (!field) {
            return;
        }

        field.classList.toggle('is-invalid', isInvalid);
        if (isInvalid) {
            field.classList.remove('is-valid');
        }
    };

    const setFieldError = function (field, message) {
        if (!field) {
            return;
        }

        window.EdgeValidationTiming?.mark(field);
        setFieldState(field, true);

        const holder = field.matches('[data-material-combobox-input]')
            ? field.closest('[data-material-field]')
            : (field.closest('label') || field.parentElement);
        if (!holder || holder.querySelector('.costing-field-error')) {
            return;
        }

        const error = document.createElement('small');
        error.className = 'costing-field-error';
        error.textContent = message;
        holder.appendChild(error);
    };

    const clearFieldError = function (field) {
        if (!field) {
            return;
        }

        field.classList.remove('is-invalid');
        const holder = field.matches('[data-material-combobox-input]')
            ? field.closest('[data-material-field]')
            : (field.closest('label') || field.parentElement);
        holder?.querySelector('.costing-field-error')?.remove();
    };

    const normalizeMaterialName = function (value) {
        return String(value || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase();
    };

    const materialDisplayField = function (row) {
        const picker = row.querySelector('[data-material-picker]');
        return picker?.value
            ? row.querySelector('[data-material-combobox-input]')
            : row.querySelector('input[name="item_name[]"]');
    };

    const clearDuplicateMaterialErrors = function (form) {
        form.querySelectorAll('[data-duplicate-material-error]').forEach(function (error) {
            const holder = error.parentElement;
            const field = holder?.querySelector('[data-material-combobox-input], input[name="item_name[]"]');
            error.remove();
            if (field && !holder.querySelector('.costing-field-error')) {
                field.classList.remove('is-invalid');
            }
        });
    };

    const validateDuplicateMaterials = function (form, showError) {
        if (showError) clearDuplicateMaterialErrors(form);
        const rowsByIdentity = new Map();

        form.querySelectorAll('.costing-row').forEach(function (row) {
            if (!rowHasMeaningfulData(row)) return;
            const materialId = row.querySelector('[data-material-picker]')?.value || '';
            const name = normalizeMaterialName(row.querySelector('input[name="item_name[]"]')?.value);
            if (name === '') return;
            const identity = /^[1-9]\d*$/.test(materialId) ? `stock:${materialId}` : `non-stock:${name}`;
            const rows = rowsByIdentity.get(identity) || [];
            rows.push(row);
            rowsByIdentity.set(identity, rows);
        });

        let firstInvalid = null;
        rowsByIdentity.forEach(function (rows) {
            if (rows.length < 2) return;
            rows.forEach(function (row) {
                const field = materialDisplayField(row);
                const holder = field?.closest('label') || field?.parentElement;
                if (!field || !holder) return;
                firstInvalid = firstInvalid || field;
                if (!showError) return;
                field.classList.add('is-invalid');
                const error = document.createElement('small');
                error.className = 'costing-field-error';
                error.dataset.duplicateMaterialError = 'true';
                error.textContent = 'Duplicate material row. Update the existing row instead.';
                holder.appendChild(error);
            });
        });

        return firstInvalid;
    };

    const isValidManualMaterialName = function (value) {
        const name = String(value || '').trim().replace(/\s+/g, ' ');
        return name.length >= 2 && name.length <= 100 && /\p{L}/u.test(name);
    };

    const findExactStockMaterialOption = function (row, value) {
        const sharedMatch = window.EdgeMaterialSuggestions?.findExactOption(
            row.querySelector('[data-material-picker]'),
            value
        );
        if (sharedMatch) return sharedMatch;

        const identity = normalizeMaterialName(value);
        if (identity === '') return null;

        return Array.from(row.querySelector('[data-material-picker]')?.options || []).find(function (option) {
            return option.value !== '' && normalizeMaterialName(option.getAttribute('data-name') || '') === identity;
        }) || null;
    };

    const updateManualMaterialDecision = function (row, showError) {
        const nameField = row.querySelector('input[name="item_name[]"]');
        const choiceField = row.querySelector('[data-non-stock-choice]');
        const decisionState = window.EdgeMaterialSuggestions?.syncNonStockDecision(row, {
            manualValues: ['manual'],
        });
        const exactOption = decisionState?.exactOption || null;

        if (row.classList.contains('is-waiting-material-decision')) {
            row.querySelectorAll('input[name="quantity[]"], select[name="unit[]"], input[name="unit_cost[]"]').forEach(clearFieldError);
        }

        if (!exactOption) {
            return true;
        }

        if (choiceField?.value === 'keep') {
            clearFieldError(nameField);
            return true;
        }

        if (showError) {
            setFieldError(nameField, 'Choose Use from stock or Keep as Non-stock.');
        } else {
            clearFieldError(nameField);
        }
        return false;
    };

    const resetAmountsForStockUnit = function (row, stockUnit) {
        const unit = row.querySelector('select[name="unit[]"]');
        const quantity = row.querySelector('input[name="quantity[]"]');
        const cost = row.querySelector('input[name="unit_cost[]"]');
        if (!stockUnit || !unit || unit.value === stockUnit || (!quantity?.value.trim() && !cost?.value.trim())) return;

        [quantity, cost].forEach(function (field) {
            if (!field) return;
            field.value = '';
            clearFieldError(field);
            setFieldError(field, 'Unit changed. Enter this again.');
        });
    };

    const selectExistingMaterialOption = function (row, option) {
        const picker = row.querySelector('[data-material-picker]');
        const nameField = row.querySelector('input[name="item_name[]"]');
        const unitField = row.querySelector('select[name="unit[]"]');
        const comboboxInput = row.querySelector('[data-material-combobox-input]');
        if (!picker || !option) return;

        resetAmountsForStockUnit(row, option.getAttribute('data-unit') || '');
        picker.value = option.value;
        const choiceField = row.querySelector('[data-non-stock-choice]');
        if (choiceField) choiceField.value = '';
        if (nameField) nameField.value = option.getAttribute('data-name') || option.textContent.trim();
        if (unitField && option.getAttribute('data-unit')) unitField.value = option.getAttribute('data-unit');
        if (comboboxInput) comboboxInput.value = option.textContent.trim();
        window.EdgeMaterialSuggestions?.close(row.querySelector('[data-material-suggestion-field]'));
        setLinkedMaterialState(row);
        updateMaterialAvailability(row);
        const form = row.closest('[data-costing-form]');
        if (form) {
            validateDuplicateMaterials(form, true);
            syncTotal(form);
        }
    };

    // Green check lang kapag bago at valid ang manual material.
    const updateManualMaterialNameState = function (row, showError) {
        const picker = row.querySelector('[data-material-picker]');
        const nameField = row.querySelector('input[name="item_name[]"]');
        const isManual = picker && picker.value === 'manual' && nameField && !nameField.disabled && !nameField.readOnly;

        if (!isManual) {
            nameField?.classList.remove('is-valid');
            clearFieldError(nameField);
            return true;
        }

        const materialName = nameField.value.trim();
        if (isValidManualMaterialName(materialName)) {
            const decisionIsValid = updateManualMaterialDecision(row, showError);
            if (!decisionIsValid) {
                nameField.classList.remove('is-valid');
                return false;
            }
            clearFieldError(nameField);
            nameField.classList.add('is-valid');
            return true;
        }

        updateManualMaterialDecision(row, false);
        nameField.classList.remove('is-valid');
        if (showError) {
            setFieldError(nameField, materialName === ''
                ? 'Material name is required.'
                : 'Use 2 to 100 characters with at least one letter.');
        }
        return false;
    };

    const clearCostingError = function (form) {
        form.querySelectorAll('.is-invalid-total').forEach(function (field) {
            field.classList.remove('is-invalid-total');
        });
    };

    const clearCostingErrorWhenResolved = function (form) {
        if (!form.querySelector('.is-invalid')) {
            clearCostingError(form);
        }
    };

    const normalizeDecimalField = function (field) {
        if (!field) {
            return;
        }

        const value = field.value.trim();
        if (/^\.\d+$/.test(value)) {
            field.value = `0${value}`;
        }
    };

    const isValidCostText = function (value) {
        const raw = moneyRawText(value);
        return /^(?:0|[1-9]\d*)(\.\d{1,2})?$/.test(raw) && Number(raw) > 0;
    };

    const isValidDraftCostText = function (value) {
        const raw = moneyRawText(value);
        return raw === '' || /^(?:0|[1-9]\d*)(\.\d{1,2})?$/.test(raw);
    };

    const isValidDirectCostText = function (value) {
        const raw = moneyRawText(value);
        return raw === '' || (/^(?:0|[1-9]\d*)(\.\d{1,2})?$/.test(raw) && Number(raw) >= 0);
    };

    const hasMeaningfulFindings = function (value) {
        const text = String(value || '').trim();
        return text.length >= 10 && text.length <= 1000 && /\p{L}/u.test(text);
    };

    const clearFindingsSuccess = function (field) {
        if (!field) return;
        field.classList.remove('is-valid');
        delete field.dataset.findingsErrorShown;
        const check = field.closest('label')?.querySelector('[data-findings-check]');
        if (check) check.hidden = true;
    };

    const showFindingsSuccess = function (field) {
        if (!field) return;
        field.classList.remove('is-invalid');
        field.classList.add('is-valid');
        delete field.dataset.findingsErrorShown;
        const check = field.closest('label')?.querySelector('[data-findings-check]');
        if (check) check.hidden = false;
        const reminder = field.closest('label')?.querySelector('[data-findings-reminder]');
        if (reminder) {
            reminder.classList.remove('is-error');
            reminder.classList.remove('is-valid');
            reminder.hidden = true;
        }
    };

    const showFindingsError = function (field) {
        if (!field) return;
        window.EdgeValidationTiming?.mark(field);
        clearFindingsSuccess(field);
        field.classList.add('is-invalid');
        field.dataset.findingsErrorShown = 'true';
        const reminder = field.closest('label')?.querySelector('[data-findings-reminder]');
        if (reminder) {
            reminder.classList.remove('is-valid');
            reminder.classList.add('is-error');
            reminder.textContent = 'Enter at least 10 characters.';
            reminder.hidden = false;
        }
    };

    const showFindingsNeutral = function (field) {
        if (!field) return;
        clearFindingsSuccess(field);
        field.classList.remove('is-invalid');
        delete field.dataset.findingsErrorShown;
        const reminder = field.closest('label')?.querySelector('[data-findings-reminder]');
        if (reminder) {
            reminder.classList.remove('is-error', 'is-valid');
            reminder.textContent = '';
            reminder.hidden = true;
        }
    };

    const validateFindingsField = function (field, showError) {
        clearFindingsSuccess(field);
        clearFieldError(field);

        if (hasMeaningfulFindings(field?.value || '')) {
            showFindingsSuccess(field);
            return true;
        }

        if (showError) showFindingsError(field);
        return false;
    };

    const updateFindingsCount = function (form) {
        const field = form.querySelector('textarea[name="engineer_findings"]');
        const counter = form.querySelector('[data-findings-count]');
        if (field && counter) counter.textContent = `${field.value.length} / 1000`;
    };

    const costErrorMessage = function (value) {
        const raw = moneyRawText(value);
        const number = Number(raw);
        if (/^(?:0|[1-9]\d*)\.\d{3,}$/.test(raw)) {
            return 'Maximum 2 decimal places.';
        }
        if (value !== '' && Number.isFinite(number) && number <= 0) {
            return 'Unit cost must be greater than ₱0.';
        }
        return 'Enter a valid amount.';
    };

    const isWholeCountUnit = function (unit) {
        return ['unit', 'pc', 'pcs', 'roll', 'box', 'pack', 'set', 'lot', 'bundle', 'sheet', 'pair', 'tube'].includes(unit);
    };

    const isValidQuantityText = function (value, unit) {
        if (isWholeCountUnit(unit)) {
            return /^[1-9]\d*$/.test(value);
        }

        return /^(?:0|[1-9]\d*)(\.\d{1,2})?$/.test(value) && Number(value) > 0;
    };

    const cleanQuantityInput = function (field, unit) {
        if (!field) return;

        let value = field.value.replace(/[^\d.]/g, '');
        if (isWholeCountUnit(unit)) {
            value = value.replace(/\D/g, '');
        } else {
            const parts = value.split('.');
            const whole = parts.shift() || '';
            const decimal = parts.join('').slice(0, 2);
            value = whole === '' && (parts.length > 0 || decimal !== '')
                ? `0.${decimal}`
                : `${whole}${parts.length > 0 ? `.${decimal}` : ''}`;
        }

        if (field.value !== value) field.value = value;
    };

    const normalizeQuantityForUnit = function (field, unit) {
        if (!field || !isWholeCountUnit(unit)) return;
        const value = Number(field.value);
        if (Number.isInteger(value) && value > 0) {
            field.value = String(value);
        }
    };

    const updateCostEntryNumbers = function (form) {
        form.querySelectorAll('.costing-row').forEach(function (row, index) {
            const number = row.querySelector('[data-costing-row-number]');
            if (number) number.textContent = `Material ${index + 1}`;
            const removeButton = row.querySelector('[data-remove-costing-row]');
            if (removeButton) removeButton.hidden = false;
        });
    };

    const quantityErrorMessage = function (value, unit) {
        if (value.trim() === '') return 'Qty is required.';
        if (isWholeCountUnit(unit)) {
            return `Enter a whole number greater than 0 for ${unit || 'this unit'}.`;
        }
        if (/^(?:0|[1-9]\d*)\.\d{3,}$/.test(value)) {
            return 'Maximum 2 decimal places.';
        }
        return 'Qty must be greater than 0.';
    };

    const addCostingRow = function (form, type = 'material') {
        const rowsBox = form.querySelector('[data-costing-rows]');
        const firstRow = rowsBox?.querySelector('.costing-row');
        if (!rowsBox || !firstRow) {
            return null;
        }

        rowsBox.closest('details')?.setAttribute('open', '');

        const row = firstRow.cloneNode(true);
        delete row.dataset.costingValidationAttempted;
        row.classList.remove('is-shared-material-linked', 'is-waiting-material-decision');
        row.querySelectorAll('[data-shared-material-linked-feedback], [data-duplicate-material-error]').forEach(function (node) {
            node.remove();
        });
        row.querySelectorAll('input').forEach(function (field) {
            field.value = field.name === 'item_type[]' ? 'material' : '';
            clearFieldError(field);
            field.classList.remove('is-valid', 'is-invalid');
            delete field.dataset.validationTouched;
        });
        row.querySelectorAll('select').forEach(function (field) {
            field.selectedIndex = 0;
            clearFieldError(field);
            field.classList.remove('is-valid', 'is-invalid');
            delete field.dataset.validationTouched;
        });

        const typeField = row.querySelector('[name="item_type[]"]');
        if (typeField) {
            typeField.value = type;
        }

        rowsBox.appendChild(row);
        bindRow(form, row);
        updateCostEntryNumbers(form);
        syncTotal(form);
        saveFormDraft(form);
        updateSaveDraftState(form);

        return row;
    };

    const isValidGoogleDriveUrl = function (value) {
        if (value.trim() === '') return true;
        try {
            const url = new URL(value);
            if (url.protocol !== 'https:' || url.hostname.toLowerCase() !== 'drive.google.com') return false;
            const path = url.pathname;
            const sharedFile = /^\/file\/d\/[A-Za-z0-9_-]+(?:\/|$)/.test(path);
            const sharedFolder = /^\/drive\/(?:u\/\d+\/)?folders\/[A-Za-z0-9_-]+(?:\/|$)/.test(path);
            const sharedId = ['/open', '/uc'].includes(path) && /^[A-Za-z0-9_-]+$/.test(url.searchParams.get('id') || '');
            return sharedFile || sharedFolder || sharedId;
        } catch (error) {
            return false;
        }
    };

    const updateDriveUrlState = function (field, showError) {
        if (!field) return true;
        const feedback = field.closest('[data-inspection-evidence]')?.querySelector('[data-inspection-drive-feedback]');
        const value = field.value.trim();
        const valid = isValidGoogleDriveUrl(value);
        field.classList.toggle('is-valid', value !== '' && valid);
        field.classList.toggle('is-invalid', value !== '' && !valid && showError);
        if (feedback) {
            feedback.classList.toggle('is-valid', value !== '' && valid);
            feedback.classList.toggle('is-invalid', value !== '' && !valid && showError);
            feedback.textContent = value !== '' && !valid && showError
                ? 'Use a Google Drive file or folder link.'
                : '';
            feedback.hidden = feedback.textContent === '';
        }
        return valid;
    };

    const validateCosting = function (form, requireFinal) {
        let total = 0;
        let firstInvalid = null;
        const findings = form.querySelector('textarea[name="engineer_findings"]');

        clearCostingError(form);
        form.querySelectorAll('.is-invalid').forEach(function (field) {
            field.classList.remove('is-invalid');
        });
        form.querySelectorAll('.costing-field-error').forEach(function (field) {
            field.remove();
        });
        form.querySelectorAll('.is-invalid-total').forEach(function (field) {
            field.classList.remove('is-invalid-total');
        });

        const driveUrl = form.querySelector('[data-inspection-drive-url]');
        if (!updateDriveUrlState(driveUrl, true)) {
            firstInvalid = driveUrl;
        }

        const materialRows = Array.from(form.querySelectorAll('.costing-row'));

        materialRows.forEach(function (row) {
            if (requireFinal) row.dataset.costingValidationAttempted = 'true';
            const name = row.querySelector('input[name="item_name[]"]');
            const quantity = row.querySelector('input[name="quantity[]"]');
            const unit = row.querySelector('select[name="unit[]"]');
            const unitCost = row.querySelector('input[name="unit_cost[]"]');
            const nameValue = name?.value.trim() || '';
            const quantityText = quantity?.value.trim() || '';
            const quantityValue = Number(quantityText || 0);
            const unitValue = unit?.value.trim() || '';
            const unitCostText = moneyRawText(unitCost?.value || '');
            const materialPicker = row.querySelector('[data-material-picker]');
            const visiblePicker = row.querySelector('[data-material-combobox-input]');
            let materialPickerValue = materialPicker?.value || '';

            // Ibalik ang stock ID kapag valid ang nakikitang material name.
            // Para hindi red ang field dahil lang nawala ang hidden select value.
            if (materialPicker && materialPickerValue === '' && visiblePicker) {
                const exactOption = findExactStockMaterialOption(row, visiblePicker.value);
                if (exactOption) {
                    materialPicker.value = exactOption.value;
                    materialPickerValue = exactOption.value;
                    setLinkedMaterialState(row);
                    updateMaterialAvailability(row);
                }
            }

            const awaitingMaterialSelection = materialPickerValue === '';
            const rowHasValue = rowHasMeaningfulData(row);

            if (!rowHasValue && !requireFinal) {
                return;
            }

            // Kapag may laman ang row, kailangan pa rin makita ang blank PHP error
            // kahit nag-refresh at ibinalik ang draft.
            const costIsValid = requireFinal
                ? isValidCostText(unitCostText)
                : (unitCostText === '' ? !rowHasValue : isValidDraftCostText(unitCostText));
            if (isValidQuantityText(quantityText, unitValue) && costIsValid) {
                total += quantityValue * moneyNumber(unitCostText);
            }

            if (awaitingMaterialSelection) {
                window.EdgeMaterialSuggestions?.close(row.querySelector('[data-material-suggestion-field]'));
                const combobox = row.querySelector('[data-material-combobox]');
                combobox?.classList.remove('is-open');
                const comboboxList = combobox?.querySelector('[data-material-combobox-list]');
                if (comboboxList) {
                    comboboxList.hidden = true;
                    comboboxList.replaceChildren();
                }
                setFieldError(visiblePicker, 'Select a material first to continue.');
                firstInvalid = firstInvalid || visiblePicker;
                return;
            }

            if (nameValue === '') {
                if (name) name.dataset.validationTouched = 'true';
                setFieldError(name, 'Material name is required.');
                firstInvalid = firstInvalid || name;
            } else {
                const validMaterialName = updateManualMaterialNameState(row, true);
                if (!validMaterialName) {
                    const exactOption = findExactStockMaterialOption(row, nameValue);
                    const choiceButton = row.querySelector('[data-use-existing-material]');
                    firstInvalid = firstInvalid || (exactOption ? choiceButton : name);
                }
            }

            if (row.classList.contains('is-waiting-material-decision')) return;

            if (!isValidQuantityText(quantityText, unitValue)) {
                setFieldError(quantity, quantityErrorMessage(quantityText, unitValue));
                firstInvalid = firstInvalid || quantity;
            }

            if (!costIsValid) {
                setFieldError(unitCost, unitCostText === ''
                    ? 'Unit cost is required.'
                    : (requireFinal
                        ? costErrorMessage(unitCostText)
                        : 'Enter 0 or a valid amount with up to 2 decimal places.'));
                firstInvalid = firstInvalid || unitCost;
            }

            if (unitValue === '') {
                setFieldError(unit, 'Select a unit.');
                firstInvalid = firstInvalid || unit;
            }

        });

        const duplicateMaterialField = validateDuplicateMaterials(form, true);
        firstInvalid = firstInvalid || duplicateMaterialField;

        form.querySelectorAll('[data-direct-cost]').forEach(function (field) {
            const amountText = moneyRawText(field.value);
            if (!isValidDirectCostText(amountText)) {
                setFieldError(field, 'Enter 0 or a valid amount with up to 2 decimal places.');
                firstInvalid = firstInvalid || field;
                return;
            }
            total += moneyNumber(amountText);
        });

        const seenAssets = new Set();
        form.querySelectorAll('[data-asset-requirement-row]').forEach(function (row) {
            const asset = row.querySelector('select[name="asset_requirement_asset_id[]"]');
            const quantity = row.querySelector('input[name="asset_requirement_quantity[]"]');
            const assetId = asset?.value || '';
            const quantityText = quantity?.value.trim() || '';

            if (!assetRequirementHasMeaningfulData(row)) {
                return;
            }

            if (assetId === '') {
                setFieldError(asset, 'Select an asset.');
                firstInvalid = firstInvalid || asset;
            } else if (seenAssets.has(assetId)) {
                setFieldError(asset, 'This asset is already added.');
                firstInvalid = firstInvalid || asset;
            } else {
                seenAssets.add(assetId);
            }

            if (!/^[1-9]\d*$/.test(quantityText)) {
                setFieldError(quantity, 'Enter 1 or more.');
                firstInvalid = firstInvalid || quantity;
            }
        });

        if (findings) {
            clearFindingsSuccess(findings);
            if (hasMeaningfulFindings(findings.value)) {
                showFindingsSuccess(findings);
            } else if (requireFinal) {
                showFindingsError(findings);
                firstInvalid = firstInvalid || findings;
            }
        }

        if (requireFinal && total <= 0) {
            const totalBox = form.querySelector('[data-costing-total]');
            totalBox?.classList.add('is-invalid-total');
            firstInvalid = firstInvalid || totalBox;
        }

        const firstMarkedInvalid = form.querySelector('.is-invalid, .is-invalid-total');
        if (firstMarkedInvalid) {
            const invalidRow = firstMarkedInvalid.closest('.costing-row');
            const invalidName = invalidRow?.querySelector('input[name="item_name[]"]');
            const needsMaterialChoice = firstMarkedInvalid === invalidName
                && findExactStockMaterialOption(invalidRow, invalidName.value)
                && (invalidRow.querySelector('[data-non-stock-choice]')?.value || '') === '';
            firstInvalid = needsMaterialChoice
                ? invalidRow.querySelector('[data-use-existing-material]')
                : firstMarkedInvalid;
        }

        if (firstInvalid) {
            let parentSection = firstInvalid.closest('details');
            while (parentSection) {
                parentSection.setAttribute('open', '');
                parentSection = parentSection.parentElement?.closest('details') || null;
            }
            firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (typeof firstInvalid.focus === 'function'
                && !firstInvalid.matches('[data-material-combobox-input]')) {
                firstInvalid.focus();
            }
            return false;
        }

        return true;
    };

    const isCostingReadyForSubmit = function (form) {
        const findings = form.querySelector('textarea[name="engineer_findings"]');
        if (!findings || !hasMeaningfulFindings(findings.value)) return false;

        const rows = Array.from(form.querySelectorAll('.costing-row')).filter(rowHasMeaningfulData);
        const materialRowsAreValid = rows.every(function (row) {
            const name = row.querySelector('input[name="item_name[]"]')?.value.trim() || '';
            const quantity = row.querySelector('input[name="quantity[]"]')?.value.trim() || '';
            const unit = row.querySelector('select[name="unit[]"]')?.value || '';
            const unitCost = row.querySelector('input[name="unit_cost[]"]')?.value.trim() || '';
            return name !== ''
                && unit !== ''
                && isValidQuantityText(quantity, unit)
                && isValidCostText(unitCost)
                && updateManualMaterialDecision(row, false);
        });
        if (!materialRowsAreValid) return false;
        if (validateDuplicateMaterials(form, false)) return false;

        const directAmounts = Array.from(form.querySelectorAll('[data-direct-cost]'));
        if (!directAmounts.every(function (field) { return isValidDirectCostText(field.value.trim()); })) return false;

        const seenAssets = new Set();
        const assetRowsAreValid = Array.from(form.querySelectorAll('[data-asset-requirement-row]')).every(function (row) {
            if (!assetRequirementHasMeaningfulData(row)) return true;
            const assetId = row.querySelector('select[name="asset_requirement_asset_id[]"]')?.value || '';
            const quantity = row.querySelector('input[name="asset_requirement_quantity[]"]')?.value.trim() || '';
            if (assetId === '' || seenAssets.has(assetId) || !/^[1-9]\d*$/.test(quantity)) return false;
            seenAssets.add(assetId);
            return true;
        });
        if (!assetRowsAreValid) return false;

        const materialTotal = rows.reduce(function (sum, row) {
            return sum + Number(row.querySelector('input[name="quantity[]"]')?.value || 0)
                * moneyNumber(row.querySelector('input[name="unit_cost[]"]')?.value || 0);
        }, 0);
        const directTotal = directAmounts.reduce(function (sum, field) {
            return sum + moneyNumber(field.value);
        }, 0);
        return materialTotal + directTotal > 0;
    };

    const bindRow = function (form, row) {
        const typeField = row.querySelector('[name="item_type[]"]');
        let previousType = typeField?.value || 'material';
        setLinkedMaterialState(row);
        updateMaterialAvailability(row);
        updateManualMaterialNameState(row, false);
        normalizeQuantityForUnit(
            row.querySelector('input[name="quantity[]"]'),
            row.querySelector('select[name="unit[]"]')?.value || ''
        );

        const materialPicker = row.querySelector('[data-material-picker]');
        const materialNameField = row.querySelector('input[name="item_name[]"]');

        const showMissingFieldsAfterChoice = function () {
            if (row.dataset.costingValidationAttempted !== 'true') return;
            const quantity = row.querySelector('input[name="quantity[]"]');
            const unit = row.querySelector('select[name="unit[]"]');
            const cost = row.querySelector('input[name="unit_cost[]"]');
            const quantityText = quantity?.value.trim() || '';
            const unitValue = unit?.value || '';
            const costText = cost?.value.trim() || '';
            if (quantity && !quantity.disabled && !isValidQuantityText(quantityText, unitValue)) {
                setFieldError(quantity, quantityErrorMessage(quantityText, unitValue));
            }
            if (unit && !unit.disabled && unitValue === '') setFieldError(unit, 'Select a unit.');
            if (cost && !cost.disabled && !isValidCostText(costText)) {
                setFieldError(cost, costText === '' ? 'Unit cost is required.' : costErrorMessage(costText));
            }
        };

        row.addEventListener('edge:material-suggestion-selected', function (event) {
            const choiceField = row.querySelector('[data-non-stock-choice]');
            const suggestedName = String(event.detail?.name || '').trim();

            // Pangalan lang muna. Engineer pa rin ang pipili kung stock o non-stock.
            if (materialPicker) materialPicker.value = 'manual';
            if (materialNameField) materialNameField.value = suggestedName;
            if (choiceField) choiceField.value = '';
            setLinkedMaterialState(row);
            updateMaterialAvailability(row);
            updateManualMaterialNameState(row, false);
            validateDuplicateMaterials(form, true);
            syncTotal(form);
            saveFormDraft(form);
            updateSaveDraftState(form);
        });
        window.EdgeMaterialSuggestions?.bind(row);

        row.addEventListener('edge:non-stock-choice-reset', function () {
            updateManualMaterialNameState(row, false);
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        row.addEventListener('edge:material-row-merged', function () {
            updateCostEntryNumbers(form);
            validateDuplicateMaterials(form, true);
            syncTotal(form);
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        row.querySelector('[data-use-existing-material]')?.addEventListener('click', function () {
            const decision = row.querySelector('[data-manual-material-decision]');
            const option = Array.from(materialPicker?.options || []).find(function (item) {
                return item.value === decision?.dataset.materialId;
            });
            selectExistingMaterialOption(row, option);
            showMissingFieldsAfterChoice();
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        row.querySelector('[data-keep-non-stock]')?.addEventListener('click', function () {
            const choiceField = row.querySelector('[data-non-stock-choice]');
            if (choiceField) choiceField.value = 'keep';
            updateManualMaterialNameState(row, false);
            showMissingFieldsAfterChoice();
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        row.querySelector('[data-manual-material-decision]')?.addEventListener('focusout', function (event) {
            const decision = event.currentTarget;
            window.setTimeout(function () {
                if (!decision.contains(document.activeElement)) {
                    updateManualMaterialNameState(row, true);
                    updateSaveDraftState(form);
                }
            }, 0);
        });

        typeField?.addEventListener('change', function () {
            const nextType = typeField.value;
            const applyTypeChange = function () {
                typeField.value = nextType;
                previousType = nextType;
                resetRowForType(row);
                syncTotal(form);
                saveFormDraft(form);
                updateSaveDraftState(form);
            };
            if (costingRowHasCompletedData(row)) {
                typeField.value = previousType;
                openInspectionActionConfirm({
                    trigger: typeField,
                    title: 'Change Cost Type?',
                    message: 'Changing the type will clear the current row details.',
                    confirm: 'Change Type',
                    onConfirm: applyTypeChange,
                });
                return;
            }
            applyTypeChange();
        });

        row.querySelectorAll('[data-costing-decimal]').forEach(function (field) {
            window.EdgeValidationTiming?.bind(field);
            field.addEventListener('input', function () {
                if (field.name === 'quantity[]') {
                    const unit = row.querySelector('select[name="unit[]"]')?.value || '';
                    cleanQuantityInput(field, unit);
                } else if (field.name === 'unit_cost[]') {
                    const removedInvalidText = formatMoneyFieldWhileTyping(field);
                    const value = field.value.trim();
                    clearFieldError(field);
                    field.classList.remove('is-valid');
                    if (removedInvalidText && window.EdgeValidationTiming?.shouldShow(field)) {
                        setFieldError(field, 'Numbers only. Use up to 2 decimal places.');
                    } else if (value !== '' && !isValidCostText(value) && isValidDraftCostText(value) && window.EdgeValidationTiming?.shouldShow(field)) {
                        setFieldError(field, costErrorMessage(value));
                    } else if (isValidDraftCostText(value)) {
                        clearFieldError(field);
                        field.classList.toggle('is-valid', value !== '' && isValidCostText(value));
                    } else if (window.EdgeValidationTiming?.shouldShow(field)) {
                        setFieldError(field, 'Enter 0 or a valid amount with up to 2 decimal places.');
                    }
                }
                if (field.name === 'quantity[]') {
                    const value = field.value.trim();
                    const unit = row.querySelector('select[name="unit[]"]')?.value || '';
                    if (!isValidQuantityText(value, unit) && window.EdgeValidationTiming?.shouldShow(field) && rowHasMeaningfulData(row)) {
                        setFieldError(field, quantityErrorMessage(value, unit));
                    } else {
                        clearFieldError(field);
                        field.classList.toggle('is-valid', value !== '' && isValidQuantityText(value, unit));
                    }
                }
                clearCostingErrorWhenResolved(form);
                syncTotal(form);
                updateMaterialAvailability(row);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });

            field.addEventListener('blur', function () {
                normalizeDecimalField(field);
                const value = field.value.trim();
                const unit = row.querySelector('select[name="unit[]"]')?.value || '';
                const valid = field.name === 'unit_cost[]'
                    ? isValidCostText(value)
                    : isValidQuantityText(value, unit);
                if (valid && value !== '') {
                    clearFieldError(field);
                } else if (rowHasMeaningfulData(row)) {
                    setFieldError(field, field.name === 'unit_cost[]'
                        ? (value === '' ? 'Unit cost is required.' : costErrorMessage(value))
                        : quantityErrorMessage(value, unit));
                } else {
                    clearFieldError(field);
                }
                if (field.name === 'unit_cost[]' && valid) {
                    formatMoneyField(field);
                }
                syncTotal(form);
                updateMaterialAvailability(row);
            });
        });

        row.querySelector('[data-material-picker]')?.addEventListener('change', function (event) {
            const option = event.target.selectedOptions[0];
            const name = option?.getAttribute('data-name') || '';
            const unit = option?.getAttribute('data-unit') || '';
            const nameField = row.querySelector('input[name="item_name[]"]');
            const visiblePicker = row.querySelector('[data-material-combobox-input]');
            const unitField = row.querySelector('select[name="unit[]"]');
            const choiceField = row.querySelector('[data-non-stock-choice]');
            if (choiceField) choiceField.value = '';
            if (name && nameField) {
                nameField.value = name;
            }
            if (unit && unitField && Array.from(unitField.options).some((optionItem) => optionItem.value === unit)) {
                resetAmountsForStockUnit(row, unit);
                unitField.value = unit;
            }
            normalizeQuantityForUnit(row.querySelector('input[name="quantity[]"]'), unitField?.value || '');
            if (!name) {
                if (nameField) nameField.value = '';
                if (unitField) unitField.selectedIndex = 0;
                const quantityField = row.querySelector('input[name="quantity[]"]');
                const costField = row.querySelector('input[name="unit_cost[]"]');
                const notesField = row.querySelector('input[name="notes[]"]');
                if (quantityField) quantityField.value = '';
                if (costField) costField.value = '';
                if (notesField) notesField.value = '';
            }
            setLinkedMaterialState(row);
            if (nameField) {
                delete nameField.dataset.validationTouched;
                nameField.classList.remove('is-valid');
            }
            if (name) {
                clearFieldError(visiblePicker);
                if (visiblePicker) delete visiblePicker.dataset.validationTouched;
            }
            updateManualMaterialNameState(row, false);
            if (materialPicker?.value === 'manual' && row.dataset.costingValidationAttempted === 'true') {
                [nameField, row.querySelector('input[name="quantity[]"]'), unitField, row.querySelector('input[name="unit_cost[]"]')].forEach(clearFieldError);
                if (nameField) nameField.dataset.validationTouched = 'true';
                updateManualMaterialNameState(row, true);
                showMissingFieldsAfterChoice();
            }
            const duplicateMaterialField = validateDuplicateMaterials(form, true);
            syncMaterialComboboxText();
            window.EdgeMaterialSuggestions?.close(row.querySelector('[data-material-suggestion-field]'));
            updateMaterialAvailability(row);
            syncTotal(form);
            if (name && !duplicateMaterialField) {
                row.querySelector('input[name="quantity[]"]')?.focus();
            }
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        row.querySelector('select[name="unit[]"]')?.addEventListener('change', function (event) {
            const quantity = row.querySelector('input[name="quantity[]"]');
            normalizeQuantityForUnit(quantity, event.target.value);
            const value = quantity?.value.trim() || '';
            if (value !== '') {
                if (isValidQuantityText(value, event.target.value)) {
                    clearFieldError(quantity);
                } else {
                    setFieldError(quantity, quantityErrorMessage(value, event.target.value));
                }
            }
            syncTotal(form);
            updateMaterialAvailability(row);
        });

        row.querySelector('select[name="unit[]"]')?.addEventListener('blur', function (event) {
            if (rowHasMeaningfulData(row) && event.target.value === '') {
                setFieldError(event.target, 'Select a unit.');
            }
        });

        row.querySelectorAll('input, select').forEach(function (field) {
            field.addEventListener('input', function () {
                if (field.name === 'item_name[]' || field.name === 'notes[]') {
                    updateManualMaterialNameState(row, field.dataset.validationTouched === 'true');
                } else if (!field.matches('[data-costing-decimal]')) {
                    clearFieldError(field);
                }
                if (field.name === 'item_name[]' && (field.dataset.validationTouched === 'true' || form.querySelector('[data-duplicate-material-error]'))) validateDuplicateMaterials(form, true);
                clearCostingErrorWhenResolved(form);
                updateMaterialAvailability(row);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });

            field.addEventListener('change', function () {
                if (field.matches('select[name="unit[]"][data-locked]')) {
                    const option = row.querySelector('[data-material-picker]')?.selectedOptions[0];
                    field.value = option?.getAttribute('data-unit') || field.value;
                }
                if (field.name === 'item_name[]' || field.name === 'notes[]') {
                    updateManualMaterialNameState(row, field.dataset.validationTouched === 'true');
                } else {
                    clearFieldError(field);
                }
                if (field.name === 'item_name[]') validateDuplicateMaterials(form, true);
                clearCostingErrorWhenResolved(form);
                updateMaterialAvailability(row);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });
        });

        row.querySelector('input[name="item_name[]"]')?.addEventListener('blur', function (event) {
            event.target.dataset.validationTouched = 'true';
            updateManualMaterialNameState(row, true);
            validateDuplicateMaterials(form, true);
        });

        row.querySelector('input[name="notes[]"]')?.addEventListener('blur', function (event) {
            event.target.dataset.validationTouched = 'true';
            updateManualMaterialNameState(row, true);
        });

        row.querySelector('[data-remove-costing-row]')?.addEventListener('click', function () {
            const removeRow = function () {
                const rows = form.querySelectorAll('.costing-row');
                if (rows.length <= 1) {
                    // Ibalik ang huling row sa blank na default material row.
                    resetRowForType(row);
                } else {
                    row.remove();
                }
                updateCostEntryNumbers(form);
                validateDuplicateMaterials(form, true);
                syncTotal(form);
                saveFormDraft(form);
                updateSaveDraftState(form);
            };
            if (rowHasMeaningfulData(row)) {
                openInspectionActionConfirm({
                    trigger: this,
                    title: 'Remove Material?',
                    message: 'This material row has entered details. Remove it?',
                    confirm: 'Remove',
                    onConfirm: removeRow,
                });
                return;
            }
            removeRow();
        });
    };

    const bindInspectionEvidence = function (form) {
        const evidence = form.querySelector('[data-inspection-evidence]');
        const photoInput = evidence?.querySelector('[data-inspection-photo-input]');
        const preview = evidence?.querySelector('[data-inspection-photo-preview]');
        const feedback = evidence?.querySelector('[data-inspection-photo-feedback]');
        const photoLimit = evidence?.querySelector('[data-inspection-photo-limit]');
        const photoAdd = evidence?.querySelector('[data-inspection-photo-add]');
        const driveUrl = evidence?.querySelector('[data-inspection-drive-url]');
        if (!evidence) return;

        let savedPhotoCount = Number.parseInt(evidence.dataset.savedPhotoCount || '0', 10) || 0;
        let previewUrls = [];

        const syncPhotoUploadState = function () {
            if (!photoInput) return;
            const atLimit = savedPhotoCount >= 3;
            photoInput.disabled = atLimit || evidence.dataset.photoUploading === 'true';
            if (photoAdd) photoAdd.hidden = atLimit;
            if (photoLimit) photoLimit.hidden = !atLimit;
        };

        const clearPreviewUrls = function () {
            previewUrls.forEach(function (url) { URL.revokeObjectURL(url); });
            previewUrls = [];
        };

        const setPhotoUploadNavigationState = function (isSaving) {
            const root = document.documentElement;
            root.classList.toggle('inspection-photo-uploading', isSaving);
            document.querySelectorAll('.inspection-details-back, .sidebar--engineer a[href], .brand-title-link, a[href*="/LOGIN/php/logout.php"]').forEach(function (link) {
                link.classList.toggle('inspection-navigation-is-busy', isSaving);
                if (isSaving) {
                    link.setAttribute('aria-disabled', 'true');
                } else {
                    link.removeAttribute('aria-disabled');
                }
            });
        };

        const appendSavedPhotos = function (photos) {
            if (!Array.isArray(photos) || photos.length === 0) return;
            let savedBox = evidence.querySelector('.inspection-evidence__saved');
            if (!savedBox) {
                savedBox = document.createElement('div');
                savedBox.className = 'inspection-evidence__saved';
                savedBox.setAttribute('aria-label', 'Saved inspection photos');
                const photoArea = evidence.querySelector('[data-inspection-photo-area]');
                if (!photoArea) return;
                photoArea.insertBefore(savedBox, photoAdd || null);
            }

            photos.forEach(function (photo) {
                const card = document.createElement('figure');
                const image = document.createElement('img');
                const caption = document.createElement('figcaption');
                const remove = document.createElement('button');
                card.dataset.savedEvidenceId = String(photo.id || '');
                image.src = photo.url;
                image.alt = 'Saved inspection evidence';
                image.dataset.inspectionPhotoLightbox = '';
                image.dataset.photoName = photo.name || 'Inspection photo';
                image.setAttribute('role', 'button');
                image.tabIndex = 0;
                caption.textContent = photo.name || 'Inspection photo';
                remove.type = 'button';
                remove.dataset.removeSavedPhoto = '';
                remove.textContent = 'Remove';
                card.append(image, caption, remove);
                savedBox.appendChild(card);
            });
        };

        const setPhotoFiles = function (files) {
            if (!photoInput || typeof DataTransfer === 'undefined') return;
            const transfer = new DataTransfer();
            files.forEach(function (file) { transfer.items.add(file); });
            photoInput.files = transfer.files;
        };

        const renderPhotoPreview = function () {
            if (!photoInput || !preview) return;
            clearPreviewUrls();
            preview.innerHTML = '';

            Array.from(photoInput.files || []).forEach(function (file, index) {
                const card = document.createElement('figure');
                const image = document.createElement('img');
                const caption = document.createElement('figcaption');
                const remove = document.createElement('button');
                const previewUrl = URL.createObjectURL(file);
                previewUrls.push(previewUrl);
                image.src = previewUrl;
                image.alt = 'Selected inspection photo';
                image.dataset.inspectionPhotoLightbox = '';
                image.dataset.photoName = file.name;
                image.setAttribute('role', 'button');
                image.tabIndex = 0;
                caption.textContent = file.name;
                remove.type = 'button';
                remove.textContent = 'Remove';
                remove.addEventListener('click', function () {
                    const remaining = Array.from(photoInput.files || []).filter(function (_, fileIndex) {
                        return fileIndex !== index;
                    });
                    setPhotoFiles(remaining);
                    renderPhotoPreview();
                    updateSaveDraftState(form);
                });
                card.append(image, caption, remove);
                preview.appendChild(card);
            });
        };

        const deleteSavedPhoto = function (button) {
            const card = button.closest('[data-saved-evidence-id]');
            const evidenceId = card?.dataset.savedEvidenceId || '';
            if (!card || !evidenceId) return;

            const data = new FormData();
            data.set('csrf_token', form.querySelector('input[name="csrf_token"]')?.value || '');
            data.set('inspection_id', form.querySelector('input[name="inspection_id"]')?.value || '');
            data.set('evidence_action', 'delete_photo');
            data.set('evidence_id', evidenceId);
            button.disabled = true;
            button.textContent = 'Removing...';

            fetch(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: data,
            })
                .then(function (response) {
                    return parseInspectionJsonResponse(response, 'Unable to remove the photo. Please try again.');
                })
                .then(function (payload) {
                    const savedBox = card.parentElement;
                    card.remove();
                    savedPhotoCount = Math.max(0, savedPhotoCount - 1);
                    evidence.dataset.savedPhotoCount = String(savedPhotoCount);
                    if (savedBox && !savedBox.querySelector('figure')) savedBox.remove();
                    syncPhotoUploadState();
                    window.EdgeInlineFeedback?.show(feedback, payload.message || 'Photo removed.', 'inspection-evidence__feedback is-saved', 4000);
                })
                .catch(function (error) {
                    button.disabled = false;
                    button.textContent = 'Remove';
                    window.EdgeInlineFeedback?.show(feedback, error.message || 'Unable to remove the photo.', 'inspection-evidence__feedback is-error');
                });
        };

        evidence.addEventListener('click', function (event) {
            const button = event.target.closest('[data-remove-saved-photo]');
            if (!button) return;
            deleteSavedPhoto(button);
        });

        // Huwag lumipat ng page habang may photo upload pa.
        if (form.dataset.photoNavigationBlockBound !== '1') {
            form.dataset.photoNavigationBlockBound = '1';
            document.addEventListener('click', function (event) {
                if (!document.documentElement.classList.contains('inspection-photo-uploading')) return;
                const link = event.target.closest('.inspection-details-back, .sidebar--engineer a[href], .brand-title-link');
                if (!link) return;
                event.preventDefault();
                event.stopImmediatePropagation();
            }, true);
        }

        photoInput?.addEventListener('change', function () {
            const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
            const selected = Array.from(photoInput.files || []);
            const invalidType = selected.some(function (file) { return !allowedTypes.includes(file.type); });
            const tooLarge = selected.some(function (file) { return file.size > 2 * 1024 * 1024; });
            const tooMany = savedPhotoCount + selected.length > 3;
            let message = '';
            if (tooMany) message = `You can add ${Math.max(0, 3 - savedPhotoCount)} more photo(s) only.`;
            else if (tooLarge) message = 'Each photo must be 2 MB or smaller.';
            else if (invalidType) message = 'Use JPG, PNG, or WEBP photos only.';

            if (message !== '') {
                photoInput.value = '';
                window.EdgeInlineFeedback?.show(feedback, message, 'inspection-evidence__feedback is-error');
            } else {
                window.EdgeInlineFeedback?.hide(feedback);
            }
            renderPhotoPreview();
            updateSaveDraftState(form);
            if (message === '' && selected.length > 0) {
                form.inspectionPhotoSavePromise = form.savePendingInspectionPhotos?.();
            }
        });

        // Photo ay agad sine-save para hindi mawala kapag lumipat ng page.
        form.savePendingInspectionPhotos = function () {
            const files = Array.from(photoInput?.files || []);
            if (!photoInput || files.length === 0) return Promise.resolve(true);

            const data = new FormData();
            data.set('csrf_token', form.querySelector('input[name="csrf_token"]')?.value || '');
            data.set('inspection_id', form.querySelector('input[name="inspection_id"]')?.value || '');
            data.set('evidence_action', 'upload_photos');
            files.forEach(function (file) { data.append('inspection_photos[]', file); });
            evidence.dataset.photoUploading = 'true';
            photoInput.disabled = true;
            setPhotoUploadNavigationState(true);
            window.EdgeInlineFeedback?.show(feedback, 'Saving photo...', 'inspection-evidence__feedback is-saving');

            return fetch(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: data,
            })
                .then(function (response) {
                    return parseInspectionJsonResponse(response, 'Unable to save the selected photo. Please try again.');
                })
                .then(function (payload) {
                    appendSavedPhotos(payload.photos || []);
                    savedPhotoCount += (payload.photos || []).length;
                    evidence.dataset.savedPhotoCount = String(savedPhotoCount);
                    photoInput.value = '';
                    clearPreviewUrls();
                    if (preview) preview.innerHTML = '';
                    window.EdgeInlineFeedback?.show(feedback, payload.message || 'Photo saved as draft.', 'inspection-evidence__feedback is-saved', 4000);
                    return true;
                })
                .catch(function (error) {
                    const isDuplicate = error.message === 'This photo is already added.';
                    if (isDuplicate) {
                        photoInput.value = '';
                        clearPreviewUrls();
                        if (preview) preview.innerHTML = '';
                        updateSaveDraftState(form);
                    }
                    window.EdgeInlineFeedback?.show(feedback, isDuplicate
                        ? error.message
                        : 'Photo not saved. ' + (error.message || 'Please try again.'), 'inspection-evidence__feedback is-error');
                    return false;
                })
                .finally(function () {
                    evidence.dataset.photoUploading = 'false';
                    setPhotoUploadNavigationState(false);
                    syncPhotoUploadState();
                });
        };

        syncPhotoUploadState();
        window.EdgeValidationTiming?.bind(driveUrl);
        driveUrl?.addEventListener('input', function () {
            updateDriveUrlState(driveUrl, window.EdgeValidationTiming?.shouldShow(driveUrl));
            saveFormDraft(form);
            updateSaveDraftState(form);
        });
        driveUrl?.addEventListener('blur', function () {
            updateDriveUrlState(driveUrl, true);
        });
        updateDriveUrlState(driveUrl, false);
    };

    const bindInspectionDraftAutoSave = function (form) {
        if (form.dataset.draftAutoSaveBound === '1') return;
        form.dataset.draftAutoSaveBound = '1';

        const saveNow = function () {
            if (form.dataset.isSaving === 'true') return;
            flushFormDraft(form);
        };

        document.addEventListener('click', function (event) {
            const link = event.target.closest('.inspection-details-back, .sidebar--engineer a[href], .brand-title-link, a[href*="/LOGIN/php/logout.php"]');
            if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            if (link.classList.contains('inspection-navigation-is-busy')) return;
            if (isFormDirty(form) && form.dataset.isSaving !== 'true') {
                event.preventDefault();
                openInspectionActionConfirm({
                    trigger: link,
                    title: 'Leave this inspection?',
                    message: 'Your latest changes are saved as a draft.',
                    confirm: 'Leave & Keep Draft',
                    secondaryConfirm: 'Discard Changes',
                    secondaryDestructive: true,
                    onConfirm: function () {
                        saveNow();
                        window.location.assign(link.href);
                    },
                    onSecondaryConfirm: function () {
                        window.SharedFormDraft?.remove(storageKeyForForm(form));
                        window.location.assign(link.href);
                    },
                });
                return;
            }
            saveNow();
        });

        window.addEventListener('pagehide', saveNow);
        window.addEventListener('edge:logout-complete', saveNow);
    };

    const bindCostingForm = function (form) {
        if (!form || form.dataset.costingHandlersBound === '1') {
            return;
        }
        form.dataset.costingHandlersBound = '1';

        // Huwag ipakita ang lumang browser draft sa locked report.
        if (form.classList.contains('inspection-costing-form--readonly')) {
            window.SharedFormDraft?.remove(storageKeyForForm(form));
            syncTotal(form);
            return;
        }

        form.querySelectorAll('.costing-row').forEach(function (row) {
            bindRow(form, row);
        });
        updateCostEntryNumbers(form);
        form.querySelectorAll('[data-asset-requirement-row]').forEach(function (row) {
            bindAssetRequirementRow(form, row);
        });
        bindInspectionEvidence(form);
        bindInspectionDraftAutoSave(form);

        // Kunin muna ang saved server values bago mag-restore ng unsaved browser draft.
        form.dataset.savedSnapshot = formSnapshot(form);
        const draftWasRestored = restoreFormDraft(form);
        updateCostEntryNumbers(form);
        if (draftWasRestored) {
            // Ibalik din ang error state ng dating invalid na draft fields.
            validateCosting(form, false);
            // Ang na-restore na draft ang baseline ng button, pero server baseline ay hindi binabago.
            form.dataset.draftBaselineSnapshot = formSnapshot(form);
            const restoreNoticeKey = storageKeyForForm(form) + '.restoreNotice';
            if (window.sessionStorage.getItem(restoreNoticeKey) !== '1' && typeof window.showToast === 'function') {
                window.showToast('Unsaved inspection draft restored.', 'info');
                window.sessionStorage.setItem(restoreNoticeKey, '1');
            }
        }

        form.querySelectorAll('[data-direct-cost]').forEach(function (field) {
            window.EdgeValidationTiming?.bind(field);
            field.addEventListener('input', function () {
                const removedInvalidText = formatMoneyFieldWhileTyping(field);
                const amount = field.value.trim();
                clearFieldError(field);
                field.classList.remove('is-valid');
                if (removedInvalidText && window.EdgeValidationTiming?.shouldShow(field)) {
                    setFieldError(field, 'Numbers only. Use up to 2 decimal places.');
                } else if (isValidDirectCostText(amount)) {
                    clearFieldError(field);
                    field.classList.toggle('is-valid', amount !== '');
                } else if (window.EdgeValidationTiming?.shouldShow(field)) {
                    setFieldError(field, 'Enter 0 or a valid amount with up to 2 decimal places.');
                }
                clearCostingErrorWhenResolved(form);
                syncTotal(form);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });
            field.addEventListener('blur', function () {
                normalizeDecimalField(field);
                const amount = field.value.trim();
                if (isValidDirectCostText(amount)) {
                    clearFieldError(field);
                    formatMoneyField(field);
                } else {
                    setFieldError(field, 'Enter 0 or a valid amount with up to 2 decimal places.');
                }
                syncTotal(form);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });
        });

        form.querySelectorAll('input[name="unit_cost[]"], [data-direct-cost]').forEach(formatMoneyField);

        form.querySelector('[data-add-costing-row]')?.addEventListener('click', function () {
            addCostingRow(form);
        });

        form.querySelector('[data-add-asset-requirement]')?.addEventListener('click', function () {
            addAssetRequirementRow(form);
            saveFormDraft(form);
            updateSaveDraftState(form);
        });

        form.querySelector('[data-save-draft]')?.addEventListener('click', function (event) {
            if (form.dataset.isSaving === 'true') {
                event.preventDefault();
                event.stopPropagation();
                return;
            }
            if (!isFormDirty(form)) {
                event.preventDefault();
                event.stopPropagation();
                window.showToast?.('No changes to save.', 'neutral');
            }
        });

        form.querySelectorAll('textarea').forEach(function (field) {
            field.addEventListener('input', function () {
                if (field.name === 'engineer_findings') {
                    updateFindingsCount(form);
                    if (hasMeaningfulFindings(field.value)) {
                        validateFindingsField(field, false);
                    } else if (field.dataset.touched === 'true' || field.dataset.findingsErrorShown === 'true' || form.dataset.validationAttempted === 'true') {
                        validateFindingsField(field, true);
                    } else {
                        showFindingsNeutral(field);
                    }
                } else {
                    clearFieldError(field);
                }
                clearCostingErrorWhenResolved(form);
                saveFormDraft(form);
                updateSaveDraftState(form);
            });
        });
        updateFindingsCount(form);

        const findings = form.querySelector('textarea[name="engineer_findings"]');
        window.EdgeValidationTiming?.bind(findings);
        findings?.addEventListener('blur', function () {
            findings.dataset.touched = 'true';
            validateFindingsField(findings, true);
            clearCostingErrorWhenResolved(form);
            updateSaveDraftState(form);
        });
        if (findings) {
            if (hasMeaningfulFindings(findings.value)) {
                validateFindingsField(findings, false);
            } else if (findings.value.trim() !== '') {
                // Ipakita agad ang error sa dating draft na may maling laman.
                validateFindingsField(findings, true);
            } else {
                showFindingsNeutral(findings);
            }
        }

        form.addEventListener('submit', function (event) {
            if (form.dataset.isSaving === 'true') {
                event.preventDefault();
                return;
            }

            const action = event.submitter?.value || 'save_draft';
            const isFinalSubmit = action === 'submit_to_admin';

            if (isFinalSubmit
                && form.dataset.returnedRevision === 'true'
                && !isFormDirty(form)
                && form.dataset.revisionHasSavedChanges !== 'true') {
                event.preventDefault();
                const reportField = form.querySelector('textarea[name="engineer_findings"]');
                reportField?.closest('details')?.setAttribute('open', '');
                reportField?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                reportField?.focus();
                return;
            }

            if (!isFinalSubmit && !isFormDirty(form)) {
                event.preventDefault();
                updateSaveDraftState(form);
                window.showToast?.('No changes to save.', 'neutral');
                return;
            }

            form.querySelectorAll('[data-costing-decimal]').forEach(normalizeDecimalField);
            form.dataset.validationAttempted = 'true';

            // Draft na may kulang na field: i-save muna sa browser at huwag i-block.
            if (!isFinalSubmit && !validateCosting(form, false)) {
                if (hasUserDraftContent(form)) {
                    event.preventDefault();
                    saveFormDraft(form);
                    updateSaveDraftState(form);
                    window.sessionStorage.setItem('engineer.siteInspection.draftSavedNotice', '1');
                    window.setTimeout(function () {
                        window.location.href = '/codesamplecaps/ENGINEER/dashboards/site_inspections.php';
                    }, 200);
                }
                return;
            }

            // Draft ay puwedeng kulang o may error. Final submit lang ang required na valid.
            if (isFinalSubmit && !validateCosting(form, true)) {
                event.preventDefault();
                return;
            }

            if (isFinalSubmit && form.dataset.submitConfirmed !== 'true') {
                event.preventDefault();
                const currentTotals = syncTotal(form);
                const materialTotal = currentTotals.categoryTotals.material || 0;
                openInspectionActionConfirm({
                    trigger: event.submitter,
                    title: 'Submit report to Admin?',
                    message: 'Please review the total before sending. You cannot edit this report while Admin is reviewing it.',
                    confirm: 'Submit to Admin',
                    summary: {
                        materials: money.format(materialTotal),
                        otherCosts: money.format(Math.max(0, currentTotals.total - materialTotal)),
                        total: money.format(currentTotals.total),
                    },
                    onConfirm: function () {
                        form.dataset.submitConfirmed = 'true';
                        submitCostingToAdmin(form, event.submitter);
                    },
                });
                return;
            }

            if (!isFinalSubmit) {
                const saveButton = form.querySelector('[data-save-draft]');
                if (saveButton) {
                    form.dataset.isSaving = 'true';
                    saveButton.disabled = true;
                    saveButton.classList.remove('is-disabled');
                    saveButton.classList.add('is-loading');
                    saveButton.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Saving...';
                }
            }
        });

        syncTotal(form);
        updateSaveDraftState(form);
    };

    // Sa details page lang i-restore ang draft para hindi mag-warning ang list page.
    if (isInspectionDetailsPage) {
        document.querySelectorAll('[data-costing-form]').forEach(bindCostingForm);
    }

    const activateInspectionTab = function (modal, nextTab) {
        if (!modal || !nextTab) return;

        const requestedButton = modal.querySelector('[data-inspection-tab="' + nextTab + '"]');
        if (!requestedButton || requestedButton.disabled) {
            nextTab = 'details';
        }

        window.localStorage.setItem(`${activeTabKey}.${modal.id}`, nextTab);
        const modalPanel = modal.querySelector('.inspection-modal__panel');
        if (modalPanel) {
            modalPanel.scrollTop = 0;
        }

        modal.querySelectorAll('[data-inspection-tab]').forEach(function (button) {
            const isActive = button.getAttribute('data-inspection-tab') === nextTab;
            button.classList.toggle('is-active', isActive);
            button.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });
        modal.querySelectorAll('[data-inspection-tab-panel]').forEach(function (panel) {
            panel.hidden = panel.getAttribute('data-inspection-tab-panel') !== nextTab;
        });
        modal.classList.remove('is-restoring-tab');
        modal.querySelectorAll('[data-inspection-report-actions]').forEach(function (actions) {
            actions.hidden = nextTab !== 'report';
        });
        if (nextTab === 'report' && !modal.hidden && !document.hidden) {
            const inspectionId = Number.parseInt(modal.id.replace(/^inspectionModal/, ''), 10);
            if (inspectionId > 0) {
                document.dispatchEvent(new CustomEvent('edge:inspection-report-opened', {
                    detail: { inspectionId: inspectionId },
                }));
            }
        }
    };

    document.addEventListener('click', function (event) {
        const tab = event.target.closest('[data-inspection-tab]');
        if (!tab) return;

        activateInspectionTab(tab.closest('.inspection-modal'), tab.getAttribute('data-inspection-tab'));
    });

    const inspectionActionConfirmModal = document.querySelector('[data-inspection-action-confirm-modal]');
    const inspectionActionConfirmTitle = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-title]');
    const inspectionActionConfirmMessage = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-message]');
    const inspectionActionConfirmSummary = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-summary]');
    const inspectionActionConfirmMaterials = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-materials]');
    const inspectionActionConfirmOtherCosts = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-other-costs]');
    const inspectionActionConfirmTotal = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-total]');
    const inspectionActionConfirmReasonWrap = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-reason-wrap]');
    const inspectionActionConfirmReason = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-reason]');
    const inspectionActionConfirmReasonError = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-reason-error]');
    const inspectionActionConfirmCancel = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-cancel]');
    const inspectionActionConfirmSubmit = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-submit]');
    const inspectionActionConfirmClose = inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-close]');
    let pendingInspectionActionConfirm = null;
    const inspectionActionConfirmController = window.SharedModalController?.create({
        modal: inspectionActionConfirmModal,
        canClose: function () {
            return inspectionActionConfirmModal?.dataset.submitting !== 'true';
        },
        onClose: function () {
            pendingInspectionActionConfirm = null;
        },
    });

    const closeInspectionActionConfirm = function (returnFocus) {
        if (!inspectionActionConfirmModal || inspectionActionConfirmModal.dataset.submitting === 'true') return;
        inspectionActionConfirmController?.close({ restoreFocus: returnFocus });
        pendingInspectionActionConfirm = null;
    };

    const openInspectionActionConfirm = function (options) {
        if (!inspectionActionConfirmModal || inspectionActionConfirmModal.dataset.submitting === 'true') return;
        pendingInspectionActionConfirm = options;
        inspectionActionConfirmTitle.textContent = options.title;
        inspectionActionConfirmMessage.textContent = options.message;
        inspectionActionConfirmSubmit.textContent = options.confirm;
        const hasSecondaryAction = typeof options.onSecondaryConfirm === 'function';
        inspectionActionConfirmCancel.hidden = false;
        inspectionActionConfirmCancel.textContent = hasSecondaryAction
            ? (options.secondaryConfirm || 'Cancel')
            : 'Cancel';
        inspectionActionConfirmCancel.classList.toggle('inspection-action-confirm__discard', Boolean(options.secondaryDestructive));
        inspectionActionConfirmSubmit.classList.toggle('inspection-action-confirm__save-draft', hasSecondaryAction);
        inspectionActionConfirmSubmit.classList.toggle('inspection-action-confirm__hold', Boolean(options.holdAction));
        inspectionActionConfirmClose.hidden = Boolean(options.hideClose);
        if (inspectionActionConfirmSummary) {
            inspectionActionConfirmSummary.hidden = !options.summary;
        }
        if (options.summary) {
            inspectionActionConfirmMaterials.textContent = options.summary.materials;
            inspectionActionConfirmOtherCosts.textContent = options.summary.otherCosts;
            inspectionActionConfirmTotal.textContent = options.summary.total;
        }
        if (inspectionActionConfirmReasonWrap) {
            inspectionActionConfirmReasonWrap.hidden = !Boolean(options.requiresReason);
        }
        if (inspectionActionConfirmReason) {
            inspectionActionConfirmReason.value = '';
            inspectionActionConfirmReason.setAttribute('aria-invalid', 'false');
        }
        if (inspectionActionConfirmReasonError) {
            inspectionActionConfirmReasonError.textContent = '';
            inspectionActionConfirmReasonError.hidden = true;
        }
        inspectionActionConfirmSubmit.disabled = false;
        inspectionActionConfirmCancel.disabled = false;
        inspectionActionConfirmController?.open({
            trigger: options.trigger,
            focus: options.requiresReason ? inspectionActionConfirmReason : inspectionActionConfirmCancel,
        });
    };

    inspectionActionConfirmCancel?.addEventListener('click', function () {
        const action = pendingInspectionActionConfirm;
        if (action?.onSecondaryConfirm) {
            if (inspectionActionConfirmModal?.dataset.submitting === 'true') return;
            inspectionActionConfirmModal.dataset.submitting = 'true';
            inspectionActionConfirmCancel.disabled = true;
            inspectionActionConfirmSubmit.disabled = true;
            Promise.resolve()
                .then(function () { return action.onSecondaryConfirm(); })
                .then(function (success) {
                    if (success !== false) {
                        inspectionActionConfirmController?.close({ restoreFocus: false, force: true });
                        pendingInspectionActionConfirm = null;
                    }
                })
                .finally(function () {
                    if (!inspectionActionConfirmModal.hidden) {
                        inspectionActionConfirmCancel.disabled = false;
                        inspectionActionConfirmSubmit.disabled = false;
                    }
                    inspectionActionConfirmModal.dataset.submitting = '';
                });
            return;
        }
        closeInspectionActionConfirm(true);
    });
    inspectionActionConfirmModal?.querySelector('[data-inspection-action-confirm-close]')?.addEventListener('click', function () {
        closeInspectionActionConfirm(true);
    });
    inspectionActionConfirmReason?.addEventListener('input', function () {
        inspectionActionConfirmReason.setAttribute('aria-invalid', 'false');
        if (inspectionActionConfirmReasonError) {
            inspectionActionConfirmReasonError.textContent = '';
            inspectionActionConfirmReasonError.hidden = true;
        }
    });
    inspectionActionConfirmSubmit?.addEventListener('click', function () {
        const action = pendingInspectionActionConfirm;
        if (!action || inspectionActionConfirmModal?.dataset.submitting === 'true') return;
        const reason = inspectionActionConfirmReason?.value.trim() || '';
        if (action.requiresReason && (reason.match(/\p{L}/gu) || []).length < 5) {
            inspectionActionConfirmReason?.setAttribute('aria-invalid', 'true');
            if (inspectionActionConfirmReasonError) {
                inspectionActionConfirmReasonError.textContent = 'Enter a hold reason with at least 5 letters.';
                inspectionActionConfirmReasonError.hidden = false;
            }
            inspectionActionConfirmReason?.focus();
            return;
        }
        inspectionActionConfirmModal.dataset.submitting = 'true';
        inspectionActionConfirmCancel.disabled = true;
        inspectionActionConfirmSubmit.disabled = true;
        inspectionActionConfirmSubmit.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Processing...';
        if (action.holdAction) {
            window.edgeActionLoading?.show({ title: 'Putting inspection on hold...', message: 'Please wait.' });
        }
        Promise.resolve()
            .then(function () { return action.onConfirm(reason); })
            .then(function (success) {
                if (success !== false) {
                    inspectionActionConfirmController?.close({ restoreFocus: false, force: true });
                    pendingInspectionActionConfirm = null;
                }
            })
            .finally(function () {
                if (action.holdAction) window.edgeActionLoading?.hide();
                if (!inspectionActionConfirmModal.hidden) {
                    inspectionActionConfirmCancel.disabled = false;
                    inspectionActionConfirmSubmit.disabled = false;
                    inspectionActionConfirmSubmit.textContent = action.confirm;
                }
                inspectionActionConfirmModal.dataset.submitting = '';
            });
    });

    const parseInspectionJsonResponse = function (response, fallbackMessage) {
        return response.text().then(function (text) {
            let payload = {};
            try {
                payload = text ? JSON.parse(text) : {};
            } catch (error) {
                throw new Error('The server returned an invalid response. Please try again.');
            }
            if (!response.ok || payload.success !== true) {
                throw new Error(payload.message || fallbackMessage);
            }
            return payload;
        });
    };

    const applyWorkflowFallback = function (form, payload) {
        const card = form.closest('.inspection-card');
        const status = payload?.status || '';
        if (!card || !status) return;

        const statusNode = card.querySelector('.inspection-status');
        if (statusNode) {
            const displayStatus = status === 'Submitted' ? 'Waiting for Admin' : status;
            statusNode.dataset.status = displayStatus;
            statusNode.textContent = displayStatus;
        }

        const steps = Array.from(card.querySelectorAll('.inspection-workflow__step'));
        const progressIndexByStatus = {
            Assigned: 0,
            Acknowledged: 0,
            Ongoing: 1,
            'On Hold': 1,
            Completed: 2,
            Submitted: 2,
        };
        const currentIndex = progressIndexByStatus[status] ?? -1;
        steps.forEach(function (step, index) {
            step.classList.toggle('is-done', currentIndex > index);
            step.classList.toggle('is-current', currentIndex === index);
            const label = step.querySelector('span')?.textContent.trim() || '';
            const timestampKey = label === 'Submitted to Admin' ? 'Submitted' : label;
            const timestamp = payload.timestamps?.[timestampKey] || '';
            if (timestamp) {
                let timeNode = step.querySelector('small');
                if (!timeNode) {
                    timeNode = document.createElement('small');
                    step.appendChild(timeNode);
                }
                timeNode.textContent = timestamp;
            }

            if (status === 'Submitted' && label === 'Submitted to Admin') {
                let noteNode = step.querySelector('.inspection-workflow__status-note');
                if (!noteNode) {
                    noteNode = document.createElement('small');
                    noteNode.className = 'inspection-workflow__status-note';
                    step.appendChild(noteNode);
                }
                noteNode.textContent = 'Waiting for Admin review';
            }
        });

        const actionButton = form.querySelector('[data-workflow-transition]')
            || (form.id ? document.querySelector('[data-workflow-transition][form="' + CSS.escape(form.id) + '"]') : null);
        const actionField = form.elements.workflow_action;
        const nextAction = {
            Assigned: ['start', 'Start Inspection'],
            Acknowledged: ['start', 'Start Inspection'],
            Ongoing: ['complete', 'Submit to Admin'],
        }[status];
        if (!nextAction) {
            actionButton?.remove();
            form.remove();
            return;
        }
        actionField.value = nextAction[0];
        actionButton.textContent = nextAction[1];
        actionButton.disabled = false;
        actionButton.toggleAttribute('data-complete-inspection', nextAction[0] === 'complete');
    };

    const requestWorkflowTransition = function (form, button, holdReason) {
        const action = form.elements.workflow_action?.value || '';
        const originalLabel = button.dataset.originalLabel || button.textContent.trim();
        const data = new URLSearchParams();
        data.append('csrf_token', form.elements.csrf_token?.value || '');
        data.append('inspection_id', String(form.elements.inspection_id?.value || ''));
        data.append('workflow_action', action);
        if (holdReason) data.append('hold_reason', holdReason);
        form.dataset.isTransitioning = 'true';
        button.disabled = true;
        button.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Updating...';

        return fetch(form.getAttribute('action') || window.location.href, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: data.toString(),
        })
            .then(function (response) {
                return parseInspectionJsonResponse(response, 'Unable to update the inspection. Please try again.');
            })
            .then(function (payload) {
                const transitionedInspectionId = String(payload.inspection_id || form.elements.inspection_id?.value || '');
                if (action === 'start' && transitionedInspectionId !== '') {
                    const draftKey = `engineer.siteInspection.costing.${transitionedInspectionId}`;
                    window.SharedFormDraft?.remove(draftKey);
                    window.sessionStorage.removeItem(draftKey + '.restoreNotice');
                }
                return refreshInspectionCard(String(payload.inspection_id || form.elements.inspection_id?.value || ''), true)
                    .then(function (updatedCard) {
                        if (action === 'start' || action === 'resume') {
                            activateInspectionTab(updatedCard?.querySelector('.inspection-modal'), 'report');
                        } else if (action === 'hold') {
                            activateInspectionTab(updatedCard?.querySelector('.inspection-modal'), 'details');
                        }
                        return updatedCard;
                    })
                    .catch(function () {
                        applyWorkflowFallback(form, payload);
                        return null;
                    })
                    .then(function () {
                        if (typeof window.showToast === 'function') {
                            window.showToast(payload.message || 'Inspection updated.', 'success', { duration: 4000 });
                        }
                        return true;
                    });
            })
            .catch(function (error) {
                // Check the server state first. A lost connection may still have saved the action.
                return refreshInspectionCard(String(form.elements.inspection_id?.value || ''), true)
                    .catch(function () { return null; })
                    .then(function () {
                        if (button.isConnected) {
                            button.disabled = false;
                            button.textContent = originalLabel;
                        }
                        form.dataset.isTransitioning = '';
                        if (typeof window.showToast === 'function') {
                            window.showToast(error.message || 'Unable to update the inspection. Please try again.', 'error', { duration: 8000 });
                        }
                        return false;
                    });
            });
    };

    const saveReportBeforeHold = function (workflowForm) {
        const report = workflowForm.closest('.inspection-modal')?.querySelector('[data-costing-form]');
        if (!report || report.classList.contains('inspection-costing-form--readonly')) {
            return Promise.reject(new Error('Unable to check the report. Please refresh and try again.'));
        }
        return Promise.resolve(report.inspectionPhotoSavePromise || true).then(function (photosSaved) {
            if (!photosSaved || (report.querySelector('[data-inspection-photo-input]')?.files.length || 0) > 0) {
                throw new Error('Photo not saved. Please retry the photo upload before putting the inspection on hold.');
            }
            if (formSnapshot(report) === (report.dataset.savedSnapshot || '')) return true;
            report.querySelectorAll('[data-costing-decimal]').forEach(normalizeDecimalField);
            if (!validateCosting(report, false)) {
                flushFormDraft(report);
                throw new Error('Please complete or correct the report fields before putting the inspection on hold.');
            }
            const data = new FormData(report);
            data.set('costing_action', 'save_draft');
            return fetch(report.getAttribute('action') || window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: data,
            }).then(function (response) {
                return parseInspectionJsonResponse(response, 'Unable to save the draft. Please try again.');
            }).then(function () {
                const draftTimer = draftSaveTimers.get(report);
                if (draftTimer) window.clearTimeout(draftTimer);
                draftSaveTimers.delete(report);
                report.dataset.savedSnapshot = formSnapshot(report);
                delete report.dataset.draftBaselineSnapshot;
                window.SharedFormDraft?.remove(storageKeyForForm(report));
                updateSaveDraftState(report);
                return true;
            });
        });
    };

    const setInspectionSubmittingState = function (form, isSubmitting) {
        const modal = form.closest('.inspection-modal');
        const controls = modal?.querySelectorAll('button, input, select, textarea') || [];

        controls.forEach(function (control) {
            if (isSubmitting) {
                control.dataset.submitWasDisabled = control.disabled ? 'true' : 'false';
                control.disabled = true;
            } else {
                if (control.dataset.submitWasDisabled === 'false') {
                    control.disabled = false;
                }
                delete control.dataset.submitWasDisabled;
            }
        });

        modal?.setAttribute('aria-busy', isSubmitting ? 'true' : 'false');
        document.body.classList.toggle('inspection-is-submitting', isSubmitting);
        if (isSubmitting) {
            window.edgeActionLoading?.show({
                title: 'Submitting inspection report...',
                message: 'Please wait. Do not close this page.',
            });
        } else {
            window.edgeActionLoading?.hide();
        }
    };

    const submitCostingToAdmin = function (form, button) {
        const originalLabel = button?.textContent.trim() || 'Submit to Admin';
        const data = new FormData(form);
        data.set('costing_action', 'submit_to_admin');
        setInspectionSubmittingState(form, true);
        form.dataset.isSaving = 'true';
        if (button) {
            button.disabled = true;
            button.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Submitting...';
        }

        return fetch(form.getAttribute('action') || window.location.href, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: data,
        })
            .then(function (response) {
                return parseInspectionJsonResponse(response, 'Unable to submit the inspection to Admin. Please try again.');
            })
            .then(function (payload) {
                window.SharedFormDraft?.remove(storageKeyForForm(form));
                window.sessionStorage.removeItem(storageKeyForForm(form) + '.restoreNotice');
                window.location.href = '/codesamplecaps/ENGINEER/dashboards/site_inspections.php?submitted=1';
                return true;
            })
            .catch(function (error) {
                return refreshInspectionCard(String(form.querySelector('input[name="inspection_id"]')?.value || ''), true)
                    .catch(function () { return null; })
                    .then(function () {
                        if (button?.isConnected) {
                            button.disabled = false;
                            button.textContent = originalLabel;
                        }
                        form.dataset.isSaving = 'false';
                        form.dataset.submitConfirmed = '';
                        if (typeof window.showToast === 'function') {
                            window.showToast(error.message || 'Unable to submit the inspection to Admin. Please try again.', 'error', { duration: 8000 });
                        }
                        return false;
                    });
            })
            .finally(function () {
                setInspectionSubmittingState(form, false);
            });
    };

    const completionModal = document.querySelector('[data-complete-inspection-modal]');
    const completionCancelButton = completionModal?.querySelector('[data-complete-inspection-cancel]');
    const completionConfirmButton = completionModal?.querySelector('[data-complete-inspection-confirm]');
    let pendingCompletionForm = null;
    let pendingCompletionButton = null;
    const completionModalController = window.SharedModalController?.create({
        modal: completionModal,
        canClose: function () {
            return completionModal?.dataset.isCompleting !== 'true';
        },
        onClose: function () {
            pendingCompletionForm = null;
            pendingCompletionButton = null;
        },
    });

    const closeCompletionModal = function () {
        if (!completionModal || completionModal.dataset.isCompleting === 'true') {
            return;
        }
        completionModalController?.close();
        pendingCompletionForm = null;
        pendingCompletionButton = null;
    };

    const openCompletionModal = function (form, button) {
        if (!completionModal || completionModal.dataset.isCompleting === 'true') {
            return;
        }
        pendingCompletionForm = form;
        pendingCompletionButton = button;
        completionModalController?.open({ trigger: button, focus: completionCancelButton });
    };

    completionCancelButton?.addEventListener('click', closeCompletionModal);

    completionConfirmButton?.addEventListener('click', function () {
        if (!pendingCompletionForm || completionModal?.dataset.isCompleting === 'true') {
            return;
        }

        completionModal.dataset.isCompleting = 'true';
        completionCancelButton.disabled = true;
        completionConfirmButton.disabled = true;
        completionConfirmButton.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Submitting costing...';
        pendingCompletionButton.dataset.originalLabel = pendingCompletionButton.textContent.trim() || 'Submit to Admin';
        pendingCompletionButton.disabled = true;
        pendingCompletionButton.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Submitting costing...';
        requestWorkflowTransition(pendingCompletionForm, pendingCompletionButton).then(function (success) {
            if (success) {
                completionModalController?.close({ restoreFocus: false, force: true });
                completionModal.dataset.isCompleting = '';
                pendingCompletionForm = null;
                pendingCompletionButton = null;
                return;
            }
            completionModal.dataset.isCompleting = '';
            completionCancelButton.disabled = false;
            completionConfirmButton.disabled = false;
            completionConfirmButton.textContent = 'Submit Report';
        });
    });

    const rescheduleModal = document.querySelector('[data-engineer-reschedule-modal]');
    const rescheduleReviewModal = document.querySelector('[data-engineer-reschedule-review-modal]');
    const rescheduleForm = document.querySelector('[data-engineer-reschedule-form]');
    const rescheduleCancelButton = rescheduleModal?.querySelector('[data-engineer-reschedule-cancel]');
    const rescheduleReviewCancelButton = rescheduleReviewModal?.querySelector('[data-engineer-reschedule-review-cancel]');
    const rescheduleReviewSubmitButton = rescheduleReviewModal?.querySelector('[data-engineer-reschedule-review-submit]');
    let rescheduleTrigger = null;

    const setRescheduleFieldError = function (field, message) {
        if (!field) return;
        const error = rescheduleModal?.querySelector('[data-engineer-reschedule-error="' + field.name.replace('schedule_preferred_', '') + '"]')
            || rescheduleModal?.querySelector('[data-engineer-reschedule-error="reason"]');
        field.setAttribute('aria-invalid', message ? 'true' : 'false');
        if (error) {
            error.textContent = message || '';
            error.hidden = !message;
        }
    };

    const closeRescheduleModal = function () {
        if (!rescheduleModal || rescheduleModal.dataset.submitting === 'true') return;
        rescheduleModal.hidden = true;
        rescheduleTrigger?.focus();
    };

    const closeRescheduleModalByButton = function () {
        closeRescheduleModal();
        if (rescheduleForm) {
            rescheduleForm.dataset.submitted = '';
        }
    };

    const closeRescheduleReviewModal = function (returnToForm) {
        if (!rescheduleReviewModal || rescheduleReviewModal.dataset.submitting === 'true') return;
        rescheduleReviewModal.hidden = true;
        if (returnToForm && rescheduleModal) {
            rescheduleModal.hidden = false;
            rescheduleForm?.querySelector('[data-engineer-reschedule-reason]')?.focus();
        }
    };

    const validateRescheduleForm = function () {
        if (!rescheduleForm) return false;
        const reason = rescheduleForm.elements.schedule_response_note;
        const date = rescheduleForm.elements.schedule_preferred_date;
        const checks = [
            [reason, reason.value.trim().replace(/\s+/g, '').length >= 5, 'Enter at least 5 characters.'],
            [date, date.value !== '', 'Choose a preferred new date.'],
        ];
        let firstInvalid = null;
        checks.forEach(function ([field, isValid, message]) {
            setRescheduleFieldError(field, isValid ? '' : message);
            if (!isValid && !firstInvalid) firstInvalid = field;
        });

        firstInvalid?.focus();
        return !firstInvalid;
    };

    const openRescheduleReview = function () {
        if (!rescheduleModal || !rescheduleReviewModal || !rescheduleForm || !validateRescheduleForm()) return;
        const official = rescheduleModal.querySelector('[data-engineer-reschedule-official]')?.textContent || 'Not set';
        const details = [
            ['Official schedule', official],
            ['Requested date', rescheduleForm.elements.schedule_preferred_date.value],
            ['Reason', rescheduleForm.elements.schedule_response_note.value],
        ];
        const list = rescheduleReviewModal.querySelector('[data-engineer-reschedule-review-details]');
        list?.replaceChildren();
        details.forEach(function ([label, value]) {
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = label;
            description.textContent = value;
            list?.append(term, description);
        });
        rescheduleModal.hidden = true;
        rescheduleReviewModal.hidden = false;
        rescheduleReviewCancelButton?.focus();
    };

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-engineer-reschedule-open]');
        if (!button || !rescheduleModal || !rescheduleForm) return;

        rescheduleTrigger = button;
        rescheduleForm.reset();
        rescheduleForm.dataset.submitted = '';
        rescheduleForm.dataset.reviewConfirmed = '';
        rescheduleForm.elements.inspection_id.value = button.dataset.inspectionId || '';
        const inspectionIdForDraft = rescheduleForm.elements.inspection_id.value || '';
        const official = rescheduleModal.querySelector('[data-engineer-reschedule-official]');
        if (official) official.textContent = button.dataset.officialSchedule || 'Not set';
        rescheduleForm.querySelectorAll('[aria-invalid="true"]').forEach(function (field) {
            setRescheduleFieldError(field, '');
            field.dataset.touched = '';
        });

        try {
            const draftKey = 'reschedule-draft-' + inspectionIdForDraft;
            const raw = sessionStorage.getItem(draftKey);
            if (raw && rescheduleModal.dataset.rescheduleSent !== '1') {
                const draft = JSON.parse(raw);
                if (draft) {
                    if (draft.date) rescheduleForm.elements.schedule_preferred_date.value = draft.date;
                    if (draft.reason) rescheduleForm.elements.schedule_response_note.value = draft.reason;
                    rescheduleForm.querySelectorAll('textarea, input, select').forEach(function (field) {
                        if (field.value) field.dataset.touched = 'true';
                    });
                }
            } else if (raw && rescheduleModal.dataset.rescheduleSent === '1') {
                sessionStorage.removeItem(draftKey);
            }
        } catch (error) {
            // Tuloy lang kapag hindi mabasa ang local draft.
        }

        rescheduleModal.hidden = false;
        rescheduleForm.elements.schedule_response_note.focus();
    });

    // Manage touched state and validation for reschedule form fields
    rescheduleForm?.querySelectorAll('textarea, input, select').forEach(function (field) {
        field.addEventListener('input', function () {
            field.dataset.touched = 'true';
            setRescheduleFieldError(field, '');
            if (field.name === 'schedule_response_note') return;
        });
        field.addEventListener('change', function () {
            field.dataset.touched = 'true';
            setRescheduleFieldError(field, '');
        });
        field.addEventListener('blur', function () {
            field.dataset.touched = 'true';
            if (field.name === 'schedule_response_note') {
                const valid = field.value.trim().replace(/\s+/g, '').length >= 5;
                setRescheduleFieldError(field, valid ? '' : 'Enter at least 5 characters.');
            } else if (field.name === 'schedule_preferred_date') {
                setRescheduleFieldError(field, field.value ? '' : 'Choose a preferred new date.');
            }
        });
    });

    rescheduleForm?.addEventListener('submit', function (event) {
        if (rescheduleForm.dataset.reviewConfirmed === 'true') return;
        event.preventDefault();
        rescheduleForm.dataset.submitted = 'true';
        openRescheduleReview();
    });

    const closeRescheduleButton = rescheduleModal?.querySelector('[data-engineer-reschedule-close]');
    rescheduleCancelButton?.addEventListener('click', closeRescheduleModalByButton);
    closeRescheduleButton?.addEventListener('click', closeRescheduleModalByButton);
    rescheduleModal?.addEventListener('click', function (event) {
        if (event.target === rescheduleModal) closeRescheduleModalByButton();
    });
    rescheduleReviewCancelButton?.addEventListener('click', function () { closeRescheduleReviewModal(true); });
    rescheduleReviewModal?.addEventListener('click', function (event) {
        if (event.target === rescheduleReviewModal) closeRescheduleReviewModal(true);
    });
    rescheduleReviewSubmitButton?.addEventListener('click', function () {
        if (!rescheduleForm || rescheduleReviewModal?.dataset.submitting === 'true') return;
        // save draft to sessionStorage to preserve values on network failure
        try {
            const inspectionIdForDraft = rescheduleForm.elements.inspection_id.value || '';
            const draftKey = 'reschedule-draft-' + inspectionIdForDraft;
            const draft = {
                reason: rescheduleForm.elements.schedule_response_note.value,
                date: rescheduleForm.elements.schedule_preferred_date.value,
            };
            sessionStorage.setItem(draftKey, JSON.stringify(draft));
        } catch (e) { /* ignore */ }

        rescheduleReviewModal.dataset.submitting = 'true';
        rescheduleReviewCancelButton.disabled = true;
        rescheduleReviewSubmitButton.disabled = true;
        rescheduleReviewSubmitButton.innerHTML = '<span class="inspection-button-spinner" aria-hidden="true"></span> Sending...';
        rescheduleForm.dataset.reviewConfirmed = 'true';
        rescheduleForm.requestSubmit();
    });

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-workflow-transition]');
        if (!button) return;
        const linkedFormId = button.getAttribute('form') || '';
        const form = linkedFormId ? document.getElementById(linkedFormId) : button.closest('form');
        const action = form?.elements.workflow_action?.value || '';
        if (!form || form.dataset.isTransitioning === 'true') return;

        if (action === 'complete') {
            const modal = button.closest('.inspection-modal');
            const costingForm = modal?.querySelector('[data-costing-form]');
            const findings = costingForm?.querySelector('textarea[name="engineer_findings"]');
            activateInspectionTab(modal, 'report');
            if (costingForm) costingForm.dataset.validationAttempted = 'true';
            const reportIsValid = costingForm ? validateCosting(costingForm, true) : false;
            const findingsAreValid = hasMeaningfulFindings(findings?.value || '');

            if (!reportIsValid || !findingsAreValid) {
                if (!findingsAreValid && findings) {
                    setFieldError(findings, 'Enter 10 to 1,000 characters.');
                }
                (findings && !findingsAreValid ? findings : costingForm?.querySelector('.is-invalid'))?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                (findings && !findingsAreValid ? findings : costingForm?.querySelector('.is-invalid'))?.focus();
                return;
            }
            if (button.getAttribute('data-complete-ready') !== 'true' || (costingForm && isFormDirty(costingForm))) {
                costingForm?.querySelector('[data-save-draft]')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            openCompletionModal(form, button);
            return;
        }

        if (action === 'start') {
            openInspectionActionConfirm({
                trigger: button,
                title: 'Start Inspection?',
                message: 'This will save the start time and unlock the inspection report and cost estimate form.',
                confirm: 'Start Inspection',
                onConfirm: function () {
                    return requestWorkflowTransition(form, button);
                },
            });
            return;
        }

        if (action === 'hold') {
            openInspectionActionConfirm({
                trigger: button,
                title: 'Put Inspection On Hold?',
                message: 'Admin will see this reason.',
                confirm: 'Put On Hold',
                requiresReason: true,
                holdAction: true,
                onConfirm: function (reason) {
                    return saveReportBeforeHold(form).then(function () {
                        return requestWorkflowTransition(form, button, reason);
                    }).catch(function (error) {
                        window.showToast?.(error.message || 'Unable to save the draft. Please try again.', 'error', { duration: 8000 });
                        return false;
                    });
                },
            });
            return;
        }

        if (action === 'resume') {
            openInspectionActionConfirm({
                trigger: button,
                title: 'Resume Inspection?',
                message: 'This will return the inspection to Ongoing.',
                confirm: 'Resume Inspection',
                onConfirm: function () {
                    return requestWorkflowTransition(form, button);
                },
            });
        }
    });

    const closeInspectionModal = function (modal) {
        if (!modal) {
            return;
        }

        modal.hidden = true;
        document.body.classList.remove('inspection-modal-open');
        window.localStorage.removeItem(activeModalKey);
    };

    const openInspectionModal = function (modal) {
        if (!modal) {
            return;
        }

        modal.hidden = false;
        document.body.classList.add('inspection-modal-open');
        window.localStorage.setItem(activeModalKey, modal.id);
        const savedTab = window.localStorage.getItem(`${activeTabKey}.${modal.id}`);
        if (modal.dataset.reportSubmitted === 'true') {
            activateInspectionTab(modal, 'report');
        } else if (savedTab === 'details' || savedTab === 'report') {
            activateInspectionTab(modal, savedTab);
        }
        modal.querySelector('[data-inspection-modal-close]')?.focus();
    };

    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-inspection-modal-open]');
        if (!button) return;

        const modal = document.getElementById(button.getAttribute('data-inspection-modal-open'));
        openInspectionModal(modal);
    });

    document.addEventListener('scroll', function (event) {
        const panel = event.target.closest?.('.inspection-modal__panel');
        if (panel) {
            window.localStorage.setItem(modalScrollKey, String(panel.scrollTop));
        }
    }, true);

    document.addEventListener('click', function (event) {
        const modal = event.target.closest('.inspection-modal');
        if (modal && (event.target === modal || event.target.closest('[data-inspection-modal-close]'))) {
            closeInspectionModal(modal);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            if (rescheduleReviewModal && !rescheduleReviewModal.hidden) {
                event.preventDefault();
                closeRescheduleReviewModal(true);
                return;
            }
            if (rescheduleModal && !rescheduleModal.hidden) {
                event.preventDefault();
                closeRescheduleModal();
                return;
            }
            if (completionModal && !completionModal.hidden) {
                event.preventDefault();
                closeCompletionModal();
                return;
            }
            document.querySelectorAll('.inspection-modal:not([hidden])').forEach(closeInspectionModal);
        }
    });

    // Warn user about unsaved reschedule form changes using native beforeunload prompt
    window.addEventListener('beforeunload', function (e) {
        try {
            if (window.__edgeLogoutInProgress) return;
            if (!rescheduleForm) return;
            const hasTouched = Array.from(rescheduleForm.querySelectorAll('textarea, input, select')).some(function (f) { return f.dataset.touched === 'true'; });
            if (hasTouched && !rescheduleForm.dataset.submitted) {
                e.preventDefault();
                e.returnValue = 'You have unsaved changes.';
            }
        } catch (err) { /* ignore */ }
    });

    const inspectionPanel = document.querySelector('.inspection-panel');
    const inspectionFilterButtons = Array.from(document.querySelectorAll('[data-inspection-filter]'));
    const inspectionFilterEmpty = inspectionPanel?.querySelector('[data-inspection-filter-empty]');
    const inspectionListControls = document.querySelector('[data-shared-list-controls]');
    const inspectionSearchInput = inspectionListControls?.querySelector('[data-shared-list-search]');
    const inspectionSortInput = document.querySelector('[data-inspection-sort]');
    const inspectionFilterLabel = document.querySelector('[data-inspection-filter-label]');
    const inspectionFilterMessages = {
        all: 'No site inspections yet.',
        assigned: 'No assigned site inspections.',
        ongoing: 'No ongoing site inspections.',
        waiting: 'No inspections waiting for Admin.',
        approved: 'No approved inspection costing.',
        returned: 'No returned inspections.',
    };
    let activeInspectionFilter = 'all';

    const inspectionMatchesFilter = function (card, filter) {
        const status = card.querySelector('.inspection-card__head .inspection-status')?.dataset.status || '';
        if (filter === 'assigned') return ['Assigned', 'Acknowledged', 'Scheduled Today', 'Overdue - Not Started'].includes(status);
        if (filter === 'ongoing') return status === 'Ongoing';
        if (filter === 'waiting') return ['Submitted', 'Costing Submitted', 'Submitted to Admin', 'Submitted for Admin Review', 'Waiting for Admin Review', 'Waiting for Admin'].includes(status);
        if (filter === 'approved') return status === 'Costing Approved';
        if (filter === 'returned') return status === 'Returned for Revision';
        return true;
    };

    const applyInspectionFilter = function () {
        if (!inspectionPanel || inspectionFilterButtons.length === 0) return;

        const cards = Array.from(inspectionPanel.querySelectorAll(':scope > [data-inspection-card-id]'));
        const query = String(inspectionSearchInput?.value || '').trim().toLowerCase();
        const sortDirection = inspectionSortInput?.value === 'oldest' ? 1 : -1;
        const sortedCards = cards.slice().sort(function (left, right) {
            const dateDifference = (Number(left.dataset.listSort) - Number(right.dataset.listSort)) * sortDirection;
            return dateDifference || (Number(left.dataset.listPriority ?? 3) - Number(right.dataset.listPriority ?? 3));
        });
        const orderChanged = sortedCards.some(function (card, index) { return cards[index] !== card; });
        if (orderChanged) {
            const fragment = document.createDocumentFragment();
            sortedCards.forEach(function (card) { fragment.appendChild(card); });
            inspectionPanel.insertBefore(fragment, inspectionFilterEmpty || null);
        }
        let visibleCount = 0;
        sortedCards.forEach(function (card) {
            // Huwag isara ang details habang nagbabago ang New o status.
            const detailsAreOpen = Boolean(card.querySelector('.inspection-modal:not([hidden])'));
            const matchesSearch = query === '' || String(card.dataset.listSearch || '').includes(query);
            const shouldHide = (!inspectionMatchesFilter(card, activeInspectionFilter) || !matchesSearch) && !detailsAreOpen;
            if (card.hidden !== shouldHide) card.hidden = shouldHide;
            if (!shouldHide) visibleCount++;
        });

        inspectionFilterButtons.forEach(function (button) {
            const filter = button.dataset.inspectionFilter;
            button.setAttribute('aria-pressed', filter === activeInspectionFilter ? 'true' : 'false');
            const count = button.querySelector('[data-inspection-filter-count]');
            const nextCount = String(cards.filter(function (card) { return inspectionMatchesFilter(card, filter); }).length);
            if (count && count.textContent !== nextCount) count.textContent = nextCount;
        });

        const initialEmptyMessage = inspectionPanel.querySelector('[data-inspection-empty]');
        if (initialEmptyMessage) initialEmptyMessage.hidden = cards.length > 0;
        if (inspectionFilterEmpty) {
            inspectionFilterEmpty.hidden = visibleCount > 0 || Boolean(initialEmptyMessage && cards.length === 0);
            const message = cards.length === 0
                ? inspectionFilterMessages.all
                : (query !== '' ? 'No inspections match your search.' : inspectionFilterMessages[activeInspectionFilter]);
            if (inspectionFilterEmpty.textContent !== message) inspectionFilterEmpty.textContent = message;
        }
    };

    inspectionFilterButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            activeInspectionFilter = button.dataset.inspectionFilter || 'all';
            if (inspectionFilterLabel) inspectionFilterLabel.textContent = activeInspectionFilter === 'all' ? 'Status' : 'Status: ' + (button.dataset.filterLabel || '');
            button.closest('details')?.removeAttribute('open');
            applyInspectionFilter();
        });
    });

    inspectionListControls?.addEventListener('shared:list-controls-change', applyInspectionFilter);
    inspectionSortInput?.addEventListener('change', applyInspectionFilter);

    if (inspectionPanel && inspectionFilterButtons.length > 0) {
        let filterRefreshQueued = false;
        const inspectionFilterObserver = new MutationObserver(function (records) {
            const changed = records.some(function (record) {
                if (record.type === 'childList') return record.target === inspectionPanel;
                return (record.attributeName === 'class' && record.target.matches('[data-inspection-card-id]'))
                    || (record.attributeName === 'data-status' && record.target.matches('.inspection-status'))
                    || (record.attributeName === 'hidden' && record.target.matches('.inspection-modal'));
            });
            if (!changed || filterRefreshQueued) return;
            filterRefreshQueued = true;
            window.queueMicrotask(function () {
                filterRefreshQueued = false;
                applyInspectionFilter();
            });
        });
        inspectionFilterObserver.observe(inspectionPanel, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['class', 'data-status', 'hidden'],
        });
        applyInspectionFilter();
    }

    const inspectionRefreshUrl = new URL(window.location.href);
    if (!document.querySelector('.inspection-modal--page')) {
        inspectionRefreshUrl.searchParams.delete('inspection_id');
    }
    let inspectionRefreshInProgress = false;
    let inspectionRefreshDeferred = false;
    let inspectionSchedulePollInProgress = false;
    const pendingInspectionIds = new Set();

    const replaceInspectionCardSnapshot = function (currentCard, nextCard, keepModalOpen) {
        const currentModal = currentCard?.querySelector('.inspection-modal');
        const isDetailsPage = currentModal?.classList.contains('inspection-modal--page') === true;
        const keepOpen = Boolean(keepModalOpen && currentModal && !currentModal.hidden);
        const savedScrollTop = currentModal?.querySelector('.inspection-modal__panel')?.scrollTop || 0;
        const savedTab = currentModal?.querySelector('[data-inspection-tab].is-active')?.getAttribute('data-inspection-tab') || 'details';
        const importedCard = document.importNode(nextCard, true);

        currentCard.replaceWith(importedCard);
        bindCostingForm(importedCard.querySelector('[data-costing-form]'));

        if (keepOpen) {
            const nextModal = importedCard.querySelector('.inspection-modal');
            const nextPanel = nextModal?.querySelector('.inspection-modal__panel');
            if (nextModal) {
                nextModal.hidden = false;
                if (isDetailsPage) {
                    nextModal.classList.add('inspection-modal--page');
                    nextPanel?.setAttribute('role', 'region');
                    nextPanel?.removeAttribute('aria-modal');
                    document.body.classList.remove('inspection-modal-open');
                    window.localStorage.removeItem(activeModalKey);
                } else {
                    document.body.classList.add('inspection-modal-open');
                    window.localStorage.setItem(activeModalKey, nextModal.id);
                }
                activateInspectionTab(nextModal, savedTab);
            }
            if (nextPanel && !isDetailsPage) nextPanel.scrollTop = savedScrollTop;
        }

        return importedCard;
    };

    const refreshInspectionCard = function (inspectionId, keepModalOpen) {
        if (!inspectionPanel || !inspectionId) {
            return Promise.reject(new Error('Inspection card is not available.'));
        }

        const currentCard = inspectionPanel.querySelector('[data-inspection-card-id="' + CSS.escape(String(inspectionId)) + '"]');
        if (!currentCard) {
            return Promise.reject(new Error('Inspection card is not available.'));
        }

        return fetch(inspectionRefreshUrl.toString(), {
            headers: {
                Accept: 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
        })
            .then(function (response) {
                if (!response.ok) throw new Error('Inspection details refresh failed.');
                return response.text();
            })
            .then(function (html) {
                const nextDocument = new DOMParser().parseFromString(html, 'text/html');
                const nextCard = nextDocument.querySelector('[data-inspection-card-id="' + CSS.escape(String(inspectionId)) + '"]');
                if (!nextCard) throw new Error('Updated inspection details were not found.');

                return replaceInspectionCardSnapshot(currentCard, nextCard, keepModalOpen);
            });
    };

    const pollInspectionScheduleUpdates = function () {
        if (!inspectionPanel || inspectionSchedulePollInProgress || document.hidden) return;
        if (document.querySelector('[data-inspection-action-confirm-modal]:not([hidden]), [data-engineer-reschedule-modal]:not([hidden]), [data-engineer-reschedule-review-modal]:not([hidden])')) return;

        inspectionSchedulePollInProgress = true;
        fetch(inspectionRefreshUrl.toString(), {
            headers: {
                Accept: 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
        })
            .then(function (response) {
                if (!response.ok) throw new Error('Inspection schedule check failed.');
                return response.text();
            })
            .then(function (html) {
                const nextDocument = new DOMParser().parseFromString(html, 'text/html');
                let scheduleWasUpdated = false;
                let reportWasReturned = false;

                inspectionPanel.querySelectorAll(':scope > [data-inspection-card-id]').forEach(function (currentCard) {
                    const inspectionId = currentCard.dataset.inspectionCardId || '';
                    const nextCard = nextDocument.querySelector('[data-inspection-card-id="' + CSS.escape(inspectionId) + '"]');
                    const costingForm = currentCard.querySelector('[data-costing-form]');
                    const hasUnsavedReport = costingForm
                        && !costingForm.classList.contains('inspection-costing-form--readonly')
                        && isFormDirty(costingForm);
                    if (hasUnsavedReport) return;

                    if (!nextCard) {
                        const currentModal = currentCard.querySelector('.inspection-modal');
                        if (currentModal && !currentModal.hidden) {
                            document.body.classList.remove('inspection-modal-open');
                            window.localStorage.removeItem(activeModalKey);
                        }
                        currentCard.remove();
                        return;
                    }
                    if (currentCard.dataset.inspectionSyncKey === nextCard.dataset.inspectionSyncKey) return;

                    const scheduleChanged = currentCard.dataset.inspectionScheduleKey !== nextCard.dataset.inspectionScheduleKey;
                    const reviewChanged = currentCard.dataset.inspectionReviewKey !== nextCard.dataset.inspectionReviewKey;
                    const wasReturned = reviewChanged && nextCard.dataset.inspectionReviewStatus === 'Returned';
                    const keepModalOpen = !currentCard.querySelector('.inspection-modal')?.hidden;
                    replaceInspectionCardSnapshot(currentCard, nextCard, keepModalOpen);
                    if (scheduleChanged) scheduleWasUpdated = true;
                    if (wasReturned) reportWasReturned = true;
                });

                mergeAssignedInspectionCards(nextDocument);
                if (scheduleWasUpdated && typeof window.showToast === 'function') {
                    window.showToast('Inspection schedule updated by Admin.', 'success', { duration: 5000 });
                }
                if (reportWasReturned && typeof window.showToast === 'function') {
                    window.showToast('Admin returned the inspection report. Open it to view the reason.', 'warning', { duration: 7000 });
                }
            })
            .catch(function () {
                // Susubok ulit sa next check.
            })
            .finally(function () {
                inspectionSchedulePollInProgress = false;
            });
    };

    const inspectionRefreshIsBlocked = function () {
        return Boolean(document.querySelector([
            '.inspection-modal:not([hidden])',
            '[data-complete-inspection-modal]:not([hidden])',
            '[data-engineer-reschedule-modal]:not([hidden])',
            '[data-engineer-reschedule-review-modal]:not([hidden])',
        ].join(', ')));
    };

    const mergeAssignedInspectionCards = function (nextDocument) {
        const result = { success: false, insertedIds: [], missingIds: [] };
        if (!inspectionPanel) return result;
        if (inspectionPanel.classList.contains('has-details-page')) return result;

        const nextPanel = nextDocument.querySelector('.inspection-panel');
        if (!nextPanel) return result;

        const nextCards = Array.from(nextPanel.querySelectorAll(':scope > [data-inspection-card-id]'));
        const currentCardsById = new Map(Array.from(inspectionPanel.querySelectorAll(':scope > [data-inspection-card-id]')).map(function (card) {
            return [card.dataset.inspectionCardId || '', card];
        }));
        const scrollX = window.scrollX;
        const scrollY = window.scrollY;

        nextCards.forEach(function (nextCard, index) {
            const inspectionId = nextCard.dataset.inspectionCardId || '';
            if (inspectionId === '' || currentCardsById.has(inspectionId)) return;

            const importedCard = document.importNode(nextCard, true);
            const followingCard = nextCards.slice(index + 1).map(function (card) {
                return currentCardsById.get(card.dataset.inspectionCardId || '');
            }).find(Boolean);
            inspectionPanel.insertBefore(importedCard, followingCard || null);
            currentCardsById.set(inspectionId, importedCard);
            result.insertedIds.push(inspectionId);
        });

        pendingInspectionIds.forEach(function (inspectionId) {
            if (currentCardsById.has(inspectionId)) {
                pendingInspectionIds.delete(inspectionId);
            } else {
                result.missingIds.push(inspectionId);
            }
        });

        if (result.insertedIds.length > 0) {
            inspectionPanel.querySelector(':scope > [data-inspection-empty]')?.remove();
        }
        result.success = result.missingIds.length === 0;
        window.requestAnimationFrame(function () {
            window.scrollTo(scrollX, scrollY);
        });
        return result;
    };

    const refreshAssignedInspectionCards = function () {
        if (!inspectionPanel || inspectionRefreshInProgress || pendingInspectionIds.size === 0) return;
        if (inspectionRefreshIsBlocked()) {
            inspectionRefreshDeferred = true;
            return;
        }

        inspectionRefreshInProgress = true;
        inspectionRefreshDeferred = false;

        fetch(inspectionRefreshUrl.toString(), {
            headers: {
                Accept: 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
            },
            cache: 'no-store',
        })
            .then(function (response) {
                if (!response.ok) throw new Error('Inspection list refresh failed.');
                return response.text();
            })
            .then(function (html) {
                if (inspectionRefreshIsBlocked()) {
                    inspectionRefreshDeferred = true;
                    return;
                }
                const nextDocument = new DOMParser().parseFromString(html, 'text/html');
                mergeAssignedInspectionCards(nextDocument);
            })
            .catch(function () {
                // Mananatili ang lumang cards. Susubok ulit sa next bell check.
            })
            .finally(function () {
                inspectionRefreshInProgress = false;
            });
    };

    if (inspectionPanel) {
        pollInspectionScheduleUpdates();

        const modalStateObserver = new MutationObserver(function () {
            if (inspectionRefreshDeferred && !inspectionRefreshIsBlocked()) {
                refreshAssignedInspectionCards();
            }
        });
        modalStateObserver.observe(document.querySelector('.inspection-shell') || inspectionPanel, {
            subtree: true,
            attributes: true,
            attributeFilter: ['hidden'],
        });

    }

    document.addEventListener('edge:engineer-notifications-updated', function (event) {
        const assignmentItems = Array.isArray(event.detail?.assignment_items)
            ? event.detail.assignment_items
            : [];
        const activeAssignmentIds = new Set();

        assignmentItems.forEach(function (item) {
            const inspectionId = String(Number.parseInt(item?.inspection_id || '0', 10));
            if (inspectionId === '0') return;

            activeAssignmentIds.add(inspectionId);
            if (!document.querySelector('[data-inspection-card-id="' + CSS.escape(inspectionId) + '"]')) {
                pendingInspectionIds.add(inspectionId);
            }
        });
        pendingInspectionIds.forEach(function (inspectionId) {
            if (!activeAssignmentIds.has(inspectionId)) pendingInspectionIds.delete(inspectionId);
        });
        refreshAssignedInspectionCards();

        const toastItems = Array.isArray(event.detail?.new_items) ? event.detail.new_items : [];
        toastItems.forEach(function (item) {
            const inspectionId = String(Number.parseInt(item?.inspection_id || '0', 10));
            const isScheduleUpdate = item?.type === 'site_inspection_schedule_updated' || item?.type === 'engineer_reschedule_approved';
            const isCostingReviewUpdate = item?.type === 'inspection_costing_approved' || item?.type === 'inspection_returned_for_revision';
            const card = inspectionId === '0' ? null : document.querySelector('[data-inspection-card-id="' + CSS.escape(inspectionId) + '"]');
            if ((isScheduleUpdate || isCostingReviewUpdate) && card) {
                pollInspectionScheduleUpdates();
            }
        });
    });

    const inspectionPageUrl = new URL(window.location.href);
    const requestedInspectionId = Number.parseInt(inspectionPageUrl.searchParams.get('inspection_id') || '0', 10);
    const requestedModal = requestedInspectionId > 0 ? document.getElementById('inspectionModal' + requestedInspectionId) : null;
    if (requestedModal) {
        if (requestedModal.classList.contains('inspection-modal--page')) {
            const savedTab = window.localStorage.getItem(`${activeTabKey}.${requestedModal.id}`);
            if (inspectionPageUrl.searchParams.get('tab') === 'report' || requestedModal.dataset.reportSubmitted === 'true') {
                activateInspectionTab(requestedModal, 'report');
            } else if (savedTab === 'details' || savedTab === 'report') {
                activateInspectionTab(requestedModal, savedTab);
            } else {
                activateInspectionTab(requestedModal, 'details');
            }
            window.localStorage.removeItem(activeModalKey);
            document.body.classList.remove('inspection-modal-open');
            if (inspectionPageUrl.searchParams.has('tab')) {
                inspectionPageUrl.searchParams.delete('tab');
                window.history.replaceState({}, document.title, inspectionPageUrl);
            }
        } else {
            openInspectionModal(requestedModal);
        }
        const requestedCard = requestedModal.closest('[data-inspection-card-id]');
        const requestedButton = requestedCard?.querySelector('[data-engineer-notification-id]');
        const notificationId = Number.parseInt(requestedButton?.dataset.engineerNotificationId || '0', 10);
        if (notificationId > 0 && typeof window.edgeEngineerMarkNotificationRead === 'function') {
            window.edgeEngineerMarkNotificationRead(notificationId, requestedInspectionId)
                .then(function (data) {
                    if (!data?.success) return;
                    requestedButton?.removeAttribute('data-engineer-notification-id');
                    requestedCard?.querySelector('[data-inspection-new-badge]')?.remove();
                    requestedCard?.classList.remove('is-unviewed');
                    requestedCard?.classList.add('is-viewed');
                })
                .catch(function () {
                    // Mananatiling New kapag hindi naisave ang read state.
                });
        }
        if (!requestedModal.classList.contains('inspection-modal--page')) {
            const url = new URL(window.location.href);
            url.searchParams.delete('inspection_id');
            window.history.replaceState({}, document.title, url);
        }
    } else {
        window.localStorage.removeItem(activeModalKey);
    }

    if (window.sessionStorage.getItem('engineer.siteInspection.draftSavedNotice') === '1'
        && typeof window.showToast === 'function') {
        window.sessionStorage.removeItem('engineer.siteInspection.draftSavedNotice');
        window.showToast('Draft saved', 'neutral');
    }

    const draftSavedFromServer = new URLSearchParams(window.location.search).get('draft_saved') === '1';
    if (draftSavedFromServer && typeof window.showToast === 'function') {
        window.showToast('Draft saved', 'neutral');
        const cleanUrl = new URL(window.location.href);
        cleanUrl.searchParams.delete('draft_saved');
        window.history.replaceState({}, document.title, cleanUrl);
    }

});
