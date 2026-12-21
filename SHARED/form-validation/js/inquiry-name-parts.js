(function () {
    'use strict';
    const keys = ['first_name', 'middle_name', 'last_name', 'suffix'];
    const fullName = (form) => keys.map((key) => (form.querySelector('[name="' + key + '"]')?.value || '').trim()).filter(Boolean).join(' ');
    const validField = (field) => {
        const value = field.value.trim();
        if (!value) return !field.required;
        return /^[\p{L}\p{M} .'\u2019-]+$/u.test(value) && /\p{L}/u.test(value);
    };
    const validOtherService = (value) => (String(value || '').match(/\p{L}/gu) || []).length >= 4;
    const validPhone = (value) => /^09\d{9}$/.test(String(value || ''));
    const normalizePhone = (value) => {
        let digits = String(value || '').replace(/\D/g, '');
        if (digits.startsWith('639')) digits = '09' + digits.slice(3);
        else if (!digits.startsWith('09')) digits = '09' + digits.replace(/^0+/, '').replace(/^9?/, '');
        return digits.slice(0, 11);
    };
    const validCompany = (input) => {
        const value = String(input || '').trim();
        const length = Array.from(value).length;
        return value === '' || (length >= 2 && length <= 150
            && /^[\p{L}\p{M}\p{N} .,'\u2019&()\-]+$/u.test(value) && /\p{L}/u.test(value));
    };
    const messages = Object.freeze({
        name: 'Use letters and valid punctuation.',
        company: 'Enter a valid company name.',
        phone: 'Enter 11 digits starting with 09.',
        address: 'Enter a valid address with at least 3 letters.',
        description: 'Enter at least 10 characters with 5 letters.',
        date: 'Select an allowed inspection date.',
        email: 'Please enter a complete email address.',
        otherService: 'Enter at least 4 letters.',
    });
    window.EdgeInquiryName = { fullName, validField, validOtherService, validPhone, normalizePhone, validCompany, messages };
}());
