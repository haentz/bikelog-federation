-- ── webhook_deliveries ──────────────────────────────────────────────
-- Receiver-side dedup ledger for Bikelog webhook deliveries. Bikelog
-- guarantees the X-Bikelog-Delivery header is stable across retries of
-- the same logical delivery, so the unique PK is a hard double-process
-- guard. `status` records the terminal outcome — useful for an admin
-- view and for retry-on-restart logic if we ever want it.
CREATE TABLE IF NOT EXISTS webhook_deliveries (
  delivery_id   TEXT        PRIMARY KEY,
  received_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  event         TEXT        NOT NULL,
  bikelog_user_id INTEGER,
  bikelog_ride_id BIGINT,
  status        TEXT        NOT NULL
    CHECK (status IN ('processed','skipped','error')),
  detail        TEXT
);


-- ── fediverse_accounts.timezone ─────────────────────────────────────
-- Captured at OAuth time from verify_credentials.source (Mastodon
-- exposes the user's chosen tz there). Used to format workout_date in
-- the user's local time in posted status text. NULL means "unknown" —
-- the formatter falls back to UTC.
ALTER TABLE fediverse_accounts
  ADD COLUMN IF NOT EXISTS timezone TEXT;
