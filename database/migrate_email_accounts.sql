USE sistem_piket;

ALTER TABLE members
    MODIFY nim VARCHAR(40) NULL,
    MODIFY department VARCHAR(80) NOT NULL DEFAULT '';

ALTER TABLE users ADD COLUMN email VARCHAR(254) NULL AFTER id;

UPDATE users u
LEFT JOIN members m ON m.id = u.member_id
SET u.email = CASE
    WHEN u.role = 'admin' THEN CONCAT('admin+', u.id, '@localhost.invalid')
    ELSE CONCAT('member+', COALESCE(m.nim, u.id), '@legacy.invalid')
END;

ALTER TABLE users
    MODIFY email VARCHAR(254) NOT NULL,
    MODIFY password_hash VARCHAR(255) NULL,
    ADD UNIQUE KEY uq_users_email (email),
    DROP INDEX username,
    DROP COLUMN username;

UPDATE users SET password_hash = NULL WHERE role = 'member';

CREATE TABLE activation_tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_activation_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_activation_user (user_id, used_at, expires_at)
) ENGINE=InnoDB;

CREATE TABLE remember_tokens (
    selector CHAR(24) PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_remember_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_remember_user (user_id),
    INDEX idx_remember_expiry (expires_at)
) ENGINE=InnoDB;

CREATE TABLE email_notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    recipient_email VARCHAR(254) NOT NULL,
    event_type ENUM('account_activation', 'schedule_assigned', 'fine_created', 'payment_confirmed') NOT NULL,
    payload JSON NOT NULL,
    status ENUM('queued', 'sent', 'failed') NOT NULL DEFAULT 'queued',
    sent_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_email_notification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_email_notification_queue (status, created_at)
) ENGINE=InnoDB;

ALTER TABLE users DROP FOREIGN KEY fk_users_member;
ALTER TABLE users ADD CONSTRAINT fk_users_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT;

ALTER TABLE schedule_series DROP FOREIGN KEY fk_series_member;
ALTER TABLE schedule_series ADD CONSTRAINT fk_series_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT;

ALTER TABLE schedules DROP FOREIGN KEY fk_schedules_member;
ALTER TABLE schedules ADD CONSTRAINT fk_schedules_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT;

ALTER TABLE fines DROP FOREIGN KEY fk_fines_member;
ALTER TABLE fines DROP FOREIGN KEY fk_fines_schedule;
ALTER TABLE fines
    ADD CONSTRAINT fk_fines_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_fines_schedule FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE RESTRICT;

ALTER TABLE payments DROP FOREIGN KEY fk_payments_fine;
ALTER TABLE payments ADD CONSTRAINT fk_payments_fine FOREIGN KEY (fine_id) REFERENCES fines(id) ON DELETE RESTRICT;