-- A product can be offered in a store only as part of its combos (not as a single product).
-- The store row (web_store_products) means "this store has the product"; spr_IsSoldAlone = 0 hides it from the catalog and search
-- and blocks ordering it on its own, while combos of that store can still use it (fixed items and choice lists).
ALTER TABLE web_store_products
    ADD COLUMN spr_IsSoldAlone tinyint(1) NOT NULL DEFAULT 1 COMMENT '0 = only available inside combos of this store' AFTER spr_IsAvailable;
