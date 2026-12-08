-- Merge duplicate technicians (MySQL).
--
-- A duplicate is a technician whose name_key is another technician's name_key
-- plus a " (N)" suffix: the "Edwin" / "Edwin (2)" pairs that the unique-names
-- migration (2026_11_01_000010) produced. Only technicians are touched; every
-- other record keeps its row and is simply pointed at the surviving technician.
--
-- Which one survives, per group:
--   1. a live one over a soft-deleted one (somebody already deleted the other),
--   2. then the one without the " (N)" suffix,
--   3. then the lowest id.
-- The survivor then takes any value it lacks from the others (phone, rate,
-- location, ...), is renamed without the " (N)" suffix, and the others are
-- hard-deleted.
--
-- HOW TO RUN: in a client session (Workbench, DBeaver, TablePlus, or `mysql`
-- then `source <this file>`), NOT piped in with `mysql < file`. The script
-- opens a transaction and leaves it open: read the two result sets at the end,
-- then run COMMIT; (or ROLLBACK; to undo everything). If any statement errors,
-- run ROLLBACK; and do not commit. Take a backup first.

SET SQL_SAFE_UPDATES = 0;
START TRANSACTION;

-- 1. Work out the groups --------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS tech_members;
DROP TEMPORARY TABLE IF EXISTS tech_groups;
DROP TEMPORARY TABLE IF EXISTS tech_map;

CREATE TEMPORARY TABLE tech_members AS
SELECT id,
       IF(name_key REGEXP ' [(][0-9]+[)]$',
          LEFT(name_key, CHAR_LENGTH(name_key) - CHAR_LENGTH(SUBSTRING_INDEX(name_key, ' (', -1)) - 2),
          name_key) AS base_key,
       (deleted_at IS NOT NULL) AS is_deleted,
       (name_key REGEXP ' [(][0-9]+[)]$') AS suffixed
FROM technicians
WHERE name_key IS NOT NULL;

CREATE TEMPORARY TABLE tech_groups AS
SELECT base_key,
       CAST(SUBSTRING(MIN(CONCAT(is_deleted, suffixed, LPAD(id, 20, '0'))), 3) AS UNSIGNED) AS keeper_id
FROM tech_members
GROUP BY base_key
HAVING COUNT(*) > 1;

CREATE TEMPORARY TABLE tech_map (
    dup_id    BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    keeper_id BIGINT UNSIGNED NOT NULL
);

INSERT INTO tech_map (dup_id, keeper_id)
SELECT m.id, g.keeper_id
FROM tech_members m
JOIN tech_groups g ON g.base_key = m.base_key
WHERE m.id <> g.keeper_id;

-- RESULT SET 1: what is about to happen (duplicate -> survivor).
SELECT d.id AS dup_id, d.name AS dup_name, d.deleted_at AS dup_deleted_at,
       k.id AS keeper_id, k.name AS keeper_name, k.deleted_at AS keeper_deleted_at
FROM tech_map m
JOIN technicians d ON d.id = m.dup_id
JOIN technicians k ON k.id = m.keeper_id
ORDER BY k.id, d.id;

-- 2. The survivor takes what it lacks from the duplicates -----------------------
UPDATE technicians k
JOIN (
    SELECT m.keeper_id,
           MAX(d.phone)               AS phone,
           MAX(d.contact_person)      AS contact_person,
           MAX(d.hourly_rate)         AS hourly_rate,
           MAX(d.emergency_available) AS emergency_available,
           MAX(d.emergency_notes)     AS emergency_notes,
           MAX(d.user_id)             AS user_id,
           MAX(d.location)            AS location,
           MAX(d.coverage_notes)      AS coverage_notes,
           MAX(d.category_id)         AS category_id
    FROM tech_map m
    JOIN technicians d ON d.id = m.dup_id
    GROUP BY m.keeper_id
) x ON x.keeper_id = k.id
SET k.phone               = COALESCE(k.phone, x.phone),
    k.contact_person      = COALESCE(k.contact_person, x.contact_person),
    k.hourly_rate         = COALESCE(k.hourly_rate, x.hourly_rate),
    k.emergency_available = GREATEST(k.emergency_available, x.emergency_available),
    k.emergency_notes     = COALESCE(k.emergency_notes, x.emergency_notes),
    k.user_id             = COALESCE(k.user_id, x.user_id),
    k.location            = COALESCE(k.location, x.location),
    k.coverage_notes      = COALESCE(k.coverage_notes, x.coverage_notes),
    k.category_id         = COALESCE(k.category_id, x.category_id);

