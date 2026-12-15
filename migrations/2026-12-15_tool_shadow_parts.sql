-- Tool targeting: what fills each turn's targeted list (core / matched areas / new / the user's top N, in chars, and each matched area's size), so Insights can
-- show which part to trim. The code works without it (it then records the rest as before).
-- Run once on the server DB (kachowdk_ai), AFTER the deploy:  kdb < migrations/2026-12-15_tool_shadow_parts.sql
ALTER TABLE tool_shadow_log ADD COLUMN parts TEXT NULL AFTER called;
