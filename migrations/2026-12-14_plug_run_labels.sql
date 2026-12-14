-- Which programme a single run of an appliance was ("last night the washer was on Cotton 30"), told by the user. A labelled run forms (or joins) the programme of that name
-- instead of being clustered by length and energy. Run AFTER the deploy: kdb < migrations/2026-12-14_plug_run_labels.sql. The code tolerates the table being missing.
CREATE TABLE plug_run_labels (
    user_id   INT UNSIGNED NOT NULL,
    plug      VARCHAR(40) NOT NULL,
    run_start DATETIME NOT NULL,                -- UTC, the first reading of the run (App\Home\PlugProfile::runs 'start')
    name      VARCHAR(60) NOT NULL,
    PRIMARY KEY (user_id, plug, run_start),
    CONSTRAINT fk_prl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
