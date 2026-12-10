-- Full current schema. Import this first, then seed.sql.
-- An existing database is brought up to date with the files in migrations/ instead.
SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS `lab_management`
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;

USE `lab_management`;

CREATE TABLE `users` (
  `user_id`           INT          NOT NULL AUTO_INCREMENT,
  `username`          VARCHAR(50)  NOT NULL,
  `email`             VARCHAR(100) NOT NULL,
  `password_hash`     VARCHAR(255) NOT NULL,
  `role`              ENUM('Admin', 'Researcher', 'Student') NOT NULL DEFAULT 'Student',
  `status`            ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `password_version`  INT          NOT NULL DEFAULT 0,
  `max_booking_hours` INT          NOT NULL DEFAULT 4,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `equipment` (
  `equipment_id` INT          NOT NULL AUTO_INCREMENT,
  `name`         VARCHAR(100) NOT NULL,
  `asset_tag`    VARCHAR(50)  NOT NULL,
  `category`     VARCHAR(50)  NOT NULL,
  `status`       ENUM('Available', 'Maintenance', 'Decommissioned') NOT NULL DEFAULT 'Available',
  `location`     VARCHAR(100) NOT NULL,
  PRIMARY KEY (`equipment_id`),
  UNIQUE KEY `uq_equipment_asset_tag` (`asset_tag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `reservations` (
  `reservation_id`   INT       NOT NULL AUTO_INCREMENT,
  `user_id`          INT       NOT NULL,
  `equipment_id`     INT       NOT NULL,
  `start_time`       DATETIME  NOT NULL,
  `end_time`         DATETIME  NOT NULL,
  `purpose`          TEXT      NOT NULL,
  `status`           ENUM('Pending', 'Approved', 'Rejected', 'Cancelled') NOT NULL DEFAULT 'Pending',
  `rejection_reason` TEXT      NULL DEFAULT NULL,
  `reviewed_by`      INT       NULL DEFAULT NULL,
  `reviewed_at`      DATETIME  NULL DEFAULT NULL,
  `cancelled_at`     DATETIME  NULL DEFAULT NULL,
  `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`reservation_id`),
  KEY `idx_reservations_user` (`user_id`),
  KEY `idx_reservations_equipment_time` (`equipment_id`, `start_time`, `end_time`),
  KEY `idx_reservations_reviewed_by` (`reviewed_by`),

  CONSTRAINT `fk_reservations_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
    ON DELETE RESTRICT,

  CONSTRAINT `fk_reservations_equipment`
    FOREIGN KEY (`equipment_id`) REFERENCES `equipment` (`equipment_id`)
    ON DELETE RESTRICT,

  CONSTRAINT `fk_reservations_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`user_id`)
    ON DELETE RESTRICT,

  CONSTRAINT `chk_reservations_times`
    CHECK (`end_time` > `start_time`),

  CONSTRAINT `chk_reservations_rejection_reason`
    CHECK (`status` <> 'Rejected' OR `rejection_reason` IS NOT NULL),

  CONSTRAINT `chk_reservations_cancelled_at`
    CHECK (`status` <> 'Cancelled' OR `cancelled_at` IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
