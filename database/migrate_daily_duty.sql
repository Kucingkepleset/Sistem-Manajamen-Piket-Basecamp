USE sistem_piket;

-- Before migrating an existing database, create a backup with mysqldump.
-- Keep the completed record if legacy shifts created duplicate member/date rows.
DELETE older
FROM schedules AS older
JOIN schedules AS newer
  ON newer.member_id = older.member_id
 AND newer.duty_date = older.duty_date
 AND (
      (newer.status = 'completed' AND older.status <> 'completed')
      OR (newer.status = older.status AND newer.id > older.id)
 );

ALTER TABLE schedules
    MODIFY status ENUM('scheduled', 'completed', 'missed') NOT NULL DEFAULT 'scheduled',
    DROP INDEX uq_member_shift,
    DROP COLUMN shift,
    ADD UNIQUE KEY uq_member_date (member_id, duty_date);

ALTER TABLE fines
    ADD COLUMN schedule_id BIGINT UNSIGNED NULL UNIQUE AFTER member_id,
    ADD CONSTRAINT fk_fines_schedule
        FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE;
