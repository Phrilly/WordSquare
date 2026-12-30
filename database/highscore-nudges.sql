CREATE TABLE IF NOT EXISTS nudge_locks (
    mode VARCHAR(20) NOT NULL PRIMARY KEY
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS nudge_score_owners (
    mode VARCHAR(20) NOT NULL,
    score_day DATE NOT NULL,
    score_id INT UNSIGNED NOT NULL,
    owner_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (mode, score_day, score_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS nudge_subscriptions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mode VARCHAR(20) NOT NULL,
    score_day DATE NOT NULL,
    score_id INT UNSIGNED NOT NULL,
    owner_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    endpoint TEXT NOT NULL,
    p256dh VARCHAR(100) CHARACTER SET ascii NOT NULL,
    auth VARCHAR(50) CHARACTER SET ascii NOT NULL,
    status ENUM('active', 'pending', 'sent') NOT NULL,
    next_attempt_at DATETIME NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY nudge_owner_score (mode, score_day, score_id, owner_hash),
    INDEX nudge_pending (status, score_day)
) ENGINE=InnoDB;
