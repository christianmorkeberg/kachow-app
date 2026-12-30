-- A private drawing can now be marked as kørepenge (mileage paid out to the owner) for a period, so "what is owed" = business driving deduction − what has been drawn for it.
-- Old rows stay as they are (NULL = an ordinary drawing). The code works without these columns until this has been run (the period then only lives in the note).
ALTER TABLE owner_draws
    ADD COLUMN kind VARCHAR(20) NULL AFTER note,
    ADD COLUMN period_from DATE NULL AFTER kind,
    ADD COLUMN period_to DATE NULL AFTER period_from,
    ADD INDEX idx_draws_kind (user_id, kind, period_from);
