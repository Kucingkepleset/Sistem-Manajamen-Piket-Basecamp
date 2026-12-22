<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

function sendAppEmail(string $recipient, string $subject, string $message): bool
{
    $host = trim((string)(getenv('MAIL_HOST') ?: ''));
    $from = trim((string)(getenv('MAIL_FROM') ?: ''));
    if ($host === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        error_log('Email delivery is not configured: MAIL_HOST and MAIL_FROM are required.');
        return false;
    }

    $mailer = new PHPMailer(true);
    try {
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->Port = (int)(getenv('MAIL_PORT') ?: 587);
        $mailer->SMTPAuth = (string)(getenv('MAIL_USERNAME') ?: '') !== '';
        $mailer->Timeout = 10;
        if ($mailer->SMTPAuth) {
            $mailer->Username = (string)getenv('MAIL_USERNAME');
            $mailer->Password = (string)getenv('MAIL_PASSWORD');
            if ($mailer->Password === '') {
                throw new RuntimeException('MAIL_PASSWORD is required when MAIL_USERNAME is set.');
            }
        }
        $encryption = strtolower((string)(getenv('MAIL_ENCRYPTION') ?: 'tls'));
        if ($encryption === 'tls') {
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encryption === 'ssl') {
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($encryption !== 'none') {
            throw new RuntimeException('MAIL_ENCRYPTION must be tls, ssl, or none.');
        }
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($from, (string)(getenv('MAIL_FROM_NAME') ?: 'SI PIKET Basecamp'));
        $mailer->addAddress($recipient);
        $mailer->isHTML(false);
        $mailer->Subject = $subject;
        $mailer->Body = $message;
        $mailer->send();
        return true;
    } catch (Throwable $exception) {
        error_log('Email delivery failed: ' . $exception->getMessage());
        return false;
    }
}

function queueTodayDutyReminders(PDO $pdo): int
{
    $stmt = $pdo->prepare(
        "SELECT s.id AS schedule_id, u.id AS user_id, u.email, m.name, s.duty_date
         FROM schedules s
         JOIN members m ON m.id = s.member_id
         JOIN users u ON u.member_id = m.id AND u.role = 'member'
         WHERE s.duty_date = ? AND s.status = 'scheduled' AND m.status = 'Aktif'
           AND u.email IS NOT NULL AND u.email <> ''"
    );
    $stmt->execute([date('Y-m-d')]);
    $queue = $pdo->prepare(
        "INSERT INTO email_notifications (user_id, schedule_id, recipient_email, event_type, payload)
         VALUES (?, ?, ?, 'daily_schedule_reminder', ?)
         ON DUPLICATE KEY UPDATE id = id"
    );
    $queued = 0;
    foreach ($stmt->fetchAll() as $schedule) {
        $queue->execute([
            $schedule['user_id'],
            $schedule['schedule_id'],
            $schedule['email'],
            json_encode([
                'name' => $schedule['name'],
                'date' => $schedule['duty_date'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $queued += $queue->rowCount() === 1 ? 1 : 0;
    }
    return $queued;
}

function sendQueuedEmails(PDO $pdo, int $limit = 50): int
{
    $stmt = $pdo->prepare("SELECT id, recipient_email, event_type, payload FROM email_notifications WHERE status = 'queued' ORDER BY id LIMIT ?");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $sent = 0;
    $markSent = $pdo->prepare("UPDATE email_notifications SET status = 'sent', sent_at = NOW() WHERE id = ? AND status = 'queued'");
    foreach ($stmt->fetchAll() as $notification) {
        $payload = json_decode($notification['payload'], true) ?: [];
        [$subject, $message] = match ($notification['event_type']) {
            'schedule_assigned' => [
                'Jadwal piket baru',
                'Kamu mendapat jadwal piket pada: ' . implode(', ', $payload['dates'] ?? []) . '.',
            ],
            'daily_schedule_reminder' => [
                'Pengingat jadwal piket hari ini',
                'Halo ' . ($payload['name'] ?? 'Anggota') . ", kamu memiliki jadwal piket hari ini (" .
                    ($payload['date'] ?? date('Y-m-d')) . "). Silakan selesaikan piket dan unggah bukti sebelum pukul 00.00 WIB.",
            ],
            'fine_created' => [
                'Informasi denda piket',
                'Denda dicatat: ' . ($payload['reason'] ?? '-') . ' sebesar Rp' . number_format((int)($payload['amount'] ?? 0), 0, ',', '.') . '.',
            ],
            'payment_confirmed' => [
                'Pembayaran denda dikonfirmasi',
                'Pembayaran sebesar Rp' . number_format((int)($payload['amount'] ?? 0), 0, ',', '.') . ' telah dicatat.',
            ],
            default => ['Notifikasi SI PIKET Basecamp', 'Ada pembaruan pada akun Anda.'],
        };
        if (sendAppEmail($notification['recipient_email'], $subject, $message)) {
            $markSent->execute([$notification['id']]);
            $sent++;
        }
    }
    return $sent;
}