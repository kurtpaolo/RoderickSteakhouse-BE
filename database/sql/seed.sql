-- Roderick Steak House - Restaurant Catalog
-- Optional initial catalog for an EMPTY application database after schema.sql.
-- Includes menu, quantity inventory, dining layout, categories and access-role names.
-- No customer accounts, passwords, reservations, payment records or private data are included.
-- Existing records are not overwritten or truncated.

BEGIN;
SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SET search_path TO public, pg_catalog;
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

INSERT INTO public.categories (id, name, created_at, updated_at) VALUES (1, 'Steaks', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.categories (id, name, created_at, updated_at) VALUES (2, 'Wines', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.categories (id, name, created_at, updated_at) VALUES (3, 'Sides', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.categories (id, name, created_at, updated_at) VALUES (4, 'Desserts', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');

INSERT INTO public.dining_areas (id, name, table_deposit_amount, created_at, updated_at) VALUES (1, 'Main Dining Hall', 1500.00, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_areas (id, name, table_deposit_amount, created_at, updated_at) VALUES (2, 'Wine Cellar', 4000.00, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_areas (id, name, table_deposit_amount, created_at, updated_at) VALUES (3, 'Skyline Mezzanine Terrace', 2500.00, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_areas (id, name, table_deposit_amount, created_at, updated_at) VALUES (4, 'The Chef Table Experience', 8500.00, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');

INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (8, 3, 'M-02', 2, 4, 'maintenance', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (1, 1, 'T-01', 2, 4, 'available', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (2, 1, 'T-02', 2, 4, 'available', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (5, 2, 'V-01', 4, 10, 'available', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (6, 2, 'V-02', 2, 6, 'available', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (9, 4, 'CT-01', 6, 12, 'available', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (3, 1, 'T-03', 4, 8, 'available', '2026-11-30 18:39:11.25942+08', '2026-12-07 01:32:36+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (4, 1, 'T-04', 1, 2, 'available', '2026-11-30 18:39:11.25942+08', '2026-12-07 01:32:36+08');
INSERT INTO public.dining_tables (id, dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at) VALUES (7, 3, 'M-01', 2, 4, 'available', '2026-11-30 18:39:11.25942+08', '2026-12-07 01:32:36+08');

INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (7, 3, 'Perigord Black Truffle Pomme Purée', 'Yukon Gold potatoes whipped with Normandy butter, infused with freshly shaved French black truffles.', 850.00, '/images/menu/truffle-puree.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (8, 3, 'Roasted Bone Marrow Canoes', 'Roasted prime beef marrow bones with charred sourdough toasts and caper-shallot herb salad.', 950.00, '/images/menu/bone-marrow.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (9, 4, 'Smoked Madagascar Bourbon Vanilla Gelato', 'Handcrafted smoky vanilla custard churned tableside with 25-year aged balsamic drizzle and gold leaf.', 650.00, '/images/menu/bourbon-gelato.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (1, 1, '45-Day Dry-Aged Tomahawk (1.2kg)', 'Massive bone-in ribeye dry-aged in our Himalayan salt vault for 45 days. Charred over Japanese Binchotan coals with rendered bone marrow butter.', 6500.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/asAxsi2YyLl04sfvnXRBhQQ6YIDkCxmsK1wksL0D.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 21:38:21+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (2, 1, 'A5 Miyazaki Wagyu Striploin (300g)', 'Supreme BMS 11 Japanese black cattle striploin with buttery marbling, served with freshly grated Shizuoka wasabi and smoked salt flakes.', 5800.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/kZLqcLwpD4uKwLc5OCpM9SFEeJRKwl6jyx27GqK6.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 23:15:29+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (3, 1, 'USDA Prime Bone-In Ribeye (600g)', 'Certified USDA Prime Angus, aged 35 days on European white oak racks, finished tableside with rosemary tallow basting.', 4200.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/dTRj2tIceIHftgEf58CV7c3jsRlBijuLlhn1U8iO.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 23:14:20+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (13, 2, 'Opus One Napa Valley Reserve Blend', 'Dom Pérignon Rosé Vintage Champagne', 34000.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/id8YWLTJvIg23xlHIstvH8v388nnUzuRE2i0sAJK.webp', true, '2026-11-30 23:18:48+08', '2026-11-30 23:19:15+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (14, 2, 'Dom Pérignon Rosé Vintage Champagne', 'Vintage pink Champagne with lifted wild strawberry, candied citrus peel, toasted brioche, and an ultra-fine mineral finish.', 26000.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/Eh7ZQfwpFY713651nYA579qYMSOMHKVcDoMWevsq.webp', true, '2026-11-30 23:19:58+08', '2026-11-30 23:19:58+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (15, 2, 'Estate Reserve Pinot Noir', 'Estate Reserve Pinot Noir (By the Glass / Carafe)', 18500.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/gaGnH3sv8yYRqQrq1g8jbp6ZyuIEAKP33cxCRSRR.webp', true, '2026-11-30 23:20:22+08', '2026-11-30 23:20:39+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (16, 2, 'Krug Grande Cuvée Champagne Flight', 'Trio of chilled coupes showcasing Krug''s multi-vintage reserve blend—hazelnut, citrus zest, marzipan, and vibrant celebratory mousse', 32000.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/V0DXFAQZcF1tg9hZfNOIsk9ArOlEqZy3r46Nc7Uu.webp', true, '2026-11-30 23:21:18+08', '2026-11-30 23:21:18+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (17, 3, 'Parmesan Black Truffle Fries', 'Hand-cut twice-fried Kennebec shoestring fries tossed in white truffle oil, 24-month aged Parmigiano-Reggiano, and fresh thyme.', 680.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/SdC7mDKYJGI4BhCqSTqhMmj5qH8Si5rAcixweiUA.webp', true, '2026-11-30 23:32:41+08', '2026-11-30 23:32:41+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (18, 3, 'Wild Mushroom Velouté Soup', 'Silky slow-simmered porcini, shiitake, and cremini bisque finished with Normandy crème fraîche, chive oil, and crisp herb croutons.', 650.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/KP8gG1WDZ6UNA8u4boFHk5A71JJ33ux4YzZDv6fz.webp', true, '2026-11-30 23:33:48+08', '2026-11-30 23:33:48+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (19, 4, 'Warm Dark Brownie & Bourbon Vanilla Gelato', 'Fudgy 70% dark chocolate brownie served warm under Madagascar bourbon vanilla gelato and a rich hot bittersweet fudge pour.', 650.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/zjJJ78LH4DvhATPHGJi8MeTpsT0jKl4eScmXHWWE.webp', true, '2026-11-30 23:34:09+08', '2026-11-30 23:34:09+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (20, 3, 'Crispy Garlic & Mushroom Risotto', 'Creamy Acquerello carnaroli risotto folded with sautéed wild mushrooms, roasted garlic confit, aged Parmesan, and peppery arugula.', 890.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/qbniyP7oB4mGQKQMO1exT2pZ38lNY7OuFWMNIdzg.webp', true, '2026-11-30 23:35:21+08', '2026-11-30 23:35:21+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (21, 3, 'Aged White Cheddar Mac & Cheese', 'Cast-iron baked pasta shells enveloped in three-year aged Vermont white cheddar mornay under a golden herb-panko crust.', 780.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/fQzop9TDRwIqeKHJymIEDQKlOEtgPSpPewDKyBRk.webp', true, '2026-11-30 23:36:08+08', '2026-11-30 23:36:08+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (22, 4, 'Classic Torched Vanilla Bean Crème Brûlée', 'Silky Tahiti vanilla bean custard beneath a crackling caramelized demerara sugar crust torched crisp to order.', 690.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/kWRLGesFospyUIprd3nVuSQL2kWcTCiykFRLQShy.webp', true, '2026-11-30 23:36:33+08', '2026-11-30 23:36:33+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (23, 3, 'Rosemary & Flaky Sea Salt Focaccia', 'Warm blistered sourdough focaccia brushed with extra-virgin olive oil, fresh rosemary needles, and flaky Maldon sea salt.', 480.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/pX7AodtOu0spPQ9wIfkXtHsSogVOPQJ3c8riQ9Zq.webp', true, '2026-11-30 23:36:40+08', '2026-11-30 23:36:40+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (24, 3, 'Grilled Herb-Butter Brioche Toast', 'Thick-cut artisanal brioche charred over open flames and finished with whipped roasted-garlic parsley butter.', 450.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/bKCjpp7ZRcBqDPG95JRLLarYAbMmmlVOhruuM7tn.webp', true, '2026-11-30 23:37:19+08', '2026-11-30 23:37:19+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (25, 4, 'Valrhona Dark Chocolate Fudge Torte', 'Flourless dark chocolate torte draped in warm Valrhona chocolate ganache with a touch of espresso and sea salt flakes.', 750.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/yO2DOl81EBydA8tgNGco5YnL5wIHIqedq1kzjaA3.webp', true, '2026-11-30 23:37:35+08', '2026-11-30 23:37:35+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (26, 4, 'Triple-Layer Belgian Chocolate Ganache Cake', 'Moist dark cocoa sponge layered with whipped Belgian chocolate mousse and finished in mirror-glaze dark chocolate ganache.', 780.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/0pwjasVMCYnK8RzE2e6Pe7jWH1T57gSPlb9s2Fgg.webp', true, '2026-11-30 23:38:39+08', '2026-11-30 23:38:39+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (27, 4, 'Blueberry Compote New York Cheesecake', 'Dense, velvety baked cream cheese cake on a toasted butter-graham crust topped with slow-simmered wild blueberry compote.', 720.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/85pENqDT662jiaODDwFd0B52spzj9KOQwmKY3SBY.webp', true, '2026-11-30 23:40:15+08', '2026-11-30 23:40:15+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (28, 4, 'Wild Raspberry Coulis Reserve Cheesecake', 'Classic baked cheesecake glazed in bright tangy raspberry coulis, fresh berries, and delicate mint garnish.', 720.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/DSm5WfKciuYtSoyk4g65CBFUqktIJ6uzZ7VNB1SS.webp', true, '2026-11-30 23:41:02+08', '2026-11-30 23:41:02+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (4, 1, 'Snake River Farms American Wagyu Filet (250g)', 'Velvety tenderloin medallion with intense marbling, draped in a rich 72-hour roasted veal bone demi-glace.', 3900.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/KqbBd4JN8edQuTbE4GEbQFyKkTILlDuxxLGpePk0.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 23:15:02+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (5, 2, 'Château Margaux Premier Grand Cru Classé 2015', 'Silky tannins, graphite, black currant, and fragrant cedar notes. Bottle decanted 90 minutes prior to service.', 45000.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/NEPCOX0MyObqzryLf5gBb23qasw2RBUMYxonIjqf.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 23:17:50+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (6, 2, 'Caymus Vineyards Special Selection Cabernet 2018', 'Lush Napa Valley Cabernet Sauvignon rich with blackberry pie, French vanilla oak, and velvety chocolate finish.', 16500.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/dEARGjCZHANe00ELHpDxg22hzWzwz3N7wWM68w8B.webp', true, '2026-11-30 18:39:11.25942+08', '2026-11-30 23:18:06+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (11, 1, 'Slow-Smoked Prime Beef Short Ribs Board', 'Twelve-hour oak-smoked USDA Prime short ribs glazed in dark espresso beef jus, carved tableside with flaky Maldon sea salt.', 4400.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/iOLD0QOPqG0TmQ8I8rupUaCqhyhojs3w22fChWAQ.webp', true, '2026-11-30 23:10:18+08', '2026-11-30 23:10:18+08', NULL);
INSERT INTO public.menu_items (id, category_id, name, description, price, image_path, is_available, created_at, updated_at, archived_at) VALUES (12, 1, 'Herb-Crusted Prime Rib Roast', 'Slow-roasted prime rib encrusted in cracked black pepper, rosemary, and roasted garlic, served with horseradish cream and natural au jus.', 4900.00, 'https://pub-03f156e1cdaf47218fc8480826544128.r2.dev/menu/YUGa7NK36Qwvss9L1z52oHLoNaIGCPSY6cYdNeE4.webp', true, '2026-11-30 23:13:07+08', '2026-11-30 23:13:07+08', NULL);

INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (2, 2, 'A5 Miyazaki Wagyu Striploin (300g)', 'Steaks', 10, '2026-11-30 18:39:11.25942+08', '2026-12-01 13:57:14+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (3, 3, 'USDA Prime Bone-In Ribeye (600g)', 'Steaks', 22, '2026-11-30 18:39:11.25942+08', '2026-12-01 13:57:17+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (6, 6, 'Caymus Vineyards Special Selection Cabernet 2018', 'Wines', 11, '2026-11-30 18:39:11.25942+08', '2026-12-01 13:57:24+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (7, 5, 'Château Margaux Premier Grand Cru Classé 2015', 'Wines', 4, '2026-11-30 18:39:11.25942+08', '2026-12-01 13:57:27+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (35, 8, 'Roasted Bone Marrow Canoes', 'Sides', 12, '2026-12-01 13:57:30+08', '2026-12-01 13:57:30+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (37, 11, 'Slow-Smoked Prime Beef Short Ribs Board', 'Steaks', 12, '2026-12-01 13:57:31+08', '2026-12-01 13:57:31+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (39, 13, 'Opus One Napa Valley Reserve Blend', 'Wines', 12, '2026-12-01 13:57:33+08', '2026-12-01 13:57:33+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (40, 14, 'Dom Pérignon Rosé Vintage Champagne', 'Wines', 12, '2026-12-01 13:57:33+08', '2026-12-01 13:57:33+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (41, 15, 'Estate Reserve Pinot Noir', 'Wines', 12, '2026-12-01 13:57:34+08', '2026-12-01 13:57:34+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (42, 16, 'Krug Grande Cuvée Champagne Flight', 'Wines', 12, '2026-12-01 13:57:35+08', '2026-12-01 13:57:35+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (43, 17, 'Parmesan Black Truffle Fries', 'Sides', 12, '2026-12-01 13:57:35+08', '2026-12-01 13:57:35+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (44, 18, 'Wild Mushroom Velouté Soup', 'Sides', 12, '2026-12-01 13:57:36+08', '2026-12-01 13:57:36+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (45, 19, 'Warm Dark Brownie & Bourbon Vanilla Gelato', 'Desserts', 12, '2026-12-01 13:57:36+08', '2026-12-01 13:57:36+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (46, 20, 'Crispy Garlic & Mushroom Risotto', 'Sides', 12, '2026-12-01 13:57:37+08', '2026-12-01 13:57:37+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (47, 21, 'Aged White Cheddar Mac & Cheese', 'Sides', 12, '2026-12-01 13:57:38+08', '2026-12-01 13:57:38+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (48, 22, 'Classic Torched Vanilla Bean Crème Brûlée', 'Desserts', 12, '2026-12-01 13:57:38+08', '2026-12-01 13:57:38+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (49, 23, 'Rosemary & Flaky Sea Salt Focaccia', 'Sides', 12, '2026-12-01 13:57:39+08', '2026-12-01 13:57:39+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (50, 24, 'Grilled Herb-Butter Brioche Toast', 'Sides', 12, '2026-12-01 13:57:40+08', '2026-12-01 13:57:40+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (51, 25, 'Valrhona Dark Chocolate Fudge Torte', 'Desserts', 12, '2026-12-01 13:57:41+08', '2026-12-01 13:57:41+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (52, 26, 'Triple-Layer Belgian Chocolate Ganache Cake', 'Desserts', 12, '2026-12-01 13:57:41+08', '2026-12-01 13:57:41+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (53, 27, 'Blueberry Compote New York Cheesecake', 'Desserts', 12, '2026-12-01 13:57:42+08', '2026-12-01 13:57:42+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (54, 28, 'Wild Raspberry Coulis Reserve Cheesecake', 'Desserts', 12, '2026-12-01 13:57:43+08', '2026-12-01 13:57:43+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (5, 7, 'Perigord Black Truffle Pomme Purée', 'Sides', 0, '2026-11-30 18:39:11.25942+08', '2026-12-07 01:07:37+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (36, 9, 'Smoked Madagascar Bourbon Vanilla Gelato', 'Desserts', 13, '2026-12-01 13:57:31+08', '2026-12-07 01:32:34+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (38, 12, 'Herb-Crusted Prime Rib Roast', 'Steaks', 13, '2026-12-01 13:57:32+08', '2026-12-07 01:32:35+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (4, 4, 'Snake River Farms American Wagyu Filet (250g)', 'Steaks', 17, '2026-11-30 18:39:11.25942+08', '2026-12-07 01:32:35+08');
INSERT INTO public.inventory_items (id, menu_item_id, item_name, category, current_stock, created_at, updated_at) VALUES (1, 1, '45-Day Dry-Aged Tomahawk (1.2kg)', 'Steaks', 15, '2026-11-30 18:39:11.25942+08', '2026-12-06 21:25:41+08');

INSERT INTO public.roles (id, name, created_at, updated_at) VALUES (1, 'customer', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.roles (id, name, created_at, updated_at) VALUES (2, 'staff', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');
INSERT INTO public.roles (id, name, created_at, updated_at) VALUES (3, 'admin', '2026-11-30 18:39:11.25942+08', '2026-11-30 18:39:11.25942+08');

SELECT pg_catalog.setval('public.categories_id_seq', 4, true);

SELECT pg_catalog.setval('public.dining_areas_id_seq', 4, true);

SELECT pg_catalog.setval('public.dining_tables_id_seq', 9, true);

WITH layout(prefix, first_new, last_new, templates) AS (
  VALUES
    ('T-',  5, 12, ARRAY['T-01','T-02','T-03','T-04']),
    ('V-',  3,  6, ARRAY['V-01','V-02']),
    ('M-',  3,  9, ARRAY['M-01']),
    ('CT-', 2,  3, ARRAY['CT-01'])
)
INSERT INTO public.dining_tables
  (dining_area_id, table_number, min_capacity, max_capacity, status, created_at, updated_at)
SELECT t.dining_area_id, l.prefix || lpad(n::text, 2, '0'),
       t.min_capacity, t.max_capacity, 'available', now(), now()
FROM layout l
CROSS JOIN LATERAL generate_series(l.first_new, l.last_new) AS numbers(n)
JOIN public.dining_tables t
  ON t.table_number = l.templates[1 + (n - l.first_new) % cardinality(l.templates)]
ON CONFLICT (table_number) DO NOTHING;

SELECT pg_catalog.setval('public.inventory_items_id_seq', 55, true);

SELECT pg_catalog.setval('public.menu_items_id_seq', 29, true);

SELECT pg_catalog.setval('public.roles_id_seq', 3, true);

SET LOCAL search_path TO public, pg_catalog;
SELECT setval(pg_get_serial_sequence('public.roles', 'id'), COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM public.roles;
SELECT setval(pg_get_serial_sequence('public.categories', 'id'), COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM public.categories;
SELECT setval(pg_get_serial_sequence('public.dining_areas', 'id'), COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM public.dining_areas;
SELECT setval(pg_get_serial_sequence('public.dining_tables', 'id'), COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM public.dining_tables;
SELECT setval(pg_get_serial_sequence('public.menu_items', 'id'), COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM public.menu_items;
SELECT setval(pg_get_serial_sequence('public.inventory_items', 'id'), COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM public.inventory_items;
COMMIT;
