SET NAMES 'utf8mb4';

-- Referential policy. A foreign key carries ON DELETE CASCADE when the child row is
-- meaningless without its parent and removing it has no side effect: descriptions,
-- stats, slug history, meta values and link tables. The database then guarantees the
-- cleanup even if a caller forgets, and a parent delete can no longer half-succeed.
--
-- Everything else stays RESTRICT on purpose. A child that is an entity in its own
-- right -- t_item, t_item_comment, and the location hierarchy --
-- has files on disk, counter updates or lifecycle hooks attached to its removal, so
-- it must go through the model that performs them. There, RESTRICT is the safety
-- net: it turns a forgotten cascade into a loud failure instead of orphaned files.
--
-- t_billing_ledger, t_billing_order, t_billing_order_line and t_billing_document deliberately carry no foreign key at all, for
-- the reason given in the note above each of them. t_resource has none either: its owner
-- can be a listing, a user, a page or a plugin's record, so the owner's model removes it.

CREATE TABLE /*TABLE_PREFIX*/t_locale (
    pk_c_code CHAR(5) NOT NULL,
    s_name VARCHAR(100) NOT NULL,
    s_short_name VARCHAR(40) NOT NULL,
    s_description VARCHAR(100) NOT NULL,
    s_version VARCHAR(20) NOT NULL,
    s_direction VARCHAR(3) NOT NULL DEFAULT 'ltr',
    s_author_name VARCHAR(100) NOT NULL,
    s_author_url VARCHAR(100) NOT NULL,
    s_currency_format VARCHAR(50) NOT NULL,
    s_dec_point VARCHAR(2) NULL DEFAULT '.',
    s_thousands_sep VARCHAR(2) NULL DEFAULT '',
    i_num_dec TINYINT(4) NULL DEFAULT 2,
    s_date_format VARCHAR(20) NOT NULL,
    s_stop_words TEXT NULL,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    b_enabled_bo TINYINT(1) NOT NULL DEFAULT 1,

        PRIMARY KEY (pk_c_code)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_country (
    pk_c_code CHAR(2) NOT NULL,
    s_name VARCHAR(80) NOT NULL,
    s_slug VARCHAR(80) NOT NULL DEFAULT '',
    i_num_items INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_c_code),
        INDEX idx_num_items (i_num_items),
        INDEX idx_s_slug (s_slug),
        INDEX idx_s_name (s_name)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_currency (
    pk_c_code CHAR(3) NOT NULL,
    s_name VARCHAR(40) NOT NULL,
    s_description VARCHAR(80) NULL,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    i_decimals TINYINT UNSIGNED NOT NULL DEFAULT 2,

        PRIMARY KEY (pk_c_code),
        UNIQUE KEY uk_currency_name (s_name)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_region (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_c_country_code CHAR(2) NOT NULL,
    s_name VARCHAR(60) NOT NULL,
    s_slug VARCHAR(60) NOT NULL DEFAULT '',
    b_active TINYINT(1) NOT NULL DEFAULT 1,
    i_source_id INT NULL,
    d_coord_lat DECIMAL(10,6) NULL,
    d_coord_long DECIMAL(10,6) NULL,
    i_num_items INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_i_id),
        INDEX idx_num_items (i_num_items),
        INDEX fk_c_country_code (fk_c_country_code),
        INDEX idx_s_name (s_name),
        INDEX idx_s_slug (s_slug),
        INDEX idx_country_name (fk_c_country_code, s_name),
        -- Scoped to the country, not global: a source id identifies a row within the
        -- dataset that issued it, and this column has held ids from more than one.
        UNIQUE KEY uq_region_source (fk_c_country_code, i_source_id),
        FOREIGN KEY (fk_c_country_code) REFERENCES /*TABLE_PREFIX*/t_country (pk_c_code)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';


CREATE TABLE /*TABLE_PREFIX*/t_city (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_region_id INT UNSIGNED NOT NULL,
    s_name VARCHAR(60) NOT NULL,
    s_slug VARCHAR(60) NOT NULL DEFAULT '',
    fk_c_country_code CHAR(2) NULL,
    b_active TINYINT(1) NOT NULL DEFAULT 1,
    i_source_id INT NULL,
    d_coord_lat DECIMAL(10,6) NULL,
    d_coord_long DECIMAL(10,6) NULL,
    i_num_items INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_i_id),
        INDEX idx_num_items (i_num_items),
        INDEX fk_i_region_id (fk_i_region_id),
        INDEX idx_s_name (s_name),
        INDEX idx_s_slug (s_slug),
        INDEX idx_region_name (fk_i_region_id, s_name),
        INDEX idx_country_name (fk_c_country_code, s_name),
        -- See t_region: unique per country, so two countries may legitimately carry
        -- the same upstream id without one import overwriting the other's rows.
        UNIQUE KEY uq_city_source (fk_c_country_code, i_source_id),
        FOREIGN KEY (fk_i_region_id) REFERENCES /*TABLE_PREFIX*/t_region (pk_i_id),
        FOREIGN KEY (fk_c_country_code) REFERENCES /*TABLE_PREFIX*/t_country (pk_c_code)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_city_area (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_city_id INT UNSIGNED NOT NULL,
    s_name VARCHAR(255) NOT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX fk_i_city_id (fk_i_city_id),
        INDEX idx_s_name (s_name),
        FOREIGN KEY (fk_i_city_id) REFERENCES /*TABLE_PREFIX*/t_city (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_location_name (
    e_place_type ENUM('country','region','city') NOT NULL,
    s_place_id VARCHAR(12) NOT NULL,
    fk_c_locale_code CHAR(5) NOT NULL,
    s_name VARCHAR(100) NOT NULL,
    s_pack_name VARCHAR(100) NULL,

        PRIMARY KEY (e_place_type, s_place_id, fk_c_locale_code),
        INDEX idx_type_name (e_place_type, s_name),
        INDEX fk_c_locale_code (fk_c_locale_code),
        INDEX idx_locale_places (e_place_type, fk_c_locale_code, s_name, s_place_id, s_pack_name),
        FOREIGN KEY (fk_c_locale_code) REFERENCES /*TABLE_PREFIX*/t_locale (pk_c_code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_widget (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_description VARCHAR(40) NOT NULL,
    s_location VARCHAR(40) NOT NULL,
    e_kind ENUM('TEXT', 'HTML') NOT NULL,
    s_content MEDIUMTEXT NOT NULL,
    i_order INT NOT NULL DEFAULT 0,
    s_type VARCHAR(60) NULL,
    s_config TEXT NULL,

        PRIMARY KEY (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_admin (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_name VARCHAR(100) NOT NULL,
    s_username VARCHAR(40) NOT NULL,
    s_password CHAR(60) NOT NULL,
    s_email VARCHAR(100) NULL,
    s_secret VARCHAR(40) NULL,
    s_2fa TEXT NULL,
    b_moderator TINYINT(1) NOT NULL DEFAULT 0,
    i_auth_stamp INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uk_admin_username (s_username),
        UNIQUE KEY uk_admin_email (s_email)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_user (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    dt_reg_date DATETIME NOT NULL,
    dt_mod_date DATETIME NULL,
    s_name VARCHAR(100) NOT NULL,
    s_username VARCHAR(100) NOT NULL,
    s_password CHAR(60) NOT NULL,
    s_secret VARCHAR(40) NULL,
    s_email VARCHAR(100) NOT NULL,
    s_website VARCHAR(100) NULL,
    s_phone_land VARCHAR(45),
    s_phone_mobile VARCHAR(45),
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    b_active TINYINT(1) NOT NULL DEFAULT 0,
    s_pass_code VARCHAR(100) NULL ,
    s_pass_date DATETIME NULL ,
    s_pass_ip VARCHAR(50) NULL,
    fk_c_country_code CHAR(2) NULL,
    s_country VARCHAR(80) NULL,
    s_address VARCHAR(100) NULL,
    s_zip VARCHAR(15) NULL,
    fk_i_region_id INT UNSIGNED NULL,
    s_region VARCHAR(100),
    fk_i_city_id INT UNSIGNED NULL,
    s_city VARCHAR(100) NULL,
    fk_i_city_area_id INT UNSIGNED NULL,
    s_city_area VARCHAR(200) NULL,
    d_coord_lat DECIMAL(10,6),
    d_coord_long DECIMAL(10,6),
    b_company TINYINT(1) NOT NULL DEFAULT 0,
    i_items INT UNSIGNED NULL DEFAULT 0,
    i_comments INT UNSIGNED NULL DEFAULT 0,
    dt_access_date DATETIME NOT NULL DEFAULT  '1000-01-01 00:00:00',
    s_access_ip VARCHAR(50) NOT NULL DEFAULT '',
    i_auth_stamp INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uk_user_email (s_email),
        INDEX idx_s_name (s_name(6)),
        UNIQUE KEY uk_user_username (s_username),
        INDEX idx_reg_date (dt_reg_date),
        FOREIGN KEY (fk_c_country_code) REFERENCES /*TABLE_PREFIX*/t_country (pk_c_code),
        FOREIGN KEY (fk_i_region_id) REFERENCES /*TABLE_PREFIX*/t_region (pk_i_id),
        FOREIGN KEY (fk_i_city_id) REFERENCES /*TABLE_PREFIX*/t_city (pk_i_id),
        FOREIGN KEY (fk_i_city_area_id) REFERENCES /*TABLE_PREFIX*/t_city_area (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_user_description (
    fk_i_user_id INT UNSIGNED NOT NULL,
    fk_c_locale_code CHAR(5) NOT NULL,
    s_info TEXT NULL,

        PRIMARY KEY (fk_i_user_id, fk_c_locale_code),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_c_locale_code) REFERENCES /*TABLE_PREFIX*/t_locale (pk_c_code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_category (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_parent_id INT UNSIGNED NULL,
    i_expiration_days INT(3) UNSIGNED NOT NULL DEFAULT 0,
    i_position INT(2) UNSIGNED NOT NULL DEFAULT 0,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    b_price_enabled TINYINT(1) NOT NULL DEFAULT 1,
    s_icon VARCHAR(250) NULL,
    i_num_items INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_i_id),
        INDEX fk_i_parent_id (fk_i_parent_id),
        INDEX i_position (i_position),
        FOREIGN KEY (fk_i_parent_id) REFERENCES /*TABLE_PREFIX*/t_category (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_category_description (
    fk_i_category_id INT UNSIGNED NOT NULL,
    fk_c_locale_code CHAR(5) NOT NULL,
    s_name VARCHAR(100) NULL DEFAULT NULL,
    s_description TEXT NULL,
    s_slug VARCHAR(255) NOT NULL,

        PRIMARY KEY (fk_i_category_id, fk_c_locale_code),
        INDEX idx_s_slug (s_slug),
        FOREIGN KEY (fk_i_category_id) REFERENCES /*TABLE_PREFIX*/t_category (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_c_locale_code) REFERENCES /*TABLE_PREFIX*/t_locale (pk_c_code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_user_id INT UNSIGNED NULL,
    fk_i_category_id INT UNSIGNED NOT NULL,
    dt_pub_date DATETIME NOT NULL,
    -- Set once, at insert, and never again -- item.bump moves dt_pub_date on purpose
    -- to resort the listing, and would overwrite the only record of when it first
    -- went live if it shared a column. Nothing currently reads this column back (the
    -- listing quota counts live rows through dt_expiration, below), but it stays
    -- anyway -- a bump is a one-way trip and the original publish date is otherwise
    -- unrecoverable once dt_pub_date moves.
    dt_first_pub_date DATETIME NULL,
    dt_mod_date DATETIME NULL,
    -- No longer written by core -- i_price holds the price. Kept for readers.
    f_price FLOAT NULL,
    i_price BIGINT(20) NULL,
    fk_c_currency_code CHAR(3) NULL,
    s_contact_name VARCHAR(100) NULL,
    s_contact_email VARCHAR(140) NOT NULL,
    s_contact_phone VARCHAR(40) NULL,
    s_ip VARCHAR(64) NOT NULL DEFAULT '',
    b_premium TINYINT(1) NOT NULL DEFAULT 0,
    dt_premium_expiration DATETIME NULL,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    b_active TINYINT(1) NOT NULL DEFAULT 0,
    b_spam TINYINT(1) NOT NULL DEFAULT 0,
    s_secret VARCHAR(40) NULL,
    b_show_email TINYINT(1) NULL,
    dt_expiration datetime NOT NULL DEFAULT '9999-12-31 23:59:59',

        PRIMARY KEY (pk_i_id),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id),
        FOREIGN KEY (fk_i_category_id) REFERENCES /*TABLE_PREFIX*/t_category (pk_i_id),
        FOREIGN KEY (fk_c_currency_code) REFERENCES /*TABLE_PREFIX*/t_currency (pk_c_code),

        INDEX fk_i_user_id (fk_i_user_id),
        INDEX idx_b_premium (b_premium),
        INDEX idx_s_contact_email (s_contact_email(10)),
        INDEX fk_i_category_id (fk_i_category_id),
        INDEX fk_c_currency_code (fk_c_currency_code),
        INDEX idx_pub_date (dt_pub_date),
        INDEX idx_price (i_price),
        -- What Entitlements::liveListings() filters on: a seller's rows not yet expired.
        INDEX idx_user_expiration (fk_i_user_id, dt_expiration),
        INDEX idx_expiration (dt_expiration),
        -- Search::makeSQL() by category: live listings in a category, newest first, and their count.
        INDEX idx_category_live (fk_i_category_id, b_enabled, b_active, b_spam, dt_pub_date, dt_expiration, b_premium),
        -- Category pages by date, with the id as tiebreak: InnoDB keeps the primary key after the last column.
        INDEX idx_category_sort (fk_i_category_id, b_enabled, b_active, b_spam, dt_pub_date)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_description (
    fk_i_item_id INT UNSIGNED NOT NULL,
    fk_c_locale_code CHAR(5) NOT NULL,
    s_title VARCHAR(100) NOT NULL,
    s_description MEDIUMTEXT NOT NULL,
        PRIMARY KEY (fk_i_item_id, fk_c_locale_code),
        FULLTEXT s_description (s_description, s_title),
        FULLTEXT s_title (s_title),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_c_locale_code) REFERENCES /*TABLE_PREFIX*/t_locale (pk_c_code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';


CREATE TABLE /*TABLE_PREFIX*/t_item_location (
    fk_i_item_id INT UNSIGNED NOT NULL,
    fk_c_country_code CHAR(2) NULL,
    s_country VARCHAR(80) NULL,
    s_address VARCHAR(100) NULL,
    s_zip VARCHAR(15) NULL,
    fk_i_region_id INT UNSIGNED NULL,
    s_region VARCHAR(100),
    fk_i_city_id INT UNSIGNED NULL,
    s_city VARCHAR(100) NULL,
    fk_i_city_area_id INT UNSIGNED NULL,
    s_city_area VARCHAR(200) NULL,
    d_coord_lat DECIMAL(10,6),
    d_coord_long DECIMAL(10,6),
    -- The point distance search uses: the listing's own position, else its city or region centre.
    d_geo_lat DECIMAL(10,6) NULL,
    d_geo_long DECIMAL(10,6) NULL,
    e_geo_precision ENUM('exact','city','region') NULL,

        PRIMARY KEY (fk_i_item_id),
        INDEX idx_geo (d_geo_lat, d_geo_long),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_c_country_code) REFERENCES /*TABLE_PREFIX*/t_country (pk_c_code),
        FOREIGN KEY (fk_i_region_id) REFERENCES /*TABLE_PREFIX*/t_region (pk_i_id),
        FOREIGN KEY (fk_i_city_id) REFERENCES /*TABLE_PREFIX*/t_city (pk_i_id),
        FOREIGN KEY (fk_i_city_area_id) REFERENCES /*TABLE_PREFIX*/t_city_area (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_stats (
    fk_i_item_id INT UNSIGNED NOT NULL,
    i_num_views INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_spam INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_repeated INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_bad_classified INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_offensive INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_expired INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_premium_views INT UNSIGNED NOT NULL DEFAULT 0,
    dt_date DATE NULL,
    i_num_saved INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (fk_i_item_id),
        INDEX i_num_spam (i_num_spam),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_stats_daily (
    dt_date DATE NOT NULL,
    i_bucket TINYINT UNSIGNED NOT NULL,
    i_num_views INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_spam INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_repeated INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_bad_classified INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_offensive INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_expired INT UNSIGNED NOT NULL DEFAULT 0,
    i_num_premium_views INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (dt_date, i_bucket)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_job_queue (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_type VARCHAR(60) NOT NULL,
    s_unique VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    s_storage VARCHAR(30) NULL,
    s_payload TEXT NOT NULL,
    s_status VARCHAR(10) NOT NULL DEFAULT 'pending',
    i_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    s_last_error VARCHAR(250) NULL,
    s_worker VARCHAR(30) NULL,
    dt_next_run DATETIME NOT NULL,
    dt_locked DATETIME NULL,
    dt_created DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uk_type_unique (s_type, s_unique),
        INDEX idx_status_next (s_status, dt_next_run)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_resource (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_owner_type VARCHAR(20) NOT NULL,
    i_owner_id INT UNSIGNED NOT NULL,
    s_name VARCHAR(60) NULL,
    s_extension VARCHAR(10) NULL,
    s_content_type VARCHAR(40) NULL,
    s_path VARCHAR(250) NULL,
    s_storage VARCHAR(30) NOT NULL DEFAULT 'local',
    dt_created DATETIME NOT NULL,
    dt_updated DATETIME NULL,
    s_base_name VARCHAR(40) NULL,
    i_width SMALLINT UNSIGNED NULL,
    i_height SMALLINT UNSIGNED NULL,

        PRIMARY KEY (pk_i_id),
        INDEX idx_owner (s_owner_type, i_owner_id),
        INDEX idx_storage (s_storage)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_variant (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_item_id INT UNSIGNED NOT NULL,
    s_sku VARCHAR(64) NULL,
    s_options TEXT NULL,
    i_price BIGINT(20) NULL,
    i_compare_price BIGINT(20) NULL,
    i_stock INT NULL,
    i_weight INT UNSIGNED NULL,
    s_shipping_class VARCHAR(40) NULL,
    fk_i_resource_id INT UNSIGNED NULL,
    i_position SMALLINT NOT NULL DEFAULT 0,

        PRIMARY KEY (pk_i_id),
        INDEX idx_item (fk_i_item_id),
        INDEX idx_sku (s_sku),
        INDEX idx_compare_price (i_compare_price),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_resource_id) REFERENCES /*TABLE_PREFIX*/t_resource (pk_i_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_facet_term (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_key VARCHAR(48) NOT NULL,
    s_value VARCHAR(191) NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY idx_term (s_key, s_value)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_facet (
    fk_i_term_id INT UNSIGNED NOT NULL,
    d_number DOUBLE NOT NULL DEFAULT 0,
    fk_i_item_id INT UNSIGNED NOT NULL,
    fk_i_variant_id INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (fk_i_term_id, d_number, fk_i_item_id, fk_i_variant_id),
        INDEX idx_item (fk_i_item_id, fk_i_term_id),
        FOREIGN KEY (fk_i_term_id) REFERENCES /*TABLE_PREFIX*/t_facet_term (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_comment (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_item_id INT UNSIGNED NOT NULL,
    dt_pub_date DATETIME NOT NULL,
    s_title VARCHAR(200) NOT NULL,
    s_author_name VARCHAR(100) NOT NULL,
    s_author_email VARCHAR(100) NOT NULL,
    s_body TEXT NOT NULL,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    b_active TINYINT(1) NOT NULL DEFAULT 0,
    b_spam TINYINT(1) NOT NULL DEFAULT 0,
    fk_i_user_id INT UNSIGNED NULL,
    i_rating TINYINT UNSIGNED NULL,

        PRIMARY KEY (pk_i_id),
        INDEX fk_i_item_id (fk_i_item_id),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_preference (
    s_section VARCHAR(128) NOT NULL,
    s_name VARCHAR(128) NOT NULL,
    s_value LONGTEXT NOT NULL,
    e_type ENUM('STRING', 'INTEGER', 'BOOLEAN') NOT NULL,

        UNIQUE KEY uk_preference_section_name (s_section, s_name)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_pages (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_internal_name VARCHAR(50) NULL,
    b_indelible TINYINT(1) NOT NULL DEFAULT 0,
    b_link TINYINT(1) NOT NULL DEFAULT 1,
    dt_pub_date DATETIME NOT NULL,
    dt_mod_date DATETIME NULL,
    i_order INT(3) NOT NULL DEFAULT 0,
    s_meta TEXT NULL,

        PRIMARY KEY (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_pages_description (
    fk_i_pages_id INT UNSIGNED NOT NULL,
    fk_c_locale_code CHAR(5) NOT NULL,
    s_title VARCHAR(255) NOT NULL,
    s_text TEXT,

        PRIMARY KEY (fk_i_pages_id, fk_c_locale_code),
        FOREIGN KEY (fk_i_pages_id) REFERENCES /*TABLE_PREFIX*/t_pages (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_c_locale_code) REFERENCES /*TABLE_PREFIX*/t_locale (pk_c_code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_alerts (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_email VARCHAR(100) DEFAULT NULL,
    fk_i_user_id INT UNSIGNED DEFAULT NULL,
    s_search LONGTEXT,
    s_secret VARCHAR(40) NULL,
    b_active TINYINT(1) NOT NULL DEFAULT 0,
    e_type enum('INSTANT','HOURLY','DAILY','WEEKLY','CUSTOM') NOT NULL,
    dt_date DATETIME NULL,
    dt_unsub_date DATETIME NULL DEFAULT NULL,
    fk_i_item_id INT UNSIGNED NULL,

    PRIMARY KEY (pk_i_id),
    INDEX idx_type (e_type, b_active, dt_unsub_date),
    INDEX idx_user (fk_i_user_id),
    INDEX idx_email (s_email),
    INDEX idx_item (fk_i_item_id),
    FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_latest_searches (
  d_date DATETIME NOT NULL,
  s_search VARCHAR(255) NOT NULL,

  INDEX idx_date (d_date)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_meta_group (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_name VARCHAR(255) NOT NULL,
    s_slug VARCHAR(255) NOT NULL,
    i_position INT(2) UNSIGNED NOT NULL DEFAULT 0,
    s_meta MEDIUMTEXT NULL DEFAULT NULL,

        PRIMARY KEY (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_meta_fields (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_name VARCHAR(255) NOT NULL,
    s_slug VARCHAR(255) NOT NULL,
    e_type ENUM('TEXT','NUMBER','TEXTAREA','DROPDOWN','RADIO','CHECKBOX','URL', 'DATE', 'DATEINTERVAL') NOT NULL DEFAULT  'TEXT',
    s_options VARCHAR(2048) NULL,
    b_required TINYINT(1) NOT NULL DEFAULT 0,
    b_searchable TINYINT(1) NOT NULL DEFAULT 0,
    s_meta MEDIUMTEXT NULL DEFAULT NULL,
    i_position INT(2) UNSIGNED NOT NULL DEFAULT 0,
    fk_i_group_id INT UNSIGNED NULL DEFAULT NULL,

        PRIMARY KEY (pk_i_id),
        FOREIGN KEY (fk_i_group_id) REFERENCES /*TABLE_PREFIX*/t_meta_group (pk_i_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_meta_group_categories (
    fk_i_group_id INT UNSIGNED NOT NULL,
    fk_i_category_id INT UNSIGNED NOT NULL,

        PRIMARY KEY (fk_i_group_id, fk_i_category_id),
        INDEX idx_group_cat_category (fk_i_category_id),
        FOREIGN KEY (fk_i_group_id) REFERENCES /*TABLE_PREFIX*/t_meta_group (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_category_id) REFERENCES /*TABLE_PREFIX*/t_category (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_meta_group_fields (
    fk_i_group_id INT UNSIGNED NOT NULL,
    fk_i_field_id INT UNSIGNED NOT NULL,
    i_position INT(2) UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (fk_i_group_id, fk_i_field_id),
        INDEX idx_group_fields_field (fk_i_field_id),
        FOREIGN KEY (fk_i_group_id) REFERENCES /*TABLE_PREFIX*/t_meta_group (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_field_id) REFERENCES /*TABLE_PREFIX*/t_meta_fields (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_form_submission (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_group_id INT UNSIGNED NOT NULL,
    s_context_type VARCHAR(20) NOT NULL,
    i_context_id INT UNSIGNED NOT NULL DEFAULT 0,
    fk_i_user_id INT UNSIGNED NULL DEFAULT NULL,
    s_ip VARCHAR(45) NULL DEFAULT NULL,
    s_status VARCHAR(20) NOT NULL DEFAULT 'new',
    dt_created DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX idx_form (fk_i_group_id, dt_created),
        INDEX idx_context (s_context_type, i_context_id),
        INDEX idx_status (s_status),
        FOREIGN KEY (fk_i_group_id) REFERENCES /*TABLE_PREFIX*/t_meta_group (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_form_submission_value (
    fk_i_submission_id INT UNSIGNED NOT NULL,
    fk_i_field_id INT UNSIGNED NOT NULL,
    s_value TEXT NULL,
    s_multi VARCHAR(20) NOT NULL DEFAULT '',

        PRIMARY KEY (fk_i_submission_id, fk_i_field_id, s_multi),
        INDEX idx_field (fk_i_field_id),
        FOREIGN KEY (fk_i_submission_id) REFERENCES /*TABLE_PREFIX*/t_form_submission (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_field_id) REFERENCES /*TABLE_PREFIX*/t_meta_fields (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_meta_categories (
    fk_i_category_id INT UNSIGNED NOT NULL,
    fk_i_field_id INT UNSIGNED NOT NULL,

        PRIMARY KEY (fk_i_category_id, fk_i_field_id),
        FOREIGN KEY (fk_i_category_id) REFERENCES /*TABLE_PREFIX*/t_category (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_field_id) REFERENCES /*TABLE_PREFIX*/t_meta_fields (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_meta (
    fk_i_item_id INT UNSIGNED NOT NULL,
    fk_i_field_id INT UNSIGNED NOT NULL,
    s_value TEXT NULL,
    s_multi VARCHAR(20) NOT NULL DEFAULT '',

        PRIMARY KEY (fk_i_item_id, fk_i_field_id, s_multi),
        INDEX s_value (s_value(255)),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_field_id) REFERENCES /*TABLE_PREFIX*/t_meta_fields (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_log (
    dt_date DATETIME NOT NULL,
    s_section VARCHAR(50) NOT NULL,
    s_action VARCHAR(50) NOT NULL,
    fk_i_id INT UNSIGNED NOT NULL,
    s_data VARCHAR(250) NOT NULL,
    s_ip VARCHAR(50) NOT NULL,
    s_who VARCHAR(50) NOT NULL,
    fk_i_who_id INT UNSIGNED NOT NULL,

        INDEX idx_date (dt_date)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_ban_rule (
  pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  s_name VARCHAR(250) NOT NULL DEFAULT '',
  s_ip VARCHAR(50) NOT NULL DEFAULT '',
  s_email VARCHAR(250) NOT NULL DEFAULT '',
  s_scope VARCHAR(20) NOT NULL DEFAULT 'all',
  dt_expires DATETIME NULL DEFAULT NULL,

  PRIMARY KEY (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_migration (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_migration VARCHAR(255) NOT NULL,
    dt_applied DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uk_migration_name (s_migration)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_keyword_block (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_keyword VARCHAR(191) NOT NULL DEFAULT '',
    s_scope ENUM('title','description','all','meta') NOT NULL DEFAULT 'all',
    b_substring TINYINT(1) NOT NULL DEFAULT 0,
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_report_log (
    fk_i_item_id INT UNSIGNED NOT NULL,
    s_reporter   VARCHAR(70) NOT NULL,
    fk_i_user_id INT UNSIGNED NULL,
    s_ip         VARCHAR(64) NULL,
    s_reason     VARCHAR(20) NOT NULL,
    dt_date      DATETIME NOT NULL,

        PRIMARY KEY (fk_i_item_id, s_reporter)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_conversation (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_item_id INT UNSIGNED NOT NULL,
    fk_i_buyer_id INT UNSIGNED NOT NULL,
    fk_i_seller_id INT UNSIGNED NOT NULL,
    s_state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'open',
    i_buyer_unread SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    i_seller_unread SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    b_buyer_blocked TINYINT(1) NOT NULL DEFAULT 0,
    b_seller_blocked TINYINT(1) NOT NULL DEFAULT 0,
    fk_i_reporter_id INT UNSIGNED NULL,
    s_report_reason VARCHAR(20) NULL,
    dt_created DATETIME NOT NULL,
    dt_last_message DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY idx_item_buyer (fk_i_item_id, fk_i_buyer_id, fk_i_seller_id),
        INDEX idx_buyer (fk_i_buyer_id, dt_last_message),
        INDEX idx_seller (fk_i_seller_id, dt_last_message),
        INDEX idx_state (s_state),
        FOREIGN KEY (fk_i_buyer_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_seller_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_message (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_conversation_id INT UNSIGNED NOT NULL,
    fk_i_sender_id INT UNSIGNED NOT NULL,
    s_body TEXT NOT NULL,
    s_state VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'sent',
    dt_created DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX idx_conversation (fk_i_conversation_id, pk_i_id),
        INDEX idx_state (s_state),
        FOREIGN KEY (fk_i_conversation_id) REFERENCES /*TABLE_PREFIX*/t_conversation (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_item_moderation_log (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_item_id INT UNSIGNED NOT NULL,
    s_source VARCHAR(20) NOT NULL DEFAULT '',
    s_reason VARCHAR(191) NOT NULL DEFAULT '',
    s_field VARCHAR(20) NOT NULL DEFAULT '',
    s_action VARCHAR(20) NOT NULL DEFAULT '',
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX fk_i_item_id (fk_i_item_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Failed sign-in and password-reset attempts, counted per source address and
-- per submitted account name inside a rolling window. Append-only, and pruned
-- by the daily cron down to the retention window.
CREATE TABLE /*TABLE_PREFIX*/t_login_attempt (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_context VARCHAR(20) NOT NULL DEFAULT '',
    s_account VARCHAR(191) NOT NULL DEFAULT '',
    s_ip VARCHAR(45) NOT NULL DEFAULT '',
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX idx_ip (s_ip, dt_date),
        INDEX idx_account (s_context, s_account(64), dt_date),
        INDEX idx_date (dt_date)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

CREATE TABLE /*TABLE_PREFIX*/t_rate_counter (
    s_bucket VARCHAR(100) NOT NULL,
    i_window INT UNSIGNED NOT NULL,
    i_expires INT UNSIGNED NOT NULL,
    i_count INT UNSIGNED NOT NULL DEFAULT 0,

        PRIMARY KEY (s_bucket, i_window),
        INDEX idx_expires (i_expires)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- REST API keys ('key', 'public') and refresh tokens. The secret is stored as a sha256 hash
-- and looked up by s_token_id, the public half of the token.
CREATE TABLE /*TABLE_PREFIX*/t_api_credential (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    e_kind ENUM('key', 'public', 'refresh') NOT NULL,
    s_token_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    s_secret_hash CHAR(64) NOT NULL,
    s_name VARCHAR(100) NOT NULL DEFAULT '',
    s_scopes VARCHAR(500) NOT NULL,
    fk_i_user_id INT UNSIGNED NULL,
    fk_i_admin_id INT UNSIGNED NULL,
    s_family CHAR(16) NULL,
    i_rate_limit INT UNSIGNED NULL,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    dt_expires DATETIME NULL,
    dt_revoked DATETIME NULL,
    dt_last_used DATETIME NULL,
    s_last_ip VARCHAR(45) NOT NULL DEFAULT '',
    dt_created DATETIME NOT NULL,
    i_auth_stamp INT UNSIGNED NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uk_token_id (s_token_id),
        INDEX idx_user (fk_i_user_id),
        INDEX idx_admin (fk_i_admin_id),
        INDEX idx_family (s_family),
        INDEX idx_kind_expires (e_kind, dt_expires),
        INDEX idx_kind_revoked (e_kind, dt_revoked),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE,
        FOREIGN KEY (fk_i_admin_id) REFERENCES /*TABLE_PREFIX*/t_admin (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Shared key-value store for core and plugins: values by group and key, with an optional
-- expiry (pruned daily) and state. Keys compare byte for byte. No user column: whoever
-- stores personal data here handles its export and erasure.
CREATE TABLE /*TABLE_PREFIX*/t_key_value (
    s_group VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    s_key VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    s_value MEDIUMTEXT NULL,
    s_state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    dt_created DATETIME NOT NULL,
    dt_updated DATETIME NULL,
    dt_expires DATETIME NULL,

        PRIMARY KEY (s_group, s_key),
        INDEX idx_expires (dt_expires)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Credit balance per user. The ledger below is the source of truth. This row is a
-- cache that keeps a balance read off a SUM(), and is the row a debit locks.
CREATE TABLE /*TABLE_PREFIX*/t_billing_wallet (
    fk_i_user_id INT UNSIGNED NOT NULL,
    i_balance BIGINT NOT NULL DEFAULT 0,
    dt_mod_date DATETIME NOT NULL,

        PRIMARY KEY (fk_i_user_id),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Append-only credit ledger. Never updated, never deleted -- a refund is a new
-- negative row. Deliberately carries no foreign key to t_user: the audit trail has
-- to outlive the account it describes, and a cascade would erase the accounting
-- history of every deleted user.
--
-- s_idempotency_key is UNIQUE because gateways retry webhooks. A replayed callback
-- must insert nothing rather than credit twice, and the constraint makes the double
-- credit unrepresentable instead of merely unlikely.
CREATE TABLE /*TABLE_PREFIX*/t_billing_ledger (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_user_id INT UNSIGNED NOT NULL,
    i_amount BIGINT NOT NULL,
    i_balance_after BIGINT NOT NULL,
    s_reason VARCHAR(32) NOT NULL DEFAULT '',
    s_ref_type VARCHAR(32) NULL,
    i_ref_id INT UNSIGNED NULL,
    s_idempotency_key VARCHAR(191) NULL,
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uq_idempotency (s_idempotency_key),
        INDEX idx_user_date (fk_i_user_id, dt_date),
        INDEX idx_ref (s_ref_type, i_ref_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Payment intents. Core records them and fulfils them, while a gateway plugin drives
-- the status transitions. i_amount is in micros (value x 1000000), like t_item.i_price
-- -- money is never stored as a float. No foreign key to t_user, for the same reason
-- as the ledger.
CREATE TABLE /*TABLE_PREFIX*/t_billing_order (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_user_id INT UNSIGNED NOT NULL,
    s_gateway VARCHAR(64) NOT NULL DEFAULT '',
    s_external_ref VARCHAR(191) NULL,
    i_amount BIGINT NOT NULL DEFAULT 0,
    s_currency CHAR(3) NOT NULL DEFAULT '',
    i_credits INT UNSIGNED NOT NULL DEFAULT 0,
    s_status VARCHAR(16) NOT NULL DEFAULT 'pending',
    s_meta TEXT NULL,
    dt_date DATETIME NOT NULL,
    dt_paid_date DATETIME NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uq_gateway_ref (s_gateway, s_external_ref),
        INDEX idx_user_status (fk_i_user_id, s_status),
        INDEX idx_date (dt_date),
        INDEX idx_status_date (s_status, dt_date)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- What a goods order holds: item lines, then its shipping, tax, discount and fee lines.
-- Amounts in micros, like the order. No foreign keys: a sale outlives the listing and the
-- account, as t_billing_order does.
CREATE TABLE /*TABLE_PREFIX*/t_billing_order_line (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_order_id INT UNSIGNED NOT NULL,
    s_kind VARCHAR(16) NOT NULL DEFAULT 'item',
    fk_i_item_id INT UNSIGNED NULL,
    fk_i_variant_id INT UNSIGNED NULL,
    s_title VARCHAR(200) NOT NULL,
    s_options TEXT NULL,
    s_sku VARCHAR(64) NULL,
    i_qty INT UNSIGNED NOT NULL DEFAULT 1,
    i_unit BIGINT NOT NULL DEFAULT 0,
    i_amount BIGINT NOT NULL DEFAULT 0,
    s_meta TEXT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX idx_order (fk_i_order_id),
        INDEX idx_item (fk_i_item_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Numbered invoices and credit notes. s_data freezes what the document says, so it never
-- changes after issue: rows are only inserted. No foreign key, like the orders: the legal
-- record outlives the order and the account.
CREATE TABLE /*TABLE_PREFIX*/t_billing_document (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    s_number VARCHAR(40) NOT NULL,
    dt_date DATETIME NOT NULL,
    fk_i_order_id INT UNSIGNED NOT NULL,
    i_total BIGINT NOT NULL,
    s_currency CHAR(3) NOT NULL,
    s_data MEDIUMTEXT NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uq_type_number (s_type, s_number),
        INDEX idx_date (dt_date),
        INDEX idx_order (fk_i_order_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- What a user is entitled to: a quantity, a duration, or both, per feature. Cascades
-- with the user, unlike the ledger and orders above -- an entitlement without an
-- account means nothing. One row per (user, feature): the unique key is what lets
-- Entitlements::grant() merge atomically via INSERT ... ON DUPLICATE KEY UPDATE
-- instead of a read-then-write that two concurrent purchases could race.
CREATE TABLE /*TABLE_PREFIX*/t_user_entitlement (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_user_id INT UNSIGNED NOT NULL,
    s_feature VARCHAR(64) NOT NULL DEFAULT '',
    i_quantity INT NULL,
    dt_expiration DATETIME NULL,
    s_source VARCHAR(32) NOT NULL DEFAULT 'purchase',
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uq_user_feature (fk_i_user_id, s_feature),
        INDEX idx_expiration (dt_expiration),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Which roles a user holds, asked for or was refused. A plugin registers the role ids.
CREATE TABLE /*TABLE_PREFIX*/t_user_role (
    fk_i_user_id INT UNSIGNED NOT NULL,
    s_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    s_state VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'held',
    dt_date DATETIME NOT NULL,
    s_note VARCHAR(500) NULL,

        PRIMARY KEY (fk_i_user_id, s_role),
        INDEX idx_state_role (s_state, s_role, fk_i_user_id),
        INDEX idx_request_date (s_state, dt_date, fk_i_user_id, s_role),
        INDEX idx_role_request_date (s_state, s_role, dt_date, fk_i_user_id),
        FOREIGN KEY (fk_i_user_id) REFERENCES /*TABLE_PREFIX*/t_user (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- The price list an admin sells credits from. A row here is edited and removed by an
-- admin, not appended to like the ledger, so it carries no history requirement.
CREATE TABLE /*TABLE_PREFIX*/t_billing_package (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    s_name VARCHAR(120) NOT NULL DEFAULT '',
    i_amount BIGINT NOT NULL DEFAULT 0,
    s_currency CHAR(3) NOT NULL DEFAULT '',
    i_credits INT UNSIGNED NOT NULL DEFAULT 0,
    i_position INT UNSIGNED NOT NULL DEFAULT 0,
    b_enabled TINYINT(1) NOT NULL DEFAULT 1,
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        INDEX idx_enabled_position (b_enabled, i_position)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- One row per (item, upgrade): bump, highlight, urgent, and whatever a site registers
-- later, all behind a single registry id instead of a column each. Not a JSON column
-- on t_item -- the expiry sweep needs an indexed dt_expiration, and two upgrades bought
-- on one listing at once would be a read-modify-write race on a shared blob. The unique
-- key is the point: buying the same upgrade twice extends the row rather than growing a
-- second one. Cascades with the item -- an upgrade on a deleted listing means nothing.
CREATE TABLE /*TABLE_PREFIX*/t_item_upgrade (
    pk_i_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    fk_i_item_id INT UNSIGNED NOT NULL,
    s_upgrade VARCHAR(64) NOT NULL DEFAULT '',
    dt_expiration DATETIME NULL,
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (pk_i_id),
        UNIQUE KEY uq_item_upgrade (fk_i_item_id, s_upgrade),
        INDEX idx_expiration (dt_expiration),
        FOREIGN KEY (fk_i_item_id) REFERENCES /*TABLE_PREFIX*/t_item (pk_i_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';

-- Old slugs of categories, regions and cities, so links to a renamed one still redirect.
-- A category slug has its locale, a location slug an empty one. No foreign key: fk_i_id
-- points into t_category, t_region or t_city by e_type, so a delete removes its rows itself.
CREATE TABLE /*TABLE_PREFIX*/t_slug_history (
    e_type ENUM('CATEGORY', 'REGION', 'CITY') NOT NULL,
    fk_i_id INT UNSIGNED NOT NULL,
    fk_c_locale_code CHAR(5) NOT NULL DEFAULT '',
    s_slug VARCHAR(191) NOT NULL,
    dt_date DATETIME NOT NULL,

        PRIMARY KEY (e_type, s_slug, fk_c_locale_code),
        INDEX idx_owner (e_type, fk_i_id)
) ENGINE=InnoDB DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci';
