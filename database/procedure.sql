-- Pasar Kampus stored functions (PostgreSQL).
-- Every lifecycle write goes through these functions; direct SQL is for migration
-- and seed only. All mutations lock the relevant row with FOR UPDATE.

-- Purchase: auto-cancel pending transactions that have exceeded 7 days since created_at.
-- The transaction-local GUC stops the sweep triggers from re-running this UPDATE.
DROP FUNCTION IF EXISTS cancel_expired_purchases();
CREATE OR REPLACE FUNCTION cancel_expired_purchases()
RETURNS INT
LANGUAGE plpgsql
AS $$
DECLARE
    v_cancelled_count INT;
BEGIN
    IF COALESCE(current_setting('pasar_kampus.sweeping', true), '') = 'on' THEN
        RETURN 0;
    END IF;

    PERFORM set_config('pasar_kampus.sweeping', 'on', true);

    UPDATE purchase pu
    SET cancelled_at = CURRENT_TIMESTAMP,
        cancelled_by = 'system',
        cancel_reason = 'Melewati batas waktu maksimal transaksi 7 hari',
        updated_at = CURRENT_TIMESTAMP
    WHERE pu.cancelled_at IS NULL
      AND pu.created_at IS NOT NULL
      AND CURRENT_TIMESTAMP > pu.created_at + INTERVAL '7 days'
      AND NOT EXISTS (
          SELECT 1
          FROM invoice i
          WHERE i.purchase_id = pu.purchase_id
      );

    GET DIAGNOSTICS v_cancelled_count = ROW_COUNT;

    PERFORM set_config('pasar_kampus.sweeping', 'off', true);

    RETURN v_cancelled_count;
END;
$$;

-- Offer: buyer places or replaces an offer on an available product.
DROP FUNCTION IF EXISTS place_offer(integer, integer, numeric);
CREATE OR REPLACE FUNCTION place_offer(p_product_id INT, p_user_id INT, p_price NUMERIC)
RETURNS INT
LANGUAGE plpgsql
AS $$
DECLARE
    v_price NUMERIC(19, 0);
    v_seller INT;
    v_status VARCHAR(255);
    v_offer_id INT;
BEGIN
    SELECT price, user_id, status INTO v_price, v_seller, v_status
    FROM products
    WHERE product_id = p_product_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Produk % tidak ditemukan', p_product_id;
    END IF;

    IF v_status <> 'Tersedia' THEN
        RAISE EXCEPTION 'Produk tidak tersedia (%)', v_status;
    END IF;

    IF v_seller = p_user_id THEN
        RAISE EXCEPTION 'Penjual tidak dapat menawar produk sendiri';
    END IF;

    PERFORM cancel_expired_purchases();

    IF EXISTS (
        SELECT 1 FROM purchase
        WHERE product_id = p_product_id AND cancelled_at IS NULL
    ) THEN
        RAISE EXCEPTION 'Produk sudah memiliki purchase aktif';
    END IF;

    IF p_price < v_price * 0.5 OR p_price >= v_price THEN
        RAISE EXCEPTION 'Harga tawar harus >= 50%% dan < harga produk (%)', v_price;
    END IF;

    IF EXISTS (
        SELECT 1 FROM offer
        WHERE product_id = p_product_id
          AND user_id = p_user_id
          AND status = 'OPEN'
    ) THEN
        RAISE EXCEPTION 'Offer masih OPEN; tidak dapat mengajukan offer baru';
    END IF;

    INSERT INTO offer (product_id, user_id, bargain_price, stage, status)
    VALUES (p_product_id, p_user_id, p_price, 1, 'OPEN')
    ON CONFLICT (product_id, user_id) DO UPDATE
        SET bargain_price = EXCLUDED.bargain_price,
            stage = 1,
            status = 'OPEN',
            updated_at = CURRENT_TIMESTAMP
    RETURNING offer_id INTO v_offer_id;

    RETURN v_offer_id;
END;
$$;

-- Offer: seller counters a stage-1 offer. Stage 2 locks the price for that buyer.
DROP FUNCTION IF EXISTS counter_offer(integer, integer, numeric);
CREATE OR REPLACE FUNCTION counter_offer(p_offer_id INT, p_actor_id INT, p_price NUMERIC)
RETURNS VOID
LANGUAGE plpgsql
AS $$
DECLARE
    v_offer offer%ROWTYPE;
    v_seller INT;
    v_product_price NUMERIC(19, 0);
    v_product_status VARCHAR(255);
