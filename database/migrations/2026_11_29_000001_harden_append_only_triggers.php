<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // deliveries is mutable state (queued -> sent/failed -> retried); separate it from
        // truly append-only tables so non-owner DB roles can update delivery status.
        try {
            DB::statement('GRANT UPDATE ON deliveries TO PUBLIC');
        } catch (Throwable) {
        }

        // Strict append-only enforcement on audit_logs even for table owners.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION unb_prevent_audit_log_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs is append-only (% is prohibited)', TG_OP;
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement('DROP TRIGGER IF EXISTS trg_audit_logs_append_only ON audit_logs');
        DB::statement(<<<'SQL'
            CREATE TRIGGER trg_audit_logs_append_only
            BEFORE UPDATE OR DELETE ON audit_logs
            FOR EACH ROW
            EXECUTE FUNCTION unb_prevent_audit_log_mutation()
        SQL);

        // Protect immutable content on story_notes and downloads while allowing FK SET NULL cascades.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION unb_prevent_story_note_update()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'story_notes is append-only (UPDATE is prohibited)';
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement('DROP TRIGGER IF EXISTS trg_story_notes_append_only ON story_notes');
        DB::statement(<<<'SQL'
            CREATE TRIGGER trg_story_notes_append_only
            BEFORE UPDATE ON story_notes
            FOR EACH ROW
            EXECUTE FUNCTION unb_prevent_story_note_update()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION unb_prevent_story_event_update()
            RETURNS trigger AS $$
            BEGIN
                IF OLD.actor_id IS NOT NULL AND NEW.actor_id IS NULL
                    AND NEW.story_id = OLD.story_id
                    AND NEW.action = OLD.action
                    AND NEW.from_status IS NOT DISTINCT FROM OLD.from_status
                    AND NEW.to_status = OLD.to_status
                    AND NEW.payload IS NOT DISTINCT FROM OLD.payload THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'story_events is append-only (UPDATE is prohibited)';
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement('DROP TRIGGER IF EXISTS trg_story_events_append_only ON story_events');
        DB::statement(<<<'SQL'
            CREATE TRIGGER trg_story_events_append_only
            BEFORE UPDATE ON story_events
            FOR EACH ROW
            EXECUTE FUNCTION unb_prevent_story_event_update()
        SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION unb_prevent_download_update()
            RETURNS trigger AS $$
            BEGIN
                IF OLD.client_user_id IS NOT NULL AND NEW.client_user_id IS NULL
                    AND NEW.client_id = OLD.client_id
                    AND NEW.item_type = OLD.item_type
                    AND NEW.item_id = OLD.item_id
                    AND NEW.format = OLD.format
                    AND NEW.size_bytes IS NOT DISTINCT FROM OLD.size_bytes THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'downloads is append-only (UPDATE is prohibited)';
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement('DROP TRIGGER IF EXISTS trg_downloads_append_only ON downloads');
        DB::statement(<<<'SQL'
            CREATE TRIGGER trg_downloads_append_only
            BEFORE UPDATE ON downloads
            FOR EACH ROW
            EXECUTE FUNCTION unb_prevent_download_update()
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP TRIGGER IF EXISTS trg_audit_logs_append_only ON audit_logs');
        DB::statement('DROP TRIGGER IF EXISTS trg_story_notes_append_only ON story_notes');
        DB::statement('DROP TRIGGER IF EXISTS trg_story_events_append_only ON story_events');
        DB::statement('DROP TRIGGER IF EXISTS trg_downloads_append_only ON downloads');

        DB::statement('DROP FUNCTION IF EXISTS unb_prevent_audit_log_mutation()');
        DB::statement('DROP FUNCTION IF EXISTS unb_prevent_story_note_update()');
        DB::statement('DROP FUNCTION IF EXISTS unb_prevent_story_event_update()');
        DB::statement('DROP FUNCTION IF EXISTS unb_prevent_download_update()');
    }
};
