-- Image URLs are stored absolute ('/images/...') now that the storefront is served at / and the CMS at
-- /administrativo/..., so a relative '../images/...' no longer resolves. Idempotent.
UPDATE web_product_images SET pim_Url = CONCAT('/', SUBSTRING(pim_Url, 4)) WHERE pim_Url LIKE '../%';
UPDATE web_categories SET cat_ImageUrl = CONCAT('/', SUBSTRING(cat_ImageUrl, 4)) WHERE cat_ImageUrl LIKE '../%';
UPDATE web_categories SET cat_IconUrl = CONCAT('/', SUBSTRING(cat_IconUrl, 4)) WHERE cat_IconUrl LIKE '../%';
UPDATE web_banners SET ban_ImageUrl = CONCAT('/', SUBSTRING(ban_ImageUrl, 4)) WHERE ban_ImageUrl LIKE '../%';
