-- =====================================================================
-- D' Todo Listo — development seed (catalog, stores, promotions, staff)
-- Loads the demo data the storefront and CMS prototypes were designed with,
-- into the tables of database/schema.sql.
--
-- Run AFTER db/schema.sql (MariaDB 10.11; the schema already uses utf8mb4_unicode_ci):
--   mysql -uroot web_dtodo < db/seed_dev.sql
--
-- Re-runnable: truncates the CATALOG and CONFIG tables only. Orders,
-- customers, addresses and audit rows are never touched.
--
-- Mapping notes:
--   * Product key (slug) = prd_Sku. Illustrations: assets/art/<sku>.svg (pim_Url).
--   * Product "meta" line (Preparado al momento, Botella...) = prd_UnitLabel.
--   * Store "eta" range is stored as its upper bound in sto_DeliveryEtaMinutes.
--   * Offer / banner dates were moved to the Nov–Dec 2026 window so the
--     demo has live offers. The Oct-2026 "ended" promotion is kept on purpose.
--   * Combo drink is a choice option ("Elige tu gaseosa") linked to the drink
--     product (opt_LinkedProductID), not a fixed combo item.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE TABLE web_banner_stores;
TRUNCATE TABLE web_banners;
TRUNCATE TABLE web_promotion_targets;
TRUNCATE TABLE web_promotion_stores;
TRUNCATE TABLE web_promotions;
TRUNCATE TABLE web_combo_items;
TRUNCATE TABLE web_store_options;
TRUNCATE TABLE web_store_products;
TRUNCATE TABLE web_product_option_groups;
TRUNCATE TABLE web_options;
TRUNCATE TABLE web_option_groups;
TRUNCATE TABLE web_product_images;
TRUNCATE TABLE web_product_categories;
TRUNCATE TABLE web_products;
TRUNCATE TABLE web_categories;
TRUNCATE TABLE web_suppliers;
TRUNCATE TABLE web_store_zone_buildings;
TRUNCATE TABLE web_store_delivery_zones;
TRUNCATE TABLE web_store_closures;
TRUNCATE TABLE web_store_hours;
TRUNCATE TABLE web_stores;
TRUNCATE TABLE web_cancellation_reasons;
TRUNCATE TABLE web_settings;
TRUNCATE TABLE sec_driver_statuses;
TRUNCATE TABLE sec_staff_stores;
TRUNCATE TABLE sec_staff_users;

-- ---------------------------------------------------------------------
-- Settings and staff reference data
-- ---------------------------------------------------------------------
INSERT INTO web_settings (stg_ID, stg_Key, stg_Value, stg_Description) VALUES
(1, 'order_number_prefix', 'DTL-', 'Prefix for ord_OrderNumber'),
(2, 'order_number_start', '10482', 'First number of the order sequence'),
(3, 'default_timezone', 'America/Guatemala', 'Local time for hours and closures');

INSERT INTO web_cancellation_reasons (crs_ID, crs_Code, crs_Label, crs_AppliesTo, crs_IsNoteRequired, crs_SortOrder) VALUES
(1, 'OUT_OF_ZONE', 'Dirección fuera de la zona', 'staff', 0, 1),
(2, 'NO_STOCK', 'No tenemos los productos', 'staff', 0, 2),
(3, 'STORE_CLOSING', 'La tienda está por cerrar', 'staff', 0, 3),
(4, 'NO_ANSWER', 'No pudimos contactar al cliente', 'staff', 0, 4),
(5, 'OTHER', 'Otro motivo', 'staff', 1, 5),
(6, 'CUSTOMER_CHANGED_MIND', 'Ya no lo necesito', 'customer', 0, 6),
(7, 'TOO_SLOW', 'Está tardando mucho', 'customer', 0, 7);

INSERT INTO sec_staff_users (stf_ID, stf_UUID, stf_Email, stf_FirstName, stf_LastName, stf_Role, stf_IsActive) VALUES
(1, '7d1f0c2e-1a00-4c5b-9a10-000000000001', 'gerencia@dtodo.local', 'Andrés', NULL, 'admin', 1),
(2, '7d1f0c2e-1a00-4c5b-9a10-000000000002', 'kevin@dtodo.local', 'Kevin', 'Ajú', 'driver', 1),
(3, '7d1f0c2e-1a00-4c5b-9a10-000000000003', 'marta@dtodo.local', 'Marta', 'Chen', 'driver', 1),
(4, '7d1f0c2e-1a00-4c5b-9a10-000000000004', 'luis@dtodo.local', 'Luis', 'Sic', 'driver', 1);

INSERT INTO sec_staff_stores (sst_ID, sst_StaffID, sst_StoreID, sst_RoleAtStore) VALUES
(1, 1, 1, 'store_manager'), (2, 1, 2, 'store_manager'), (3, 1, 3, 'store_manager'), (4, 1, 4, 'store_manager'), (5, 1, 5, 'store_manager'),
(6, 2, 1, 'driver'), (7, 2, 2, 'driver'), (8, 2, 3, 'driver'), (9, 2, 4, 'driver'), (10, 2, 5, 'driver'),
(11, 3, 1, 'driver'), (12, 3, 2, 'driver'), (13, 3, 3, 'driver'), (14, 3, 4, 'driver'), (15, 3, 5, 'driver'),
(16, 4, 1, 'driver'), (17, 4, 2, 'driver'), (18, 4, 3, 'driver'), (19, 4, 4, 'driver'), (20, 4, 5, 'driver');

INSERT INTO sec_driver_statuses (drv_ID, drv_StaffID, drv_Status) VALUES
(1, 2, 'on_delivery'), (2, 3, 'available'), (3, 4, 'available');

INSERT INTO web_suppliers (sup_ID, sup_Name, sup_IsActive) VALUES
(1, 'Distribuidora La Central', 1),
(2, 'Bebidas del Valle', 1),
(3, 'Snacks de Guatemala', 1),
(4, 'Panadería San Martín', 1),
(5, 'Lácteos Los Altos', 1),
(6, 'Huerto Verde', 1),
(7, 'Cocina propia', 1);

