<?php
require_once __DIR__ . '/material_detail_suggestion_service.php';

function material_category_list(mysqli $conn): array
{
    $result = $conn->query('SELECT name FROM material_categories ORDER BY name');
    return array_column($result->fetch_all(MYSQLI_ASSOC), 'name');
}

function material_category_add(mysqli $conn, string $name): string
{
    $name = material_detail_normalize_name($name);
    $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($length > 80 || !material_detail_suggestion_valid_name($name)) {
        throw new InvalidArgumentException('Enter a valid category name, up to 80 characters.');
    }
    if (in_array(material_detail_name_identity($name), ['other', 'uncategorized'], true)) {
        throw new InvalidArgumentException('This category name is reserved.');
    }
    $statement = $conn->prepare('INSERT INTO material_categories (name) VALUES (?)');
    $statement->bind_param('s', $name);
    try {
        $statement->execute();
    } catch (mysqli_sql_exception $exception) {
        if ($exception->getCode() === 1062) {
            throw new InvalidArgumentException('This category already exists.');
        }
        throw $exception;
    }
    return $name;
}
