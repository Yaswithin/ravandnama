-- LAB ONLY. Synthetic accounts with ids 1..9 (S1b-I, S1b-II, S3). The "hash" is a fixed non-hash placeholder, never a real one.
-- scripts/lab.sh applies this file only to the lab database rn_lab inside the lab containers.
INSERT INTO `users` (`id`, `email`, `password_hash`, `created_at`) VALUES
(1, 'lab-seed-1@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(2, 'lab-seed-2@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(3, 'lab-seed-3@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(4, 'lab-seed-4@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(5, 'lab-seed-5@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(6, 'lab-seed-6@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(7, 'lab-seed-7@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(8, 'lab-seed-8@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00'),
(9, 'lab-seed-9@lab.invalid', 'LAB-NOT-A-REAL-HASH', '2000-01-01 00:00:00');
