<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            // 1. Add per-zone table deposit column to dining_areas and seed each experience tier.
            DB::unprepared(<<<'SQL'
ALTER TABLE public.dining_areas
    ADD COLUMN IF NOT EXISTS table_deposit_amount NUMERIC(10, 2) NOT NULL DEFAULT 1500.00;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'dining_areas_table_deposit_nonnegative'
          AND conrelid = 'public.dining_areas'::regclass
    ) THEN
        ALTER TABLE public.dining_areas
            ADD CONSTRAINT dining_areas_table_deposit_nonnegative
            CHECK (table_deposit_amount >= 0);
    END IF;
END $$;

UPDATE public.dining_areas SET table_deposit_amount = 1500.00 WHERE name = 'Main Dining Hall';
UPDATE public.dining_areas SET table_deposit_amount = 2500.00 WHERE name = 'Skyline Mezzanine Terrace';
UPDATE public.dining_areas SET table_deposit_amount = 4000.00 WHERE name = 'Wine Cellar';
UPDATE public.dining_areas SET table_deposit_amount = 8500.00 WHERE name = 'The Chef Table Experience';

ALTER TABLE public.reservations
    ALTER COLUMN table_deposit_amount SET DEFAULT 1500.00,
    ALTER COLUMN total_amount SET DEFAULT 1500.00;
SQL);

            // 2. Update vw_dining_area_summary to read the live per-zone table deposit.
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE VIEW public.vw_dining_area_summary
WITH (security_invoker = true) AS
SELECT
    da.id,
    da.name,
    COUNT(dt.id)::INTEGER AS active_tables_count,
    MIN(dt.min_capacity)::INTEGER AS min_capacity,
    MAX(dt.max_capacity)::INTEGER AS max_capacity,
    COALESCE((
        SELECT jsonb_agg(
            jsonb_build_object('min', ranges.min_capacity, 'max', ranges.max_capacity)
            ORDER BY ranges.min_capacity, ranges.max_capacity
        )
        FROM (
            SELECT DISTINCT t.min_capacity, t.max_capacity
            FROM public.dining_tables t
            WHERE t.dining_area_id = da.id
              AND t.status <> 'maintenance'
        ) ranges
    ), '[]'::jsonb) AS capacity_ranges,
    da.table_deposit_amount AS required_table_deposit
FROM public.dining_areas da
LEFT JOIN public.dining_tables dt
    ON dt.dining_area_id = da.id
   AND dt.status <> 'maintenance'
GROUP BY da.id, da.name, da.table_deposit_amount
ORDER BY da.id ASC;
SQL);

            // 3. Update sp_create_reservation to lock and read dining_areas.table_deposit_amount FOR SHARE.
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE PROCEDURE public.sp_create_reservation(
    IN  p_customer_id          INTEGER,
    IN  p_actor_user_id        INTEGER,
    IN  p_attendee_name        VARCHAR(120),
    IN  p_dining_area_id       INTEGER,
    IN  p_reservation_date     DATE,
    IN  p_time_slot            TIME,
    IN  p_guest_count          SMALLINT,
    IN  p_special_requests     TEXT,
    IN  p_preordered_items     JSONB,
    IN  p_expected_total       NUMERIC(10, 2),
    IN  p_reservation_code     VARCHAR(30),
    IN  p_receipt_number       VARCHAR(40),
    IN  p_payment_reference_no VARCHAR(80),
    OUT out_reservation_id     INTEGER,
    OUT out_dining_table_id    INTEGER,
    OUT out_total_amount       NUMERIC(10, 2)
)
LANGUAGE plpgsql
SET search_path = pg_catalog, public
AS $$
DECLARE
    v_now_ph TIMESTAMP;
    v_start TIMESTAMP;
    v_iso_dow INTEGER;
    v_duration SMALLINT;
    v_table_deposit NUMERIC(10, 2);
    v_meal_total NUMERIC(10, 2) := 0.00;
    v_item JSONB;
    v_menu_id INTEGER;
    v_qty INTEGER;
    v_unit_price NUMERIC(10, 2);
    v_dish_name VARCHAR(120);
    v_inv_id INTEGER;
    v_available BIGINT;
    v_req RECORD;
    v_items JSONB := COALESCE(p_preordered_items, '[]'::jsonb);
