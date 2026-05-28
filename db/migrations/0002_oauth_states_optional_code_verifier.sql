-- Mastodon-compatible OAuth uses a confidential client (client_id +
-- client_secret) and per the bridge brief skips PKCE — so `code_verifier`
-- is genuinely absent on those rows. Drop NOT NULL so we can store NULL
-- instead of an empty-string sentinel.

ALTER TABLE oauth_states ALTER COLUMN code_verifier DROP NOT NULL;
