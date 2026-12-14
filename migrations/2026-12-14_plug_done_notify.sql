-- "Tell me when the washer is done": one row per person and plug that asked for a push when a run of that appliance finishes (a person turns it on for themself).
-- notified_run_start remembers the last run already announced, so a run is announced once. Run AFTER the deploy: kdb < migrations/2026-12-14_plug_done_notify.sql
-- The code tolerates the table being missing (the tool then says so).
CREATE TABLE plug_done_notify (
    user_id           INT UNSIGNED NOT NULL,
    plug              VARCHAR(40) NOT NULL,
    created_at        DATETIME NOT NULL,        -- UTC; runs that ended before this are not announced
    notified_run_start DATETIME NULL,           -- UTC start of the last run announced
    PRIMARY KEY (user_id, plug),
    CONSTRAINT fk_pdn_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