BEGIN
    -- Record the signed-in customer ID for audit triggers in this transaction.
    PERFORM set_config('app.current_user_id', COALESCE(p_actor_user_id::TEXT, ''), TRUE);
    PERFORM set_config('app.current_staff_id', '', TRUE);

    v_now_ph := NOW() AT TIME ZONE 'Asia/Manila';
    v_start := p_reservation_date + p_time_slot;
    v_iso_dow := EXTRACT(ISODOW FROM p_reservation_date)::INTEGER;

    IF v_start <= v_now_ph THEN
        RAISE EXCEPTION 'That seating time has already passed. Please select an upcoming time slot.'
            USING ERRCODE = 'RSH05';
    END IF;

    IF p_time_slot IN (TIME '11:30:00', TIME '13:00:00') AND v_iso_dow IN (1, 2) THEN
        RAISE EXCEPTION 'The restaurant is closed for this seating.'
            USING ERRCODE = 'RSH05';
    END IF;

    -- Lock the chosen dining area row FOR SHARE and read its official table deposit.
    SELECT da.table_deposit_amount
    INTO v_table_deposit
    FROM public.dining_areas da
    WHERE da.id = p_dining_area_id
    FOR SHARE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Selected dining area does not exist.'
            USING ERRCODE = 'RSH07';
    END IF;

    -- Serialize concurrent booking submissions for the same user.
    PERFORM 1 FROM public.users WHERE id = p_actor_user_id FOR UPDATE;

    -- Lock candidate tables in the chosen dining zone and pick the smallest table that fits the party.
    v_duration := CASE WHEN p_guest_count > 6 THEN 150 ELSE 120 END;

    SELECT t.id
    INTO out_dining_table_id
    FROM public.fn_available_tables(
        p_dining_area_id,
        p_reservation_date,
        p_time_slot,
        p_guest_count::INTEGER,
        NULL,
        v_duration::INTEGER,
        TRUE
    ) t
    LIMIT 1;

    IF out_dining_table_id IS NULL THEN
        RAISE EXCEPTION 'No suitable table is available for this dining period.'
            USING ERRCODE = 'RSH01';
    END IF;

    -- Acquire deterministic FOR SHARE locks on referenced menu items before reading live prices
    -- or locking inventory_items, preventing mid-transaction price/availability drift.
    PERFORM 1
    FROM public.menu_items mi
    WHERE mi.id IN (
        SELECT (elem->>'menu_item_id')::INTEGER
        FROM jsonb_array_elements(v_items) elem
    )
    ORDER BY mi.id ASC
    FOR SHARE;

    -- Validate all pre-ordered dishes and compute the official meal subtotal from live menu prices.
    FOR v_item IN SELECT value FROM jsonb_array_elements(v_items)
    LOOP
        v_menu_id := (v_item->>'menu_item_id')::INTEGER;
        v_qty := (v_item->>'quantity')::INTEGER;

        SELECT mi.price, mi.name
        INTO v_unit_price, v_dish_name
        FROM public.menu_items mi
        WHERE mi.id = v_menu_id
          AND mi.is_available = TRUE
          AND mi.archived_at IS NULL;

        IF NOT FOUND THEN
            RAISE EXCEPTION 'One of the selected menu items is no longer available.'
                USING ERRCODE = 'RSH07';
        END IF;

        v_meal_total := ROUND(v_meal_total + (v_unit_price * v_qty), 2);
    END LOOP;

    out_total_amount := ROUND(v_table_deposit + v_meal_total, 2);

    IF p_expected_total IS NOT NULL AND ROUND(p_expected_total, 2) <> out_total_amount THEN
        RAISE EXCEPTION 'Menu pricing changed while checking out. Please review your summary and try again.'
            USING ERRCODE = 'RSH03';
    END IF;

    IF out_total_amount > 99999999.99 THEN
        RAISE EXCEPTION 'Pre-order exceeds the supported booking amount.'
            USING ERRCODE = 'RSH05';
    END IF;

    -- Lock and verify stock per unique dish in deterministic ID order to avoid deadlocks.
    FOR v_req IN
        SELECT
            (elem->>'menu_item_id')::INTEGER AS menu_item_id,
            SUM((elem->>'quantity')::INTEGER)::INTEGER AS total_qty
        FROM jsonb_array_elements(v_items) elem
        GROUP BY (elem->>'menu_item_id')::INTEGER
        ORDER BY (elem->>'menu_item_id')::INTEGER ASC
    LOOP
        IF v_req.total_qty > 10 THEN
            RAISE EXCEPTION 'A dish is limited to 10 quantities per booking, including different cooking preferences.'
                USING ERRCODE = 'RSH07';
        END IF;

        SELECT ii.id, ii.current_stock, mi.name
        INTO v_inv_id, v_available, v_dish_name
        FROM public.inventory_items ii
        JOIN public.menu_items mi ON mi.id = ii.menu_item_id
        WHERE ii.menu_item_id = v_req.menu_item_id
        FOR UPDATE OF ii;

        IF NOT FOUND THEN
            RAISE EXCEPTION 'This dish needs an inventory record before it can be preordered.'
                USING ERRCODE = 'RSH07';
        END IF;

        IF v_available < v_req.total_qty THEN
            RAISE EXCEPTION 'Only % left in stock for %.', v_available, v_dish_name
                USING ERRCODE = 'RSH02';
        END IF;

        UPDATE public.inventory_items
        SET current_stock = current_stock - v_req.total_qty,
            updated_at = NOW()
        WHERE id = v_inv_id;
    END LOOP;

    -- Insert the confirmed reservation.
    INSERT INTO public.reservations (
        reservation_code,
        customer_id,
        attendee_name,
        dining_area_id,
        dining_table_id,
        reservation_date,
        time_slot,
        guest_count,
        duration_minutes,
        table_deposit_amount,
        meal_deposit_amount,
        total_amount,
        special_requests,
        status
    )
    VALUES (
        p_reservation_code,
        p_customer_id,
        BTRIM(p_attendee_name),
        p_dining_area_id,
        out_dining_table_id,
        p_reservation_date,
        p_time_slot,
        p_guest_count,
        v_duration,
        v_table_deposit,
        v_meal_total,
        out_total_amount,
        NULLIF(BTRIM(COALESCE(p_special_requests, '')), ''),
        'confirmed'
    )
    RETURNING id INTO out_reservation_id;

    -- Insert each pre-ordered line item using the FOR SHARE locked dish price and name.
    FOR v_item IN SELECT value FROM jsonb_array_elements(v_items)
    LOOP
        v_menu_id := (v_item->>'menu_item_id')::INTEGER;
        v_qty := (v_item->>'quantity')::INTEGER;

        SELECT mi.price, mi.name
        INTO v_unit_price, v_dish_name
        FROM public.menu_items mi
        WHERE mi.id = v_menu_id;

        INSERT INTO public.reservation_items (
            reservation_id,
            menu_item_id,
            item_name,
            quantity,
            unit_price,
            subtotal,
            cooking_preference,
            special_instructions
        )
        VALUES (
            out_reservation_id,
            v_menu_id,
            v_dish_name,
            v_qty,
            v_unit_price,
            ROUND(v_unit_price * v_qty, 2),
            NULLIF(BTRIM(COALESCE(v_item->>'cooking_preference', '')), ''),
            NULLIF(BTRIM(COALESCE(v_item->>'special_instructions', '')), '')
        );
    END LOOP;

    -- Record inventory holds per pre-ordered dish for auditability and future void restoration.
    FOR v_req IN
        SELECT
            ii.id AS inventory_item_id,
            SUM((elem->>'quantity')::INTEGER)::BIGINT AS total_qty
        FROM jsonb_array_elements(v_items) elem
        JOIN public.inventory_items ii ON ii.menu_item_id = (elem->>'menu_item_id')::INTEGER
        GROUP BY ii.id
        ORDER BY ii.id ASC
    LOOP
        INSERT INTO public.inventory_transactions (
            inventory_item_id,
            reservation_id,
            transaction_type,
            quantity,
            reference_note,
            logged_by_staff_id
        )
        VALUES (
            v_req.inventory_item_id,
            out_reservation_id,
            'reservation_hold',
            v_req.total_qty,
            'Pre-order hold for ' || p_reservation_code,
            NULL
        );
    END LOOP;

    -- Record the verified simulated card payment (raw card digits and CVV are never stored).
    INSERT INTO public.payments (
        reservation_id,
        receipt_number,
        payment_reference_no,
        payment_type,
        payment_method,
        table_component,
        meal_component,
        amount,
        status,
        verified_at
    )
    VALUES (
        out_reservation_id,
        p_receipt_number,
        p_payment_reference_no,
        CASE WHEN v_meal_total > 0 THEN 'meal_preorder' ELSE 'table_deposit' END,
        'card',
        v_table_deposit,
        v_meal_total,
        out_total_amount,
        'verified',
        NOW()
    );
