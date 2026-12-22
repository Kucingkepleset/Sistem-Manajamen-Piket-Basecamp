<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/api/config.php';

$host = getenv('DB_HOST') ?: '';
if ($host === '') {
    fwrite(STDOUT, "[init_db] DB_HOST tidak diatur, melewati inisialisasi database.\n");
    exit(0);
}

$maxAttempts = 15;
$pdo = null;
for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
    try {
        $pdo = db();
        break;
    } catch (Throwable $e) {
        fwrite(STDERR, "[init_db] Menunggu MySQL ({$attempt}/{$maxAttempts}): {$e->getMessage()}\n");
        sleep(2);
    }
}

if (!$pdo instanceof PDO) {
    fwrite(STDERR, "[init_db] Gagal terhubung ke MySQL setelah {$maxAttempts} percobaan.\n");
    exit(1);
}

$schemaPath = dirname(__DIR__) . '/database/schema.sql';
$sql = file_get_contents($schemaPath);
if ($sql === false) {
    fwrite(STDERR, "[init_db] Tidak dapat membaca {$schemaPath}.\n");
    exit(1);
}

// Hapus CREATE DATABASE / USE agar kompatibel dengan database managed (mis. Railway/Render)
$sql = preg_replace('/^\s*CREATE\s+DATABASE\b.*?;\s*/ims', '', $sql) ?? $sql;
$sql = preg_replace('/^\s*USE\s+[^;]+;\s*/im', '', $sql) ?? $sql;

$statements = array_filter(array_map('trim', explode(';', $sql)));
foreach ($statements as $statement) {
    $pdo->exec($statement);
}
fwrite(STDOUT, "[init_db] Skema database siap.\n");

// Jalankan setup admin otomatis jika belum ada user dan ADMIN_PASSWORD diisi
$userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$adminPassword = (string)(getenv('ADMIN_PASSWORD') ?: '');
if ($userCount === 0 && $adminPassword !== '') {
    fwrite(STDOUT, "[init_db] Membuat akun admin awal...\n");
    require dirname(__DIR__) . '/setup.php';
} elseif ($userCount === 0) {
    fwrite(STDOUT, "[init_db] Belum ada akun admin. Atur ADMIN_PASSWORD (>=12 karakter) atau jalankan php setup.php.\n");
}
