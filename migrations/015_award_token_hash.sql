-- Award confirmation links: store only a hash (#182).

-- ---- STEP 1: before the deploy -------------------------------------------------------------------
ALTER TABLE award_confirmations
    ADD COLUMN token_hash     CHAR(64) NULL AFTER token,
    ADD COLUMN old_token_hash CHAR(64) NULL AFTER token_hash,
    MODIFY token CHAR(64) NULL,
    ADD UNIQUE KEY uniq_award_token_hash (token_hash),
    ADD KEY idx_award_old_token_hash (old_token_hash);

UPDATE award_confirmations SET old_token_hash = SHA2(token, 256) WHERE token IS NOT NULL;

-- STEP 2: after the new code is live, remove the old plain-text links.