-- ---------------------------------------------------------------------
-- Stores, hours, closures, delivery zones
-- 1 Zona 10 · 2 Torre Real (no pickup) · 3 Zona 14 · 4 Zona 15 · 5 Cayalá
-- ---------------------------------------------------------------------
INSERT INTO web_stores (sto_ID, sto_Code, sto_Name, sto_ShortName, sto_Phone, sto_AddressLine, sto_Zona,
    sto_IsPickupEnabled, sto_DeliveryEtaMinutes, sto_PickupReadyMinutes, sto_DefaultDeliveryFee,
    sto_DeliveryMinOrderAmount, sto_DeliveryFeeBelowMin, sto_SlotLengthMinutes, sto_SlotLeadMinutes, sto_ScheduleDaysAhead) VALUES
(1, 'Z10', "D' Todo Listo Zona 10", 'Zona 10', '2333 1010', '4a Avenida 6-50, Zona 10', 10, 1, 35, 15, 0.00, 150.00, 15.00, 30, 60, 0),
(2, 'TRR', "D' Todo Listo Torre Real", 'Torre Real', '2333 2020', 'Lobby, Torre Real, 12 calle 1-25, Zona 10', 10, 0, 15, NULL, 0.00, 0.00, 0.00, 30, 60, 0),
(3, 'Z14', "D' Todo Listo Zona 14", 'Zona 14', '2333 1414', '13 calle 3-40, Zona 14', 14, 1, 40, 15, 0.00, 150.00, 15.00, 30, 60, 0),
(4, 'Z15', "D' Todo Listo Zona 15", 'Zona 15', '2333 1515', 'Bulevar Vista Hermosa 18-20, Zona 15', 15, 1, 45, 15, 10.00, 100.00, 20.00, 30, 60, 0),
(5, 'CAY', "D' Todo Listo Cayalá", 'Cayalá', '2333 1616', 'Paseo Cayalá, local 12, Zona 16', 16, 1, 20, 15, 0.00, 75.00, 10.00, 30, 60, 0);

