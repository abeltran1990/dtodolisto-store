-- Several supplier codes per product (each belongs to a supplier) and a history of product code changes.
CREATE TABLE IF NOT EXISTS web_product_supplier_codes (
    psc_ID           int          NOT NULL AUTO_INCREMENT,
    psc_ProductID    int          NOT NULL,
    psc_SupplierID   int          NOT NULL,
    psc_Code         varchar(60)  NOT NULL COMMENT 'The supplier''s own code for this product',
    psc_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    psc_DateUpdated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (psc_ID),
    UNIQUE KEY idx_product_supplier_codes_Product_Supplier_Code (psc_ProductID, psc_SupplierID, psc_Code),
    KEY idx_product_supplier_codes_SupplierID_Code (psc_SupplierID, psc_Code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE web_product_supplier_codes ADD CONSTRAINT fk_product_supplier_codes_products FOREIGN KEY (psc_ProductID) REFERENCES web_products (prd_ID);
ALTER TABLE web_product_supplier_codes ADD CONSTRAINT fk_product_supplier_codes_suppliers FOREIGN KEY (psc_SupplierID) REFERENCES web_suppliers (sup_ID);

-- Old product codes (prd_Sku). The storefront and bulk upload still find a product by a code it used to have.
CREATE TABLE IF NOT EXISTS web_product_code_history (
    pch_ID                 int          NOT NULL AUTO_INCREMENT,
    pch_ProductID          int          NOT NULL,
    pch_OldCode            varchar(50)  NOT NULL,
    pch_NewCode            varchar(50)  NOT NULL,
    pch_ChangedByStaffID   int          NULL,
    pch_DateCreated        datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (pch_ID),
    KEY idx_product_code_history_OldCode (pch_OldCode),
    KEY idx_product_code_history_ProductID (pch_ProductID)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE web_product_code_history ADD CONSTRAINT fk_product_code_history_products FOREIGN KEY (pch_ProductID) REFERENCES web_products (prd_ID);
