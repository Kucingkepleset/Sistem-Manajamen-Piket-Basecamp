USE sistem_piket;

ALTER TABLE users
    ADD COLUMN login_identifier VARCHAR(120) NULL AFTER id,
    MODIFY email VARCHAR(254) NULL;

UPDATE users u
LEFT JOIN members m ON m.id = u.member_id
SET u.login_identifier = CASE
    WHEN u.role = 'admin' THEN 'admin'
    ELSE LOWER(TRIM(m.nim))
END
WHERE u.login_identifier IS NULL OR u.login_identifier = '';

ALTER TABLE users
    MODIFY login_identifier VARCHAR(120) NOT NULL,
    ADD UNIQUE KEY uq_users_login_identifier (login_identifier);
