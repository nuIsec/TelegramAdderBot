-- MySQL 8.x InnoDB schema for Telegram Members & IDs Bot (PHP 8.6)
-- Automatically applied by App\Database\Migrator or `php migrate.php`.

CREATE TABLE IF NOT EXISTS migrations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(191) NOT NULL UNIQUE,
    applied_at VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bot global configuration (default_language, maintenance_mode, etc.)
CREATE TABLE IF NOT EXISTS settings (
    key_name VARCHAR(191) NOT NULL PRIMARY KEY,
    value_text LONGTEXT NOT NULL,
    updated_at VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Force Subscribe required channels (validated for bot membership/admin status)
CREATE TABLE IF NOT EXISTS force_sub_channels (
    channel_id VARCHAR(128) NOT NULL PRIMARY KEY,
    username VARCHAR(191) NULL,
    title VARCHAR(255) NOT NULL,
    invite_link VARCHAR(512) NULL,
    created_at VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registered Telegram bot users and active language preference
CREATE TABLE IF NOT EXISTS users (
    id BIGINT NOT NULL PRIMARY KEY,
    username VARCHAR(191) NULL,
    first_name VARCHAR(255) NOT NULL DEFAULT '',
    language VARCHAR(16) NOT NULL DEFAULT 'en',
    created_at VARCHAR(64) NOT NULL,
    updated_at VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Active user/admin conversation sections & multi-step state payloads (encrypted)
CREATE TABLE IF NOT EXISTS user_states (
    user_id BIGINT NOT NULL PRIMARY KEY,
    flow VARCHAR(64) NOT NULL,
    step VARCHAR(64) NOT NULL,
    data_json LONGTEXT NOT NULL,
    updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Linked Telegram MTProto user accounts per bot user
CREATE TABLE IF NOT EXISTS accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    phone VARCHAR(32) NOT NULL,
    label VARCHAR(255) NOT NULL DEFAULT '',
    username VARCHAR(191) NULL,
    authorized_at VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    monitor_enabled TINYINT(1) NOT NULL DEFAULT 1,
    notified_logout TINYINT(1) NOT NULL DEFAULT 0,
    last_checked_at BIGINT NOT NULL DEFAULT 0,
    UNIQUE KEY uniq_user_phone (user_id, phone),
    KEY idx_accounts_monitor (monitor_enabled, notified_logout, last_checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Encrypted MTProto session archives (AES-256-GCM) to prevent plaintext session leaks
CREATE TABLE IF NOT EXISTS mtproto_sessions (
    session_key VARCHAR(128) NOT NULL PRIMARY KEY,
    user_id BIGINT NOT NULL,
    phone VARCHAR(32) NOT NULL,
    encrypted_payload LONGTEXT NOT NULL,
    updated_at VARCHAR(64) NOT NULL,
    KEY idx_sessions_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Background worker jobs (ID extraction & member addition, encrypted)
CREATE TABLE IF NOT EXISTS jobs (
    id VARCHAR(64) NOT NULL PRIMARY KEY,
    type VARCHAR(64) NOT NULL,
    payload_json LONGTEXT NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'pending',
    created_at VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Latest extracted member lists per bot user (compressed & AES-256-GCM encrypted with access_hash)
CREATE TABLE IF NOT EXISTS extracted_lists (
    user_id BIGINT NOT NULL PRIMARY KEY,
    source_target VARCHAR(255) NOT NULL DEFAULT '',
    members_count INT NOT NULL DEFAULT 0,
    payload_json LONGTEXT NOT NULL,
    updated_at VARCHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Strictly user-isolated activity & execution logs (encrypted message payloads scoped by user_id)
CREATE TABLE IF NOT EXISTS user_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    job_id VARCHAR(64) NULL,
    level VARCHAR(16) NOT NULL DEFAULT 'info',
    event_type VARCHAR(48) NOT NULL,
    target VARCHAR(255) NULL,
    phone VARCHAR(32) NULL,
    message_enc LONGTEXT NOT NULL,
    created_at BIGINT NOT NULL,
    KEY idx_user_logs_uid_created (user_id, created_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

