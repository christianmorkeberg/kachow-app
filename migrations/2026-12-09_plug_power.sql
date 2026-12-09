-- Smart-plug power monitoring (Shelly plugs report watts / energy; see App\Home\PlugPower). Run AFTER the deploy: kdb < migrations/2026-12-09_plug_power.sql
-- The code tolerates the tables being missing (the hook then answers "not set up yet" and the card is empty).
CREATE TABLE plug_readings (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    plug        VARCHAR(40) NOT NULL,
    recorded_at DATETIME NOT NULL,              -- UTC
    watts       DECIMAL(8,2) NOT NULL,
    total_wh    DECIMAL(14,3) NULL,             -- the plug's own running energy counter (Wh)
    is_on       TINYINT(1) NULL,
    voltage     DECIMAL(6,2) NULL,
    KEY idx_plug_time (user_id, plug, recorded_at),
    CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE plug_labels (
    user_id INT UNSIGNED NOT NULL,
    plug    VARCHAR(40) NOT NULL,
    label   VARCHAR(60) NOT NULL,
    PRIMARY KEY (user_id, plug),
    CONSTRAINT fk_pl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
