-- AES-256-GCM credentials use a 12-byte nonce alongside older 24-byte sodium nonces.

ALTER TABLE credentials MODIFY nonce VARBINARY(24) NOT NULL;
