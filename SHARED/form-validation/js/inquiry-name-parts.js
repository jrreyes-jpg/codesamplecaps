(function () {
    'use strict';
    const keys = ['first_name', 'middle_name', 'last_name', 'suffix'];
    const fullName = (form) => keys.map((key) => (form.querySelector('[name="' + key + '"]')?.value || '').trim()).filter(Boolean).join(' ');
    const validField = (field) => {
        const value = field.value.trim();
        if (!value) return !field.required;
        return /^[\p{L}\p{M} .'\u2019-]+$/u.test(value) && /\p{L}/u.test(value);
    };
    const messages = Object.freeze({
        name: 'Use letters and valid punctuation.',
        company: 'Enter a valid company name.',
        phone: 'Enter 11 digits starting with 09.',
        address: 'Enter a valid address with at least 3 letters.',
        description: 'Enter at least 10 characters with 5 letters.',
        date: 'Select an allowed inspection date.',
        email: 'Please enter a complete email address.',
    });
    window.EdgeInquiryName = { fullName, validField, messages };
}());