BEGIN
    SELECT * INTO v_offer
    FROM offer
    WHERE offer_id = p_offer_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Offer % tidak ditemukan', p_offer_id;
    END IF;

    IF v_offer.status <> 'OPEN' THEN
        RAISE EXCEPTION 'Offer % sudah CLOSED', p_offer_id;
    END IF;

    IF v_offer.stage <> 1 THEN
        RAISE EXCEPTION 'Offer % sudah pada stage 2', p_offer_id;
    END IF;

    SELECT user_id, status INTO v_seller, v_product_status
    FROM products
    WHERE product_id = v_offer.product_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Produk % tidak ditemukan', v_offer.product_id;
    END IF;

    IF v_product_status <> 'Tersedia' THEN
        RAISE EXCEPTION 'Produk tidak tersedia (%)', v_product_status;
    END IF;

    IF p_actor_id <> v_seller THEN
        RAISE EXCEPTION 'Hanya penjual yang dapat mengajukan tawar banding';
    END IF;

    SELECT price INTO v_product_price
    FROM products
    WHERE product_id = v_offer.product_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Produk % tidak ditemukan', v_offer.product_id;
    END IF;

    IF p_price <= v_offer.bargain_price OR p_price > v_product_price THEN
        RAISE EXCEPTION 'Harga banding harus > % dan <= %', v_offer.bargain_price, v_product_price;
    END IF;

    UPDATE offer
    SET bargain_price = p_price,
        stage = 2,
        updated_at = CURRENT_TIMESTAMP
    WHERE offer_id = p_offer_id;
END;
$$;

-- Offer: the other party accepts. Creates the purchase at the locked price and
-- closes every open offer for that product.
DROP FUNCTION IF EXISTS accept_offer(integer, integer);
CREATE OR REPLACE FUNCTION accept_offer(p_offer_id INT, p_actor_id INT)
RETURNS INT
LANGUAGE plpgsql
AS $$
DECLARE
    v_offer offer%ROWTYPE;
    v_seller INT;
    v_product_status VARCHAR(255);
    v_purchase_id INT;
BEGIN
    SELECT * INTO v_offer
    FROM offer
    WHERE offer_id = p_offer_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Offer % tidak ditemukan', p_offer_id;
    END IF;

    IF v_offer.status <> 'OPEN' THEN
        RAISE EXCEPTION 'Offer % sudah CLOSED', p_offer_id;
    END IF;

    SELECT user_id, status INTO v_seller, v_product_status
    FROM products
    WHERE product_id = v_offer.product_id;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Produk % tidak ditemukan', v_offer.product_id;
    END IF;

    IF v_product_status <> 'Tersedia' THEN
        RAISE EXCEPTION 'Produk tidak tersedia (%)', v_product_status;
    END IF;

    IF v_offer.stage = 1 THEN
        IF p_actor_id <> v_seller THEN
            RAISE EXCEPTION 'Hanya penjual yang dapat menerima offer stage 1';
        END IF;
    ELSIF v_offer.stage = 2 THEN
        IF p_actor_id <> v_offer.user_id THEN
            RAISE EXCEPTION 'Hanya pembeli yang dapat menerima tawaran banding';
        END IF;
    END IF;

    PERFORM 1
    FROM products
    WHERE product_id = v_offer.product_id
    FOR UPDATE;

    PERFORM cancel_expired_purchases();

    IF EXISTS (
        SELECT 1 FROM purchase
        WHERE product_id = v_offer.product_id AND cancelled_at IS NULL
    ) THEN
        RAISE EXCEPTION 'Produk sudah memiliki purchase aktif';
    END IF;

    INSERT INTO purchase (user_id, product_id, amount)
    VALUES (v_offer.user_id, v_offer.product_id, v_offer.bargain_price)
    RETURNING purchase_id INTO v_purchase_id;

    UPDATE offer
    SET status = 'CLOSED',
        updated_at = CURRENT_TIMESTAMP
    WHERE product_id = v_offer.product_id
      AND status = 'OPEN';

    RETURN v_purchase_id;
END;
$$;

-- Purchase: direct buy at products.price. Closes every open offer.
DROP FUNCTION IF EXISTS create_purchase(integer, integer);
CREATE OR REPLACE FUNCTION create_purchase(p_product_id INT, p_user_id INT)
RETURNS INT
LANGUAGE plpgsql
AS $$
DECLARE
    v_product products%ROWTYPE;
    v_purchase_id INT;
