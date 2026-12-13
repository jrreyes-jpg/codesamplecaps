<?php

// Parehong service choices para sa online at walk-in inquiry.
function inquiry_common_service_categories(): array
{
    return [
        'New Automation Installation',
        'System Upgrade/Retrofitting',
        'Preventive Maintenance',
        'Emergency Troubleshooting',
    ];
}

function inquiry_service_categories(string $otherLabel): array
{
    return [...inquiry_common_service_categories(), $otherLabel];
}

function inquiry_other_service_details_valid(string $details): bool
{
    $details = trim($details);
    preg_match_all('/\p{L}/u', $details, $letters);
    return mb_strlen($details, 'UTF-8') <= 250 && count($letters[0]) >= 4;
}

function inquiry_service_description_parts(string $description): array
{
    $description = trim($description);
    if (preg_match('/(?:\r?\n){2}Other service details:\s*(.+)\z/is', $description, $matches)) {
        return [trim(substr($description, 0, -strlen($matches[0]))), trim($matches[1])];
    }
    return [$description, ''];
}

function inquiry_other_service_preview(string $details): string
{
    $details = preg_replace('/\s+/u', ' ', trim($details)) ?? '';
    return $details === '' ? 'Other Service' : 'Other Service: ' . mb_strimwidth($details, 0, 42, '...', 'UTF-8');
}
