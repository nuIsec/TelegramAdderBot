-- Reference database schema for Telegram Members & IDs Bot (PHP 8.6)
-- Automatically applied by App\Database\Migrator or `php migrate.php`.

CREATE TABLE IF NOT EXISTS migrations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    applied_at VARCHAR(64) NOT NULL
);

-- Bot global configuration (default_language, maintenance_mode, etc.)
CREATE TABLE IF NOT EXISTS settings (
    key_name TEXT NOT NULL PRIMARY KEY,
    value_text TEXT NOT NULL,
    updated_at VARCHAR(64) NOT NULL
);

-- Force Subscribe required channels (validated for bot membership/admin status)
CREATE TABLE IF NOT EXISTS force_sub_channels (
    channel_id VARCHAR(128) NOT NULL PRIMARY KEY,
    username VARCHAR(191) NULL,
    title VARCHAR(255) NOT NULL,
    invite_link VARCHAR(512) NULL,
    created_at VARCHAR(64) NOT NULL
);

-- Registered Telegram bot users and active language preference
CREATE TABLE IF NOT EXISTS users (
    id BIGINT NOT NULL PRIMARY KEY,
    username VARCHAR(191) NULL,
    first_name VARCHAR(255) NOT NULL DEFAULT '',
    language VARCHAR(16) NOT NULL DEFAULT 'en',
    created_at VARCHAR(64) NOT NULL,
    updated_at VARCHAR(64) NOT NULL
);

-- Active user/admin conversation sections & multi-step state payloads
CREATE TABLE IF NOT EXISTS user_states (
    user_id BIGINT NOT NULL PRIMARY KEY,
    flow VARCHAR(64) NOT NULL,
    step VARCHAR(64) NOT NULL,
    data_json TEXT NOT NULL,
    updated_at BIGINT NOT NULL
);

-- Linked Telegram MTProto user accounts per bot user
CREATE TABLE IF NOT EXISTS accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id BIGINT NOT NULL,
    phone VARCHAR(32) NOT NULL,
    label VARCHAR(255) NOT NULL DEFAULT '',
    username VARCHAR(191) NULL,
    authorized_at VARCHAR(64) NOT NULL,
    UNIQUE (user_id, phone)
);

-- Encrypted MTProto session archives (AES-256-GCM) to prevent plaintext session leaks
CREATE TABLE IF NOT EXISTS mtproto_sessions (
    session_key VARCHAR(128) NOT NULL PRIMARY KEY,
    user_id BIGINT NOT NULL,
    phone VARCHAR(32) NOT NULL,
    encrypted_payload TEXT NOT NULL,
    updated_at VARCHAR(64) NOT NULL
);

-- Background worker jobs (ID extraction & member addition)
CREATE TABLE IF NOT EXISTS jobs (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    type VARCHAR(64) NOT NULL,
    payload_json TEXT NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    created_at VARCHAR(64) NOT NULL
);