BEGIN
    SELECT * INTO v_product
    FROM products
    WHERE product_id = p_product_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Produk % tidak ditemukan', p_product_id;
    END IF;

    IF v_product.status <> 'Tersedia' THEN
        RAISE EXCEPTION 'Produk tidak tersedia (%)', v_product.status;
    END IF;

    IF v_product.user_id = p_user_id THEN
        RAISE EXCEPTION 'Penjual tidak dapat membeli produk sendiri';
    END IF;

    PERFORM cancel_expired_purchases();

    IF EXISTS (
        SELECT 1 FROM purchase
        WHERE product_id = p_product_id AND cancelled_at IS NULL
    ) THEN
        RAISE EXCEPTION 'Produk sudah memiliki purchase aktif';
    END IF;

    IF EXISTS (
        SELECT 1 FROM offer
        WHERE product_id = p_product_id
          AND user_id = p_user_id
          AND stage = 2
          AND status = 'OPEN'
    ) THEN
        RAISE EXCEPTION 'Gunakan terima tawaran penjual untuk offer stage 2';
    END IF;

    INSERT INTO purchase (user_id, product_id, amount)
    VALUES (p_user_id, p_product_id, v_product.price)
    RETURNING purchase_id INTO v_purchase_id;

    UPDATE offer
    SET status = 'CLOSED',
        updated_at = CURRENT_TIMESTAMP
    WHERE product_id = p_product_id
      AND status = 'OPEN';

    RETURN v_purchase_id;
END;
$$;

-- Purchase: seller fills the meeting point; product derives as Pickup.
DROP FUNCTION IF EXISTS set_meeting_point(integer, integer, numeric, numeric);
CREATE OR REPLACE FUNCTION set_meeting_point(p_purchase_id INT, p_actor_id INT, p_lat NUMERIC, p_lng NUMERIC)
RETURNS VOID
LANGUAGE plpgsql
AS $$
DECLARE
    v_purchase purchase%ROWTYPE;
    v_seller INT;
BEGIN
    SELECT * INTO v_purchase
    FROM purchase
    WHERE purchase_id = p_purchase_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Purchase % tidak ditemukan', p_purchase_id;
    END IF;

    IF v_purchase.cancelled_at IS NOT NULL THEN
        RAISE EXCEPTION 'Purchase % sudah dibatalkan', p_purchase_id;
    END IF;

    IF EXISTS (
        SELECT 1 FROM invoice WHERE purchase_id = p_purchase_id
    ) THEN
        RAISE EXCEPTION 'Purchase % sudah selesai', p_purchase_id;
    END IF;

    IF v_purchase.created_at IS NOT NULL
       AND CURRENT_TIMESTAMP > v_purchase.created_at + INTERVAL '7 days'
    THEN
        RAISE EXCEPTION 'Purchase % sudah melewati batas waktu maksimal transaksi 7 hari', p_purchase_id;
    END IF;

    SELECT user_id INTO v_seller
    FROM products
    WHERE product_id = v_purchase.product_id;

    IF p_actor_id <> v_seller THEN
        RAISE EXCEPTION 'Hanya penjual yang dapat mengisi titik temu';
    END IF;

    IF p_lat IS NULL OR p_lng IS NULL THEN
        RAISE EXCEPTION 'Koordinat tidak boleh NULL';
    END IF;

    IF p_lat < -90 OR p_lat > 90 OR p_lng < -180 OR p_lng > 180 THEN
        RAISE EXCEPTION 'Koordinat di luar rentang';
    END IF;

    UPDATE purchase
    SET meeting_lat = p_lat,
        meeting_lng = p_lng,
        updated_at = CURRENT_TIMESTAMP
    WHERE purchase_id = p_purchase_id;
END;
$$;

-- Complete the order: the invoice row is what makes the purchase Done.
DROP FUNCTION IF EXISTS create_invoice(integer, integer, integer, numeric, numeric, varchar);
DROP FUNCTION IF EXISTS complete_purchase(integer, integer);
CREATE OR REPLACE FUNCTION complete_purchase(
    p_purchase_id INT,
    p_actor_id INT
)
RETURNS INT
LANGUAGE plpgsql
AS $$
DECLARE
    v_purchase purchase%ROWTYPE;
    v_seller INT;
    v_invoice_id INT;
BEGIN
    SELECT * INTO v_purchase
    FROM purchase
    WHERE purchase_id = p_purchase_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Purchase % tidak ditemukan', p_purchase_id;
    END IF;

    IF v_purchase.cancelled_at IS NOT NULL THEN
        RAISE EXCEPTION 'Purchase % sudah dibatalkan', p_purchase_id;
    END IF;

    IF EXISTS (
        SELECT 1 FROM invoice WHERE purchase_id = p_purchase_id
    ) THEN
        RAISE EXCEPTION 'Purchase % sudah selesai', p_purchase_id;
    END IF;

    IF v_purchase.meeting_lat IS NULL OR v_purchase.meeting_lng IS NULL THEN
        RAISE EXCEPTION 'Titik temu belum diisi';
    END IF;

    SELECT user_id INTO v_seller
    FROM products
    WHERE product_id = v_purchase.product_id;

    IF p_actor_id <> v_seller THEN
        RAISE EXCEPTION 'Hanya penjual yang dapat menyelesaikan pesanan';
    END IF;

    INSERT INTO invoice (purchase_id)
    VALUES (p_purchase_id)
    RETURNING invoice_id INTO v_invoice_id;

    RETURN v_invoice_id;
