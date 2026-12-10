<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Lock down direct Supabase anon/authenticated access to views, migrations, and app routines
        // so all traffic goes through the Laravel API backend.
        DB::unprepared(<<<'SQL'
DO $$
DECLARE
    v_role TEXT;
    v_view TEXT;
    v_proc REGPROCEDURE;
BEGIN
    -- Revoke default PUBLIC execute on our application routines so anon/authenticated do not inherit it.
    FOR v_proc IN
        SELECT p.oid::regprocedure
        FROM pg_proc p
        JOIN pg_namespace n ON n.oid = p.pronamespace
        WHERE n.nspname = 'public'
          AND p.proname IN (
              'sp_create_reservation',
              'sp_void_reservation',
              'sp_reassign_reservation_table',
              'sp_adjust_inventory',
              'fn_available_tables',
              'fn_current_actor_int',
              'fn_set_updated_at',
              'fn_guard_table_maintenance',
              'fn_audit_reservations',
              'fn_audit_operational_changes',
              'require_menu_inventory_pair'
          )
    LOOP
        EXECUTE format('REVOKE ALL PRIVILEGES ON ROUTINE %s FROM PUBLIC', v_proc);
    END LOOP;

    FOREACH v_role IN ARRAY ARRAY['anon', 'authenticated'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = v_role) THEN
            -- Revoke direct access on all public views (vw_*).
            FOR v_view IN SELECT viewname FROM pg_views WHERE schemaname = 'public' LOOP
                EXECUTE format('REVOKE ALL PRIVILEGES ON TABLE public.%I FROM %I', v_view, v_role);
            END LOOP;

            -- Revoke direct access on Laravel's migrations table if present.
            IF EXISTS (SELECT 1 FROM pg_tables WHERE schemaname = 'public' AND tablename = 'migrations') THEN
                EXECUTE format('REVOKE ALL PRIVILEGES ON TABLE public.migrations FROM %I', v_role);
            END IF;

            -- Revoke execute on our application routines.
            FOR v_proc IN
                SELECT p.oid::regprocedure
                FROM pg_proc p
                JOIN pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'public'
                  AND p.proname IN (
                      'sp_create_reservation',
                      'sp_void_reservation',
                      'sp_reassign_reservation_table',
                      'sp_adjust_inventory',
                      'fn_available_tables',
                      'fn_current_actor_int',
                      'fn_set_updated_at',
                      'fn_guard_table_maintenance',
                      'fn_audit_reservations',
                      'fn_audit_operational_changes',
                      'require_menu_inventory_pair'
                  )
            LOOP
                EXECUTE format('REVOKE ALL PRIVILEGES ON ROUTINE %s FROM %I', v_proc, v_role);
            END LOOP;
        END IF;
    END LOOP;
END $$;
SQL);
    }

    public function down(): void
    {
        // Privilege revocations are intentionally kept on rollback for security safety.
    }
};
