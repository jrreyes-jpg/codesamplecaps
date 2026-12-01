-- Listahan ng material categories para sa Inventory.
CREATE TABLE IF NOT EXISTS material_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(80) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_material_category_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO material_categories (name) VALUES
('Cable & Wire'), ('Connectors & Terminals'), ('Conduit & Raceway'),
('Fasteners & Hardware'), ('Electrical Components'), ('Network Components'),
('Automation / Control Components'), ('Uncategorized');

-- Panatilihin ang dating custom categories.
INSERT IGNORE INTO material_categories (name)
SELECT DISTINCT TRIM(specific_category) FROM materials
WHERE category = 'Other' AND specific_category IS NOT NULL AND TRIM(specific_category) <> '' AND TRIM(specific_category) <> 'Other';

INSERT IGNORE INTO material_categories (name)
SELECT DISTINCT TRIM(category) FROM materials
WHERE category IS NOT NULL AND TRIM(category) <> '' AND category <> 'Other';

-- Rollback: DROP TABLE material_categories; (only after checking dependencies).
