<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Jalankan melalui CLI atau Task Scheduler.\n");
}

date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/duties.php';
require_once __DIR__ . '/mail.php';

try {
    $count = processOverdueDuties(db());
    $queued = queueTodayDutyReminders(db());
    $sent = sendQueuedEmails(db());
    echo "Piket terlewat diproses: {$count}; pengingat piket ditambahkan: {$queued}; email notifikasi terkirim: {$sent}.\n";
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    fwrite(STDERR, "Pemrosesan denda otomatis gagal: {$exception->getMessage()}\n");
    exit(1);
}
