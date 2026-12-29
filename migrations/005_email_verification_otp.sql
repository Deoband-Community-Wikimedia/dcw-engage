-- Email verification: link -> 8-character OTP.

ALTER TABLE email_verifications
    ADD COLUMN attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER token_hash;

UPDATE email_verifications
   SET invalidated_at = NOW()
 WHERE used_at IS NULL
   AND invalidated_at IS NULL;