END;
$$;

-- Purchase: soft cancel. The row stays as history; product returns to Belum Terjual.
DROP FUNCTION IF EXISTS cancel_purchase(integer, integer, varchar);
CREATE OR REPLACE FUNCTION cancel_purchase(p_purchase_id INT, p_actor_id INT, p_reason VARCHAR)
RETURNS VOID
LANGUAGE plpgsql
AS $$
DECLARE
    v_purchase purchase%ROWTYPE;
    v_seller INT;
    v_role VARCHAR(10);
BEGIN
    SELECT * INTO v_purchase
    FROM purchase
    WHERE purchase_id = p_purchase_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Purchase % tidak ditemukan', p_purchase_id;
    END IF;

    IF v_purchase.cancelled_at IS NOT NULL THEN
        RAISE EXCEPTION 'Purchase % sudah dibatalkan', p_purchase_id;
    END IF;

    IF EXISTS (
        SELECT 1 FROM invoice WHERE purchase_id = p_purchase_id
    ) THEN
        RAISE EXCEPTION 'Purchase % sudah selesai', p_purchase_id;
    END IF;

    SELECT user_id INTO v_seller
    FROM products
    WHERE product_id = v_purchase.product_id;

    IF p_actor_id = v_purchase.user_id THEN
        v_role := 'buyer';
    ELSIF p_actor_id = v_seller THEN
        v_role := 'seller';
    ELSE
        RAISE EXCEPTION 'Hanya pembeli atau penjual yang dapat membatalkan';
    END IF;

    IF v_role = 'buyer' AND v_purchase.meeting_lat IS NOT NULL THEN
        RAISE EXCEPTION 'Pembeli tidak dapat membatalkan setelah titik temu diisi';
    END IF;

    UPDATE purchase
    SET cancelled_at = CURRENT_TIMESTAMP,
        cancelled_by = v_role,
        cancel_reason = p_reason,
        updated_at = CURRENT_TIMESTAMP
    WHERE purchase_id = p_purchase_id;
END;
$$;

-- Profile: first identity conflict for a phone/NIM pair, or NULL when both are
-- free. p_profile_id is the row being updated; 0 means a new profile.
DROP FUNCTION IF EXISTS profile_identity_conflict(integer, text, text);
CREATE OR REPLACE FUNCTION profile_identity_conflict(
    p_profile_id integer,
    p_phone text,
    p_student_number text
) RETURNS text
LANGUAGE sql STABLE
AS $$
    SELECT CASE
        WHEN EXISTS (
            SELECT 1 FROM user_profiles
            WHERE phone = p_phone AND profile_id <> p_profile_id
        ) THEN 'Nomor telepon sudah digunakan pengguna lain.'
        WHEN EXISTS (
            SELECT 1 FROM user_profiles
            WHERE student_number = p_student_number AND profile_id <> p_profile_id
        ) THEN 'NIM sudah digunakan pengguna lain.'
    END;
$$;

-- Trigger function: auto-cancel a pending purchase row when inserted or updated
-- after exceeding 7 days from created_at without a completion record.
DROP TRIGGER IF EXISTS trg_purchase_timeout_before_row ON purchase;
DROP FUNCTION IF EXISTS trg_purchase_check_timeout();
CREATE OR REPLACE FUNCTION trg_purchase_check_timeout()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    IF NEW.cancelled_at IS NULL
       AND NEW.created_at IS NOT NULL
       AND CURRENT_TIMESTAMP > NEW.created_at + INTERVAL '7 days'
       AND (
           TG_OP = 'INSERT'
           OR NOT EXISTS (
               SELECT 1
               FROM invoice i
               WHERE i.purchase_id = NEW.purchase_id
           )
       )
    THEN
        IF TG_OP = 'UPDATE' THEN
            NEW.meeting_lat := OLD.meeting_lat;
            NEW.meeting_lng := OLD.meeting_lng;
        END IF;
        NEW.cancelled_at := CURRENT_TIMESTAMP;
        NEW.cancelled_by := 'system';
        NEW.cancel_reason := 'Melewati batas waktu maksimal transaksi 7 hari';
        NEW.updated_at := CURRENT_TIMESTAMP;
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_purchase_timeout_before_row
    BEFORE INSERT OR UPDATE ON purchase
    FOR EACH ROW
    EXECUTE FUNCTION trg_purchase_check_timeout();

