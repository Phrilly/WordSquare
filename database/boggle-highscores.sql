-- Run against the database selected in your hosting control panel.
CREATE TABLE IF NOT EXISTS boggle_highscores (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    initials CHAR(3) NOT NULL,
    score INT UNSIGNED NOT NULL,
    words_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    INDEX idx_boggle_highscores_created_score (created_at, score)
);

ALTER TABLE boggle_highscores
    ADD COLUMN IF NOT EXISTS words_json MEDIUMTEXT NOT NULL DEFAULT '[]' AFTER score;

ALTER TABLE boggle_highscores
    ADD COLUMN IF NOT EXISTS round_scores VARCHAR(64) NULL DEFAULT NULL AFTER words_json;

-- "Monster of Shame" flag: set when a match showed a sustained burst of
-- wrong guesses (manually trying combinations rather than known words).
ALTER TABLE boggle_highscores
    ADD COLUMN IF NOT EXISTS flagged TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 AFTER round_scores;
