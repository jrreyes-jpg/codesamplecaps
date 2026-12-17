<?php

function inquiry_name_max_length(): int
{
    return 150;
}

function inquiry_company_name_is_valid(string $name): bool
{
    $name = trim($name);
    if ($name === '') return true;
    $length = mb_strlen($name, 'UTF-8');
    return $length >= 2 && $length <= 150
        && (bool)preg_match('/\p{L}/u', $name)
        && (bool)preg_match('/^[\p{L}\p{M}\p{N} .,\'\x{2019}&()\-]+$/u', $name);
}

function inquiry_name_is_valid(string $name): bool
{
    $name = trim($name);
    if ($name === '' || mb_strlen($name, 'UTF-8') > inquiry_name_max_length()) {
        return false;
    }

    if (!preg_match('/^[\p{L}\p{M} .\'\x{2019}-]+$/u', $name)) {
        return false;
    }

    preg_match_all('/\p{L}/u', $name, $letters);
    return count($letters[0] ?? []) >= 2;
}

function inquiry_name_parts(array $input): array
{
    $parts = [];
    foreach (['first_name', 'middle_name', 'last_name', 'suffix'] as $key) {
        $value = preg_replace('/\s+/u', ' ', trim((string)($input[$key] ?? ''))) ?? '';
        $required = $key === 'first_name' || $key === 'last_name';
        $max = $key === 'suffix' ? 20 : 60;
        if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $max
            || ($value !== '' && (!preg_match('/^[\p{L}\p{M} .\'\x{2019}-]+$/u', $value) || !preg_match('/\p{L}/u', $value)))) {
            throw new InvalidArgumentException('Please enter a valid ' . str_replace('_', ' ', $key) . '.');
        }
        $parts[$key] = $value;
    }
    if (mb_strlen(implode(' ', array_filter($parts)), 'UTF-8') > inquiry_name_max_length()) {
        throw new InvalidArgumentException('Full name must be 150 characters or less.');
    }
    return $parts;
}

function inquiry_name_join(array $parts): string
{
    return implode(' ', array_filter([$parts['first_name'], $parts['middle_name'], $parts['last_name'], $parts['suffix']], static fn ($part) => $part !== ''));
}

function inquiry_name_store_parts(mysqli $conn, int $inquiryId, array $parts): void
{
    $stmt = $conn->prepare('UPDATE service_inquiries SET contact_first_name = ?, contact_middle_name = ?, contact_last_name = ?, contact_suffix = ? WHERE id = ?');
    if (!$stmt) throw new RuntimeException('Name fields are not ready. Apply the database migration.');
    $stmt->bind_param('ssssi', $parts['first_name'], $parts['middle_name'], $parts['last_name'], $parts['suffix'], $inquiryId);
    if (!$stmt->execute()) throw new RuntimeException('Unable to save the name fields.');
}