EXCEPTION
    WHEN unique_violation THEN
        RAISE EXCEPTION 'A duplicate reservation reference occurred. Please try submitting again.'
            USING ERRCODE = 'RSH08';
    WHEN check_violation THEN
        RAISE EXCEPTION 'Booking details violated a database constraint: %', SQLERRM
            USING ERRCODE = 'RSH05';
END;
$$;
SQL);

            // 4. Preserve Supabase anon/authenticated lockdown on the replaced view and procedure.
            DB::unprepared(<<<'SQL'
DO $$
DECLARE
    v_role TEXT;
    v_proc REGPROCEDURE;
BEGIN
    FOR v_proc IN
        SELECT p.oid::regprocedure
        FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = 'public' AND p.proname = 'sp_create_reservation'
    LOOP
        EXECUTE format('REVOKE ALL PRIVILEGES ON ROUTINE %s FROM PUBLIC', v_proc);
    END LOOP;

    FOREACH v_role IN ARRAY ARRAY['anon', 'authenticated'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = v_role) THEN
            EXECUTE format('REVOKE ALL PRIVILEGES ON TABLE public.vw_dining_area_summary FROM %I', v_role);
            FOR v_proc IN
                SELECT p.oid::regprocedure
                FROM pg_proc p
                JOIN pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'public' AND p.proname = 'sp_create_reservation'
            LOOP
                EXECUTE format('REVOKE ALL PRIVILEGES ON ROUTINE %s FROM %I', v_proc, v_role);
            END LOOP;
        END IF;
    END LOOP;
END $$;
SQL);
        });
    }

    public function down(): void
    {
        // Keep dining_areas.table_deposit_amount in place for backward compatibility.
    }
};
