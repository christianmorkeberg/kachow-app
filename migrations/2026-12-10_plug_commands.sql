-- Switching a smart plug on/off from the assistant: the command waits here until the plug's script picks it up (it reports every 10 s and the server's answer carries the command).
-- Run AFTER the deploy: kdb < migrations/2026-12-10_plug_commands.sql. The code tolerates the table being missing (the tool then says it is not set up).
CREATE TABLE plug_commands (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL,
    plug       VARCHAR(40) NOT NULL,
    want_on    TINYINT(1) NOT NULL,
    created_at DATETIME NOT NULL,               -- UTC
    done_at    DATETIME NULL,                   -- UTC; set when the plug reports the wanted state
    KEY idx_pc_pending (user_id, plug, done_at),
    CONSTRAINT fk_pc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
