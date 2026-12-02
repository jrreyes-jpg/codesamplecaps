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

// Gamitin sa transaction ng material para hindi mabura ang napiling category.
function material_category_lock_for_use(mysqli $conn, string $category, string $specificCategory = ''): void
{
    $table = $conn->query("SHOW TABLES LIKE 'material_categories'");
    if (!$table || $table->num_rows === 0) return;
    $legacy = $category === 'Other';
    $name = $legacy ? trim($specificCategory) : trim($category);
    if ($name === '') return;
    $statement = $conn->prepare('SELECT id FROM material_categories WHERE name = ? FOR UPDATE');
    $statement->bind_param('s', $name);
    $statement->execute();
    $found = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!$found && !$legacy) throw new RuntimeException('Category no longer exists. Please select another category.');
}

function material_category_delete(mysqli $conn, string $name): void
{
    $name = material_detail_normalize_name($name);
    if ($name === '' || in_array(material_detail_name_identity($name), ['uncategorized', 'other'], true)) {
        throw new InvalidArgumentException('This category cannot be deleted.');
    }
    $conn->begin_transaction();
    try {
        $statement = $conn->prepare('SELECT id, name FROM material_categories WHERE name = ? FOR UPDATE');
        $statement->bind_param('s', $name);
        $statement->execute();
        $category = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!$category) throw new InvalidArgumentException('Category not found. Refresh the page.');
        $savedName = (string)$category['name'];
        $usage = $conn->prepare("SELECT id FROM materials WHERE category = ? OR (category = 'Other' AND specific_category = ?) LIMIT 1");
        $usage->bind_param('ss', $savedName, $savedName);
        $usage->execute();
        $used = $usage->get_result()->fetch_assoc();
        $usage->close();
        if ($used) throw new InvalidArgumentException('Category is used by an active or archived material. Move it first.');
        $id = (int)$category['id'];
        $delete = $conn->prepare('DELETE FROM material_categories WHERE id = ?');
        $delete->bind_param('i', $id);
        $delete->execute();
        $delete->close();
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}
