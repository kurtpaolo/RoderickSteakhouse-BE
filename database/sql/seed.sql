-- Roderick Steak House - Demo Seed Dataset (PostgreSQL / Supabase)

TRUNCATE TABLE
    inventory_transactions,
    inventory_items,
    payments,
    reservation_items,
    reservations,
    menu_items,
    categories,
    dining_tables,
    dining_areas,
    staff,
    customers,
    users,
    roles
RESTART IDENTITY CASCADE;

-- 1. Roles
INSERT INTO roles (id, name) VALUES
(1, 'customer'),
(2, 'staff'),
(3, 'admin');

-- 2. Users (Admin2026!, Staff2026!, Customer2026!)
INSERT INTO users (id, role_id, email, password) VALUES
(1, 3, 'admin@rodericksteakhouse.ph', '$2y$10$qSkqkQSZIsFY237K3fxaJOBZO2iHfNdFeNMz/B/1x.A1/qjFwnF5y'),
(2, 2, 'manager@rodericksteakhouse.ph', '$2y$10$iYm.fiJ9ecGAwqC1tXhVVO.Fxhxa.QqicD7NV1xjVZUC.GoLpMuBK'),
(3, 1, 'patron@example.com', '$2y$10$hrHTqjHkxOnf250p.U47p.6w3dkXZgVwMq/x5gXTX2atSlUF44zQq'),
(4, 1, 'vip.diner@example.com', '$2y$10$hrHTqjHkxOnf250p.U47p.6w3dkXZgVwMq/x5gXTX2atSlUF44zQq');

-- 3. Customers
INSERT INTO customers (id, user_id, first_name, last_name, phone) VALUES
(1, 3, 'Victor', 'Consunji', '+63 918 888 2233'),
(2, 4, 'Carmela', 'Santos', '+63 920 999 4455');

-- 4. Staff
INSERT INTO staff (id, user_id, first_name, last_name) VALUES
(1, 1, 'Roderick', 'Orfella'),
(2, 2, 'Gianna', 'Torres');

-- 5. Dining Areas
INSERT INTO dining_areas (id, name) VALUES
(1, 'Main Dining Hall'),
(2, 'The Sommelier Cellar Vault'),
(3, 'Skyline Mezzanine Terrace'),
(4, 'The Chef Table Experience');

-- 6. Dining Tables
INSERT INTO dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status) VALUES
(1, 1, 'T-01', 2, 4, 'available'),
(2, 1, 'T-02', 2, 4, 'reserved'),
(3, 1, 'T-03', 4, 8, 'available'),
(4, 1, 'T-04', 1, 2, 'available'),
(5, 2, 'V-01', 4, 10, 'reserved'),
(6, 2, 'V-02', 2, 6, 'available'),
(7, 3, 'M-01', 2, 4, 'available'),
(8, 3, 'M-02', 2, 4, 'maintenance'),
(9, 4, 'CT-01', 6, 12, 'available');

-- 7. Menu Categories
INSERT INTO categories (id, name) VALUES
(1, 'Steaks'),
(2, 'Wines'),
(3, 'Sides'),
(4, 'Desserts');