-- Trigger function: sweep any other overdue pending purchases on purchase DML.
-- cancel_expired_purchases() guards itself with a transaction-local GUC, so the
-- sweep's own UPDATE cannot re-enter.
DROP TRIGGER IF EXISTS trg_purchase_timeout_before_stmt ON purchase;
DROP TRIGGER IF EXISTS trg_purchase_timeout_after_stmt ON purchase;
DROP FUNCTION IF EXISTS trg_purchase_sweep_expired();
CREATE OR REPLACE FUNCTION trg_purchase_sweep_expired()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
BEGIN
    PERFORM cancel_expired_purchases();

    RETURN NULL;
END;
$$;

CREATE TRIGGER trg_purchase_timeout_before_stmt
    BEFORE INSERT ON purchase
    FOR EACH STATEMENT
    EXECUTE FUNCTION trg_purchase_sweep_expired();

CREATE TRIGGER trg_purchase_timeout_after_stmt
    AFTER UPDATE ON purchase
    FOR EACH STATEMENT
    EXECUTE FUNCTION trg_purchase_sweep_expired();

-- Trigger function: reject completing a cancelled or expired purchase.
DROP TRIGGER IF EXISTS trg_invoice_reject_expired_purchase ON invoice;
DROP FUNCTION IF EXISTS trg_invoice_check_purchase_timeout();
CREATE OR REPLACE FUNCTION trg_invoice_check_purchase_timeout()
RETURNS TRIGGER
LANGUAGE plpgsql
AS $$
DECLARE
    v_purchase purchase%ROWTYPE;
BEGIN
    SELECT * INTO v_purchase
    FROM purchase
    WHERE purchase_id = NEW.purchase_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Purchase % tidak ditemukan', NEW.purchase_id;
    END IF;

    IF v_purchase.cancelled_at IS NOT NULL THEN
        RAISE EXCEPTION 'Purchase % sudah dibatalkan', NEW.purchase_id;
    END IF;

    IF v_purchase.created_at IS NOT NULL
       AND CURRENT_TIMESTAMP > v_purchase.created_at + INTERVAL '7 days'
    THEN
        RAISE EXCEPTION 'Purchase % sudah melewati batas waktu maksimal transaksi 7 hari', NEW.purchase_id;
    END IF;

    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_invoice_reject_expired_purchase
    BEFORE INSERT ON invoice
    FOR EACH ROW
    EXECUTE FUNCTION trg_invoice_check_purchase_timeout();

-- Read model: category ids from the user's newest profile, as a JSON array.
DROP FUNCTION IF EXISTS user_preferred_category_ids(integer);
CREATE OR REPLACE FUNCTION user_preferred_category_ids(p_user_id integer)
RETURNS jsonb
LANGUAGE sql STABLE
AS $$
    SELECT COALESCE(jsonb_agg(up.category_id ORDER BY up.category_id), '[]'::jsonb)
    FROM user_preferences up
    WHERE up.profile_id = (
        SELECT profile_id
        FROM user_profiles
        WHERE user_id = p_user_id
        ORDER BY profile_id DESC
        LIMIT 1
    );
$$;

-- Read model: the single source of catalog filtering. NULL or empty values
-- disable the matching filter.
DROP FUNCTION IF EXISTS catalog_matching_ids(text, jsonb, text, numeric, numeric, integer, integer, integer);
CREATE OR REPLACE FUNCTION catalog_matching_ids(
    p_search text DEFAULT NULL,
    p_categories jsonb DEFAULT NULL,
    p_campus text DEFAULT NULL,
    p_min_price numeric DEFAULT NULL,
    p_max_price numeric DEFAULT NULL,
    p_condition integer DEFAULT NULL,
    p_exclude_user_id integer DEFAULT NULL,
    p_exclude_id integer DEFAULT NULL
) RETURNS SETOF integer
LANGUAGE sql STABLE
AS $$
    SELECT d.id
    FROM v_product_display d
    JOIN users u ON u.user_id = d.user_id
    WHERE u.account_status = 'Aktif'
      AND d.listing_status = 'Tersedia'
      AND d.lifecycle <> 'Done'
      AND (p_search IS NULL OR TRIM(p_search) = ''
           OR d.title ILIKE '%' || TRIM(p_search) || '%'
           OR COALESCE(d.description, '') ILIKE '%' || TRIM(p_search) || '%'
           OR COALESCE(d.profile_campus, '') ILIKE '%' || TRIM(p_search) || '%')
      AND (p_categories IS NULL
           OR jsonb_typeof(p_categories) <> 'array'
           OR jsonb_array_length(p_categories) = 0
           OR d.category IN (SELECT jsonb_array_elements_text(p_categories)))
      AND (p_campus IS NULL OR TRIM(p_campus) = ''
           OR COALESCE(d.profile_campus, '') = TRIM(p_campus))
      AND (p_min_price IS NULL OR d.price >= p_min_price)
      AND (p_max_price IS NULL OR d.price <= p_max_price)
      AND (p_condition IS NULL OR p_condition < 1 OR p_condition > 4
           OR d.condition = p_condition)
      AND (p_exclude_user_id IS NULL OR p_exclude_user_id <= 0
           OR d.user_id <> p_exclude_user_id)
      AND (p_exclude_id IS NULL OR p_exclude_id <= 0 OR d.id <> p_exclude_id);
