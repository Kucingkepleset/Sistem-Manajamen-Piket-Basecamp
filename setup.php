<?php
declare(strict_types=1);

require_once __DIR__ . '/api/config.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Jalankan setup ini dari terminal/CLI, bukan melalui browser.\n");
}

$pdo = db();
if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
    exit("Setup dibatalkan: akun sudah tersedia. Tidak ada data yang diubah.\n");
}

$adminLogin = strtolower(trim((string)(getenv('ADMIN_LOGIN') ?: 'admin')));
$adminEmail = strtolower(trim((string)(getenv('ADMIN_EMAIL') ?: '')));
$adminPassword = (string)(getenv('ADMIN_PASSWORD') ?: '');
if (strlen($adminLogin) < 3 || strlen($adminLogin) > 120 ||
    ($adminEmail !== '' && !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) ||
    strlen($adminPassword) < 12 || strlen($adminPassword) > 255) {
    exit("Atur ADMIN_LOGIN, ADMIN_EMAIL opsional, dan ADMIN_PASSWORD (minimal 12 karakter) sebelum menjalankan setup.\n");
}

$pdo->beginTransaction();
try {
    $userInsert = $pdo->prepare('INSERT INTO users (login_identifier, email, password_hash, role, member_id) VALUES (?, ?, ?, ?, NULL)');
    $userInsert->execute([$adminLogin, $adminEmail ?: null, password_hash($adminPassword, PASSWORD_DEFAULT), 'admin']);
    $pdo->commit();
    echo "Setup selesai. Akun administrator dibuat dengan login '{$adminLogin}'" . ($adminEmail ? " dan email {$adminEmail}" : '') . ".\n";
} catch (Throwable $exception) {
    $pdo->rollBack();
    throw $exception;
}
