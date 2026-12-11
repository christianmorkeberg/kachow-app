-- The tariffs and the electricity tax Energinet publishes (grid tariff, system and transmission tariff, elafgift), kept here so the cards read them from the database
-- instead of the web service. They change a few times a year; every row carries its validity period, and a fetch already includes the periods announced ahead.
-- The "Spot prices" job (bin/spot-prices-cron.php) refreshes them when no stored rate covers today or the copy is over two weeks old.
-- Run AFTER the deploy: kdb < migrations/2026-12-11_tariff_rates.sql. The code tolerates the table being missing (it keeps them in a temp file, as before).
CREATE TABLE tariff_rates (
    gln        VARCHAR(20) NOT NULL,            -- the charge owner (grid company, Energinet)
    code       VARCHAR(20) NOT NULL,            -- charge type code, e.g. DT_C_01
    valid_from DATETIME NOT NULL,               -- Danish local time
    valid_to   DATETIME NOT NULL,               -- Danish local time, 9999-12-31 = open ended
    prices     TEXT NOT NULL,                   -- JSON list of 24 DKK/kWh excl. VAT (hour of day); a flat charge only has the first
    fetched_at DATETIME NOT NULL,               -- UTC
    PRIMARY KEY (gln, code, valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