$$;

DROP FUNCTION IF EXISTS count_catalog_products(text, jsonb, text, numeric, numeric, integer, integer, integer);
CREATE OR REPLACE FUNCTION count_catalog_products(
    p_search text DEFAULT NULL,
    p_categories jsonb DEFAULT NULL,
    p_campus text DEFAULT NULL,
    p_min_price numeric DEFAULT NULL,
    p_max_price numeric DEFAULT NULL,
    p_condition integer DEFAULT NULL,
    p_exclude_user_id integer DEFAULT NULL,
    p_exclude_id integer DEFAULT NULL
) RETURNS bigint
LANGUAGE sql STABLE
AS $$
    SELECT COUNT(*)
    FROM catalog_matching_ids(
        p_search, p_categories, p_campus, p_min_price, p_max_price,
        p_condition, p_exclude_user_id, p_exclude_id);
$$;

-- Catalog page rows. Output columns are the components/common/card.php contract.
DROP FUNCTION IF EXISTS search_catalog(text, jsonb, text, numeric, numeric, integer, text, text, integer, integer, jsonb, integer, integer);
CREATE OR REPLACE FUNCTION search_catalog(
    p_search text DEFAULT NULL,
    p_categories jsonb DEFAULT NULL,
    p_campus text DEFAULT NULL,
    p_min_price numeric DEFAULT NULL,
    p_max_price numeric DEFAULT NULL,
    p_condition integer DEFAULT NULL,
    p_sort text DEFAULT 'recommended',
    p_seed text DEFAULT NULL,
    p_exclude_user_id integer DEFAULT NULL,
    p_exclude_id integer DEFAULT NULL,
    p_prefer_category_ids jsonb DEFAULT NULL,
    p_limit integer DEFAULT NULL,
    p_offset integer DEFAULT 0
) RETURNS TABLE (
    id integer,
    title text,
    short_desc text,
    category text,
    location text,
    "condition" text,
    original_price numeric,
    price numeric,
    image text,
    lifecycle text,
    lifecycle_label text
)
LANGUAGE sql STABLE
AS $$
    SELECT
        d.id,
        d.title,
        d.short_description,
        d.category,
        d.location,
        d.condition_label,
        d.original_price,
        d.price,
        d.image,
        d.lifecycle,
        d.lifecycle_label
    FROM v_product_display d
    JOIN catalog_matching_ids(
        p_search, p_categories, p_campus, p_min_price, p_max_price,
        p_condition, p_exclude_user_id, p_exclude_id
    ) AS ids(id) ON ids.id = d.id
    ORDER BY
        CASE WHEN p_sort = 'recommended'
             THEN (d.category_id IN (
                 SELECT (jsonb_array_elements_text(p_prefer_category_ids))::integer
             ))::integer
        END DESC NULLS LAST,
        CASE WHEN p_sort = 'price_asc' THEN d.price END ASC NULLS LAST,
        CASE WHEN p_sort = 'price_desc' THEN d.price END DESC NULLS LAST,
        CASE WHEN p_sort = 'recommended'
                  AND NULLIF(TRIM(COALESCE(p_seed, '')), '') IS NOT NULL
             THEN MD5(d.id::text || p_seed)
        END ASC NULLS LAST,
        d.id DESC
    LIMIT COALESCE(NULLIF(p_limit, 0), 2147483647)
    OFFSET GREATEST(COALESCE(p_offset, 0), 0);
$$;

-- Read model: the single source of seller listing filtering. p_status uses the
-- seller-facing labels.
DROP FUNCTION IF EXISTS owner_matching_ids(integer, text, jsonb, text);
CREATE OR REPLACE FUNCTION owner_matching_ids(
    p_user_id integer,
    p_search text DEFAULT NULL,
    p_categories jsonb DEFAULT NULL,
    p_status text DEFAULT NULL
) RETURNS SETOF integer
LANGUAGE sql STABLE
AS $$
    SELECT o.id
    FROM v_owner_products o
    WHERE o.user_id = p_user_id
      AND (p_search IS NULL OR TRIM(p_search) = ''
           OR o.title ILIKE '%' || TRIM(p_search) || '%'
           OR COALESCE(o.description, '') ILIKE '%' || TRIM(p_search) || '%')
      AND (p_categories IS NULL
           OR jsonb_typeof(p_categories) <> 'array'
           OR jsonb_array_length(p_categories) = 0
           OR o.category IN (SELECT jsonb_array_elements_text(p_categories)))
      AND (p_status IS NULL OR TRIM(p_status) = ''
           OR (p_status = 'Dijual' AND o.lifecycle = 'Belum Terjual')
           OR (p_status = 'Pemesanan' AND o.lifecycle = 'Appointment')
           OR (p_status = 'Pengambilan' AND o.lifecycle = 'Pickup')
           OR (p_status = 'Terjual' AND o.lifecycle = 'Done'));