-- 3. Point everything at the survivor -------------------------------------------
-- Tables that restrict deleting a technician (a plain UPDATE: if one of these
-- ever hits a unique key, the statement fails loudly instead of losing data).
UPDATE attendance_entries   t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE pay_entries          t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE daily_pay_lines      t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE daily_pay_payments   t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE part_usages          t JOIN tech_map m ON t.paid_by_technician_id = m.dup_id SET t.paid_by_technician_id = m.keeper_id;
UPDATE stock_movements      t JOIN tech_map m ON t.paid_by_technician_id = m.dup_id SET t.paid_by_technician_id = m.keeper_id;
UPDATE stock_movements      t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE issue_inspections    t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE assignments          t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE trips                t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
-- trip_sessions: one OPEN session per technician is a unique key. If a duplicate
-- and its survivor are both clocked in right now, this fails: close one first.
UPDATE trip_sessions        t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE technician_purchases t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;
UPDATE payments             t JOIN tech_map m ON t.technician_id         = m.dup_id SET t.technician_id         = m.keeper_id;

-- Polymorphic owners (notes and attachments on a technician).
UPDATE notes       t JOIN tech_map m ON t.notable_id   = m.dup_id SET t.notable_id   = m.keeper_id
WHERE t.notable_type   = CONCAT('App', CHAR(92), 'Models', CHAR(92), 'Technician');
UPDATE attachments t JOIN tech_map m ON t.attachable_id = m.dup_id SET t.attachable_id = m.keeper_id
WHERE t.attachable_type = CONCAT('App', CHAR(92), 'Models', CHAR(92), 'Technician');

-- Link tables that are unique per technician. IGNORE skips a row the survivor
-- already has (same ticket issue / issue / store); that leftover row stays on
-- the duplicate and is removed with it in step 4. For abilities that means the
-- survivor's own rating, notes and call-first win over the duplicate's.
UPDATE IGNORE technician_ticket_issue   t JOIN tech_map m ON t.technician_id = m.dup_id SET t.technician_id = m.keeper_id;
UPDATE IGNORE technician_issue_abilities t JOIN tech_map m ON t.technician_id = m.dup_id SET t.technician_id = m.keeper_id;
UPDATE IGNORE store_technician          t JOIN tech_map m ON t.technician_id = m.dup_id SET t.technician_id = m.keeper_id;

-- 4. Delete the duplicates ------------------------------------------------------
-- Every restricting foreign key was repointed above, so this fails (and nothing
-- is lost) only if a table was missed.
DELETE FROM technicians WHERE id IN (SELECT dup_id FROM tech_map);

-- 5. Survivors lose the " (N)" suffix --------------------------------------------
-- Safe now: the rows holding the clean name (live or soft-deleted) are gone.
UPDATE technicians t
JOIN (SELECT DISTINCT keeper_id FROM tech_map) k ON k.keeper_id = t.id
SET t.name     = LEFT(t.name,     CHAR_LENGTH(t.name)     - CHAR_LENGTH(SUBSTRING_INDEX(t.name,     ' (', -1)) - 2),
    t.name_key = LEFT(t.name_key, CHAR_LENGTH(t.name_key) - CHAR_LENGTH(SUBSTRING_INDEX(t.name_key, ' (', -1)) - 2)
WHERE t.name_key REGEXP ' [(][0-9]+[)]$';

-- RESULT SET 2: duplicates still left. Must be EMPTY before you COMMIT.
SELECT s.id, s.name
FROM technicians s
JOIN technicians b
  ON b.name_key = LEFT(s.name_key, CHAR_LENGTH(s.name_key) - CHAR_LENGTH(SUBSTRING_INDEX(s.name_key, ' (', -1)) - 2)
WHERE s.name_key REGEXP ' [(][0-9]+[)]$';

DROP TEMPORARY TABLE tech_map;
DROP TEMPORARY TABLE tech_groups;
DROP TEMPORARY TABLE tech_members;

-- Review the two result sets, then run ONE of:
--   COMMIT;
--   ROLLBACK;
