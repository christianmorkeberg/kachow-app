-- Names the user gives an appliance's programmes ("Cotton 60", "Quick") — see App\Home\PlugProfile::programmes. Run AFTER the deploy: kdb < migrations/2026-12-09_plug_programmes.sql
-- A programme is found by clustering a plug's runs; the name sticks to the programme nearest this typical length / energy. The code tolerates the table being missing.
CREATE TABLE plug_programmes (
    id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    plug    VARCHAR(40) NOT NULL,
    name    VARCHAR(60) NOT NULL,
    minutes INT NOT NULL,
    kwh     DECIMAL(8,3) NOT NULL,
    KEY idx_pp_user_plug (user_id, plug),
    CONSTRAINT fk_pp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
