USE sistem_piket;

ALTER TABLE users
    MODIFY email VARCHAR(254) NULL;

ALTER TABLE email_notifications
    MODIFY event_type ENUM(
        'account_activation',
        'schedule_assigned',
        'fine_created',
        'payment_confirmed',
        'daily_schedule_reminder'
    ) NOT NULL,
    ADD COLUMN schedule_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD CONSTRAINT fk_email_notification_schedule
        FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
    ADD UNIQUE KEY uq_email_notification_schedule_event (schedule_id, event_type);