-- 8. Menu Items
INSERT INTO menu_items (id, category_id, name, description, price, image_path, is_available) VALUES
(1, 1, '45-Day Dry-Aged Tomahawk (1.2kg)', 'Massive bone-in ribeye dry-aged in our Himalayan salt vault for 45 days. Charred over Japanese Binchotan coals with rendered bone marrow butter.', 6500.00, '/images/menu/tomahawk.webp', TRUE),
(2, 1, 'A5 Miyazaki Wagyu Striploin (300g)', 'Supreme BMS 11 Japanese black cattle striploin with buttery marbling, served with freshly grated Shizuoka wasabi and smoked salt flakes.', 5800.00, '/images/menu/miyazaki-wagyu.webp', TRUE),
(3, 1, 'USDA Prime Bone-In Ribeye (600g)', 'Certified USDA Prime Angus, aged 35 days on European white oak racks, finished tableside with rosemary tallow basting.', 4200.00, '/images/menu/prime-ribeye.webp', TRUE),
(4, 1, 'Snake River Farms American Wagyu Filet (250g)', 'Velvety tenderloin medallion with intense marbling, draped in a rich 72-hour roasted veal bone demi-glace.', 3900.00, '/images/menu/wagyu-filet.webp', TRUE),
(5, 2, 'Château Margaux Premier Grand Cru Classé 2015', 'Silky tannins, graphite, black currant, and fragrant cedar notes. Bottle decanted 90 minutes prior to service.', 45000.00, '/images/menu/chateau-margaux.webp', TRUE),
(6, 2, 'Caymus Vineyards Special Selection Cabernet 2018', 'Lush Napa Valley Cabernet Sauvignon rich with blackberry pie, French vanilla oak, and velvety chocolate finish.', 16500.00, '/images/menu/caymus-cabernet.webp', TRUE),
(7, 3, 'Perigord Black Truffle Pomme Purée', 'Yukon Gold potatoes whipped with Normandy butter, infused with freshly shaved French black truffles.', 850.00, '/images/menu/truffle-puree.webp', TRUE),
(8, 3, 'Roasted Bone Marrow Canoes', 'Roasted prime beef marrow bones with charred sourdough toasts and caper-shallot herb salad.', 950.00, '/images/menu/bone-marrow.webp', TRUE),
(9, 4, 'Smoked Madagascar Bourbon Vanilla Gelato', 'Handcrafted smoky vanilla custard churned tableside with 25-year aged balsamic drizzle and gold leaf.', 650.00, '/images/menu/bourbon-gelato.webp', TRUE);

-- 9. Reservations
INSERT INTO reservations (id, reservation_code, customer_id, dining_area_id, dining_table_id, reservation_date, time_slot, guest_count, table_deposit_amount, meal_deposit_amount, total_amount, special_requests, status) VALUES
(1, 'RSH-202611-001', 1, 1, 2, '2026-11-25', '19:00:00', 4, 1000.00, 10700.00, 11700.00, 'Allergic to shellfish. Celebrating 10th wedding anniversary; please arrange secluded corner table.', 'confirmed'),
(2, 'RSH-202612-002', 2, 2, 5, '2026-12-14', '20:30:00', 6, 1000.00, 0.00, 1000.00, 'Guests request quiet sommelier presentation before dinner.', 'pending_verification');

-- 10. Reservation Items
INSERT INTO reservation_items (id, reservation_id, menu_item_id, quantity, unit_price, subtotal, cooking_preference, special_instructions) VALUES
(1, 1, 1, 1, 6500.00, 6500.00, 'Medium-Rare', 'Carve tableside; reserve the bone for marrow basting.'),
(2, 1, 3, 1, 4200.00, 4200.00, 'Medium-Rare', 'Extra smoked sea salt on the side.');

-- 11. Payments
INSERT INTO payments (id, reservation_id, receipt_number, payment_type, payment_method, proof_image_path, payment_reference_no, amount, status, verified_by_staff_id, verified_at, admin_notes) VALUES
(1, 1, 'REC-2026-0001', 'table_deposit', 'gcash', '/storage/proofs/gcash_rsh001_dep.webp', 'GCASH-REF-8941203', 1000.00, 'verified', 2, '2026-11-20 14:32:00+08', 'Verified table deposit receipt.'),
(2, 1, 'REC-2026-0002', 'meal_preorder', 'bank_transfer', '/storage/proofs/bdo_rsh001_meal.webp', 'BDO-TRF-9021849', 10700.00, 'verified', 2, '2026-11-20 15:10:00+08', 'Full advance settlement for dry-aged cuts confirmed.'),
(3, 2, 'REC-2026-0003', 'table_deposit', 'maya', '/storage/proofs/maya_rsh002_dep.webp', 'MAYA-REF-3321456', 1000.00, 'pending_verification', NULL, NULL, 'Pending staff verification.');

