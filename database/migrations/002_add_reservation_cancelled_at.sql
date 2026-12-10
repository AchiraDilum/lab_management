-- Adds reservations.cancelled_at for databases created before requesters could cancel their own requests.
-- A Student or Researcher can cancel an upcoming Pending or Approved request from their request history;
-- the time they did it is stored here, and a CHECK requires it on every Cancelled row.
USE `lab_management`;

ALTER TABLE `reservations`
  ADD COLUMN `cancelled_at` DATETIME NULL DEFAULT NULL AFTER `reviewed_at`;

-- Nothing in the app set 'Cancelled' before this column existed, but give any hand-edited row a value
-- so the CHECK below can be added.
UPDATE `reservations`
   SET `cancelled_at` = COALESCE(`reviewed_at`, `created_at`)
 WHERE `status` = 'Cancelled' AND `cancelled_at` IS NULL;

ALTER TABLE `reservations`
  ADD CONSTRAINT `chk_reservations_cancelled_at`
    CHECK (`status` <> 'Cancelled' OR `cancelled_at` IS NOT NULL);
