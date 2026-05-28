-- Federation bridge v1 schema.
--
-- Lives in its own SCHEMA (`bikelog_federation`) inside Bikelog's database
-- for v1. The schema isolation means no cross-schema JOINs to Bikelog tables
-- are possible — the bridge talks to Bikelog over the public API only.
--
-- Schema, role, and ownership are bootstrapped out-of-band by the operator
-- (see the deployment notes). This migration creates the application objects
-- inside an already-existing schema; it does not create the schema itself,
-- because that requires CREATE on the database which the bridge role does
-- not (and should not) have. The SET search_path line below is defensive —
-- normally the role's default search_path already covers it.

SET search_path TO bikelog_federation, public;


-- ── schema_migrations ───────────────────────────────────────────────
-- Applied-migration ledger. The runner inserts a row after applying each
-- file successfully; created here so the very first run has a target.
CREATE TABLE IF NOT EXISTS schema_migrations (
  version    TEXT        PRIMARY KEY,
  applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
);


-- ── users ───────────────────────────────────────────────────────────
-- One row per bridge user, created lazily on first successful Bikelog
-- OAuth. The bikelog_user_id unique constraint is the identity anchor —
-- there is no password / email on the bridge; sign-in is Bikelog OAuth.
CREATE TABLE IF NOT EXISTS users (
  id                 BIGSERIAL   PRIMARY KEY,
  bikelog_user_id    INTEGER     NOT NULL UNIQUE,
  bikelog_username   TEXT        NOT NULL,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  paused             BOOLEAN     NOT NULL DEFAULT false,
  default_visibility TEXT        NOT NULL DEFAULT 'public'
    CHECK (default_visibility IN ('public','unlisted','private','direct')),
  posting_language   TEXT
);


-- ── bikelog_tokens ──────────────────────────────────────────────────
-- Per-user Bikelog OAuth credentials. Tokens encrypted at rest with
-- libsodium secretbox (key from env). The schema never holds plaintext.
CREATE TABLE IF NOT EXISTS bikelog_tokens (
  user_id           BIGINT      PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  access_token_enc  BYTEA       NOT NULL,
  refresh_token_enc BYTEA       NOT NULL,
  scope             TEXT        NOT NULL,
  expires_at        TIMESTAMPTZ NOT NULL,
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);


-- ── fediverse_instances ─────────────────────────────────────────────
-- Per-instance OAuth app registration (POST /api/v1/apps). Cached so a
-- second user on the same instance reuses the same client_id/secret.
CREATE TABLE IF NOT EXISTS fediverse_instances (
  id                BIGSERIAL   PRIMARY KEY,
  instance_url      TEXT        NOT NULL UNIQUE,
  software          TEXT,
  client_id         TEXT        NOT NULL,
  client_secret_enc BYTEA       NOT NULL,
  vapid_key         TEXT,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);


-- ── fediverse_accounts ──────────────────────────────────────────────
-- Per-user account on a specific instance. v1 enforces at most one
-- account per (user, instance); multi-account is a future extension.
CREATE TABLE IF NOT EXISTS fediverse_accounts (
  id                BIGSERIAL   PRIMARY KEY,
  user_id           BIGINT      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  instance_id       BIGINT      NOT NULL REFERENCES fediverse_instances(id),
  remote_account_id TEXT        NOT NULL,
  remote_username   TEXT        NOT NULL,
  display_name      TEXT,
  access_token_enc  BYTEA       NOT NULL,
  is_active         BOOLEAN     NOT NULL DEFAULT true,
  disconnected_at   TIMESTAMPTZ,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (user_id, instance_id)
);


-- ── sync_state ──────────────────────────────────────────────────────
-- Per-user polling cursor. last_seen_ride_id is set to MAX(id) at
-- connect time so historical rides are NOT auto-posted. Explicit
-- backfill is a user-initiated action handled at the application layer.
CREATE TABLE IF NOT EXISTS sync_state (
  user_id            BIGINT      PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
  last_seen_ride_id  BIGINT,
  last_sync_at       TIMESTAMPTZ,
  last_sync_status   TEXT        NOT NULL DEFAULT 'pending'
    CHECK (last_sync_status IN ('pending','ok','error','paused')),
  last_error_message TEXT,
  last_error_at      TIMESTAMPTZ
);


-- ── post_history ────────────────────────────────────────────────────
-- One row per ride successfully posted. The (user_id, bikelog_ride_id)
-- uniqueness is a hard double-post guard at the DB level, independent of
-- the application's Idempotency-Key logic.
CREATE TABLE IF NOT EXISTS post_history (
  id                   BIGSERIAL   PRIMARY KEY,
  user_id              BIGINT      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  bikelog_ride_id      BIGINT      NOT NULL,
  fediverse_account_id BIGINT      NOT NULL REFERENCES fediverse_accounts(id),
  remote_status_id     TEXT        NOT NULL,
  remote_status_url    TEXT,
  idempotency_key      TEXT        NOT NULL UNIQUE,
  posted_at            TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (user_id, bikelog_ride_id)
);


-- ── oauth_states ────────────────────────────────────────────────────
-- Short-lived per-request state for both Bikelog OAuth (first sign-in
-- and re-auth) and Mastodon OAuth. The PKCE code_verifier must survive
-- the redirect-out so it's persisted here, keyed by the opaque `state`.
-- user_id is null during the first Bikelog sign-in (no user row yet).
CREATE TABLE IF NOT EXISTS oauth_states (
  state         TEXT        PRIMARY KEY,
  flow          TEXT        NOT NULL CHECK (flow IN ('bikelog','mastodon')),
  instance_url  TEXT,
  code_verifier TEXT        NOT NULL,
  redirect_uri  TEXT        NOT NULL,
  user_id       BIGINT      REFERENCES users(id) ON DELETE CASCADE,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at    TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS oauth_states_expires_at_idx ON oauth_states(expires_at);
