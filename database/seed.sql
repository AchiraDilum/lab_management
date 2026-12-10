-- Sample data for a fresh database. Import schema.sql first.
-- The seeded admin must change their password at first sign-in (must_change_password = 1).
SET NAMES utf8mb4;

USE `lab_management`;

INSERT INTO `users` (`user_id`, `username`, `email`, `password_hash`, `role`, `status`, `must_change_password`, `max_booking_hours`) VALUES
(1, 'admin',       'admin@lab.local',       '$2y$10$VPcxs2shAtjYcjKnxhAy.Okv3jIt.WJWEO/WmzA/MW5kZ.cnLKjw.', 'Admin',      'Active', 1, 0),
(2, 'researcher1', 'researcher1@lab.local', '$2y$10$Bl4iUyWT4gKXJbG10UMA1.2ztorWFR78Ki6FEwwb8Z4CP0Skp5RYG', 'Researcher', 'Active', 0, 12),
(3, 'student1',    'student1@lab.local',    '$2y$10$wEQcCmTaJWS0HFUxGfrd5uPWx3imfxn.hHeKY9NhAjZJxU7UCc15e', 'Student',    'Active', 0, 4);

INSERT INTO `equipment` (`equipment_id`, `name`, `asset_tag`, `category`, `status`, `location`) VALUES
(1, 'Confocal Microscope',      'LAB-0001', 'Microscopy',         'Available',   'Lab A - Room 101'),
(2, 'Refrigerated Centrifuge',  'LAB-0002', 'Sample Preparation', 'Available',   'Lab A - Room 102'),
(3, 'PCR Thermal Cycler',       'LAB-0003', 'Molecular Biology',  'Available',   'Lab B - Room 201'),
(4, 'UV-Vis Spectrophotometer', 'LAB-0004', 'Analytical',         'Maintenance', 'Lab B - Room 203'),
(5, 'Fume Hood',                'LAB-0005', 'Safety',             'Available',   'Lab C - Room 301');

INSERT INTO `reservations`
  (`reservation_id`, `user_id`, `equipment_id`, `start_time`, `end_time`, `purpose`, `status`, `rejection_reason`, `reviewed_by`, `reviewed_at`) VALUES
(1, 2, 1, '2026-11-20 09:00:00', '2026-11-20 12:00:00', 'Imaging fixed cell samples for project X.',    'Approved', NULL, 1, '2026-11-11 10:00:00'),
(2, 3, 2, '2026-11-21 14:00:00', '2026-11-21 16:00:00', 'Spin down samples for lab practical.',         'Pending',  NULL, NULL, NULL),
(3, 3, 1, '2026-11-22 13:00:00', '2026-11-22 14:00:00', 'Practice imaging for coursework.',             'Rejected', 'Microscope training is required before booking.', 1, '2026-11-11 10:05:00');
