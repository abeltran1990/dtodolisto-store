/*
Base schema for a new project
Date: 2026-10-29
Database: DB_NAME

Load it once into the new, empty database with the mysql client:
    mysql -u <user> -p <database> < db/schema.sql
Every later schema change is a file in db/migrations/ (YYYY-MM-DD_name.sql),
applied with POST admin/migrations (header X-Migrate-Database: <database name>).
sys_migrations exists from the start, so the first migration file applies
without a baseline.

GET admin/backup-schema overwrites this file with a snapshot of the live
database, so once the project has its own tables this becomes its full schema.

Every table the shared modules use, in the same end state as debrain-shorturl
and debrain-quickapi after their shared_auth migrations:

  - sec_apikeys      API keys for integrations (apikey/add, apikey/token).
  - sec_sessions     One row per api token minted; Auth::isSessionActive()
                     checks it on every api-token request, so revoking a key
                     revokes its tokens.
  - sec_dpop_proofs  DPoP replay cache (modules/dpop.php).
  - sec_attempts     Failed credential checks per caller and route or gate
                     (modules/attempts.php, router 3.5.0 `limits` and `gates`).
                     Same as 2026-11-04_shared_attempts.sql in the other projects.
  - sys_migrations   Migration files applied or baselined (modules/migrations.php,
                     same definition as Migrations::createTable()).
*/

SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE IF NOT EXISTS `sec_apikeys` (
  `apk_ID` int NOT NULL AUTO_INCREMENT,
  `apk_IP` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `apk_Name` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `apk_Type` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `apk_Key` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `apk_Secret` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `apk_Duration` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT '+60 minutes',
  `apk_Status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT 'active' COMMENT 'active, revoked',
  `apk_CreatedDate` datetime DEFAULT NULL,
  PRIMARY KEY (`apk_ID`),
  UNIQUE KEY `Key` (`apk_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sec_sessions` (
  `ses_ID` int NOT NULL AUTO_INCREMENT,
  `ses_Session` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ses_IP` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ses_TokenName` varchar(100) DEFAULT NULL,
  `ses_Token` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'the jti, NOT the JWT',
  `ses_RefreshToken` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ses_TokenDate` double DEFAULT NULL,
  `ses_TokenExpiration` double DEFAULT NULL,
  `ses_Status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT 'active' COMMENT 'active, expired, revoked',
  PRIMARY KEY (`ses_ID`),
  KEY `session` (`ses_Session`),
  KEY `Token` (`ses_Token`),
  KEY `Expiration` (`ses_TokenExpiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sec_dpop_proofs` (
  `dpp_Hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'sha256(jkt|jti), hex',
  `dpp_Expiration` int NOT NULL COMMENT 'unix time after which the proof could not be accepted anyway',
  PRIMARY KEY (`dpp_Hash`),
  KEY `Expiration` (`dpp_Expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sec_attempts` (
  `att_Scope`       varchar(190) NOT NULL,
  `att_IP`          varchar(45)  NOT NULL,
  `att_WindowStart` datetime     NOT NULL,
  `att_Count`       int unsigned NOT NULL DEFAULT 1,
  `att_LastAt`      datetime     NOT NULL,
  PRIMARY KEY (`att_Scope`, `att_IP`),
  KEY `idx_att_IP` (`att_IP`),
  KEY `idx_att_WindowStart` (`att_WindowStart`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sys_migrations` (
  `mig_File` varchar(191) NOT NULL,
  `mig_Checksum` char(64) NOT NULL,
  `mig_Method` enum('applied','baseline') NOT NULL,
  `mig_AppliedAt` datetime NOT NULL,
  `mig_DurationMs` int unsigned DEFAULT NULL,
  PRIMARY KEY (`mig_File`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS=1;

-- =====================================================================
-- BUSINESS TABLES (D' Todo Listo). Source: database/schema.sql of the live
-- project, MariaDB collation (utf8mb4_unicode_ci). web_ business tables, sec_ staff/
-- security, sta_ statistics. Loaded after the base tables above.
-- =====================================================================

SET NAMES utf8mb4;

-- =====================================================================
-- 1. STORES AND COVERAGE
-- =====================================================================

CREATE TABLE web_stores (
    sto_ID                     int           NOT NULL AUTO_INCREMENT,
    sto_Code                   varchar(10)   NULL COMMENT 'Short code, e.g. Z10. Used in order numbers and reports',
    sto_Name                   varchar(150)  NULL,
    sto_ShortName              varchar(60)   NULL,
    sto_Phone                  varchar(20)   NULL,
    sto_Email                  varchar(255)  NULL,
    sto_AddressLine            varchar(255)  NULL COMMENT 'Also the pickup address',
    sto_Zona                   int           NULL,
    sto_Calle                  int           NULL,
    sto_Avenida                int           NULL,
    sto_Latitude               decimal(10,7) NULL,
    sto_Longitude              decimal(10,7) NULL,
    sto_Timezone               varchar(50)   NULL DEFAULT 'America/Guatemala',
    sto_IsActive               tinyint(1)    NULL DEFAULT 1,
    sto_IsAcceptingOrders      tinyint(1)    NULL DEFAULT 1 COMMENT 'Dashboard pause switch',
    sto_PausedReason           varchar(255)  NULL,
    sto_DatePausedUntil        datetime      NULL,
    sto_IsDeliveryNowEnabled   tinyint(1)    NULL DEFAULT 1,
    sto_IsScheduledEnabled     tinyint(1)    NULL DEFAULT 1,
    sto_IsPickupEnabled        tinyint(1)    NULL DEFAULT 0,
    sto_DeliveryEtaMinutes     int           NULL,
    sto_DeliveryEtaMinutesMin  int           NULL COMMENT 'Lower bound of the ETA range. NULL = upper bound',
    sto_PickupReadyMinutes     int           NULL,
    sto_DefaultDeliveryFee     decimal(10,2) NULL DEFAULT 0.00 COMMENT 'Fee when the minimum is met or not applied. 0 = free delivery',
    sto_DeliveryMinOrderAmount decimal(10,2) NULL DEFAULT 0.00 COMMENT 'Minimum subtotal for delivery. 0 = not applied',
    sto_DeliveryFeeBelowMin    decimal(10,2) NULL COMMENT 'Fee charged instead when the subtotal is below the minimum',
    sto_SlotLengthMinutes      int           NULL DEFAULT 30,
    sto_SlotLeadMinutes        int           NULL DEFAULT 60,
    sto_ScheduleDaysAhead      int           NULL DEFAULT 2,
    sto_UpdatedByStaffID       int           NULL,
    sto_DateCreated            datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sto_DateUpdated            datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (sto_ID),
    UNIQUE KEY idx_stores_Code (sto_Code),
    KEY idx_stores_IsActive (sto_IsActive),
    KEY idx_stores_UpdatedByStaffID (sto_UpdatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- One row per store and day of week. NULL window = service not offered that day.
CREATE TABLE web_store_hours (
    sth_ID              int          NOT NULL AUTO_INCREMENT,
    sth_StoreID         int          NOT NULL,
    sth_DayOfWeek       int          NULL COMMENT '0 = Sunday ... 6 = Saturday',
    sth_IsClosed        tinyint(1)   NULL DEFAULT 0 COMMENT '1 = closed all day',
    sth_OpensAt         varchar(5)   NULL COMMENT 'HH:MM store opens',
    sth_ClosesAt        varchar(5)   NULL COMMENT 'HH:MM store closes',
    sth_DeliveryStarts  varchar(5)   NULL COMMENT 'HH:MM first delivery',
    sth_DeliveryEnds    varchar(5)   NULL COMMENT 'HH:MM last delivery',
    sth_PickupStarts    varchar(5)   NULL COMMENT 'HH:MM first pickup',
    sth_PickupEnds      varchar(5)   NULL COMMENT 'HH:MM last pickup',
    sth_DateCreated     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sth_DateUpdated     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (sth_ID),
    UNIQUE KEY idx_store_hours_StoreID_DayOfWeek (sth_StoreID, sth_DayOfWeek)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Planned closed periods: holidays and temporary closures.
-- Immediate, unplanned pauses use sto_IsAcceptingOrders instead.
CREATE TABLE web_store_closures (
    stc_ID                 int           NOT NULL AUTO_INCREMENT,
    stc_StoreID            int           NOT NULL,
    stc_ClosureType        varchar(20)   NULL DEFAULT 'holiday' COMMENT 'holiday | temporary',
    stc_DateStarts         datetime      NULL COMMENT 'Closed from',
    stc_DateEnds           datetime      NULL COMMENT 'Closed until',
    stc_AppliesTo          varchar(10)   NULL DEFAULT 'all' COMMENT 'all | delivery | pickup',
    stc_IsRecurringYearly  tinyint(1)    NULL DEFAULT 0 COMMENT 'Holiday repeated every year on the same dates',
    stc_Reason             varchar(255)  NULL COMMENT 'Internal reason',
    stc_CustomerMessage    varchar(255)  NULL COMMENT 'Shown to customers, e.g. Cerrado por inventario',
    stc_CreatedByStaffID   int           NULL,
    stc_DateCreated        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    stc_DateUpdated        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (stc_ID),
    KEY idx_store_closures_StoreID_DateStarts_DateEnds (stc_StoreID, stc_DateStarts, stc_DateEnds),
    KEY idx_store_closures_CreatedByStaffID (stc_CreatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_store_delivery_zones (
    szn_ID                     int           NOT NULL AUTO_INCREMENT,
    szn_StoreID                int           NOT NULL,
    szn_Name                   varchar(100)  NULL,
    szn_ZoneType               varchar(20)   NULL DEFAULT 'street_grid' COMMENT 'street_grid | building_list | polygon (future) | radius (future)',
    szn_Zona                   int           NULL COMMENT 'Guatemala City zona. Calle/avenida numbers repeat per zona',
    szn_CalleFrom              int           NULL,
    szn_CalleTo                int           NULL,
    szn_AvenidaFrom            int           NULL,
    szn_AvenidaTo              int           NULL,
    szn_Polygon                text          NULL COMMENT 'Reserved: GeoJSON polygon',
    szn_RadiusMeters           int           NULL COMMENT 'Reserved',
    szn_DefaultDeliveryFee     decimal(10,2) NULL COMMENT 'NULL = store value. 0 = free',
    szn_DeliveryMinOrderAmount decimal(10,2) NULL COMMENT 'NULL = store value. 0 = not applied',
    szn_DeliveryFeeBelowMin    decimal(10,2) NULL COMMENT 'NULL = store value',
    szn_EtaMinutes             int           NULL COMMENT 'NULL = store value',
    szn_IsActive               tinyint(1)    NULL DEFAULT 1,
    szn_SortOrder              int           NULL DEFAULT 0,
    szn_DateCreated            datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    szn_DateUpdated            datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (szn_ID),
    KEY idx_store_delivery_zones_StoreID (szn_StoreID),
    KEY idx_store_delivery_zones_Zona (szn_Zona)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_store_zone_buildings (
    bld_ID              int           NOT NULL AUTO_INCREMENT,
    bld_DeliveryZoneID  int           NOT NULL,
    bld_Name            varchar(150)  NULL,
    bld_Address         varchar(255)  NULL,
    bld_Latitude        decimal(10,7) NULL,
    bld_Longitude       decimal(10,7) NULL,
    bld_IsActive        tinyint(1)    NULL DEFAULT 1,
    bld_SortOrder       int           NULL DEFAULT 0,
    bld_DateCreated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bld_DateUpdated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (bld_ID),
    KEY idx_store_zone_buildings_DeliveryZoneID (bld_DeliveryZoneID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Optional: only needed to cap orders per scheduled slot.
CREATE TABLE web_delivery_slots (
    dsl_ID             int       NOT NULL AUTO_INCREMENT,
    dsl_StoreID        int       NOT NULL,
    dsl_DateSlotStart  datetime  NULL,
    dsl_DateSlotEnd    datetime  NULL,
    dsl_Capacity       int       NULL,
    dsl_BookedCount    int       NULL DEFAULT 0,
    dsl_DateCreated    datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dsl_DateUpdated    datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (dsl_ID),
    UNIQUE KEY idx_delivery_slots_StoreID_DateSlotStart (dsl_StoreID, dsl_DateSlotStart)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 2. CUSTOMERS
-- =====================================================================

CREATE TABLE web_customers (
    cus_ID                  int           NOT NULL AUTO_INCREMENT,
    cus_UUID                varchar(36)   NOT NULL,
    cus_PhoneNumber         varchar(20)   NOT NULL COMMENT 'Unique identifier. Normalized E.164, e.g. +50255551234',
    cus_FirstName           varchar(100)  NULL,
    cus_LastName            varchar(100)  NULL,
    cus_Email               varchar(255)  NULL COMMENT 'Optional, not unique. For manual receipts',
    cus_InvoiceNit          varchar(20)   NULL DEFAULT 'CF' COMMENT 'Default tax ID for invoices. CF = consumidor final',
    cus_InvoiceName         varchar(150)  NULL COMMENT 'Default Facturado a',
    cus_InvoiceAddress      varchar(255)  NULL COMMENT 'Default Dirección de factura',
    cus_IsWhatsAppOptIn     tinyint(1)    NULL DEFAULT 1,
    cus_IsMarketingOptIn    tinyint(1)    NULL DEFAULT 0,
    cus_FavoriteStoreID     int           NULL,
    cus_LastFulfilmentType  varchar(20)   NULL COMMENT 'delivery_now | delivery_scheduled | pickup',
    cus_IsBlocked           tinyint(1)    NULL DEFAULT 0,
    cus_BlockedReason       varchar(255)  NULL,
    cus_DateLastOrder       datetime      NULL,
    cus_DateCreated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cus_DateUpdated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (cus_ID),
    UNIQUE KEY idx_customers_UUID (cus_UUID),
    UNIQUE KEY idx_customers_PhoneNumber (cus_PhoneNumber),
    KEY idx_customers_Email (cus_Email),
    KEY idx_customers_FavoriteStoreID (cus_FavoriteStoreID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_addresses (
    adr_ID            int           NOT NULL AUTO_INCREMENT,
    adr_UUID          varchar(36)   NOT NULL,
    adr_CustomerID    int           NOT NULL,
    adr_Label         varchar(50)   NULL COMMENT 'Casa, Oficina',
    adr_AddressType   varchar(20)   NULL DEFAULT 'street' COMMENT 'street | building',
    adr_Zona          int           NULL,
    adr_Calle         int           NULL,
    adr_Avenida       int           NULL,
    adr_HouseNumber   varchar(20)   NULL COMMENT 'e.g. 12-50',
    adr_BuildingID    int           NULL COMMENT 'When AddressType = building',
    adr_Unit          varchar(50)   NULL COMMENT 'Apartment or office',
    adr_Reference     varchar(255)  NULL,
    adr_Municipality  varchar(100)  NULL DEFAULT 'Guatemala',
    adr_Latitude      decimal(10,7) NULL,
    adr_Longitude     decimal(10,7) NULL,
    adr_IsDefault     tinyint(1)    NULL DEFAULT 0,
    adr_DateLastUsed  datetime      NULL,
    adr_DateCreated   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    adr_DateUpdated   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (adr_ID),
    UNIQUE KEY idx_addresses_UUID (adr_UUID),
    KEY idx_addresses_CustomerID (adr_CustomerID),
    KEY idx_addresses_BuildingID (adr_BuildingID),
    KEY idx_addresses_Zona_Calle_Avenida (adr_Zona, adr_Calle, adr_Avenida)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Optional: only if customer notifications use web push.
CREATE TABLE web_push_subscriptions (
    psb_ID           int           NOT NULL AUTO_INCREMENT,
    psb_CustomerID   int           NOT NULL,
    psb_Endpoint     varchar(500)  NULL,
    psb_KeyP256dh    varchar(255)  NULL,
    psb_KeyAuth      varchar(255)  NULL,
    psb_UserAgent    varchar(255)  NULL,
    psb_IsActive     tinyint(1)    NULL DEFAULT 1,
    psb_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    psb_DateUpdated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (psb_ID),
    KEY idx_push_subscriptions_CustomerID (psb_CustomerID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 3. CATALOG
-- =====================================================================

CREATE TABLE web_categories (
    cat_ID                int           NOT NULL AUTO_INCREMENT,
    cat_ParentCategoryID  int           NULL COMMENT 'NULL = top level',
    cat_Name              varchar(100)  NULL,
    cat_Slug              varchar(120)  NULL,
    cat_Path              varchar(400)  NULL COMMENT 'Materialized path, e.g. /bebidas/gaseosas/regulares',
    cat_Depth             int           NULL DEFAULT 1 COMMENT '1-3, enforced by the application',
    cat_IconUrl           varchar(500)  NULL,
    cat_ImageUrl          varchar(500)  NULL,
    cat_SortOrder         int           NULL DEFAULT 0,
    cat_IsActive          tinyint(1)    NULL DEFAULT 1,
    cat_UpdatedByStaffID  int           NULL,
    cat_DateCreated       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cat_DateUpdated       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (cat_ID),
    UNIQUE KEY idx_categories_Path (cat_Path),
    KEY idx_categories_ParentCategoryID (cat_ParentCategoryID),
    KEY idx_categories_UpdatedByStaffID (cat_UpdatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_brands (
    brn_ID           int           NOT NULL AUTO_INCREMENT,
    brn_Name         varchar(100)  NULL,
    brn_LogoUrl      varchar(500)  NULL,
    brn_IsActive     tinyint(1)    NULL DEFAULT 1,
    brn_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    brn_DateUpdated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (brn_ID),
    KEY idx_brands_Name (brn_Name)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Reference only for now.
CREATE TABLE web_suppliers (
    sup_ID           int           NOT NULL AUTO_INCREMENT,
    sup_Name         varchar(150)  NULL,
    sup_Nit          varchar(20)   NULL COMMENT 'Tax number (NIT)',
    sup_ContactName  varchar(150)  NULL,
    sup_Phone        varchar(20)   NULL,
    sup_Email        varchar(255)  NULL,
    sup_Notes        text          NULL,
    sup_IsActive     tinyint(1)    NULL DEFAULT 1,
    sup_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sup_DateUpdated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (sup_ID),
    KEY idx_suppliers_Name (sup_Name)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_products (
    prd_ID                  int           NOT NULL AUTO_INCREMENT,
    prd_Sku                 varchar(50)   NULL COMMENT 'Unique. Bulk upload matches on it',
    prd_Name                varchar(150)  NULL,
    prd_ShortName           varchar(50)   NULL COMMENT 'Per-unit label: Lomito 1, Lomito 2',
    prd_Description         text          NULL,
    prd_UnitLabel           varchar(50)   NULL COMMENT '600 ml, 150 g',
    prd_ProductType         varchar(20)   NULL DEFAULT 'simple' COMMENT 'simple | prepared | combo',
    prd_IsCustomizable      tinyint(1)    NULL DEFAULT 0,
    prd_PrepMinutes         int           NULL,
    prd_Cost                decimal(10,2) NULL,
    prd_Price               decimal(10,2) NULL COMMENT 'Base price; stores may override',
    prd_PriceMin            decimal(10,2) NULL COMMENT 'Offer guardrail: cost <= min <= price',
    prd_PriceMax            decimal(10,2) NULL COMMENT 'Offer guardrail: price <= max',
    prd_CategoryID          int           NOT NULL COMMENT 'Primary category, any level',
    prd_BrandID             int           NULL,
    prd_SupplierID          int           NULL,
    prd_ImageUrl            varchar(500)  NULL COMMENT 'Main image for list views',
    prd_SearchKeywords      text          NULL,
    prd_DateAvailableFrom   datetime      NULL COMMENT 'Optional. Limited-time products such as seasonal combos',
    prd_DateAvailableUntil  datetime      NULL COMMENT 'Optional',
    prd_SortOrder           int           NULL DEFAULT 0,
    prd_IsActive            tinyint(1)    NULL DEFAULT 1,
    prd_Tint                varchar(20)   NULL COMMENT 'Tile colour class: t-amarillo | t-naranja | t-azul | t-gris. NULL = from category',
    prd_UpdatedByStaffID    int           NULL,
    prd_DateCreated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    prd_DateUpdated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (prd_ID),
    UNIQUE KEY idx_products_Sku (prd_Sku),
    KEY idx_products_CategoryID (prd_CategoryID),
    KEY idx_products_BrandID (prd_BrandID),
    KEY idx_products_SupplierID (prd_SupplierID),
    KEY idx_products_IsActive (prd_IsActive),
    KEY idx_products_UpdatedByStaffID (prd_UpdatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_product_images (
    pim_ID           int           NOT NULL AUTO_INCREMENT,
    pim_ProductID    int           NOT NULL,
    pim_Url          varchar(500)  NULL,
    pim_AltText      varchar(255)  NULL,
    pim_SortOrder    int           NULL DEFAULT 0,
    pim_IsPrimary    tinyint(1)    NULL DEFAULT 0,
    pim_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pim_DateUpdated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pim_ID),
    KEY idx_product_images_ProductID (pim_ProductID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Extra categories. prd_CategoryID stays the primary one.
CREATE TABLE web_product_categories (
    pca_ID           int       NOT NULL AUTO_INCREMENT,
    pca_ProductID    int       NOT NULL,
    pca_CategoryID   int       NOT NULL,
    pca_SortOrder    int       NULL DEFAULT 0,
    pca_DateCreated  datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pca_DateUpdated  datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pca_ID),
    UNIQUE KEY idx_product_categories_ProductID_CategoryID (pca_ProductID, pca_CategoryID),
    KEY idx_product_categories_CategoryID (pca_CategoryID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Store x product differences. Missing row = available at base price.
CREATE TABLE web_store_products (
    spr_ID                   int           NOT NULL AUTO_INCREMENT,
    spr_StoreID              int           NOT NULL,
    spr_ProductID            int           NOT NULL,
    spr_IsAvailable          tinyint(1)    NULL DEFAULT 1 COMMENT 'Set by the dashboard switch and the daily sweep',
    spr_IsSellable           tinyint(1)    NOT NULL DEFAULT 1 COMMENT 'Row = the product exists in this store (stock is tracked). 1 = it can be sold on its own; 0 = not offered alone (its combos still use it)',
    spr_DateUnavailableSince datetime      NULL COMMENT 'When it was last marked unavailable. NULL while available',
    spr_DateLastChecked      datetime      NULL COMMENT 'Last daily sweep that confirmed its state',
    spr_PriceOverride        decimal(10,2) NULL COMMENT 'NULL = base price',
    spr_CostOverride         decimal(10,2) NULL COMMENT 'NULL = base cost',
    spr_IsFeatured           tinyint(1)    NULL DEFAULT 0,
    spr_SortOrder            int           NULL,
    spr_IsInventoryTracked   tinyint(1)    NULL DEFAULT 0 COMMENT 'Future: inventory off for now',
    spr_StockQuantity        int           NULL COMMENT 'Cached total of web_inventory_movements',
    spr_LowStockThreshold    int           NULL,
    spr_UpdatedByStaffID     int           NULL,
    spr_DateCreated          datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    spr_DateUpdated          datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (spr_ID),
    UNIQUE KEY idx_store_products_StoreID_ProductID (spr_StoreID, spr_ProductID),
    KEY idx_store_products_ProductID (spr_ProductID),
    KEY idx_store_products_StoreID_IsAvailable (spr_StoreID, spr_IsAvailable),
    KEY idx_store_products_UpdatedByStaffID (spr_UpdatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_option_groups (
    opg_ID            int           NOT NULL AUTO_INCREMENT,
    opg_Name          varchar(100)  NULL COMMENT 'Shown to customers, e.g. Acompañamiento',
    opg_InternalName  varchar(100)  NULL,
    opg_MinSelect     int           NULL DEFAULT 0 COMMENT '0 = optional, 1+ = required',
    opg_MaxSelect     int           NULL DEFAULT 1 COMMENT '1 = single choice',
    opg_SortOrder     int           NULL DEFAULT 0,
    opg_IsActive      tinyint(1)    NULL DEFAULT 1,
    opg_DateCreated   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    opg_DateUpdated   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (opg_ID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_options (
    opt_ID               int           NOT NULL AUTO_INCREMENT,
    opt_OptionGroupID    int           NOT NULL,
    opt_Name             varchar(100)  NULL,
    opt_PriceDelta       decimal(10,2) NULL DEFAULT 0.00 COMMENT '0 = included',
    opt_LinkedProductID  int           NULL COMMENT 'Option that is a stock item, e.g. the drink in a combo',
    opt_IsDefault        tinyint(1)    NULL DEFAULT 0,
    opt_IsActive         tinyint(1)    NULL DEFAULT 1,
    opt_SortOrder        int           NULL DEFAULT 0,
    opt_DateCreated      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    opt_DateUpdated      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (opt_ID),
    KEY idx_options_OptionGroupID (opt_OptionGroupID),
    KEY idx_options_LinkedProductID (opt_LinkedProductID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_product_option_groups (
    pog_ID                 int       NOT NULL AUTO_INCREMENT,
    pog_ProductID          int       NOT NULL,
    pog_OptionGroupID      int       NOT NULL,
    pog_SortOrder          int       NULL DEFAULT 0,
    pog_MinSelectOverride  int       NULL COMMENT 'NULL = group default',
    pog_MaxSelectOverride  int       NULL COMMENT 'NULL = group default',
    pog_DateCreated        datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pog_DateUpdated        datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pog_ID),
    UNIQUE KEY idx_product_option_groups_ProductID_OptionGroupID (pog_ProductID, pog_OptionGroupID),
    KEY idx_product_option_groups_OptionGroupID (pog_OptionGroupID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Store x option differences, e.g. no camote today. Missing row = available.
CREATE TABLE web_store_options (
    sop_ID                   int           NOT NULL AUTO_INCREMENT,
    sop_StoreID              int           NOT NULL,
    sop_OptionID             int           NOT NULL,
    sop_IsAvailable          tinyint(1)    NULL DEFAULT 1 COMMENT 'Daily sweep state: 0 = out right now. Not copied between stores. A row exists = the option is offered (sold) in this store',
    sop_DateUnavailableSince datetime      NULL,
    sop_DateLastChecked      datetime      NULL,
    sop_PriceDeltaOverride   decimal(10,2) NULL,
    sop_UpdatedByStaffID     int           NULL,
    sop_DateCreated          datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sop_DateUpdated          datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (sop_ID),
    UNIQUE KEY idx_store_options_StoreID_OptionID (sop_StoreID, sop_OptionID),
    KEY idx_store_options_OptionID (sop_OptionID),
    KEY idx_store_options_UpdatedByStaffID (sop_UpdatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Fixed parts of a combo. Choices inside a combo use option groups.
CREATE TABLE web_combo_items (
    cmb_ID                  int       NOT NULL AUTO_INCREMENT,
    cmb_ComboProductID      int       NOT NULL,
    cmb_ComponentProductID  int       NOT NULL,
    cmb_Quantity            int       NULL DEFAULT 1,
    cmb_DateCreated         datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cmb_DateUpdated         datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (cmb_ID),
    UNIQUE KEY idx_combo_items_ComboProductID_ComponentProductID (cmb_ComboProductID, cmb_ComponentProductID),
    KEY idx_combo_items_ComponentProductID (cmb_ComponentProductID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Optional: loaded into the Redis search index.
CREATE TABLE web_search_synonyms (
    syn_ID             int           NOT NULL AUTO_INCREMENT,
    syn_Term           varchar(100)  NULL COMMENT 'e.g. sodas',
    syn_CanonicalTerm  varchar(100)  NULL COMMENT 'e.g. gaseosa',
    syn_DateCreated    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    syn_DateUpdated    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (syn_ID),
    UNIQUE KEY idx_search_synonyms_Term (syn_Term)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 4. PROMOTIONS, BANNERS, PRICING ALERTS
-- =====================================================================

-- Time-limited price discounts, per store. Combos are products (web_combo_items);
-- a combo can also be discounted by a promotion.
CREATE TABLE web_promotions (
    pro_ID                  int           NOT NULL AUTO_INCREMENT,
    pro_Name                varchar(150)  NULL,
    pro_PromoType           varchar(20)   NULL DEFAULT 'fixed_price' COMMENT 'percent_off | amount_off | fixed_price',
    pro_Value               decimal(10,2) NULL COMMENT 'Percent, amount or final price, per PromoType',
    pro_DateStarts          datetime      NULL,
    pro_DateEnds            datetime      NULL,
    pro_DaysOfWeek          varchar(13)   NULL COMMENT 'Optional, e.g. 1,2,3,4,5 (0 = Sunday)',
    pro_TimeFrom            varchar(5)    NULL COMMENT 'Optional HH:MM',
    pro_TimeTo              varchar(5)    NULL COMMENT 'Optional HH:MM',
    pro_IsAllStores         tinyint(1)    NULL DEFAULT 0 COMMENT '1 = ignore web_promotion_stores',
    pro_Priority            int           NULL DEFAULT 0,
    pro_IsStackable         tinyint(1)    NULL DEFAULT 0,
    pro_MaxUsesTotal        int           NULL,
    pro_MaxUsesPerCustomer  int           NULL,
    pro_IsShownInOffers     tinyint(1)    NULL DEFAULT 1,
    pro_IsActive            tinyint(1)    NULL DEFAULT 1,
    pro_CreatedByStaffID    int           NULL,
    pro_UpdatedByStaffID    int           NULL,
    pro_DateCreated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pro_DateUpdated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pro_ID),
    KEY idx_promotions_DateStarts_DateEnds (pro_DateStarts, pro_DateEnds),
    KEY idx_promotions_IsActive (pro_IsActive),
    KEY idx_promotions_CreatedByStaffID (pro_CreatedByStaffID),
    KEY idx_promotions_UpdatedByStaffID (pro_UpdatedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_promotion_stores (
    pst_ID             int           NOT NULL AUTO_INCREMENT,
    pst_PromotionID    int           NOT NULL,
    pst_StoreID        int           NOT NULL,
    pst_ValueOverride  decimal(10,2) NULL COMMENT 'Store-specific value. NULL = pro_Value',
    pst_DateCreated    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pst_DateUpdated    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pst_ID),
    UNIQUE KEY idx_promotion_stores_PromotionID_StoreID (pst_PromotionID, pst_StoreID),
    KEY idx_promotion_stores_StoreID (pst_StoreID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- One row per target. Exactly one of ProductID / CategoryID / BrandID is set.
CREATE TABLE web_promotion_targets (
    ptg_ID           int          NOT NULL AUTO_INCREMENT,
    ptg_PromotionID  int          NOT NULL,
    ptg_TargetType   varchar(20)  NULL DEFAULT 'product' COMMENT 'product | category | brand',
    ptg_ProductID    int          NULL,
    ptg_CategoryID   int          NULL,
    ptg_BrandID      int          NULL,
    ptg_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ptg_DateUpdated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ptg_ID),
    KEY idx_promotion_targets_PromotionID (ptg_PromotionID),
    KEY idx_promotion_targets_ProductID (ptg_ProductID),
    KEY idx_promotion_targets_CategoryID (ptg_CategoryID),
    KEY idx_promotion_targets_BrandID (ptg_BrandID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Home banners. Can point to a promotion, a product (e.g. a combo) or a category.
CREATE TABLE web_banners (
    ban_ID           int           NOT NULL AUTO_INCREMENT,
    ban_PromotionID  int           NULL,
    ban_Overline     varchar(60)   NULL COMMENT 'All caps line, e.g. SOLO ESTA SEMANA',
    ban_Title        varchar(100)  NULL,
    ban_Subtitle     varchar(150)  NULL,
    ban_ImageUrl     varchar(500)  NULL,
    ban_LinkType     varchar(20)   NULL DEFAULT 'promotion' COMMENT 'promotion | product | category | url',
    ban_ProductID    int           NULL,
    ban_CategoryID   int           NULL,
    ban_LinkUrl      varchar(500)  NULL,
    ban_DateStarts   datetime      NULL,
    ban_DateEnds     datetime      NULL,
    ban_SortOrder    int           NULL DEFAULT 0,
    ban_IsActive     tinyint(1)    NULL DEFAULT 1,
    ban_Theme        varchar(20)   NULL COMMENT 'Banner colour: amarillo | naranja | azul',
    ban_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ban_DateUpdated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ban_ID),
    KEY idx_banners_PromotionID (ban_PromotionID),
    KEY idx_banners_ProductID (ban_ProductID),
    KEY idx_banners_CategoryID (ban_CategoryID),
    KEY idx_banners_DateStarts_DateEnds (ban_DateStarts, ban_DateEnds)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_banner_stores (
    bst_ID           int       NOT NULL AUTO_INCREMENT,
    bst_BannerID     int       NOT NULL,
    bst_StoreID      int       NOT NULL,
    bst_SortOrder    int       NULL COMMENT 'Per-store order; NULL = banner default',
    bst_DateCreated  datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bst_DateUpdated  datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (bst_ID),
    UNIQUE KEY idx_banner_stores_BannerID_StoreID (bst_BannerID, bst_StoreID),
    KEY idx_banner_stores_StoreID (bst_StoreID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Confirmed but unresolved pricing guardrail warnings.
CREATE TABLE web_pricing_alerts (
    pal_ID                  int          NOT NULL AUTO_INCREMENT,
    pal_ProductID           int          NOT NULL,
    pal_StoreID             int          NULL COMMENT 'NULL = base values, all stores',
    pal_PromotionID         int          NULL COMMENT 'Set for promo_out_of_range',
    pal_Rule                varchar(30)  NULL COMMENT 'cost_above_min | price_below_min | price_above_max | price_below_cost | promo_out_of_range',
    pal_ValuesSnapshot      text         NULL COMMENT 'JSON: cost, price, price_min, price_max, offer price',
    pal_CreatedByStaffID    int          NULL COMMENT 'Who confirmed the warning; NULL for imports run by the system',
    pal_DateResolved        datetime     NULL,
    pal_ResolvedByStaffID   int          NULL,
    pal_DateCreated         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    pal_DateUpdated         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (pal_ID),
    KEY idx_pricing_alerts_ProductID (pal_ProductID),
    KEY idx_pricing_alerts_StoreID (pal_StoreID),
    KEY idx_pricing_alerts_PromotionID (pal_PromotionID),
    KEY idx_pricing_alerts_DateResolved (pal_DateResolved),
    KEY idx_pricing_alerts_CreatedByStaffID (pal_CreatedByStaffID),
    KEY idx_pricing_alerts_ResolvedByStaffID (pal_ResolvedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 5. ORDERS AND FULFILMENT
-- =====================================================================

-- One list for store rejections and for cancellations by either side.
CREATE TABLE web_cancellation_reasons (
    crs_ID              int           NOT NULL AUTO_INCREMENT,
    crs_Code            varchar(40)   NULL COMMENT 'OUT_OF_ZONE, NO_STOCK, CUSTOMER_CHANGED_MIND, TOO_SLOW, NO_ANSWER, STORE_CLOSING, OTHER',
    crs_Label           varchar(150)  NULL,
    crs_AppliesTo       varchar(10)   NULL DEFAULT 'both' COMMENT 'customer | staff | both',
    crs_IsNoteRequired  tinyint(1)    NULL DEFAULT 0,
    crs_IsActive        tinyint(1)    NULL DEFAULT 1,
    crs_SortOrder       int           NULL DEFAULT 0,
    crs_DateCreated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    crs_DateUpdated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (crs_ID),
    UNIQUE KEY idx_cancellation_reasons_Code (crs_Code)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_orders (
    ord_ID                       int           NOT NULL AUTO_INCREMENT,
    ord_UUID                     varchar(36)   NOT NULL COMMENT 'Used in the customer tracking link',
    ord_OrderNumber              varchar(20)   NOT NULL COMMENT 'Human-readable unique identifier, e.g. DTL-10482',
    ord_StoreID                  int           NOT NULL,
    ord_CustomerID               int           NOT NULL,
    -- Customer snapshot
    ord_CustomerPhone            varchar(20)   NULL,
    ord_CustomerName             varchar(150)  NULL,
    ord_CustomerEmail            varchar(255)  NULL,
    -- Tax data for the invoice (nothing is charged in the system)
    ord_InvoiceNit               varchar(20)   NULL DEFAULT 'CF' COMMENT 'NIT. CF = consumidor final',
    ord_InvoiceName              varchar(150)  NULL COMMENT 'Facturado a',
    ord_InvoiceAddress           varchar(255)  NULL COMMENT 'Dirección de factura',
    -- Fulfilment
    ord_FulfilmentType           varchar(20)   NULL DEFAULT 'delivery_now' COMMENT 'delivery_now | delivery_scheduled | pickup',
    ord_DateScheduledStart       datetime      NULL,
    ord_DateScheduledEnd         datetime      NULL,
    ord_AddressID                int           NULL COMMENT 'NULL for pickup',
    ord_DeliveryZoneID           int           NULL,
    ord_BuildingID               int           NULL,
    -- Address snapshot
    ord_Zona                     int           NULL,
    ord_Calle                    int           NULL,
    ord_Avenida                  int           NULL,
    ord_HouseNumber              varchar(20)   NULL,
    ord_BuildingName             varchar(150)  NULL,
    ord_Unit                     varchar(50)   NULL,
    ord_Reference                varchar(255)  NULL,
    ord_AddressText              varchar(500)  NULL COMMENT 'Formatted address as shown to staff and driver',
    ord_Latitude                 decimal(10,7) NULL,
    ord_Longitude                decimal(10,7) NULL,
    ord_SpecialInstructions      text          NULL,
    -- Totals at checkout
    ord_SubtotalOriginal         decimal(10,2) NULL,
    ord_DiscountTotalOriginal    decimal(10,2) NULL DEFAULT 0.00,
    ord_DeliveryFee              decimal(10,2) NULL DEFAULT 0.00 COMMENT 'Fixed at checkout; adjustments do not change it',
    ord_IsBelowDeliveryMin       tinyint(1)    NULL DEFAULT 0 COMMENT '1 = below-minimum fee applied',
    ord_TotalOriginal            decimal(10,2) NULL,
    -- Totals after adjustments (amount to collect, used in sales)
    ord_SubtotalFinal            decimal(10,2) NULL,
    ord_DiscountTotalFinal       decimal(10,2) NULL DEFAULT 0.00,
    ord_TotalFinal               decimal(10,2) NULL,
    -- Status
    ord_Status                   varchar(20)   NULL DEFAULT 'PLACED' COMMENT 'PLACED | ACCEPTED | AWAITING_CUSTOMER | READY_FOR_PICKUP | OUT_FOR_DELIVERY | PICKED_UP | DELIVERED | REJECTED | CANCELLED',
    ord_Source                   varchar(10)   NULL DEFAULT 'web' COMMENT 'web | app | phone',
    -- Payment at delivery or pickup (nothing is charged online)
    ord_PaymentMethod            varchar(10)   NULL COMMENT 'cash | card',
    ord_CardType                 varchar(20)   NULL COMMENT 'visa_mastercard | amex. Card payments only',
    ord_CashChangeFor            decimal(10,2) NULL COMMENT 'Bill the customer pays with, cash only',
    -- People and milestones
    ord_AcceptedByStaffID        int           NULL,
    ord_DriverStaffID            int           NULL,
    ord_DateAccepted             datetime      NULL,
    ord_DateReady                datetime      NULL,
    ord_DateDispatched           datetime      NULL,
    ord_DateDelivered            datetime      NULL COMMENT 'Delivered or picked up',
    ord_DateClosed               datetime      NULL,
    -- Rejection or cancellation (an order is never both)
    ord_CancelledByType          varchar(10)   NULL COMMENT 'customer | staff. Rejections are staff',
    ord_CancelledByStaffID       int           NULL,
    ord_CancellationReasonID     int           NULL,
    ord_CancellationNote         varchar(500)  NULL,
    ord_CancelledFromStatus      varchar(20)   NULL,
    ord_DateCancelled            datetime      NULL COMMENT 'Rejected or cancelled',
    -- Messages
    ord_DateConfirmationSent     datetime      NULL COMMENT 'WhatsApp confirmation',
    ord_DateReceiptSent          datetime      NULL COMMENT 'Manual receipt',
    ord_ReceiptSentByStaffID     int           NULL,
    ord_DateCreated              datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ord_DateUpdated              datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ord_ID),
    UNIQUE KEY idx_orders_UUID (ord_UUID),
    UNIQUE KEY idx_orders_OrderNumber (ord_OrderNumber),
    KEY idx_orders_StoreID_Status (ord_StoreID, ord_Status),
    KEY idx_orders_StoreID_DateCreated (ord_StoreID, ord_DateCreated),
    KEY idx_orders_CustomerID (ord_CustomerID),
    KEY idx_orders_CustomerPhone (ord_CustomerPhone),
    KEY idx_orders_InvoiceNit (ord_InvoiceNit),
    KEY idx_orders_AddressID (ord_AddressID),
    KEY idx_orders_DeliveryZoneID (ord_DeliveryZoneID),
    KEY idx_orders_BuildingID (ord_BuildingID),
    KEY idx_orders_AcceptedByStaffID (ord_AcceptedByStaffID),
    KEY idx_orders_DriverStaffID (ord_DriverStaffID),
    KEY idx_orders_CancelledByStaffID (ord_CancelledByStaffID),
    KEY idx_orders_CancellationReasonID (ord_CancellationReasonID),
    KEY idx_orders_ReceiptSentByStaffID (ord_ReceiptSentByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- One proposal of changes sent to the customer.
CREATE TABLE web_order_changes (
    och_ID                 int           NOT NULL AUTO_INCREMENT,
    och_OrderID            int           NOT NULL,
    och_Token              varchar(64)   NOT NULL COMMENT 'For the customer answer link',
    och_ProposedByStaffID  int           NOT NULL,
    och_Channel            varchar(20)   NULL DEFAULT 'whatsapp_link' COMMENT 'phone_call | whatsapp_link | sms_link | in_person',
    och_Status             varchar(20)   NULL DEFAULT 'pending' COMMENT 'pending | accepted | rejected | expired',
    och_TotalBefore        decimal(10,2) NULL,
    och_TotalAfter         decimal(10,2) NULL,
    och_Notes              text          NULL COMMENT 'What was agreed on the phone',
    och_DateResponded      datetime      NULL,
    och_DateExpires        datetime      NULL,
    och_DateCreated        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Date proposed',
    och_DateUpdated        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (och_ID),
    UNIQUE KEY idx_order_changes_Token (och_Token),
    KEY idx_order_changes_OrderID (och_OrderID),
    KEY idx_order_changes_ProposedByStaffID (och_ProposedByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Order lines are never deleted: removed lines keep their row with a status.
CREATE TABLE web_order_items (
    ori_ID                   int           NOT NULL AUTO_INCREMENT,
    ori_OrderID              int           NOT NULL,
    ori_ProductID            int           NOT NULL,
    ori_ProductName          varchar(150)  NULL COMMENT 'Snapshot',
    ori_Quantity             int           NULL DEFAULT 1 COMMENT 'Ordered. Personalized units are one row each unless identical',
    ori_QuantityConfirmed    int           NULL COMMENT 'What the store actually had',
    ori_UnitBasePrice        decimal(10,2) NULL COMMENT 'Store price before promotion',
    ori_UnitPrice            decimal(10,2) NULL COMMENT 'After promotion',
    ori_OptionsTotal         decimal(10,2) NULL DEFAULT 0.00 COMMENT 'Option deltas per unit',
    ori_DiscountAmount       decimal(10,2) NULL DEFAULT 0.00,
    ori_LineTotal            decimal(10,2) NULL COMMENT '(UnitPrice + OptionsTotal) x QuantityConfirmed',
    ori_PromotionID          int           NULL,
    ori_SpecialInstructions  text          NULL,
    ori_PickStatus           varchar(20)   NULL DEFAULT 'pending' COMMENT 'pending | picked | unavailable | replaced | removed',
    ori_ReplacesOrderItemID  int           NULL COMMENT 'Set on replacement rows',
    ori_IsAddedByStaff       tinyint(1)    NULL DEFAULT 0,
    ori_OrderChangeID        int           NULL,
    ori_DateCreated          datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ori_DateUpdated          datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ori_ID),
    KEY idx_order_items_OrderID (ori_OrderID),
    KEY idx_order_items_ProductID (ori_ProductID),
    KEY idx_order_items_PromotionID (ori_PromotionID),
    KEY idx_order_items_ReplacesOrderItemID (ori_ReplacesOrderItemID),
    KEY idx_order_items_OrderChangeID (ori_OrderChangeID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Selected options per order item, snapshotted.
CREATE TABLE web_order_item_options (
    oio_ID               int           NOT NULL AUTO_INCREMENT,
    oio_OrderItemID      int           NOT NULL,
    oio_OptionID         int           NULL COMMENT 'Reference only; snapshot columns are authoritative',
    oio_OptionGroupName  varchar(100)  NULL,
    oio_OptionName       varchar(100)  NULL,
    oio_PriceDelta       decimal(10,2) NULL DEFAULT 0.00,
    oio_Quantity         int           NULL DEFAULT 1,
    oio_DateCreated      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    oio_DateUpdated      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (oio_ID),
    KEY idx_order_item_options_OrderItemID (oio_OrderItemID),
    KEY idx_order_item_options_OptionID (oio_OptionID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Every product added, removed or changed in quantity after checkout.
-- Kept with the order for later review, including proposals the customer rejected.
CREATE TABLE web_order_adjustments (
    oad_ID              int           NOT NULL AUTO_INCREMENT,
    oad_OrderID         int           NOT NULL,
    oad_OrderItemID     int           NULL COMMENT 'Line affected; for added products, the new line',
    oad_ProductID       int           NULL,
    oad_ProductName     varchar(150)  NULL COMMENT 'Snapshot',
    oad_AdjustmentType  varchar(20)   NULL COMMENT 'added | removed | quantity_changed',
    oad_InitiatedBy     varchar(10)   NULL DEFAULT 'store' COMMENT 'store | customer',
    oad_Reason          varchar(30)   NULL COMMENT 'unavailable | customer_request | substitution | correction',
    oad_QuantityBefore  int           NULL,
    oad_QuantityAfter   int           NULL,
    oad_UnitPrice       decimal(10,2) NULL COMMENT 'Unit price incl. options at the time',
    oad_AmountDelta     decimal(10,2) NULL COMMENT 'Effect on the order total; negative for removals',
    oad_Status          varchar(10)   NULL DEFAULT 'applied' COMMENT 'proposed | applied | rejected',
    oad_OrderChangeID   int           NULL COMMENT 'Proposal it belonged to, if any',
    oad_StaffID         int           NULL COMMENT 'Who made the adjustment',
    oad_Note            varchar(500)  NULL,
    oad_DateCreated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    oad_DateUpdated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (oad_ID),
    KEY idx_order_adjustments_OrderID (oad_OrderID),
    KEY idx_order_adjustments_OrderItemID (oad_OrderItemID),
    KEY idx_order_adjustments_ProductID (oad_ProductID),
    KEY idx_order_adjustments_OrderChangeID (oad_OrderChangeID),
    KEY idx_order_adjustments_StaffID (oad_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Status history. Exactly one of StaffID / CustomerID is set, or neither for system.
CREATE TABLE web_order_status_events (
    ose_ID             int           NOT NULL AUTO_INCREMENT,
    ose_OrderID        int           NOT NULL,
    ose_FromStatus     varchar(20)   NULL,
    ose_ToStatus       varchar(20)   NULL,
    ose_ChangedByType  varchar(10)   NULL COMMENT 'customer | staff | driver | system',
    ose_StaffID        int           NULL,
    ose_CustomerID     int           NULL,
    ose_Note           varchar(500)  NULL,
    ose_DateCreated    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (ose_ID),
    KEY idx_order_status_events_OrderID (ose_OrderID),
    KEY idx_order_status_events_StaffID (ose_StaffID),
    KEY idx_order_status_events_CustomerID (ose_CustomerID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Messages to customers. WhatsApp first, SMS fallback, manual receipts.
CREATE TABLE web_notifications (
    ntf_ID                  int           NOT NULL AUTO_INCREMENT,
    ntf_OrderID             int           NULL,
    ntf_CustomerID          int           NULL,
    ntf_Channel             varchar(10)   NULL DEFAULT 'whatsapp' COMMENT 'whatsapp | sms | email | web_push',
    ntf_Template            varchar(50)   NULL COMMENT 'order_confirmed, order_changes, out_for_delivery, cancelled, receipt',
    ntf_Payload             text          NULL COMMENT 'JSON',
    ntf_Status              varchar(10)   NULL DEFAULT 'queued' COMMENT 'queued | sent | delivered | failed',
    ntf_IsManual            tinyint(1)    NULL DEFAULT 0,
    ntf_SentByStaffID       int           NULL,
    ntf_ProviderMessageRef  varchar(100)  NULL,
    ntf_DateSent            datetime      NULL,
    ntf_DateCreated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ntf_DateUpdated         datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ntf_ID),
    KEY idx_notifications_OrderID (ntf_OrderID),
    KEY idx_notifications_CustomerID (ntf_CustomerID),
    KEY idx_notifications_Status (ntf_Status),
    KEY idx_notifications_SentByStaffID (ntf_SentByStaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 6. AVAILABILITY AND INVENTORY
-- =====================================================================

-- One daily check of the shelves per store.
CREATE TABLE web_availability_sweeps (
    avs_ID                    int       NOT NULL AUTO_INCREMENT,
    avs_StoreID               int       NOT NULL,
    avs_StaffID               int       NOT NULL COMMENT 'Who did the sweep',
    avs_DateSweep             datetime  NULL COMMENT 'Calendar day, time 00:00:00',
    avs_Status                varchar(20) NULL DEFAULT 'in_progress' COMMENT 'in_progress | completed',
    avs_ItemsChecked          int       NULL DEFAULT 0,
    avs_ItemsUnavailable      int       NULL DEFAULT 0,
    avs_ItemsBackAvailable    int       NULL DEFAULT 0 COMMENT 'Unavailable before, available now',
    avs_Notes                 text      NULL,
    avs_DateCompleted         datetime  NULL,
    avs_DateCreated           datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Sweep started',
    avs_DateUpdated           datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (avs_ID),
    UNIQUE KEY idx_availability_sweeps_StoreID_DateSweep (avs_StoreID, avs_DateSweep),
    KEY idx_availability_sweeps_StaffID (avs_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- One row per product or option checked. Exactly one of ProductID / OptionID is set.
-- Starts pre-filled with everything unavailable after the previous sweep.
CREATE TABLE web_availability_sweep_items (
    avi_ID                       int           NOT NULL AUTO_INCREMENT,
    avi_AvailabilitySweepID      int           NOT NULL,
    avi_ProductID                int           NULL,
    avi_OptionID                 int           NULL,
    avi_IsPreviouslyUnavailable  tinyint(1)    NULL DEFAULT 0 COMMENT '1 = unavailable before this sweep; must be rechecked',
    avi_IsAvailable              tinyint(1)    NULL COMMENT 'Result. NULL = not checked yet',
    avi_Note                     varchar(255)  NULL,
    avi_StaffID                  int           NULL COMMENT 'Who marked it, if not the sweep owner',
    avi_DateCreated              datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    avi_DateUpdated              datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (avi_ID),
    KEY idx_availability_sweep_items_AvailabilitySweepID_ProductID (avi_AvailabilitySweepID, avi_ProductID),
    KEY idx_availability_sweep_items_AvailabilitySweepID_OptionID (avi_AvailabilitySweepID, avi_OptionID),
    KEY idx_availability_sweep_items_ProductID (avi_ProductID),
    KEY idx_availability_sweep_items_OptionID (avi_OptionID),
    KEY idx_availability_sweep_items_StaffID (avi_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Structure ready, feature off.
CREATE TABLE web_inventory_movements (
    inv_ID             int           NOT NULL AUTO_INCREMENT,
    inv_StoreID        int           NOT NULL,
    inv_ProductID      int           NOT NULL,
    inv_QuantityDelta  int           NULL,
    inv_Reason         varchar(20)   NULL COMMENT 'sale | adjustment | restock | return | replacement | cancellation',
    inv_OrderItemID    int           NULL,
    inv_StaffID        int           NULL,
    inv_Note           varchar(255)  NULL,
    inv_DateCreated    datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (inv_ID),
    KEY idx_inventory_movements_StoreID_ProductID (inv_StoreID, inv_ProductID),
    KEY idx_inventory_movements_ProductID (inv_ProductID),
    KEY idx_inventory_movements_OrderItemID (inv_OrderItemID),
    KEY idx_inventory_movements_StaffID (inv_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 7. OPERATIONS
-- =====================================================================

CREATE TABLE web_import_jobs (
    imp_ID                int           NOT NULL AUTO_INCREMENT,
    imp_StaffID           int           NOT NULL,
    imp_FileName          varchar(255)  NULL,
    imp_Status            varchar(20)   NULL DEFAULT 'queued' COMMENT 'queued | processing | completed | failed',
    imp_RowsTotal         int           NULL DEFAULT 0,
    imp_RowsCreated       int           NULL DEFAULT 0,
    imp_RowsUpdated       int           NULL DEFAULT 0,
    imp_RowsFailed        int           NULL DEFAULT 0,
    imp_RowsWithWarnings  int           NULL DEFAULT 0,
    imp_ErrorReport       text          NULL COMMENT 'JSON: errors and guardrail warnings per row',
    imp_DateFinished      datetime      NULL,
    imp_DateCreated       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    imp_DateUpdated       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (imp_ID),
    KEY idx_import_jobs_StaffID (imp_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE web_settings (
    stg_ID           int           NOT NULL AUTO_INCREMENT,
    stg_Key          varchar(100)  NULL COMMENT 'e.g. tax_included, order_number_prefix, whatsapp_sender',
    stg_Value        text          NULL,
    stg_Description  varchar(255)  NULL,
    stg_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    stg_DateUpdated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (stg_ID),
    UNIQUE KEY idx_settings_Key (stg_Key)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 8. SECURITY: STAFF, ACCESS, SESSIONS, AUDIT
-- =====================================================================

CREATE TABLE sec_staff_users (
    stf_ID            int           NOT NULL AUTO_INCREMENT,
    stf_UUID          varchar(36)   NOT NULL,
    stf_Email         varchar(255)  NULL COMMENT 'Login of admins. Optional for other roles',
    stf_Username      varchar(30)   NULL COMMENT 'Login of non-admins: lower case letters, numbers, dot, dash, underscore',
    stf_FirstName     varchar(100)  NULL,
    stf_LastName      varchar(100)  NULL,
    stf_PhoneNumber   varchar(20)   NULL,
    stf_PasswordHash  varchar(255)  NULL,
    stf_Role          varchar(20)   NULL DEFAULT 'picker' COMMENT 'admin | store_manager | picker | driver',
    stf_IsActive      tinyint(1)    NULL DEFAULT 1,
    stf_DateLastLogin datetime      NULL,
    stf_DateCreated   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    stf_DateUpdated   datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (stf_ID),
    UNIQUE KEY idx_staff_users_UUID (stf_UUID),
    UNIQUE KEY idx_staff_users_Email (stf_Email),
    UNIQUE KEY idx_staff_users_Username (stf_Username),
    KEY idx_staff_users_Role (stf_Role)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Store access. Admins see every store and need no rows here.
CREATE TABLE sec_staff_stores (
    sst_ID           int          NOT NULL AUTO_INCREMENT,
    sst_StaffID      int          NOT NULL,
    sst_StoreID      int          NOT NULL,
    sst_RoleAtStore  varchar(20)  NULL COMMENT 'store_manager | picker | driver',
    sst_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sst_DateUpdated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (sst_ID),
    UNIQUE KEY idx_staff_stores_StaffID_StoreID (sst_StaffID, sst_StoreID),
    KEY idx_staff_stores_StoreID (sst_StoreID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Optional: live driver state for dispatching.
CREATE TABLE sec_driver_statuses (
    drv_ID              int           NOT NULL AUTO_INCREMENT,
    drv_StaffID         int           NOT NULL,
    drv_Status          varchar(20)   NULL DEFAULT 'offline' COMMENT 'offline | available | on_delivery',
    drv_CurrentOrderID  int           NULL,
    drv_LastLatitude    decimal(10,7) NULL,
    drv_LastLongitude   decimal(10,7) NULL,
    drv_DateCreated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    drv_DateUpdated     datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (drv_ID),
    UNIQUE KEY idx_driver_statuses_StaffID (drv_StaffID),
    KEY idx_driver_statuses_CurrentOrderID (drv_CurrentOrderID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sec_staff_sessions (
    ses_ID           int           NOT NULL AUTO_INCREMENT,
    ses_StaffID      int           NOT NULL,
    ses_Token        varchar(128)  NOT NULL COMMENT 'Store a hash, not the raw token',
    ses_IpAddress    varchar(45)   NULL,
    ses_UserAgent    varchar(255)  NULL,
    ses_DateExpires  datetime      NULL,
    ses_DateRevoked  datetime      NULL,
    ses_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (ses_ID),
    UNIQUE KEY idx_staff_sessions_Token (ses_Token),
    KEY idx_staff_sessions_StaffID (ses_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sec_password_resets (
    pwr_ID           int           NOT NULL AUTO_INCREMENT,
    pwr_StaffID      int           NOT NULL,
    pwr_Token        varchar(128)  NOT NULL COMMENT 'Store a hash, not the raw token',
    pwr_DateExpires  datetime      NULL,
    pwr_DateUsed     datetime      NULL,
    pwr_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (pwr_ID),
    UNIQUE KEY idx_password_resets_Token (pwr_Token),
    KEY idx_password_resets_StaffID (pwr_StaffID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Devices (browsers) a staff member has approved. Trust ends 7 days after the last sign-in on it.
CREATE TABLE sec_trusted_devices (
    tdv_ID            int          NOT NULL AUTO_INCREMENT,
    tdv_StaffID       int          NOT NULL,
    tdv_DeviceHash    varchar(64)  NOT NULL COMMENT 'SHA-256 of the device cookie. One browser can be trusted for several staff members',
    tdv_UserAgent     varchar(255) NULL,
    tdv_IpAddress     varchar(45)  NULL,
    tdv_DateLastLogin datetime     NOT NULL COMMENT 'Trust ends 7 days after this',
    tdv_DateRevoked   datetime     NULL,
    tdv_DateCreated   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    tdv_DateUpdated   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (tdv_ID),
    UNIQUE KEY idx_trusted_devices_StaffID_DeviceHash (tdv_StaffID, tdv_DeviceHash),
    KEY idx_trusted_devices_DeviceHash (tdv_DeviceHash)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- A sign-in from a device that is not trusted: a 6-digit code (emailed to an admin, or shown to the admins for a non-admin).
CREATE TABLE sec_device_challenges (
    dch_ID           int          NOT NULL AUTO_INCREMENT,
    dch_StaffID      int          NOT NULL,
    dch_TokenHash    varchar(64)  NOT NULL COMMENT 'SHA-256 of the token the sign-in screen holds between the two steps',
    dch_DeviceHash   varchar(64)  NOT NULL,
    dch_Method       varchar(10)  NOT NULL COMMENT 'email (admin) | app (non-admin: the admins see the code in the CMS)',
    dch_CodeHash     varchar(64)  NOT NULL COMMENT 'HMAC of the 6-digit code',
    dch_CodePlain    varchar(6)   NULL COMMENT 'Only for method app, so admins can read it out; cleared when the challenge ends',
    dch_Attempts     tinyint      NOT NULL DEFAULT 0,
    dch_Outcome      varchar(12)  NULL COMMENT 'NULL = open | verified | superseded | failed | rejected',
    dch_UserAgent    varchar(255) NULL,
    dch_IpAddress    varchar(45)  NULL,
    dch_DateExpires  datetime     NOT NULL,
    dch_DateCreated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dch_DateUpdated  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (dch_ID),
    UNIQUE KEY idx_device_challenges_TokenHash (dch_TokenHash),
    KEY idx_device_challenges_StaffID_DateCreated (dch_StaffID, dch_DateCreated),
    KEY idx_device_challenges_Outcome_DateExpires (dch_Outcome, dch_DateExpires)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Who changed what. Includes confirmed pricing guardrail warnings.
CREATE TABLE sec_audit_logs (
    aud_ID           int           NOT NULL AUTO_INCREMENT,
    aud_StaffID      int           NULL COMMENT 'NULL = system',
    aud_StoreID      int           NULL COMMENT 'Set when the change is store-scoped',
    aud_Entity       varchar(50)   NULL COMMENT 'Table name, e.g. web_store_products',
    aud_EntityRef    int           NULL COMMENT 'Row ID in aud_Entity (polymorphic, no FK)',
    aud_Action       varchar(30)   NULL COMMENT 'create | update | delete | confirm_warning | ...',
    aud_BeforeData   text          NULL COMMENT 'JSON',
    aud_AfterData    text          NULL COMMENT 'JSON',
    aud_Note         varchar(500)  NULL COMMENT 'e.g. guardrail rules confirmed',
    aud_DateCreated  datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (aud_ID),
    KEY idx_audit_logs_Entity_EntityRef (aud_Entity, aud_EntityRef),
    KEY idx_audit_logs_StaffID (aud_StaffID),
    KEY idx_audit_logs_StoreID (aud_StoreID),
    KEY idx_audit_logs_DateCreated (aud_DateCreated)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 9. STATISTICS
-- =====================================================================

-- Every product search, whether it found products, and whether a result
-- ended up in the cart.
CREATE TABLE sta_searches (
    srh_ID               int           NOT NULL AUTO_INCREMENT,
    srh_StoreID          int           NULL COMMENT 'Store selected when searching',
    srh_CustomerID       int           NULL COMMENT 'Known after checkout or from a returning phone',
    srh_SessionRef       varchar(64)   NULL COMMENT 'Anonymous browser session',
    srh_Query            varchar(200)  NULL COMMENT 'As typed',
    srh_QueryNormalized  varchar(200)  NULL COMMENT 'Lowercase, no accents, synonyms applied',
    srh_Source           varchar(20)   NULL DEFAULT 'search_box' COMMENT 'search_box | suggestion',
    srh_ResultCount      int           NULL DEFAULT 0,
    srh_IsHit            tinyint(1)    NULL DEFAULT 0 COMMENT '1 = at least one product found',
    srh_IsAddedToCart    tinyint(1)    NULL DEFAULT 0 COMMENT '1 = a product from these results was added to the cart',
    srh_AddedProductID   int           NULL COMMENT 'First product added from these results',
    srh_DateAddedToCart  datetime      NULL,
    srh_DateCreated      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    srh_DateUpdated      datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (srh_ID),
    KEY idx_searches_StoreID_DateCreated (srh_StoreID, srh_DateCreated),
    KEY idx_searches_QueryNormalized (srh_QueryNormalized),
    KEY idx_searches_IsHit (srh_IsHit),
    KEY idx_searches_CustomerID (srh_CustomerID),
    KEY idx_searches_SessionRef (srh_SessionRef),
    KEY idx_searches_AddedProductID (srh_AddedProductID)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- Optional: nightly aggregate for the sales screen.
CREATE TABLE sta_daily_sales (
    dsa_ID                 int           NOT NULL AUTO_INCREMENT,
    dsa_StoreID            int           NOT NULL,
    dsa_DateSales          datetime      NULL COMMENT 'Calendar day, time 00:00:00',
    dsa_Orders             int           NULL DEFAULT 0,
    dsa_OrdersRejected     int           NULL DEFAULT 0,
    dsa_OrdersCancelled    int           NULL DEFAULT 0,
    dsa_OrdersWithChanges  int           NULL DEFAULT 0,
    dsa_GrossTotal         decimal(12,2) NULL DEFAULT 0.00 COMMENT 'Sum of TotalOriginal',
    dsa_FinalTotal         decimal(12,2) NULL DEFAULT 0.00 COMMENT 'Sum of TotalFinal, delivered orders',
    dsa_AvgTicket          decimal(10,2) NULL,
    dsa_AvgPrepMinutes     decimal(6,1)  NULL,
    dsa_DateCreated        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    dsa_DateUpdated        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (dsa_ID),
    UNIQUE KEY idx_daily_sales_StoreID_DateSales (dsa_StoreID, dsa_DateSales)
) ENGINE=InnoDB
AUTO_INCREMENT=1
DEFAULT CHARSET=utf8mb4
COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 10. FOREIGN KEYS
-- =====================================================================

ALTER TABLE web_stores
ADD CONSTRAINT fk_stores_staff_users
FOREIGN KEY (sto_UpdatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_store_hours
ADD CONSTRAINT fk_store_hours_stores
FOREIGN KEY (sth_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_store_closures
ADD CONSTRAINT fk_store_closures_stores
FOREIGN KEY (stc_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_store_delivery_zones
ADD CONSTRAINT fk_store_delivery_zones_stores
FOREIGN KEY (szn_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_store_zone_buildings
ADD CONSTRAINT fk_store_zone_buildings_store_delivery_zones
FOREIGN KEY (bld_DeliveryZoneID)
REFERENCES web_store_delivery_zones (szn_ID);

ALTER TABLE web_delivery_slots
ADD CONSTRAINT fk_delivery_slots_stores
FOREIGN KEY (dsl_StoreID)
REFERENCES web_stores (sto_ID);

-- Customers
ALTER TABLE web_customers
ADD CONSTRAINT fk_customers_stores
FOREIGN KEY (cus_FavoriteStoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_addresses
ADD CONSTRAINT fk_addresses_customers
FOREIGN KEY (adr_CustomerID)
REFERENCES web_customers (cus_ID);

ALTER TABLE web_addresses
ADD CONSTRAINT fk_addresses_store_zone_buildings
FOREIGN KEY (adr_BuildingID)
REFERENCES web_store_zone_buildings (bld_ID);

ALTER TABLE web_push_subscriptions
ADD CONSTRAINT fk_push_subscriptions_customers
FOREIGN KEY (psb_CustomerID)
REFERENCES web_customers (cus_ID);

-- Catalog
ALTER TABLE web_categories
ADD CONSTRAINT fk_categories_categories
FOREIGN KEY (cat_ParentCategoryID)
REFERENCES web_categories (cat_ID);

ALTER TABLE web_categories
ADD CONSTRAINT fk_categories_staff_users
FOREIGN KEY (cat_UpdatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_products
ADD CONSTRAINT fk_products_categories
FOREIGN KEY (prd_CategoryID)
REFERENCES web_categories (cat_ID);

ALTER TABLE web_products
ADD CONSTRAINT fk_products_brands
FOREIGN KEY (prd_BrandID)
REFERENCES web_brands (brn_ID);

ALTER TABLE web_products
ADD CONSTRAINT fk_products_suppliers
FOREIGN KEY (prd_SupplierID)
REFERENCES web_suppliers (sup_ID);

ALTER TABLE web_products
ADD CONSTRAINT fk_products_staff_users
FOREIGN KEY (prd_UpdatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_product_images
ADD CONSTRAINT fk_product_images_products
FOREIGN KEY (pim_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_product_categories
ADD CONSTRAINT fk_product_categories_products
FOREIGN KEY (pca_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_product_categories
ADD CONSTRAINT fk_product_categories_categories
FOREIGN KEY (pca_CategoryID)
REFERENCES web_categories (cat_ID);

ALTER TABLE web_store_products
ADD CONSTRAINT fk_store_products_stores
FOREIGN KEY (spr_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_store_products
ADD CONSTRAINT fk_store_products_products
FOREIGN KEY (spr_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_store_products
ADD CONSTRAINT fk_store_products_staff_users
FOREIGN KEY (spr_UpdatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_options
ADD CONSTRAINT fk_options_option_groups
FOREIGN KEY (opt_OptionGroupID)
REFERENCES web_option_groups (opg_ID);

ALTER TABLE web_options
ADD CONSTRAINT fk_options_products
FOREIGN KEY (opt_LinkedProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_product_option_groups
ADD CONSTRAINT fk_product_option_groups_products
FOREIGN KEY (pog_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_product_option_groups
ADD CONSTRAINT fk_product_option_groups_option_groups
FOREIGN KEY (pog_OptionGroupID)
REFERENCES web_option_groups (opg_ID);

ALTER TABLE web_store_options
ADD CONSTRAINT fk_store_options_stores
FOREIGN KEY (sop_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_store_options
ADD CONSTRAINT fk_store_options_options
FOREIGN KEY (sop_OptionID)
REFERENCES web_options (opt_ID);

ALTER TABLE web_store_options
ADD CONSTRAINT fk_store_options_staff_users
FOREIGN KEY (sop_UpdatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_combo_items
ADD CONSTRAINT fk_combo_items_products_combo
FOREIGN KEY (cmb_ComboProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_combo_items
ADD CONSTRAINT fk_combo_items_products_component
FOREIGN KEY (cmb_ComponentProductID)
REFERENCES web_products (prd_ID);

-- Promotions, banners, pricing alerts
ALTER TABLE web_promotions
ADD CONSTRAINT fk_promotions_staff_users_created
FOREIGN KEY (pro_CreatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_promotions
ADD CONSTRAINT fk_promotions_staff_users_updated
FOREIGN KEY (pro_UpdatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_promotion_stores
ADD CONSTRAINT fk_promotion_stores_promotions
FOREIGN KEY (pst_PromotionID)
REFERENCES web_promotions (pro_ID);

ALTER TABLE web_promotion_stores
ADD CONSTRAINT fk_promotion_stores_stores
FOREIGN KEY (pst_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_promotion_targets
ADD CONSTRAINT fk_promotion_targets_promotions
FOREIGN KEY (ptg_PromotionID)
REFERENCES web_promotions (pro_ID);

ALTER TABLE web_promotion_targets
ADD CONSTRAINT fk_promotion_targets_products
FOREIGN KEY (ptg_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_promotion_targets
ADD CONSTRAINT fk_promotion_targets_categories
FOREIGN KEY (ptg_CategoryID)
REFERENCES web_categories (cat_ID);

ALTER TABLE web_promotion_targets
ADD CONSTRAINT fk_promotion_targets_brands
FOREIGN KEY (ptg_BrandID)
REFERENCES web_brands (brn_ID);

ALTER TABLE web_banners
ADD CONSTRAINT fk_banners_promotions
FOREIGN KEY (ban_PromotionID)
REFERENCES web_promotions (pro_ID);

ALTER TABLE web_banners
ADD CONSTRAINT fk_banners_products
FOREIGN KEY (ban_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_banners
ADD CONSTRAINT fk_banners_categories
FOREIGN KEY (ban_CategoryID)
REFERENCES web_categories (cat_ID);

ALTER TABLE web_banner_stores
ADD CONSTRAINT fk_banner_stores_banners
FOREIGN KEY (bst_BannerID)
REFERENCES web_banners (ban_ID);

ALTER TABLE web_banner_stores
ADD CONSTRAINT fk_banner_stores_stores
FOREIGN KEY (bst_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_pricing_alerts
ADD CONSTRAINT fk_pricing_alerts_products
FOREIGN KEY (pal_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_pricing_alerts
ADD CONSTRAINT fk_pricing_alerts_stores
FOREIGN KEY (pal_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_pricing_alerts
ADD CONSTRAINT fk_pricing_alerts_promotions
FOREIGN KEY (pal_PromotionID)
REFERENCES web_promotions (pro_ID);

ALTER TABLE web_pricing_alerts
ADD CONSTRAINT fk_pricing_alerts_staff_users_created
FOREIGN KEY (pal_CreatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_pricing_alerts
ADD CONSTRAINT fk_pricing_alerts_staff_users_resolved
FOREIGN KEY (pal_ResolvedByStaffID)
REFERENCES sec_staff_users (stf_ID);

-- Orders
ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_stores
FOREIGN KEY (ord_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_customers
FOREIGN KEY (ord_CustomerID)
REFERENCES web_customers (cus_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_addresses
FOREIGN KEY (ord_AddressID)
REFERENCES web_addresses (adr_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_store_delivery_zones
FOREIGN KEY (ord_DeliveryZoneID)
REFERENCES web_store_delivery_zones (szn_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_store_zone_buildings
FOREIGN KEY (ord_BuildingID)
REFERENCES web_store_zone_buildings (bld_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_staff_users_accepted
FOREIGN KEY (ord_AcceptedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_staff_users_driver
FOREIGN KEY (ord_DriverStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_staff_users_cancelled
FOREIGN KEY (ord_CancelledByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_staff_users_receipt
FOREIGN KEY (ord_ReceiptSentByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_orders
ADD CONSTRAINT fk_orders_cancellation_reasons
FOREIGN KEY (ord_CancellationReasonID)
REFERENCES web_cancellation_reasons (crs_ID);

ALTER TABLE web_order_changes
ADD CONSTRAINT fk_order_changes_orders
FOREIGN KEY (och_OrderID)
REFERENCES web_orders (ord_ID);

ALTER TABLE web_order_changes
ADD CONSTRAINT fk_order_changes_staff_users
FOREIGN KEY (och_ProposedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_order_items
ADD CONSTRAINT fk_order_items_orders
FOREIGN KEY (ori_OrderID)
REFERENCES web_orders (ord_ID);

ALTER TABLE web_order_items
ADD CONSTRAINT fk_order_items_products
FOREIGN KEY (ori_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_order_items
ADD CONSTRAINT fk_order_items_promotions
FOREIGN KEY (ori_PromotionID)
REFERENCES web_promotions (pro_ID);

ALTER TABLE web_order_items
ADD CONSTRAINT fk_order_items_order_items
FOREIGN KEY (ori_ReplacesOrderItemID)
REFERENCES web_order_items (ori_ID);

ALTER TABLE web_order_items
ADD CONSTRAINT fk_order_items_order_changes
FOREIGN KEY (ori_OrderChangeID)
REFERENCES web_order_changes (och_ID);

ALTER TABLE web_order_item_options
ADD CONSTRAINT fk_order_item_options_order_items
FOREIGN KEY (oio_OrderItemID)
REFERENCES web_order_items (ori_ID);

ALTER TABLE web_order_item_options
ADD CONSTRAINT fk_order_item_options_options
FOREIGN KEY (oio_OptionID)
REFERENCES web_options (opt_ID);

ALTER TABLE web_order_status_events
ADD CONSTRAINT fk_order_status_events_orders
FOREIGN KEY (ose_OrderID)
REFERENCES web_orders (ord_ID);

ALTER TABLE web_order_status_events
ADD CONSTRAINT fk_order_status_events_staff_users
FOREIGN KEY (ose_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_order_status_events
ADD CONSTRAINT fk_order_status_events_customers
FOREIGN KEY (ose_CustomerID)
REFERENCES web_customers (cus_ID);

ALTER TABLE web_notifications
ADD CONSTRAINT fk_notifications_orders
FOREIGN KEY (ntf_OrderID)
REFERENCES web_orders (ord_ID);

ALTER TABLE web_notifications
ADD CONSTRAINT fk_notifications_customers
FOREIGN KEY (ntf_CustomerID)
REFERENCES web_customers (cus_ID);

ALTER TABLE web_notifications
ADD CONSTRAINT fk_notifications_staff_users
FOREIGN KEY (ntf_SentByStaffID)
REFERENCES sec_staff_users (stf_ID);

-- Inventory
ALTER TABLE web_inventory_movements
ADD CONSTRAINT fk_inventory_movements_stores
FOREIGN KEY (inv_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_inventory_movements
ADD CONSTRAINT fk_inventory_movements_products
FOREIGN KEY (inv_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_inventory_movements
ADD CONSTRAINT fk_inventory_movements_order_items
FOREIGN KEY (inv_OrderItemID)
REFERENCES web_order_items (ori_ID);

ALTER TABLE web_inventory_movements
ADD CONSTRAINT fk_inventory_movements_staff_users
FOREIGN KEY (inv_StaffID)
REFERENCES sec_staff_users (stf_ID);

-- Operations
ALTER TABLE web_import_jobs
ADD CONSTRAINT fk_import_jobs_staff_users
FOREIGN KEY (imp_StaffID)
REFERENCES sec_staff_users (stf_ID);

-- Security
ALTER TABLE sec_staff_stores
ADD CONSTRAINT fk_staff_stores_staff_users
FOREIGN KEY (sst_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_staff_stores
ADD CONSTRAINT fk_staff_stores_stores
FOREIGN KEY (sst_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE sec_driver_statuses
ADD CONSTRAINT fk_driver_statuses_staff_users
FOREIGN KEY (drv_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_driver_statuses
ADD CONSTRAINT fk_driver_statuses_orders
FOREIGN KEY (drv_CurrentOrderID)
REFERENCES web_orders (ord_ID);

ALTER TABLE sec_staff_sessions
ADD CONSTRAINT fk_staff_sessions_staff_users
FOREIGN KEY (ses_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_password_resets
ADD CONSTRAINT fk_password_resets_staff_users
FOREIGN KEY (pwr_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_audit_logs
ADD CONSTRAINT fk_audit_logs_staff_users
FOREIGN KEY (aud_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_trusted_devices
ADD CONSTRAINT fk_trusted_devices_StaffID
FOREIGN KEY (tdv_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_device_challenges
ADD CONSTRAINT fk_device_challenges_StaffID
FOREIGN KEY (dch_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sec_audit_logs
ADD CONSTRAINT fk_audit_logs_stores
FOREIGN KEY (aud_StoreID)
REFERENCES web_stores (sto_ID);

-- Statistics
ALTER TABLE sta_daily_sales
ADD CONSTRAINT fk_daily_sales_stores
FOREIGN KEY (dsa_StoreID)
REFERENCES web_stores (sto_ID);


-- Added 14 Oct 2026: closures, adjustments, availability sweeps, searches
ALTER TABLE web_store_closures
ADD CONSTRAINT fk_store_closures_staff_users
FOREIGN KEY (stc_CreatedByStaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_order_adjustments
ADD CONSTRAINT fk_order_adjustments_orders
FOREIGN KEY (oad_OrderID)
REFERENCES web_orders (ord_ID);

ALTER TABLE web_order_adjustments
ADD CONSTRAINT fk_order_adjustments_order_items
FOREIGN KEY (oad_OrderItemID)
REFERENCES web_order_items (ori_ID);

ALTER TABLE web_order_adjustments
ADD CONSTRAINT fk_order_adjustments_products
FOREIGN KEY (oad_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_order_adjustments
ADD CONSTRAINT fk_order_adjustments_order_changes
FOREIGN KEY (oad_OrderChangeID)
REFERENCES web_order_changes (och_ID);

ALTER TABLE web_order_adjustments
ADD CONSTRAINT fk_order_adjustments_staff_users
FOREIGN KEY (oad_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_availability_sweeps
ADD CONSTRAINT fk_availability_sweeps_stores
FOREIGN KEY (avs_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE web_availability_sweeps
ADD CONSTRAINT fk_availability_sweeps_staff_users
FOREIGN KEY (avs_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE web_availability_sweep_items
ADD CONSTRAINT fk_availability_sweep_items_availability_sweeps
FOREIGN KEY (avi_AvailabilitySweepID)
REFERENCES web_availability_sweeps (avs_ID);

ALTER TABLE web_availability_sweep_items
ADD CONSTRAINT fk_availability_sweep_items_products
FOREIGN KEY (avi_ProductID)
REFERENCES web_products (prd_ID);

ALTER TABLE web_availability_sweep_items
ADD CONSTRAINT fk_availability_sweep_items_options
FOREIGN KEY (avi_OptionID)
REFERENCES web_options (opt_ID);

ALTER TABLE web_availability_sweep_items
ADD CONSTRAINT fk_availability_sweep_items_staff_users
FOREIGN KEY (avi_StaffID)
REFERENCES sec_staff_users (stf_ID);

ALTER TABLE sta_searches
ADD CONSTRAINT fk_searches_stores
FOREIGN KEY (srh_StoreID)
REFERENCES web_stores (sto_ID);

ALTER TABLE sta_searches
ADD CONSTRAINT fk_searches_customers
FOREIGN KEY (srh_CustomerID)
REFERENCES web_customers (cus_ID);

ALTER TABLE sta_searches
ADD CONSTRAINT fk_searches_products
FOREIGN KEY (srh_AddedProductID)
REFERENCES web_products (prd_ID);
