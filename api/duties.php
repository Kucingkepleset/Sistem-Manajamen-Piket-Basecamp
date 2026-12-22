<?php
declare(strict_types=1);

function processOverdueDuties(PDO $pdo): int
{
    $pdo->beginTransaction();
    try {
        $overdue = $pdo->query(
            "SELECT s.id, s.member_id, s.duty_date, m.name
             FROM schedules s
             JOIN members m ON m.id = s.member_id
             WHERE s.duty_date < CURDATE() AND s.status = 'scheduled'
             ORDER BY s.duty_date, s.id
             FOR UPDATE"
        )->fetchAll();
        $fineInsert = $pdo->prepare(
            'INSERT IGNORE INTO fines (member_id, schedule_id, reason, amount) VALUES (?, ?, ?, 10000)'
        );
        $markMissed = $pdo->prepare("UPDATE schedules SET status = 'missed' WHERE id = ? AND status = 'scheduled'");
        $activityInsert = $pdo->prepare('INSERT INTO activities (description) VALUES (?)');
        $processed = 0;
        foreach ($overdue as $duty) {
            $markMissed->execute([$duty['id']]);
            if ($markMissed->rowCount() !== 1) {
                continue;
            }
            $fineInsert->execute([
                $duty['member_id'],
                $duty['id'],
                'Tidak melaksanakan piket tanggal ' . date('d/m/Y', strtotime($duty['duty_date'])),
            ]);
            $activityInsert->execute([
                $duty['name'] . ' tidak melaksanakan piket tanggal ' .
                date('d/m/Y', strtotime($duty['duty_date'])) . ' dan dikenakan denda Rp10.000',
            ]);
            $processed++;
        }
        $pdo->commit();
        return $processed;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