$$;

DROP FUNCTION IF EXISTS count_owner_products(integer, text, jsonb, text);
CREATE OR REPLACE FUNCTION count_owner_products(
    p_user_id integer,
    p_search text DEFAULT NULL,
    p_categories jsonb DEFAULT NULL,
    p_status text DEFAULT NULL
) RETURNS bigint
LANGUAGE sql STABLE
AS $$
    SELECT COUNT(*)
    FROM owner_matching_ids(p_user_id, p_search, p_categories, p_status);
$$;

-- Seller page rows. Output columns are the components/common/card-long.php props.
DROP FUNCTION IF EXISTS owner_products(integer, text, jsonb, text, integer, integer);
CREATE OR REPLACE FUNCTION owner_products(
    p_user_id integer,
    p_search text DEFAULT NULL,
    p_categories jsonb DEFAULT NULL,
    p_status text DEFAULT NULL,
    p_limit integer DEFAULT NULL,
    p_offset integer DEFAULT 0
) RETURNS TABLE (
    id integer,
    thumbnail text,
    nama text,
    harga numeric,
    kategori text,
    status text,
    purchase_id integer
)
LANGUAGE sql STABLE
AS $$
    SELECT o.id, o.thumbnail, o.title, o.price, o.category, o.status, o.purchase_id
    FROM v_owner_products o
    JOIN owner_matching_ids(p_user_id, p_search, p_categories, p_status) AS ids(id)
      ON ids.id = o.id
    ORDER BY o.id DESC
    LIMIT COALESCE(NULLIF(p_limit, 0), 2147483647)
    OFFSET GREATEST(COALESCE(p_offset, 0), 0);
$$;

-- Offer inbox paging: role is 'seller' or 'buyer'; status is the role-relative
-- state key from v_offer_inbox. Argument order mirrors owner_matching_ids.
DROP FUNCTION IF EXISTS offer_matching_ids(integer, text, text, text, date, date);
CREATE OR REPLACE FUNCTION offer_matching_ids(
    p_user_id integer,
    p_role text,
    p_search text DEFAULT NULL,
    p_status text DEFAULT NULL,
    p_start date DEFAULT NULL,
    p_end date DEFAULT NULL
) RETURNS SETOF integer
LANGUAGE sql STABLE
AS $$
    SELECT i.offer_id
    FROM v_offer_inbox i
    WHERE CASE WHEN p_role = 'seller' THEN i.seller_id ELSE i.buyer_id END = p_user_id
      AND (p_status IS NULL OR TRIM(p_status) = ''
           OR (p_role = 'seller' AND i.seller_state = p_status)
           OR (p_role <> 'seller' AND i.buyer_state = p_status))
      AND (p_search IS NULL OR TRIM(p_search) = ''
           OR i.product_title ILIKE '%' || TRIM(p_search) || '%')
      AND (p_start IS NULL OR i.created_at::date >= p_start)
      AND (p_end IS NULL OR i.created_at::date <= p_end);
$$;

DROP FUNCTION IF EXISTS count_offers(integer, text, text, text, date, date);
CREATE OR REPLACE FUNCTION count_offers(
    p_user_id integer,
    p_role text,
    p_search text DEFAULT NULL,
    p_status text DEFAULT NULL,
    p_start date DEFAULT NULL,
    p_end date DEFAULT NULL
) RETURNS bigint
LANGUAGE sql STABLE
AS $$
    SELECT COUNT(*)
    FROM offer_matching_ids(p_user_id, p_role, p_search, p_status, p_start, p_end);
$$;

