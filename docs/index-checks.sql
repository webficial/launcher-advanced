-- READ-ONLY diagnostics. Replace table names with your actual Magento table prefix if used.
SHOW INDEX FROM sales_order;
SHOW INDEX FROM sales_invoice;
SHOW INDEX FROM sales_shipment;
SHOW INDEX FROM sales_creditmemo;
SHOW INDEX FROM sales_shipment_track;
SHOW INDEX FROM customer_entity;
SHOW INDEX FROM customer_grid_flat;
SHOW INDEX FROM catalog_product_entity;
SHOW INDEX FROM catalog_product_entity_varchar;
SHOW INDEX FROM catalog_category_entity_varchar;
SHOW INDEX FROM cms_page;
SHOW INDEX FROM cms_block;

-- EXPLAIN only; use a real representative identifier in a staging database.
EXPLAIN SELECT entity_id, increment_id, store_id, status
FROM sales_order WHERE increment_id = '000012345' LIMIT 5;
EXPLAIN SELECT entity_id, increment_id FROM sales_invoice WHERE order_id = 12345 LIMIT 3;

-- Email search includes guest orders; no customer join. Check key, rows and Extra (filesort).
SHOW INDEX FROM sales_order WHERE Column_name = 'customer_email';
EXPLAIN SELECT entity_id, increment_id, store_id, status, created_at, customer_is_guest
FROM sales_order WHERE customer_email = 'guest@example.com' ORDER BY entity_id DESC LIMIT 10;

-- OPTIONAL DDL EXAMPLES (intentionally commented out).
-- Review existing leading indexes and online DDL support, table prefixes, key lengths,
-- capacity, replication, backup/rollback, and deployment procedures before adding anything.
-- Manage these in your own reviewed migration or declarative-schema companion module.
-- Do not add an index if an equivalent leading index already exists.
-- Existing full-column (customer_email) index also works with the InnoDB primary key.
-- Prefer (customer_email, entity_id) for explicitly ordered email lookup; do not duplicate.
-- ALTER TABLE sales_order ADD INDEX SALES_ORDER_CUSTOMER_EMAIL_ENTITY_ID (customer_email, entity_id);
-- ALTER TABLE sales_shipment_track ADD INDEX WEBFICIAL_LAUNCHER_TRACK_NUMBER (track_number);
-- ALTER TABLE catalog_product_entity_varchar ADD INDEX WEBFICIAL_LAUNCHER_PRODUCT_NAME (attribute_id, store_id, value);
-- ALTER TABLE catalog_category_entity_varchar ADD INDEX WEBFICIAL_LAUNCHER_CATEGORY_NAME (attribute_id, store_id, value);
-- ALTER TABLE customer_entity ADD INDEX WEBFICIAL_LAUNCHER_CUSTOMER_EMAIL (email);
-- ALTER TABLE cms_page ADD INDEX WEBFICIAL_LAUNCHER_PAGE_IDENTIFIER (identifier);
-- Clean relevant Magento DDL cache after separately deployed index changes.

-- Optional word search for larger catalogs (not required for bounded small catalogs).
-- Fulltext indexes cover ALL varchar values; review storage/write overhead and deployment first.
-- ALTER TABLE catalog_product_entity_varchar ADD FULLTEXT INDEX WEBFICIAL_LAUNCHER_PRODUCT_WORDS (value);
-- ALTER TABLE catalog_category_entity_varchar ADD FULLTEXT INDEX WEBFICIAL_LAUNCHER_CATEGORY_WORDS (value);
-- Resolve the actual name attribute ID from eav_attribute before testing; 41 is illustrative only.
-- EXPLAIN SELECT entity_id, value FROM catalog_product_entity_varchar
-- WHERE MATCH(value) AGAINST ('+Running* +short*' IN BOOLEAN MODE)
-- AND attribute_id = 41 AND store_id = 0 LIMIT 10;
