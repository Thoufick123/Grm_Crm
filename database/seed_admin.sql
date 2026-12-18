INSERT INTO `users` (`id`, `username`, `password`, `name`, `role`, `avatar`, `status`)
VALUES ('admin', 'admin', '$2y$10$YNqLtbhM2ZNScSxlluTFk.O6zJl7hTaAXNxwNXz4NhdOkRIF/jOcu', 'Super Admin', 'admin', 'SA', 'ACTIVE')
ON DUPLICATE KEY UPDATE
  `username` = 'admin',
  `password` = '$2y$10$YNqLtbhM2ZNScSxlluTFk.O6zJl7hTaAXNxwNXz4NhdOkRIF/jOcu',
  `role` = 'admin',
  `status` = 'ACTIVE';