DROP FUNCTION IF EXISTS offer_rows(integer, text, text, text, date, date, integer, integer);
CREATE OR REPLACE FUNCTION offer_rows(
    p_user_id integer,
    p_role text,
    p_search text DEFAULT NULL,
    p_status text DEFAULT NULL,
    p_start date DEFAULT NULL,
    p_end date DEFAULT NULL,
    p_limit integer DEFAULT NULL,
    p_offset integer DEFAULT 0
) RETURNS TABLE (
    offer_id integer,
    product_id integer,
    product_title text,
    thumbnail text,
    asking_price numeric,
    offer_price numeric,
    stage smallint,
    status varchar,
    state text,
    buyer_name text,
    buyer_avatar text,
    seller_name text,
    created_at timestamp
)
LANGUAGE sql STABLE
AS $$
    SELECT i.offer_id, i.product_id, i.product_title, i.thumbnail,
           i.asking_price, i.offer_price, i.stage, i.status,
           CASE WHEN p_role = 'seller' THEN i.seller_state ELSE i.buyer_state END,
           i.buyer_name, i.buyer_avatar, i.seller_name, i.created_at
    FROM v_offer_inbox i
    JOIN offer_matching_ids(p_user_id, p_role, p_search, p_status, p_start, p_end) AS ids(offer_id)
      ON ids.offer_id = i.offer_id
    ORDER BY (i.status = 'CLOSED'),
             -- The stage that needs this viewer's answer sorts first: the seller
             -- answers a fresh offer (stage 1), the buyer a counter (stage 2).
             CASE WHEN p_role = 'seller' THEN i.stage ELSE -i.stage END,
             i.created_at DESC, i.offer_id DESC
    LIMIT COALESCE(NULLIF(p_limit, 0), 2147483647)
    OFFSET GREATEST(COALESCE(p_offset, 0), 0);
$$;

-- Detail page state for one viewer: their offer and active purchase on a product.
-- Always returns exactly one row, all-NULL when the viewer has neither.
DROP FUNCTION IF EXISTS product_viewer_state(integer, integer);
CREATE OR REPLACE FUNCTION product_viewer_state(p_product_id integer, p_user_id integer)
RETURNS TABLE (
    offer_id integer,
    offer_stage smallint,
    offer_status varchar,
    offer_price numeric,
    purchase_id integer,
    purchase_amount numeric
)
LANGUAGE sql STABLE
AS $$
    SELECT off.offer_id, off.stage, off.status, off.bargain_price,
           act.purchase_id, act.amount
    FROM (SELECT 1) AS one
    LEFT JOIN LATERAL (
        SELECT offer_id, stage, status, bargain_price FROM offer
        WHERE product_id = p_product_id AND user_id = p_user_id
        LIMIT 1
    ) off ON TRUE
    LEFT JOIN LATERAL (
        SELECT purchase_id, amount FROM purchase
        WHERE product_id = p_product_id AND user_id = p_user_id AND cancelled_at IS NULL
        LIMIT 1
    ) act ON TRUE;
$$;

-- Admin dashboard trend: products posted and invoices completed per period bucket.
-- p_period: 'week' = 7 daily buckets, 'month' = 30 daily, anything else = 12 monthly.
-- p_category_id: NULL or < 1 disables the category filter.
DROP FUNCTION IF EXISTS admin_activity_trend(varchar, integer);
CREATE OR REPLACE FUNCTION admin_activity_trend(p_period VARCHAR, p_category_id INT)
RETURNS TABLE (bucket DATE, posted BIGINT, invoiced BIGINT)
LANGUAGE sql STABLE
AS $$
    WITH params AS (
        SELECT
            (CASE WHEN p_period = 'week' THEN CURRENT_DATE - 6
                  WHEN p_period = 'month' THEN CURRENT_DATE - 29
                  ELSE date_trunc('month', CURRENT_DATE) - INTERVAL '11 months' END)::date AS start_day,
            (CASE WHEN p_period = 'year' THEN INTERVAL '1 month' ELSE INTERVAL '1 day' END) AS step,
            (CASE WHEN p_period = 'year' THEN 'month' ELSE 'day' END) AS unit
    ),
    buckets AS (
        SELECT generate_series(p.start_day::timestamp, CURRENT_DATE::timestamp, p.step)::date AS day
        FROM params p
    ),
    posted AS (
        SELECT date_trunc(p.unit, pr.created_at)::date AS day, COUNT(*)::bigint AS total
        FROM products pr
        CROSS JOIN params p
        WHERE pr.created_at >= p.start_day
          AND (p_category_id IS NULL OR p_category_id < 1 OR pr.category_id = p_category_id)
        GROUP BY 1
    ),
    invoiced AS (
        SELECT date_trunc(p.unit, i.created_at)::date AS day, COUNT(*)::bigint AS total
        FROM invoice i
        JOIN purchase pu ON pu.purchase_id = i.purchase_id
        JOIN products pr ON pr.product_id = pu.product_id
        CROSS JOIN params p
        WHERE i.created_at >= p.start_day
          AND (p_category_id IS NULL OR p_category_id < 1 OR pr.category_id = p_category_id)
        GROUP BY 1
    )
    SELECT b.day, COALESCE(po.total, 0)::bigint, COALESCE(iv.total, 0)::bigint
    FROM buckets b
    LEFT JOIN posted po ON po.day = b.day
    LEFT JOIN invoiced iv ON iv.day = b.day
    ORDER BY b.day;
$$;
