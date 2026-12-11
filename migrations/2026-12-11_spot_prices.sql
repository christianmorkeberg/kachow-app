-- The spot prices Energinet publishes once a day (tomorrow's around 13:00), kept here so the Plugs / Electricity cards read them from the database instead of the web service each time.
-- A background job (bin/spot-prices-cron.php, "Spot prices" in the system tasks) fills it from noon and keeps asking every 15 minutes until tomorrow's prices are in.
-- Run AFTER the deploy: kdb < migrations/2026-12-11_spot_prices.sql. The code tolerates the table being missing (it asks the web service live, as before).
CREATE TABLE spot_prices (
    area       VARCHAR(8) NOT NULL,
    slot_utc   DATETIME NOT NULL,               -- start of the 15-minute (or hourly) price slot, UTC
    dkk_mwh    DECIMAL(10,2) NOT NULL,
    fetched_at DATETIME NOT NULL,               -- UTC
    PRIMARY KEY (area, slot_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
