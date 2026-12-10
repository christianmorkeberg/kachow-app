-- A notification type can ALSO show as an orange banner at the top of the app for as long as the problem lasts (tracking stopped, home agent offline).
-- Off unless the user asks for it (the assistant's set_notification_banner). Run AFTER the deploy: kdb < migrations/2026-12-10_notification_banner.sql
-- The code tolerates the column being missing (no banners).
ALTER TABLE notification_prefs ADD COLUMN banner TINYINT(1) NOT NULL DEFAULT 0 AFTER enabled;
