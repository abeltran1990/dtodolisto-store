-- Two separate per-store facts about a product (web_store_products):
--   1. The row itself: the product exists in this store, so its stock can be counted and swept (spr_IsAvailable, stock columns).
--   2. spr_IsSellable: it can be sold on its own. 0 = not offered alone (e.g. a burrito that is only sold inside its combos).
-- Renames spr_IsSoldAlone from 2026-12-11_store_product_sold_alone.sql; the values are kept.
ALTER TABLE web_store_products
    CHANGE COLUMN spr_IsSoldAlone spr_IsSellable tinyint(1) NOT NULL DEFAULT 1
    COMMENT 'Row = the product exists in this store (stock is tracked). 1 = it can be sold on its own; 0 = not offered alone (its combos still use it)';