-- Hours: sth_DayOfWeek 0 = domingo ... 6 = sábado. Times are HH:MM.
INSERT INTO web_store_hours (sth_StoreID, sth_DayOfWeek, sth_IsClosed, sth_OpensAt, sth_ClosesAt, sth_DeliveryStarts, sth_DeliveryEnds, sth_PickupStarts, sth_PickupEnds) VALUES
-- Zona 10
(1, 0, 0, '08:00', '20:00', '09:00', '19:30', '08:00', '20:00'),
(1, 1, 0, '07:00', '22:00', '08:00', '21:30', '07:00', '22:00'),
(1, 2, 0, '07:00', '22:00', '08:00', '21:30', '07:00', '22:00'),
(1, 3, 0, '07:00', '22:00', '08:00', '21:30', '07:00', '22:00'),
(1, 4, 0, '07:00', '22:00', '08:00', '21:30', '07:00', '22:00'),
(1, 5, 0, '07:00', '22:00', '08:00', '21:30', '07:00', '22:00'),
(1, 6, 0, '07:00', '22:00', '08:00', '21:30', '07:00', '22:00'),
-- Torre Real (delivery only)
(2, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL),
(2, 1, 0, '06:30', '21:00', '07:00', '20:30', NULL, NULL),
(2, 2, 0, '06:30', '21:00', '07:00', '20:30', NULL, NULL),
(2, 3, 0, '06:30', '21:00', '07:00', '20:30', NULL, NULL),
(2, 4, 0, '06:30', '21:00', '07:00', '20:30', NULL, NULL),
(2, 5, 0, '06:30', '21:00', '07:00', '20:30', NULL, NULL),
(2, 6, 0, '08:00', '18:00', '08:30', '17:30', NULL, NULL),
-- Zona 14
(3, 0, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
(3, 1, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
(3, 2, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
(3, 3, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
(3, 4, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
(3, 5, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
(3, 6, 0, '07:00', '23:00', '08:00', '22:30', '07:00', '23:00'),
-- Zona 15 (no delivery on Sunday)
(4, 0, 0, '09:00', '18:00', NULL, NULL, '09:00', '18:00'),
(4, 1, 0, '08:00', '21:00', '09:00', '20:00', '08:00', '21:00'),
(4, 2, 0, '08:00', '21:00', '09:00', '20:00', '08:00', '21:00'),
(4, 3, 0, '08:00', '21:00', '09:00', '20:00', '08:00', '21:00'),
(4, 4, 0, '08:00', '21:00', '09:00', '20:00', '08:00', '21:00'),
(4, 5, 0, '08:00', '21:00', '09:00', '20:00', '08:00', '21:00'),
(4, 6, 0, '08:00', '21:00', '09:00', '20:00', '08:00', '21:00'),
-- Cayalá (closed Sunday)
(5, 0, 1, NULL, NULL, NULL, NULL, NULL, NULL),
(5, 1, 0, '07:00', '20:00', '08:00', '19:00', '07:00', '20:00'),
(5, 2, 0, '07:00', '20:00', '08:00', '19:00', '07:00', '20:00'),
(5, 3, 0, '07:00', '20:00', '08:00', '19:00', '07:00', '20:00'),
(5, 4, 0, '07:00', '20:00', '08:00', '19:00', '07:00', '20:00'),
(5, 5, 0, '07:00', '20:00', '08:00', '19:00', '07:00', '20:00'),
(5, 6, 0, '07:00', '20:00', '08:00', '19:00', '07:00', '20:00');

-- Holidays repeat yearly (stc_IsRecurringYearly = 1); the app matches month and day.
-- Pickup stores keep pickup open on 1 Nov; Torre Real has no pickup, so it closes fully.
INSERT INTO web_store_closures (stc_StoreID, stc_ClosureType, stc_DateStarts, stc_DateEnds, stc_AppliesTo, stc_IsRecurringYearly, stc_Reason, stc_CustomerMessage) VALUES
(1, 'holiday', '2026-10-20 00:00:00', '2026-10-20 23:59:00', 'all', 1, 'Día de la Revolución', 'Hoy cerramos por el Día de la Revolución. Volvemos mañana.'),
(1, 'holiday', '2026-11-01 00:00:00', '2026-11-01 23:59:00', 'delivery', 1, 'Día de Todos los Santos', 'Hoy no hay entregas por Todos los Santos. Puedes recoger en tienda.'),
(1, 'holiday', '2026-12-24 18:00:00', '2026-12-25 23:59:00', 'all', 1, 'Nochebuena y Navidad', 'Cerramos por Navidad. Volvemos el 26 de diciembre.'),
(2, 'holiday', '2026-10-20 00:00:00', '2026-10-20 23:59:00', 'all', 1, 'Día de la Revolución', 'Hoy cerramos por el Día de la Revolución. Volvemos mañana.'),
(2, 'holiday', '2026-11-01 00:00:00', '2026-11-01 23:59:00', 'all', 1, 'Día de Todos los Santos', 'Hoy cerramos por Todos los Santos. Volvemos mañana.'),
(2, 'holiday', '2026-12-24 18:00:00', '2026-12-25 23:59:00', 'all', 1, 'Nochebuena y Navidad', 'Cerramos por Navidad. Volvemos el 26 de diciembre.'),
(3, 'holiday', '2026-10-20 00:00:00', '2026-10-20 23:59:00', 'all', 1, 'Día de la Revolución', 'Hoy cerramos por el Día de la Revolución. Volvemos mañana.'),
(3, 'holiday', '2026-11-01 00:00:00', '2026-11-01 23:59:00', 'delivery', 1, 'Día de Todos los Santos', 'Hoy no hay entregas por Todos los Santos. Puedes recoger en tienda.'),
(3, 'holiday', '2026-12-24 18:00:00', '2026-12-25 23:59:00', 'all', 1, 'Nochebuena y Navidad', 'Cerramos por Navidad. Volvemos el 26 de diciembre.'),
(4, 'holiday', '2026-10-20 00:00:00', '2026-10-20 23:59:00', 'all', 1, 'Día de la Revolución', 'Hoy cerramos por el Día de la Revolución. Volvemos mañana.'),
(4, 'holiday', '2026-11-01 00:00:00', '2026-11-01 23:59:00', 'delivery', 1, 'Día de Todos los Santos', 'Hoy no hay entregas por Todos los Santos. Puedes recoger en tienda.'),
(4, 'holiday', '2026-12-24 18:00:00', '2026-12-25 23:59:00', 'all', 1, 'Nochebuena y Navidad', 'Cerramos por Navidad. Volvemos el 26 de diciembre.'),
(5, 'temporary', '2026-10-15 00:00:00', '2026-10-15 23:59:00', 'delivery', 0, 'Repartidor con permiso médico', 'Hoy no tenemos repartidor. Puedes recoger en tienda.'),
(5, 'holiday', '2026-10-20 00:00:00', '2026-10-20 23:59:00', 'all', 1, 'Día de la Revolución', 'Hoy cerramos por el Día de la Revolución. Volvemos mañana.'),
(5, 'holiday', '2026-11-01 00:00:00', '2026-11-01 23:59:00', 'delivery', 1, 'Día de Todos los Santos', 'Hoy no hay entregas por Todos los Santos. Puedes recoger en tienda.'),
(5, 'holiday', '2026-12-24 18:00:00', '2026-12-25 23:59:00', 'all', 1, 'Nochebuena y Navidad', 'Cerramos por Navidad. Volvemos el 26 de diciembre.');

-- Zones: 1 Zona 10, 2 Zona 14, 3 Zona 15 (street grids); 4 Torre Real, 5 Cayalá (building lists)
INSERT INTO web_store_delivery_zones (szn_ID, szn_StoreID, szn_Name, szn_ZoneType, szn_Zona, szn_CalleFrom, szn_CalleTo, szn_AvenidaFrom, szn_AvenidaTo, szn_SortOrder) VALUES
(1, 1, 'Zona 10', 'street_grid', 10, 2, 10, 3, 7, 1),
(2, 3, 'Zona 14', 'street_grid', 14, 8, 16, 1, 6, 1),
(3, 4, 'Zona 15', 'street_grid', 15, 1, 8, 8, 12, 1),
(4, 2, 'Torre Real y alrededores', 'building_list', 10, NULL, NULL, NULL, NULL, 1),
(5, 5, 'Cayalá', 'building_list', 16, NULL, NULL, NULL, NULL, 1);

INSERT INTO web_store_zone_buildings (bld_ID, bld_DeliveryZoneID, bld_Name, bld_Address, bld_SortOrder) VALUES
(1, 4, 'Torre Real', 'Zona 10', 1),
(2, 4, 'Torre Real II', 'Zona 10', 2),
(3, 4, 'Edificio Céntrico', 'Zona 10', 3),
(4, 4, 'Condominio Las Brisas', 'Zona 10', 4),
(5, 5, 'Edificio Ciudad Cayalá A', 'Zona 16', 1),
(6, 5, 'Edificio Ciudad Cayalá B', 'Zona 16', 2),
(7, 5, 'Torre Paseo Cayalá', 'Zona 16', 3),
(8, 5, 'Oficentro Cayalá', 'Zona 16', 4);

-- ---------------------------------------------------------------------
-- Categories (cat_Path is the materialized path used in URLs)
-- ---------------------------------------------------------------------
INSERT INTO web_categories (cat_ID, cat_ParentCategoryID, cat_Name, cat_Slug, cat_Path, cat_Depth, cat_SortOrder, cat_IsActive) VALUES
(23, NULL, 'Combos', 'combos', '/combos', 1, 1, 1),
(1, NULL, 'Snacks', 'snacks', '/snacks', 1, 2, 1),
(2, 1, 'Papitas', 'papitas', '/snacks/papitas', 2, 1, 1),
(3, 2, 'Clásicas', 'clasicas', '/snacks/papitas/clasicas', 3, 1, 1),
(4, 2, 'Picantes', 'picantes', '/snacks/papitas/picantes', 3, 2, 1),
(5, 1, 'Galletas', 'galletas', '/snacks/galletas', 2, 2, 1),
(6, 1, 'Dulces y chocolates', 'dulces', '/snacks/dulces', 2, 3, 1),
(7, NULL, 'Bebidas', 'bebidas', '/bebidas', 1, 3, 1),
(8, 7, 'Gaseosas', 'gaseosas', '/bebidas/gaseosas', 2, 1, 1),
(9, 8, 'Regulares', 'regulares', '/bebidas/gaseosas/regulares', 3, 1, 1),
(10, 8, 'Sin azúcar', 'sinazucar', '/bebidas/gaseosas/sinazucar', 3, 2, 1),
(11, 7, 'Agua', 'agua', '/bebidas/agua', 2, 2, 1),
(12, 7, 'Jugos', 'jugos', '/bebidas/jugos', 2, 3, 1),
(13, 7, 'Energizantes', 'energia', '/bebidas/energia', 2, 4, 1),
(14, NULL, 'Hot Dogs', 'hotdogs', '/hotdogs', 1, 4, 1),
(15, NULL, 'Pizzas', 'pizzas', '/pizzas', 1, 5, 1),
(16, NULL, 'Sándwiches', 'sandwiches', '/sandwiches', 1, 6, 1),
(17, NULL, 'Café', 'cafe', '/cafe', 1, 7, 1),
(18, NULL, 'Abarrotes', 'abarrotes', '/abarrotes', 1, 8, 1),
(19, 18, 'Lácteos', 'lacteos', '/abarrotes/lacteos', 2, 1, 1),
(20, 18, 'Pan', 'pan', '/abarrotes/pan', 2, 2, 1),
(21, NULL, 'Frutas y Verduras', 'frutas', '/frutas', 1, 9, 1),
(22, NULL, 'Limpieza', 'limpieza', '/limpieza', 1, 10, 1);

-- ---------------------------------------------------------------------
-- Products (shared catalog). prd_Cost ≤ prd_PriceMin ≤ prd_Price ≤ prd_PriceMax
-- ---------------------------------------------------------------------
INSERT INTO web_products (prd_ID, prd_Sku, prd_Name, prd_ShortName, prd_Description, prd_UnitLabel, prd_ProductType,
    prd_IsCustomizable, prd_PrepMinutes, prd_Cost, prd_Price, prd_PriceMin, prd_PriceMax, prd_CategoryID, prd_SupplierID, prd_SortOrder, prd_IsActive) VALUES
(1, 'lomito', 'Lomito en Pan con Papas', 'Lomito', 'Lomito de res a la plancha en pan de la casa, con cebolla caramelizada y jalapeño. Escoge tu acompañamiento y el término.', 'Preparado al momento', 'prepared', 1, 12, 24.00, 45.00, 36.00, 52.00, 16, 7, 1, 1),
(2, 'hotdog', 'Hot Dog Jumbo', 'Hot dog', 'Salchicha jumbo a la plancha en pan suave. Ármalo a tu gusto.', 'Preparado al momento', 'prepared', 1, 6, 9.00, 22.00, 16.00, 26.00, 14, 7, 2, 1),
(3, 'combo', 'Combo Hot Dog + Gaseosa', 'Combo', 'Hot dog jumbo armado a tu gusto y una gaseosa de 600 ml bien fría.', 'Hot dog jumbo y gaseosa 600 ml', 'combo', 1, 6, 13.50, 28.00, 20.00, 32.00, 14, 7, 3, 1),
(4, 'combocafe', 'Combo Desayuno', 'Combo', 'Café americano de 12 oz recién hecho con un paquete de galletas con chispas.', 'Café 12 oz y galletas con chispas', 'combo', 1, 3, 10.50, 22.00, 18.00, 25.00, 17, 7, 4, 1),
(5, 'pizza', 'Pizza Personal Pepperoni', 'Pizza', 'Salsa de tomate, mozzarella y pepperoni, horneada al momento.', '8 pulgadas · 4 porciones', 'prepared', 1, 10, 15.00, 35.00, 26.00, 40.00, 15, 7, 5, 1),
(6, 'club', 'Sándwich Club', 'Sándwich', 'Triple piso con pavo, jamón, tocino, lechuga y tomate en pan tostado.', 'Pavo, jamón y tocino', 'simple', 0, NULL, 15.00, 32.00, 24.00, 36.00, 16, 7, 6, 1),
(7, 'cafe', 'Café Americano', 'Café', 'Café guatemalteco de altura, preparado al momento.', 'Recién hecho', 'prepared', 1, 3, 4.00, 14.00, 9.50, 16.00, 17, 7, 7, 1),
(8, 'cola', 'Gaseosa Cola 600 ml', 'Cola', NULL, 'Botella · bien fría', 'simple', 0, NULL, 5.00, 8.50, 6.50, 9.50, 9, 2, 8, 1),
(9, 'naranja', 'Gaseosa de Naranja 600 ml', 'Naranja', NULL, 'Botella · bien fría', 'simple', 0, NULL, 4.20, 7.00, 5.50, 8.00, 9, 2, 9, 1),
(10, 'limon', 'Gaseosa Lima-Limón 2 L', 'Lima-limón', NULL, 'Botella familiar', 'simple', 0, NULL, 9.50, 16.00, 12.00, 18.00, 9, 2, 10, 1),
(11, 'colazero', 'Cola Sin Azúcar 355 ml', 'Cola zero', NULL, 'Lata', 'simple', 0, NULL, 3.90, 6.50, 5.00, 7.50, 10, 2, 11, 1),
(12, 'agua', 'Agua Pura 600 ml', 'Agua', NULL, 'Botella', 'simple', 0, NULL, 2.40, 5.00, 3.50, 6.00, 11, 2, 12, 1),
(13, 'agua15', 'Agua Pura 1.5 L', 'Agua 1.5 L', NULL, 'Botella', 'simple', 0, NULL, 4.80, 9.00, 6.50, 10.00, 11, 2, 13, 1),
(14, 'jugo', 'Jugo de Naranja 1 L', 'Jugo', NULL, 'Sin azúcar añadida', 'simple', 0, NULL, 13.00, 18.00, 12.00, 21.00, 12, 2, 14, 1),
(15, 'energia', 'Bebida Energizante 473 ml', 'Energizante', NULL, 'Lata', 'simple', 0, NULL, 10.50, 18.00, 14.00, 21.00, 13, 1, 15, 1),
(16, 'papas', 'Papitas Clásicas 150 g', 'Papitas', NULL, 'Con sal', 'simple', 0, NULL, 7.80, 14.00, 11.00, 16.00, 3, 3, 16, 1),
(17, 'papaschile', 'Papitas Chile Limón 150 g', 'Papitas chile', NULL, 'Picantes', 'simple', 0, NULL, 8.60, 16.00, 12.00, 18.00, 4, 3, 17, 1),
(18, 'galletas', 'Galletas con Chispas 6 u', 'Galletas', NULL, 'Chocolate', 'simple', 0, NULL, 6.50, 12.00, 9.00, 14.00, 5, 3, 18, 1),
(19, 'choco', 'Barra de Chocolate 45 g', 'Chocolate', NULL, 'Chocolate con leche', 'simple', 0, NULL, 5.00, 9.00, 7.00, 10.50, 6, 1, 19, 1),
(20, 'leche', 'Leche Entera 1 L', 'Leche', NULL, 'Larga vida', 'simple', 0, NULL, 10.20, 13.50, 11.50, 15.00, 19, 5, 20, 1),
(21, 'pan', 'Pan Sándwich Blanco', 'Pan', NULL, '500 g', 'simple', 0, NULL, 11.00, 19.00, 15.00, 22.00, 20, 4, 21, 1),
(22, 'canasta', 'Canasta de Frutas', 'Canasta', NULL, 'Surtido de temporada · 3 kg', 'simple', 0, NULL, 58.00, 89.00, 72.00, 99.00, 21, 6, 22, 1),
(23, 'verduras', 'Verduras Frescas', 'Verduras', NULL, 'Bandeja lista para cocinar', 'simple', 0, NULL, 24.00, 40.00, 32.00, 45.00, 21, 6, 23, 1),
(24, 'detergente', 'Detergente Líquido 1 L', 'Detergente', NULL, 'Aroma fresco', 'simple', 0, NULL, 18.00, 29.00, 23.00, 33.00, 22, 1, 24, 1);

-- Every category a product is listed in (primary first). Combos also sit in their base category.
INSERT INTO web_product_categories (pca_ProductID, pca_CategoryID, pca_SortOrder) VALUES
(1, 16, 1), (2, 14, 1), (3, 14, 1), (3, 23, 2), (4, 17, 1), (4, 23, 2), (5, 15, 1), (6, 16, 1), (7, 17, 1),
(8, 9, 1), (9, 9, 1), (10, 9, 1), (11, 10, 1), (12, 11, 1), (13, 11, 1), (14, 12, 1), (15, 13, 1),
(16, 3, 1), (17, 4, 1), (18, 5, 1), (19, 6, 1), (20, 19, 1), (21, 20, 1), (22, 21, 1), (23, 21, 1), (24, 22, 1);

-- Illustrations (design/assets/art/<sku>.svg) and the two real photos
INSERT INTO web_product_images (pim_ProductID, pim_Url, pim_AltText, pim_SortOrder, pim_IsPrimary) VALUES
(1, 'assets/art/lomito.svg', 'Lomito en pan con papas', 0, 1),
(2, 'assets/art/hotdog.svg', 'Hot dog jumbo', 0, 1),
(3, 'assets/art/combo.svg', 'Combo hot dog y gaseosa', 0, 1),
(4, 'assets/art/combocafe.svg', 'Combo desayuno', 0, 1),
(5, 'assets/art/pizza.svg', 'Pizza personal', 0, 1),
(6, 'assets/art/club.svg', 'Sándwich club', 0, 1),
(7, 'assets/art/cafe.svg', 'Café americano', 0, 1),
(8, 'assets/art/cola.svg', 'Gaseosa cola', 0, 1),
(9, 'assets/art/naranja.svg', 'Gaseosa de naranja', 0, 1),
(10, 'assets/art/limon.svg', 'Gaseosa lima-limón', 0, 1),
(11, 'assets/art/colazero.svg', 'Cola sin azúcar', 0, 1),
(12, 'assets/art/agua.svg', 'Agua pura', 0, 1),
(13, 'assets/art/agua15.svg', 'Agua pura 1.5 L', 0, 1),
(14, 'assets/art/jugo.svg', 'Jugo de naranja', 0, 1),
(15, 'assets/art/energia.svg', 'Bebida energizante', 0, 1),
(16, 'assets/art/papas.svg', 'Papitas clásicas', 0, 1),
(17, 'assets/art/papaschile.svg', 'Papitas chile limón', 0, 1),
(18, 'assets/art/galletas.svg', 'Galletas con chispas', 0, 1),
(19, 'assets/art/choco.svg', 'Barra de chocolate', 0, 1),
(20, 'assets/art/leche.svg', 'Leche entera', 0, 1),
(21, 'assets/art/pan.svg', 'Pan sándwich', 0, 1),
(22, 'assets/produce-basket.jpg', 'Canasta de frutas', 0, 1),
(23, 'assets/fresh-produce.jpg', 'Verduras frescas', 0, 1),
(24, 'assets/art/detergente.svg', 'Detergente líquido', 0, 1);

-- Combo components (the drink is a choice option, see option group 13)
INSERT INTO web_combo_items (cmb_ComboProductID, cmb_ComponentProductID, cmb_Quantity) VALUES
(3, 2, 1),
(4, 7, 1), (4, 18, 1);

-- ---------------------------------------------------------------------
-- Options: groups and choices (opt_PriceDelta 0 = included)
-- ---------------------------------------------------------------------
INSERT INTO web_option_groups (opg_ID, opg_Name, opg_InternalName, opg_MinSelect, opg_MaxSelect, opg_SortOrder) VALUES
(1, 'Acompañamiento', 'lomito_acomp', 1, 1, 1),
(2, 'Término de la carne', 'lomito_termino', 1, 1, 2),
(3, 'Salsas', 'lomito_salsas', 0, 2, 3),
(4, 'Extras', 'lomito_extras', 0, 4, 4),
(5, 'Pan', 'hotdog_pan', 1, 1, 1),
(6, 'Ingredientes', 'hotdog_ingr', 0, 5, 2),
(7, 'Extras', 'hotdog_extras', 0, 2, 3),
(8, 'Masa', 'pizza_masa', 1, 1, 1),
(9, 'Extras', 'pizza_extras', 0, 3, 2),
(10, 'Tamaño', 'cafe_tamano', 1, 1, 1),
(11, 'Leche', 'cafe_leche', 0, 1, 2),
(12, 'Endulzante', 'cafe_endulzante', 0, 1, 3),
(13, 'Elige tu gaseosa', 'combo_bebida', 1, 1, 4);

INSERT INTO web_options (opt_ID, opt_OptionGroupID, opt_Name, opt_PriceDelta, opt_LinkedProductID, opt_IsDefault, opt_SortOrder) VALUES
(1, 1, 'Papas fritas', 0.00, NULL, 1, 1), (2, 1, 'Camote frito', 5.00, NULL, 0, 2), (3, 1, 'Aros de cebolla', 8.00, NULL, 0, 3), (4, 1, 'Ensalada de la casa', 0.00, NULL, 0, 4),
(5, 2, 'Medio', 0.00, NULL, 1, 1), (6, 2, 'Tres cuartos', 0.00, NULL, 0, 2), (7, 2, 'Bien cocido', 0.00, NULL, 0, 3),
(8, 3, 'Mayonesa', 0.00, NULL, 0, 1), (9, 3, 'Ketchup', 0.00, NULL, 0, 2), (10, 3, 'Chimichurri', 0.00, NULL, 0, 3), (11, 3, 'Chile de la casa', 0.00, NULL, 0, 4),
(12, 4, 'Queso cheddar', 6.00, NULL, 0, 1), (13, 4, 'Tocino', 8.00, NULL, 0, 2), (14, 4, 'Huevo frito', 5.00, NULL, 0, 3), (15, 4, 'Aguacate', 7.00, NULL, 0, 4),
(16, 5, 'Pan clásico', 0.00, NULL, 1, 1), (17, 5, 'Pan integral', 2.00, NULL, 0, 2),
(18, 6, 'Cebolla', 0.00, NULL, 0, 1), (19, 6, 'Repollo', 0.00, NULL, 0, 2), (20, 6, 'Guacamole', 3.00, NULL, 0, 3), (21, 6, 'Mostaza', 0.00, NULL, 0, 4), (22, 6, 'Ketchup', 0.00, NULL, 0, 5), (23, 6, 'Mayonesa', 0.00, NULL, 0, 6), (24, 6, 'Chile', 0.00, NULL, 0, 7),
(25, 7, 'Queso derretido', 4.00, NULL, 0, 1), (26, 7, 'Tocino', 6.00, NULL, 0, 2),
(27, 8, 'Tradicional', 0.00, NULL, 1, 1), (28, 8, 'Delgada', 0.00, NULL, 0, 2),
(29, 9, 'Extra queso', 6.00, NULL, 0, 1), (30, 9, 'Jalapeños', 3.00, NULL, 0, 2), (31, 9, 'Champiñones', 4.00, NULL, 0, 3), (32, 9, 'Doble pepperoni', 8.00, NULL, 0, 4),
(33, 10, '12 oz', 0.00, NULL, 1, 1), (34, 10, '16 oz', 4.00, NULL, 0, 2),
(35, 11, 'Entera', 0.00, NULL, 1, 1), (36, 11, 'Deslactosada', 0.00, NULL, 0, 2), (37, 11, 'Avena', 5.00, NULL, 0, 3),
(38, 12, 'Azúcar', 0.00, NULL, 1, 1), (39, 12, 'Sin calorías', 0.00, NULL, 0, 2), (40, 12, 'Miel', 2.00, NULL, 0, 3),
(41, 13, 'Gaseosa Cola 600 ml', 0.00, 8, 1, 1), (42, 13, 'Gaseosa de Naranja 600 ml', 0.00, 9, 0, 2);

-- Which option groups each product offers (the group limits can be overridden per product)
INSERT INTO web_product_option_groups (pog_ProductID, pog_OptionGroupID, pog_SortOrder) VALUES
(1, 1, 1), (1, 2, 2), (1, 3, 3), (1, 4, 4),
(2, 5, 1), (2, 6, 2), (2, 7, 3),
(3, 5, 1), (3, 6, 2), (3, 7, 3), (3, 13, 4),
(4, 10, 1), (4, 11, 2), (4, 12, 3),
(5, 8, 1), (5, 9, 2),
(7, 10, 1), (7, 11, 2), (7, 12, 3);

-- Options work like products: a row = offered (sold) in that store, configured per store.
-- sop_IsAvailable is the daily sweep state (0 = out right now). Every option is offered in every store here.
INSERT INTO web_store_options (sop_StoreID, sop_OptionID, sop_IsAvailable, sop_DateUnavailableSince)
SELECT s.sto_ID, o.opt_ID,
       CASE WHEN (s.sto_ID = 1 AND o.opt_ID = 2) OR (s.sto_ID = 4 AND o.opt_ID = 3) OR (s.sto_ID = 5 AND o.opt_ID = 15) THEN 0 ELSE 1 END,
       CASE WHEN (s.sto_ID = 1 AND o.opt_ID = 2) THEN '2026-11-25 07:40:00'
            WHEN (s.sto_ID = 4 AND o.opt_ID = 3) THEN '2026-11-25 08:05:00'
            WHEN (s.sto_ID = 5 AND o.opt_ID = 15) THEN '2026-11-22 07:20:00' END
FROM web_stores s CROSS JOIN web_options o;

-- ---------------------------------------------------------------------
-- Stores and what each one sells
-- Row = sold there. No row = not sold (hidden). spr_IsAvailable = 0 = sold but out right now.
-- Products hidden per store: Torre Real (pizza, canasta, verduras, detergente), Zona 14 (club), Cayalá (detergente).
-- ---------------------------------------------------------------------
INSERT INTO web_store_products (spr_StoreID, spr_ProductID, spr_IsAvailable, spr_DateUnavailableSince, spr_PriceOverride, spr_SortOrder) VALUES
-- Zona 10 (everything; canasta, jugo and detergente are out)
(1, 1, 1, NULL, NULL, 1), (1, 2, 1, NULL, NULL, 2), (1, 3, 1, NULL, NULL, 3), (1, 4, 1, NULL, NULL, 4), (1, 5, 1, NULL, NULL, 5),
(1, 6, 1, NULL, NULL, 6), (1, 7, 1, NULL, NULL, 7), (1, 8, 1, NULL, NULL, 8), (1, 9, 1, NULL, NULL, 9), (1, 10, 1, NULL, NULL, 10),
(1, 11, 1, NULL, NULL, 11), (1, 12, 1, NULL, NULL, 12), (1, 13, 1, NULL, NULL, 13), (1, 14, 0, '2026-11-25 07:40:00', NULL, 14), (1, 15, 1, NULL, NULL, 15),
(1, 16, 1, NULL, NULL, 16), (1, 17, 1, NULL, NULL, 17), (1, 18, 1, NULL, NULL, 18), (1, 19, 1, NULL, NULL, 19), (1, 20, 1, NULL, NULL, 20),
(1, 21, 1, NULL, NULL, 21), (1, 22, 0, '2026-11-24 07:40:00', NULL, 22), (1, 23, 1, NULL, NULL, 23), (1, 24, 0, '2026-11-25 07:40:00', NULL, 24),
-- Torre Real (delivery only; no pizza, canasta, verduras, detergente; lomito at Q 49)
(2, 1, 1, NULL, 49.00, 1), (2, 2, 1, NULL, NULL, 2), (2, 3, 1, NULL, NULL, 3), (2, 4, 1, NULL, NULL, 4), (2, 6, 1, NULL, NULL, 5),
(2, 7, 1, NULL, NULL, 6), (2, 8, 1, NULL, NULL, 7), (2, 9, 1, NULL, NULL, 8), (2, 10, 1, NULL, NULL, 9), (2, 11, 1, NULL, NULL, 10),
(2, 12, 1, NULL, NULL, 11), (2, 13, 1, NULL, NULL, 12), (2, 14, 1, NULL, NULL, 13), (2, 15, 1, NULL, NULL, 14), (2, 16, 1, NULL, NULL, 15),
(2, 17, 1, NULL, NULL, 16), (2, 18, 1, NULL, NULL, 17), (2, 19, 1, NULL, NULL, 18), (2, 20, 1, NULL, NULL, 19), (2, 21, 1, NULL, NULL, 20),
-- Zona 14 (no club; verduras out; cola at Q 9)
(3, 1, 1, NULL, NULL, 1), (3, 2, 1, NULL, NULL, 2), (3, 3, 1, NULL, NULL, 3), (3, 4, 1, NULL, NULL, 4), (3, 5, 1, NULL, NULL, 5),
(3, 7, 1, NULL, NULL, 6), (3, 8, 1, NULL, 9.00, 7), (3, 9, 1, NULL, NULL, 8), (3, 10, 1, NULL, NULL, 9), (3, 11, 1, NULL, NULL, 10),
(3, 12, 1, NULL, NULL, 11), (3, 13, 1, NULL, NULL, 12), (3, 14, 1, NULL, NULL, 13), (3, 15, 1, NULL, NULL, 14), (3, 16, 1, NULL, NULL, 15),
(3, 17, 1, NULL, NULL, 16), (3, 18, 1, NULL, NULL, 17), (3, 19, 1, NULL, NULL, 18), (3, 20, 1, NULL, NULL, 19), (3, 21, 1, NULL, NULL, 20),
(3, 22, 1, NULL, NULL, 21), (3, 23, 0, '2026-11-25 08:05:00', NULL, 22), (3, 24, 1, NULL, NULL, 23),
-- Zona 15 (everything; agua 1.5 L is out; café at Q 17)
(4, 1, 1, NULL, NULL, 1), (4, 2, 1, NULL, NULL, 2), (4, 3, 1, NULL, NULL, 3), (4, 4, 1, NULL, NULL, 4), (4, 5, 1, NULL, NULL, 5),
(4, 6, 1, NULL, NULL, 6), (4, 7, 1, NULL, 17.00, 7), (4, 8, 1, NULL, NULL, 8), (4, 9, 1, NULL, NULL, 9), (4, 10, 1, NULL, NULL, 10),
(4, 11, 1, NULL, NULL, 11), (4, 12, 1, NULL, NULL, 12), (4, 13, 0, '2026-11-25 08:05:00', NULL, 13), (4, 14, 1, NULL, NULL, 14), (4, 15, 1, NULL, NULL, 15),
(4, 16, 1, NULL, NULL, 16), (4, 17, 1, NULL, NULL, 17), (4, 18, 1, NULL, NULL, 18), (4, 19, 1, NULL, NULL, 19), (4, 20, 1, NULL, NULL, 20),
(4, 21, 1, NULL, NULL, 21), (4, 22, 1, NULL, NULL, 22), (4, 23, 1, NULL, NULL, 23), (4, 24, 1, NULL, NULL, 24),
-- Cayalá (no detergente; lomito at Q 47)
(5, 1, 1, NULL, 47.00, 1), (5, 2, 1, NULL, NULL, 2), (5, 3, 1, NULL, NULL, 3), (5, 4, 1, NULL, NULL, 4), (5, 5, 1, NULL, NULL, 5),
(5, 6, 1, NULL, NULL, 6), (5, 7, 1, NULL, NULL, 7), (5, 8, 1, NULL, NULL, 8), (5, 9, 1, NULL, NULL, 9), (5, 10, 1, NULL, NULL, 10),
(5, 11, 1, NULL, NULL, 11), (5, 12, 1, NULL, NULL, 12), (5, 13, 1, NULL, NULL, 13), (5, 14, 1, NULL, NULL, 14), (5, 15, 1, NULL, NULL, 15),
(5, 16, 1, NULL, NULL, 16), (5, 17, 1, NULL, NULL, 17), (5, 18, 1, NULL, NULL, 18), (5, 19, 1, NULL, NULL, 19), (5, 20, 1, NULL, NULL, 20),
(5, 21, 1, NULL, NULL, 21), (5, 22, 1, NULL, NULL, 22), (5, 23, 1, NULL, NULL, 23);

-- ---------------------------------------------------------------------
-- Promotions. pro_PromoType: fixed_price (final price) | percent_off
-- pro_IsAllStores = 1 means every store; otherwise web_promotion_stores lists them.
-- ---------------------------------------------------------------------
INSERT INTO web_promotions (pro_ID, pro_Name, pro_PromoType, pro_Value, pro_DateStarts, pro_DateEnds, pro_TimeFrom, pro_TimeTo,
    pro_IsAllStores, pro_Priority, pro_IsShownInOffers, pro_IsActive) VALUES
(1, 'Combo Hot Dog + Gaseosa', 'fixed_price', 22.00, '2026-11-20 00:00:00', '2026-12-06 23:59:00', NULL, NULL, 0, 10, 1, 1),
(2, 'Hot Dog Jumbo', 'fixed_price', 18.00, '2026-11-20 00:00:00', '2026-12-06 23:59:00', NULL, NULL, 0, 10, 1, 1),
(3, 'Gaseosa Cola 600 ml', 'fixed_price', 7.00, '2026-11-20 00:00:00', '2026-12-06 23:59:00', NULL, NULL, 1, 10, 1, 1),
(4, 'Bebida Energizante', 'fixed_price', 15.00, '2026-11-20 00:00:00', '2026-12-01 23:59:00', NULL, NULL, 0, 10, 1, 1),
(5, 'Verduras Frescas', 'percent_off', 15.00, '2026-11-20 00:00:00', '2026-12-06 23:59:00', NULL, NULL, 0, 10, 1, 1),
(6, 'Café de la mañana', 'percent_off', 25.00, '2026-11-20 00:00:00', '2026-11-30 23:59:00', '00:00', '10:00', 1, 10, 1, 1),
(7, 'Papitas Chile Limón', 'fixed_price', 14.00, '2026-11-20 00:00:00', '2026-12-06 23:59:00', NULL, NULL, 1, 10, 1, 1),
(8, 'Papitas Clásicas', 'fixed_price', 12.00, '2026-10-01 00:00:00', '2026-10-07 23:59:00', NULL, NULL, 0, 10, 1, 0);

INSERT INTO web_promotion_stores (pst_PromotionID, pst_StoreID, pst_ValueOverride) VALUES
(1, 1, NULL), (1, 2, 24.00), (1, 3, NULL), (1, 4, NULL), (1, 5, NULL),
(2, 1, NULL), (2, 3, NULL), (2, 4, NULL),
(4, 1, NULL),
(5, 1, NULL), (5, 3, NULL),
(8, 1, NULL);

INSERT INTO web_promotion_targets (ptg_PromotionID, ptg_TargetType, ptg_ProductID) VALUES
(1, 'product', 3), (2, 'product', 2), (3, 'product', 8), (4, 'product', 15), (5, 'product', 23),
(6, 'category', NULL), (7, 'product', 17), (8, 'product', 16);
-- The "café" promotion targets a category, so its row is fixed up here:
UPDATE web_promotion_targets SET ptg_CategoryID = 17 WHERE ptg_PromotionID = 6;

-- ---------------------------------------------------------------------
-- Banners. Theme colour is taken from the linked product's category (no column).
-- ---------------------------------------------------------------------
INSERT INTO web_banners (ban_ID, ban_PromotionID, ban_Overline, ban_Title, ban_Subtitle, ban_LinkType, ban_ProductID, ban_CategoryID,
    ban_DateStarts, ban_DateEnds, ban_SortOrder, ban_IsActive) VALUES
(1, 1, 'Por tiempo limitado', 'Combo Hot Dog + Gaseosa a Q 22.00', 'Hot Dog Jumbo con tu gaseosa favorita', 'product', 3, NULL,
    '2026-11-20 00:00:00', '2026-12-06 23:59:00', 1, 1),
(2, 6, 'Antes de las 10', 'Café Americano −25% antes de las 10', 'Del 20 al 30 de noviembre', 'category', NULL, 17,
    '2026-11-20 00:00:00', '2026-11-30 23:59:00', 2, 1),
(3, NULL, 'Para tu mañana', 'Combo Desayuno a Q 22.00', 'Café Americano y galletas con chispas', 'product', 4, NULL,
    '2026-11-20 00:00:00', '2026-12-06 23:59:00', 3, 1);

INSERT INTO web_banner_stores (bst_BannerID, bst_StoreID, bst_SortOrder) VALUES
(1, 1, NULL), (1, 2, NULL), (1, 3, NULL), (1, 4, NULL), (1, 5, NULL),
(2, 1, NULL), (2, 2, NULL), (2, 3, NULL), (2, 4, NULL), (2, 5, NULL),
(3, 1, NULL), (3, 2, NULL), (3, 3, NULL), (3, 4, NULL), (3, 5, NULL);


-- ---------------------------------------------------------------------
-- Stored presentation values (see schema comments) and the CMS login
-- ---------------------------------------------------------------------
UPDATE web_stores SET sto_DeliveryEtaMinutesMin = CASE sto_ID WHEN 1 THEN 25 WHEN 2 THEN 10 WHEN 3 THEN 30 WHEN 4 THEN 30 WHEN 5 THEN 15 END;

UPDATE web_products SET prd_Tint = CASE prd_ID
  WHEN 1 THEN 't-amarillo' WHEN 2 THEN 't-amarillo' WHEN 3 THEN 't-naranja' WHEN 4 THEN 't-gris'
  WHEN 5 THEN 't-naranja' WHEN 6 THEN 't-amarillo' WHEN 7 THEN 't-gris' WHEN 8 THEN 't-azul'
  WHEN 9 THEN 't-amarillo' WHEN 10 THEN 't-gris' WHEN 11 THEN 't-gris' WHEN 12 THEN 't-azul'
  WHEN 13 THEN 't-azul' WHEN 14 THEN 't-amarillo' WHEN 15 THEN 't-azul' WHEN 16 THEN 't-amarillo'
  WHEN 17 THEN 't-gris' WHEN 18 THEN 't-amarillo' WHEN 19 THEN 't-naranja' WHEN 20 THEN 't-azul'
  WHEN 21 THEN 't-amarillo' WHEN 22 THEN 't-gris' WHEN 23 THEN 't-gris' WHEN 24 THEN 't-azul' END;

UPDATE web_banners SET ban_Theme = CASE ban_ID WHEN 1 THEN 'amarillo' WHEN 2 THEN 'naranja' WHEN 3 THEN 'azul' END;

UPDATE sec_staff_users SET stf_PasswordHash = '$2y$12$WpO6E8nITPh.vPQ8mnu0UuhXuJEJGdTPayyAaKNEVMIB3ftWeqMK6' WHERE stf_ID = 1;

SET FOREIGN_KEY_CHECKS = 1;