-- 12. Inventory Items
INSERT INTO inventory_items (id, item_name, category, unit, current_stock, minimum_threshold) VALUES
(1, 'USDA Prime Tomahawk Primal Loins', 'Primal Beef Cuts', 'cuts', 14.00, 4.00),
(2, 'A5 Miyazaki Wagyu Ribeye Loins', 'Japanese Wagyu', 'kg', 8.50, 3.00),
(3, 'Certified Angus 35-Day Ribeye Subprimals', 'Primal Beef Cuts', 'cuts', 22.00, 6.00),
(4, 'Snake River Farms American Wagyu Filets', 'American Wagyu', 'cuts', 18.00, 5.00),
(5, 'Fresh Perigord Black Truffles', 'Seasonal Produce', 'grams', 250.00, 50.00),
(6, 'Caymus Vineyards Special Selection 2018', 'Cellar Wines', 'bottles', 11.00, 3.00),
(7, 'Château Margaux Grand Cru 2015', 'Cellar Wines', 'bottles', 4.00, 2.00);

-- 13. Inventory Transactions
INSERT INTO inventory_transactions (id, inventory_item_id, reservation_id, transaction_type, quantity, reference_note, logged_by_staff_id) VALUES
(1, 1, NULL, 'stock_in', 15.00, 'Direct shipment from Nebraska supplier via temperature-controlled air freight.', 1),
(2, 1, 1, 'reservation_hold', 1.00, 'Allocated 1.2kg Tomahawk to dry-aging locker #4 for Reservation RSH-202611-001.', 2),
(3, 2, NULL, 'stock_in', 10.00, 'Miyazaki Prefecture import batch certified with BMS 11 grade paperwork.', 1),
(4, 3, 1, 'reservation_hold', 1.00, 'Held 600g bone-in ribeye for Reservation RSH-202611-001.', 2),
(5, 5, NULL, 'stock_in', 300.00, 'Weekly truffle arrival from France.', 1);

-- Advance all identity sequences past seeded IDs so new inserts never collide
SELECT setval(pg_get_serial_sequence('roles', 'id'), COALESCE(MAX(id), 1)) FROM roles;
SELECT setval(pg_get_serial_sequence('users', 'id'), COALESCE(MAX(id), 1)) FROM users;
SELECT setval(pg_get_serial_sequence('customers', 'id'), COALESCE(MAX(id), 1)) FROM customers;
SELECT setval(pg_get_serial_sequence('staff', 'id'), COALESCE(MAX(id), 1)) FROM staff;
SELECT setval(pg_get_serial_sequence('dining_areas', 'id'), COALESCE(MAX(id), 1)) FROM dining_areas;
SELECT setval(pg_get_serial_sequence('dining_tables', 'id'), COALESCE(MAX(id), 1)) FROM dining_tables;
SELECT setval(pg_get_serial_sequence('categories', 'id'), COALESCE(MAX(id), 1)) FROM categories;
SELECT setval(pg_get_serial_sequence('menu_items', 'id'), COALESCE(MAX(id), 1)) FROM menu_items;
SELECT setval(pg_get_serial_sequence('reservations', 'id'), COALESCE(MAX(id), 1)) FROM reservations;
SELECT setval(pg_get_serial_sequence('reservation_items', 'id'), COALESCE(MAX(id), 1)) FROM reservation_items;
SELECT setval(pg_get_serial_sequence('payments', 'id'), COALESCE(MAX(id), 1)) FROM payments;
SELECT setval(pg_get_serial_sequence('inventory_items', 'id'), COALESCE(MAX(id), 1)) FROM inventory_items;
SELECT setval(pg_get_serial_sequence('inventory_transactions', 'id'), COALESCE(MAX(id), 1)) FROM inventory_transactions;
