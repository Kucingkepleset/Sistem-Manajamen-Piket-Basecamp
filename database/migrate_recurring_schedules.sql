USE sistem_piket;

CREATE TABLE schedule_series (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    member_id BIGINT UNSIGNED NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    repeat_every_days SMALLINT UNSIGNED NOT NULL DEFAULT 14,
    created_by BIGINT UNSIGNED NOT NULL,
    cancelled_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_series_member FOREIGN KEY (member_id) REFERENCES members(id) ON DELETE CASCADE,
    CONSTRAINT fk_series_creator FOREIGN KEY (created_by) REFERENCES users(id),
    INDEX idx_series_member (member_id, start_date, end_date)
) ENGINE=InnoDB;

ALTER TABLE schedules
    ADD COLUMN series_id BIGINT UNSIGNED NULL AFTER member_id,
    ADD CONSTRAINT fk_schedules_series
        FOREIGN KEY (series_id) REFERENCES schedule_series(id) ON DELETE SET NULL;
