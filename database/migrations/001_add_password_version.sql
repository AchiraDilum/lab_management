-- Adds users.password_version for databases created before it was in lab_management.sql.
-- The counter goes up on every password change. Sessions carry the value they signed in with,
-- and a session whose value no longer matches is signed out.
USE `lab_management`;

ALTER TABLE `users`
  ADD COLUMN `password_version` INT NOT NULL DEFAULT 0 AFTER `must_change_password`;
