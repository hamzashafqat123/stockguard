<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Hand-written SQL, because most of the safety is in the constraints. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE skus (
                id       bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                code     text   NOT NULL UNIQUE,
                name     text   NOT NULL,
                on_hand  bigint NOT NULL DEFAULT 0, -- units on the shelf
                reserved bigint NOT NULL DEFAULT 0, -- of those, units promised to a buyer
                CONSTRAINT skus_never_oversold CHECK (reserved >= 0 AND reserved <= on_hand)
            );

            CREATE TABLE reservations (
                id         uuid PRIMARY KEY,
                status     text NOT NULL DEFAULT 'held' CHECK (status IN ('held', 'sold', 'released', 'expired')),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                expires_at timestamptz NOT NULL,
                ended_at   timestamptz,
                CHECK ((status = 'held') = (ended_at IS NULL))
            );
            CREATE INDEX reservations_held ON reservations (expires_at) WHERE status = 'held';

            CREATE TABLE reservation_lines (
                reservation_id uuid   NOT NULL REFERENCES reservations,
                sku_id         bigint NOT NULL REFERENCES skus,
                quantity       bigint NOT NULL CHECK (quantity > 0),
                PRIMARY KEY (reservation_id, sku_id)
            );

            -- The ledger: one row for every change of a counter.
            -- The reservation is checked at commit, because its row is written after its stock is taken.
            CREATE TABLE stock_movements (
                id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                sku_id          bigint NOT NULL REFERENCES skus,
                reservation_id  uuid   REFERENCES reservations DEFERRABLE INITIALLY DEFERRED,
                kind            text   NOT NULL,
                on_hand_change  bigint NOT NULL,
                reserved_change bigint NOT NULL,
                created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT stock_movements_shape CHECK (CASE kind
                    WHEN 'restocked' THEN on_hand_change > 0  AND reserved_change = 0
                    WHEN 'corrected' THEN on_hand_change <> 0 AND reserved_change = 0
                    WHEN 'reserved'  THEN on_hand_change = 0  AND reserved_change > 0
                    WHEN 'sold'      THEN on_hand_change < 0  AND reserved_change = on_hand_change
                    WHEN 'released'  THEN on_hand_change = 0  AND reserved_change < 0
                    WHEN 'expired'   THEN on_hand_change = 0  AND reserved_change < 0
                    ELSE false END),
                CHECK ((reservation_id IS NULL) = (kind IN ('restocked', 'corrected')))
            );
            CREATE INDEX stock_movements_by_sku ON stock_movements (sku_id, id);

            -- A reservation takes each SKU once and gives it back or sells it once.
            CREATE UNIQUE INDEX stock_movements_one_start ON stock_movements (reservation_id, sku_id)
                WHERE kind = 'reserved';
            CREATE UNIQUE INDEX stock_movements_one_ending ON stock_movements (reservation_id, sku_id)
                WHERE kind IN ('sold', 'released', 'expired');

            CREATE FUNCTION refuse_to_edit_the_ledger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'stock_movements is append-only';
            END $$;
            CREATE TRIGGER stock_movements_append_only BEFORE UPDATE OR DELETE OR TRUNCATE ON stock_movements
                FOR EACH STATEMENT EXECUTE FUNCTION refuse_to_edit_the_ledger();

            CREATE TABLE idempotency_keys (
                key            text PRIMARY KEY,
                fingerprint    text NOT NULL, -- a hash of the request, to spot a key reused for something else
                reservation_id uuid REFERENCES reservations DEFERRABLE INITIALLY DEFERRED,
                created_at     timestamptz NOT NULL DEFAULT clock_timestamp()
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE idempotency_keys, stock_movements, reservation_lines, reservations, skus;
            DROP FUNCTION refuse_to_edit_the_ledger;
        SQL);
    }
};
