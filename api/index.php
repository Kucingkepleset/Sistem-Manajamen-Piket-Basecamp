<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/duties.php';
require_once __DIR__ . '/mail.php';

function isHttpsRequest(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $forwardedProto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    return $forwardedProto === 'https';
}

ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true,
    'secure' => isHttpsRequest(),
    'samesite' => 'Lax',
]);
session_start();
date_default_timezone_set('Asia/Jakarta');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function input(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            respond(['error' => 'Format JSON tidak valid.'], 400);
        }
        return $data;
    }
    return $_POST;
}

function requireUser(): array
{
    if (empty($_SESSION['user'])) {
        respond(['error' => 'Silakan masuk terlebih dahulu.'], 401);
    }
    return $_SESSION['user'];
}

function requireAdmin(array $user): void
{
    if ($user['role'] !== 'admin') {
        respond(['error' => 'Akses hanya tersedia untuk administrator.'], 403);
    }
}

function requireCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        respond(['error' => 'Token keamanan tidak valid. Muat ulang halaman dan coba lagi.'], 419);
    }
}

function setRememberCookie(string $value, int $expires): void
{
    setcookie('piket_remember', $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clearRememberToken(PDO $pdo): void
{
    $parts = explode(':', (string)($_COOKIE['piket_remember'] ?? ''), 2);
    if (count($parts) === 2) {
        $pdo->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$parts[0]]);
    }
    setRememberCookie('', time() - 3600);
    unset($_COOKIE['piket_remember']);
}

function issueRememberToken(PDO $pdo, int $userId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + 60 * 60 * 24 * 30;
    $pdo->prepare('INSERT INTO remember_tokens (selector, user_id, token_hash, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([$selector, $userId, hash('sha256', $validator), date('Y-m-d H:i:s', $expires)]);
    setRememberCookie($selector . ':' . $validator, $expires);
}

function restoreRememberedSession(PDO $pdo): void
{
    $parts = explode(':', (string)($_COOKIE['piket_remember'] ?? ''), 2);
    if (count($parts) !== 2 || !preg_match('/^[a-f0-9]{24}$/', $parts[0]) || !preg_match('/^[a-f0-9]{64}$/', $parts[1])) {
        if (isset($_COOKIE['piket_remember'])) {
            clearRememberToken($pdo);
        }
        return;
    }
    $stmt = $pdo->prepare(
        "SELECT r.token_hash, u.id, u.role, u.member_id, m.name, m.nim, m.department, u.email
         FROM remember_tokens r JOIN users u ON u.id = r.user_id
         LEFT JOIN members m ON m.id = u.member_id
         WHERE r.selector = ? AND r.expires_at > NOW()
           AND (u.role = 'admin' OR m.status = 'Aktif')"
    );
    $stmt->execute([$parts[0]]);
    $account = $stmt->fetch();
    if (!$account || !hash_equals($account['token_hash'], hash('sha256', $parts[1]))) {
        clearRememberToken($pdo);
        return;
    }
    $pdo->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$parts[0]]);
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id' => (int)$account['id'], 'name' => $account['name'] ?: 'Administrator',
        'email' => $account['email'], 'nim' => $account['nim'], 'department' => $account['department'],
        'role' => $account['role'], 'member_id' => $account['member_id'] ? (int)$account['member_id'] : null,
    ];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    issueRememberToken($pdo, (int)$account['id']);
}

function createActivationToken(PDO $pdo, int $userId): string
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE activation_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
        ->execute([$userId]);
    $pdo->prepare('INSERT INTO activation_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 48 HOUR))')
        ->execute([$userId, hash('sha256', $token)]);
    return $token;
}

function queueEmailNotification(PDO $pdo, int $userId, ?string $email, string $eventType, array $payload): void
{
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $pdo->prepare(
        "INSERT INTO email_notifications (user_id, recipient_email, event_type, payload)
         VALUES (?, ?, ?, ?)"
    )->execute([$userId, $email, $eventType, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}

function formattedMoney(int $amount): string
{
    return 'Rp' . number_format($amount, 0, ',', '.');
}

function parseIsoDate(string $date): ?DateTimeImmutable
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date ? $parsed : null;
}

function recurringDates(string $start, string $end, int $intervalDays = 14): array
{
    $dates = [];
    $lastDate = new DateTimeImmutable($end);
    for ($date = new DateTimeImmutable($start); $date <= $lastDate; $date = $date->modify("+{$intervalDays} days")) {
        $dates[] = $date->format('Y-m-d');
    }
    return $dates;
}

function scheduleRows(PDO $pdo, ?string $date = null, ?int $memberId = null): array
{
    $sql = "SELECT s.id, s.series_id, s.duty_date, s.status, s.proof_path, s.completed_at,
                   m.id AS member_id, m.name, m.nim, m.department
            FROM schedules s JOIN members m ON m.id = s.member_id";
    $params = [];
    if ($date !== null && $date !== '') {
        $sql .= ' WHERE s.duty_date = ?';
        $params[] = $date;
    }
    if ($memberId !== null) {
        $sql .= $params ? ' AND s.member_id = ?' : ' WHERE s.member_id = ?';
        $params[] = $memberId;
    }
    $sql .= ' ORDER BY s.duty_date DESC, m.name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_map(static function (array $row): array {
        return [
            'id' => (int)$row['id'],
            'series_id' => $row['series_id'] !== null ? (int)$row['series_id'] : null,
            'tanggal' => date('d M Y', strtotime($row['duty_date'])),
            'tanggal_iso' => $row['duty_date'],
            'nama' => $row['name'],
            'nim' => $row['nim'],
            'member_id' => (int)$row['member_id'],
            'status' => match ($row['status']) {
                'completed' => 'Sudah Piket',
                'missed' => 'Tidak Piket',
                default => 'Belum Piket',
            },
            'bukti' => $row['proof_path'],
            'jamSelesai' => $row['completed_at'] ? date('H.i', strtotime($row['completed_at'])) : null,
        ];
    }, $stmt->fetchAll());
}

function bootstrapData(PDO $pdo, array $user): array
{
    $profileQuery = $pdo->prepare(
        'SELECT u.email, u.role, u.member_id, m.name, m.nim, m.department
         FROM users u LEFT JOIN members m ON m.id = u.member_id WHERE u.id = ?'
    );
    $profileQuery->execute([$user['id']]);
    $profile = $profileQuery->fetch();
    if (!$profile || ($profile['role'] === 'member' && !$profile['member_id'])) {
        respond(['error' => 'Akun tidak lagi memiliki profil anggota yang valid.'], 401);
    }
    $user = [
        'id' => (int)$user['id'],
        'name' => $profile['name'] ?: 'Administrator',
        'email' => $profile['email'],
        'nim' => $profile['nim'],
        'department' => $profile['department'],
        'role' => $profile['role'],
        'member_id' => $profile['member_id'] ? (int)$profile['member_id'] : null,
    ];
    $_SESSION['user'] = $user;

    if ($user['role'] === 'member') {
        $memberQuery = $pdo->prepare("SELECT m.id, m.name, m.nim, m.department, m.status, u.email FROM members m JOIN users u ON u.member_id = m.id WHERE m.id = ? ORDER BY m.name");
        $memberQuery->execute([$user['member_id']]);
        $members = $memberQuery->fetchAll();
    } else {
        $members = $pdo->query("SELECT m.id, m.name, m.nim, m.department, m.status, u.email FROM members m JOIN users u ON u.member_id = m.id ORDER BY m.name")->fetchAll();
    }
    foreach ($members as &$member) {
        $member['id'] = (int)$member['id'];
    }
    unset($member);

    $memberId = $user['role'] === 'member' ? (int)$user['member_id'] : null;
    $schedules = scheduleRows($pdo, null, $memberId);
    $today = date('Y-m-d');
    $todaySchedules = array_values(array_filter($schedules, static fn(array $s): bool => $s['tanggal_iso'] === $today));
    if ($user['role'] === 'member') {
        $fineQuery = $pdo->prepare(
            "SELECT f.id, f.reason, f.amount, f.member_id, m.name
             FROM fines f JOIN members m ON m.id = f.member_id WHERE f.member_id = ? ORDER BY f.created_at DESC"
        );
        $fineQuery->execute([$user['member_id']]);
        $fines = $fineQuery->fetchAll();
    } else {
        $fines = $pdo->query(
            "SELECT f.id, f.reason, f.amount, f.member_id, m.name
             FROM fines f JOIN members m ON m.id = f.member_id ORDER BY f.created_at DESC"
        )->fetchAll();
    }
    $fineData = [];
    foreach ($fines as $fine) {
        $paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE fine_id = ?');
        $paidStmt->execute([$fine['id']]);
        $paid = (int)$paidStmt->fetchColumn();
        $amount = (int)$fine['amount'];
        $fineData[] = [
            'id' => (int)$fine['id'], 'anggota' => $fine['name'], 'member_id' => (int)$fine['member_id'],
            'alasan' => $fine['reason'], 'nominal' => formattedMoney($amount),
            'amount' => $amount, 'paid' => $paid, 'status' => $paid >= $amount ? 'Lunas' : 'Belum Lunas',
        ];
    }
    $todaySchedules = array_map(static function (array $schedule) use ($fineData): array {
        $balance = array_sum(array_map(
            static fn(array $fine): int => $fine['member_id'] === $schedule['member_id'] ? max(0, $fine['amount'] - $fine['paid']) : 0,
            $fineData
        ));
        $schedule['denda'] = $balance > 0 ? formattedMoney($balance) : '-';
        return $schedule;
    }, $todaySchedules);

    $paymentTransactions = [];
    $paymentTransactionQuery = $pdo->query(
        'SELECT p.id, p.fine_id, p.amount, p.created_at, f.member_id, m.name, f.reason
         FROM payments p JOIN fines f ON f.id = p.fine_id JOIN members m ON m.id = f.member_id
         ORDER BY p.created_at DESC, p.id DESC'
    );
    foreach ($paymentTransactionQuery->fetchAll() as $payment) {
        $paymentTransactions[] = [
            'id' => (int)$payment['id'], 'fine_id' => (int)$payment['fine_id'],
            'member_id' => (int)$payment['member_id'], 'anggota' => $payment['name'],
            'alasan' => $payment['reason'], 'amount' => (int)$payment['amount'],
            'tanggal' => date('d M Y H:i', strtotime($payment['created_at'])),
        ];
    }

    $payments = [];
    foreach ($fineData as $fine) {
        $payments[] = [
            'id' => $fine['id'], 'fine_id' => $fine['id'], 'member_id' => $fine['member_id'], 'anggota' => $fine['anggota'],
            'denda' => formattedMoney($fine['amount']), 'dibayar' => formattedMoney($fine['paid']),
            'sisa' => formattedMoney(max(0, $fine['amount'] - $fine['paid'])),
            'status' => $fine['status'],
        ];
    }
    $unpaid = array_sum(array_map(static fn(array $f): int => max(0, $f['amount'] - $f['paid']), $fineData));
    $completeCount = count(array_filter($todaySchedules, static fn(array $s): bool => $s['status'] === 'Sudah Piket'));
    $memberDuty = array_values(array_filter($todaySchedules, static fn(array $s): bool => $s['member_id'] === (int)($user['member_id'] ?? 0)));
    $activitiesStmt = $pdo->query(
        "SELECT a.description, a.created_at FROM activities a ORDER BY a.created_at DESC, a.id DESC LIMIT 8"
    );
    $activityRows = $user['role'] === 'admin' ? $activitiesStmt->fetchAll() : [];
    $activities = array_map(static fn(array $a, int $i): array => [
        'id' => $i + 1, 'text' => $a['description'],
        'time' => date('H:i', strtotime($a['created_at'])), 'date' => date('d M', strtotime($a['created_at'])),
        'type' => 'info',
    ], $activityRows, array_keys($activityRows));

    return [
        'user' => $user,
        'members' => $members,
        'schedules' => $schedules,
        'todayDuty' => $todaySchedules,
        'fines' => $fineData,
        'payments' => $payments,
        'paymentTransactions' => $paymentTransactions,
        'activities' => $activities,
        'memberDuty' => $memberDuty[0] ?? null,
        'stats' => [
            'piketHariIni' => count($todaySchedules),
            'sudahPiket' => $completeCount,
            'belumPiket' => count($todaySchedules) - $completeCount,
            'dendaBelumLunas' => $unpaid,
        ],
    ];
}

try {
    $pdo = db();
    if (empty($_SESSION['user'])) {
        restoreRememberedSession($pdo);
    }
    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($action === 'login' && $method === 'POST') {
        $data = input();
        $identifier = trim((string)($data['identifier'] ?? $data['email'] ?? ''));
        $password = (string)($data['password'] ?? '');
        $stmt = $pdo->prepare(
            "SELECT u.id, u.login_identifier, u.email, u.password_hash, u.role, u.member_id, m.name, m.nim, m.department
             FROM users u LEFT JOIN members m ON m.id = u.member_id
             WHERE u.login_identifier = ?
               AND (u.role = 'admin' OR m.status = 'Aktif') LIMIT 1"
        );
        $stmt->execute([strtolower($identifier)]);
        $account = $stmt->fetch();
        if (!$account || !$account['password_hash'] || !password_verify($password, $account['password_hash'])) {
            respond(['error' => 'NIM/username atau password salah, atau akun belum diaktifkan.'], 401);
        }
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int)$account['id'], 'name' => $account['name'] ?: 'Administrator',
            'email' => $account['email'], 'nim' => $account['nim'], 'department' => $account['department'],
            'role' => $account['role'], 'member_id' => $account['member_id'] ? (int)$account['member_id'] : null,
        ];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        if (!empty($data['remember_me'])) {
            clearRememberToken($pdo);
            issueRememberToken($pdo, (int)$account['id']);
        } else {
            clearRememberToken($pdo);
        }
        processOverdueDuties($pdo);
        respond(['user' => $_SESSION['user'], 'csrf' => $_SESSION['csrf']]);
    }

    if ($action === 'activate' && $method === 'POST') {
        $data = input();
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $token = (string)($data['token'] ?? '');
        $password = (string)($data['password'] ?? '');
        if ($email === '' || strlen($email) > 254 || strlen($password) < 8 || strlen($password) > 255 || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            respond(['error' => 'Token atau password tidak valid. Password minimal 8 karakter.'], 422);
        }
        $activate = $pdo->prepare(
            'SELECT a.id, u.id AS user_id FROM activation_tokens a JOIN users u ON u.id = a.user_id
             WHERE u.email = ? AND a.token_hash = ? AND a.used_at IS NULL AND a.expires_at > NOW() LIMIT 1'
        );
        $activate->execute([$email, hash('sha256', $token)]);
        $activation = $activate->fetch();
        if (!$activation) {
            respond(['error' => 'Tautan aktivasi tidak valid atau sudah kedaluwarsa. Minta admin membuat tautan baru.'], 400);
        }
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?')->execute([$activation['user_id']]);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $activation['user_id']]);
        $pdo->prepare("UPDATE members m JOIN users u ON u.member_id = m.id SET m.status = 'Aktif' WHERE u.id = ? AND u.role = 'member'")
            ->execute([$activation['user_id']]);
        $pdo->prepare('UPDATE activation_tokens SET used_at = NOW() WHERE id = ?')->execute([$activation['id']]);
        $pdo->commit();
        respond(['message' => 'Akun berhasil diaktifkan. Silakan masuk dengan NIM dan password baru.']);
    }

    if ($action === 'me' && $method === 'GET') {
        if (empty($_SESSION['user'])) {
            respond(['user' => null]);
        }
        respond(['user' => $_SESSION['user'], 'csrf' => $_SESSION['csrf']]);
    }

    if ($action === 'logout' && $method === 'POST') {
        requireUser();
        requireCsrf();
        clearRememberToken($pdo);
        $_SESSION = [];
        session_destroy();
        respond(['message' => 'Anda telah keluar.']);
    }

    $user = requireUser();
    if ($user['role'] === 'member') {
        $activeCheck = $pdo->prepare('SELECT status FROM members WHERE id = ?');
        $activeCheck->execute([$user['member_id']]);
        $memberAccount = $activeCheck->fetch();
        if (!$memberAccount || $memberAccount['status'] !== 'Aktif') {
            $_SESSION = [];
            session_destroy();
            clearRememberToken($pdo);
            respond(['error' => 'Akun anggota ini sudah nonaktif.'], 401);
        }
    }
    if ($method !== 'GET') {
        requireCsrf();
    }
    processOverdueDuties($pdo);

    if ($action === 'bootstrap' && $method === 'GET') {
        respond(bootstrapData($pdo, $user));
    }
    if ($action === 'member-email' && $method === 'PUT') {
        if ($user['role'] !== 'member') {
            respond(['error' => 'Pengaturan email ini hanya tersedia untuk anggota.'], 403);
        }
        $data = input();
        $email = strtolower(trim((string)($data['email'] ?? '')));
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) {
            respond(['error' => 'Masukkan alamat email yang valid.'], 422);
        }
        $email = $email === '' ? null : $email;
        if ($email !== null) {
            $duplicate = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
            $duplicate->execute([$email, $user['id']]);
            if ($duplicate->fetchColumn()) {
                respond(['error' => 'Email tersebut sudah digunakan akun lain.'], 409);
            }
        }
        $pdo->prepare('UPDATE users SET email = ? WHERE id = ? AND role = \'member\'')
            ->execute([$email, $user['id']]);
        respond(['message' => $email === null ? 'Email notifikasi dihapus.' : 'Email notifikasi berhasil disimpan.']);
    }
    if ($action === 'members' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $name = trim((string)($data['nama'] ?? ''));
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $nim = trim((string)($data['nim'] ?? '')) ?: null;
        $department = trim((string)($data['department'] ?? ''));
        if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || $nim === null || strlen($nim) > 40 || strlen($department) > 80) {
            respond(['error' => 'Nama, NIM, dan email valid wajib diisi. Department boleh dikosongkan.'], 422);
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO members (name, nim, department, status) VALUES (?, ?, ?, 'Nonaktif')");
        $stmt->execute([$name, $nim, $department]);
        $memberId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO users (login_identifier, email, password_hash, role, member_id) VALUES (?, ?, NULL, ?, ?)')
            ->execute([strtolower($nim), $email, 'member', $memberId]);
        $token = createActivationToken($pdo, (int)$pdo->lastInsertId());
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(["Anggota {$name} ditambahkan"]);
        $pdo->commit();
        respond(['message' => 'Anggota berhasil ditambahkan.', 'activation_token' => $token, 'email' => $email], 201);
    }
    if ($action === 'members' && $method === 'PUT') {
        requireAdmin($user);
        $data = input();
        $memberId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($data['nama'] ?? ''));
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $nim = trim((string)($data['nim'] ?? '')) ?: null;
        $department = trim((string)($data['department'] ?? ''));
        $status = (string)($data['status'] ?? '');
        if (!$memberId || $name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || strlen((string)$nim) > 40 || strlen($department) > 80 || !in_array($status, ['Aktif', 'Nonaktif'], true)) {
            respond(['error' => 'Data anggota tidak valid.'], 422);
        }
        $exists = $pdo->prepare('SELECT id FROM members WHERE id = ?');
        $exists->execute([$memberId]);
        if (!$exists->fetchColumn()) {
            respond(['error' => 'Anggota tidak ditemukan.'], 404);
        }
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE members SET name = ?, nim = ?, department = ?, status = ? WHERE id = ?')
            ->execute([$name, $nim, $department, $status, $memberId]);
        $pdo->prepare('UPDATE users SET login_identifier = ?, email = ? WHERE member_id = ?')->execute([strtolower((string)$nim), $email, $memberId]);
        if ($status === 'Nonaktif') {
            $pdo->prepare('DELETE r FROM remember_tokens r JOIN users u ON u.id = r.user_id WHERE u.member_id = ?')
                ->execute([$memberId]);
            $pdo->prepare('UPDATE activation_tokens a JOIN users u ON u.id = a.user_id SET a.used_at = NOW() WHERE u.member_id = ? AND a.used_at IS NULL')
                ->execute([$memberId]);
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(["Data anggota {$name} diperbarui ({$status})"]);
        $pdo->commit();
        respond(['message' => 'Data anggota berhasil diperbarui.']);
    }
    if ($action === 'members-activation' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $memberId = filter_var($data['member_id'] ?? null, FILTER_VALIDATE_INT);
        $accountQuery = $pdo->prepare("SELECT u.id, u.email FROM users u JOIN members m ON m.id = u.member_id WHERE m.id = ? AND u.role = 'member'");
        $accountQuery->execute([$memberId]);
        $account = $accountQuery->fetch();
        if (!$account) {
            respond(['error' => 'Akun anggota aktif tidak ditemukan.'], 404);
        }
        $token = createActivationToken($pdo, (int)$account['id']);
        respond(['email' => $account['email'], 'activation_token' => $token]);
    }
    if ($action === 'members-import' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $rows = $data['members'] ?? null;
        if (!is_array($rows) || count($rows) < 1 || count($rows) > 500) {
            respond(['error' => 'Impor harus berisi 1-500 anggota.'], 422);
        }

        $membersToInsert = [];
        $rowErrors = [];
        $seenEmails = [];
        $seenNims = [];
        $characterLength = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        foreach (array_values($rows) as $index => $row) {
            $rowNumber = $index + 2;
            if (!is_array($row)) {
                $rowErrors[] = "Baris {$rowNumber}: format data tidak valid.";
                continue;
            }
            $name = trim((string)($row['nama'] ?? ''));
            $email = strtolower(trim((string)($row['email'] ?? '')));
            $nim = trim((string)($row['nim'] ?? '')) ?: null;
            $department = trim((string)($row['department'] ?? ''));
            $errors = [];
            if ($name === '' || $characterLength($name) > 120) {
                $errors[] = 'nama wajib diisi (maks. 120 karakter)';
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $characterLength($email) > 254) {
                $errors[] = 'email wajib diisi dan harus valid';
            }
            if ($nim === null || $nim === '' || $characterLength($nim) > 40) {
                $errors[] = 'NIM wajib diisi (maks. 40 karakter)';
            }
            $nimKey = strtolower((string)$nim);
            if ($nim !== null && isset($seenNims[$nimKey])) {
                $errors[] = 'NIM duplikat dalam file';
            }
            if ($nim !== null) {
                $seenNims[$nimKey] = true;
            }
            if ($department !== '' && $characterLength($department) > 80) {
                $errors[] = 'department maksimal 80 karakter';
            }
            if (isset($seenEmails[$email])) {
                $errors[] = 'email duplikat dalam file';
            }
            $seenEmails[$email] = true;
            if ($errors) {
                $rowErrors[] = "Baris {$rowNumber}: " . implode(', ', $errors) . '.';
            } else {
                $membersToInsert[] = [
                    'row' => $rowNumber,
                    'name' => $name,
                    'email' => $email,
                    'nim' => $nim,
                    'department' => $department,
                ];
            }
        }
        if ($rowErrors) {
            respond(['error' => 'Data spreadsheet tidak valid. ' . implode(' ', array_slice($rowErrors, 0, 10))], 422);
        }

        $placeholders = implode(',', array_fill(0, count($membersToInsert), '?'));
        $emails = array_column($membersToInsert, 'email');
        $nims = array_map(static fn(array $member): string => strtolower((string)$member['nim']), $membersToInsert);
        $existingQuery = $pdo->prepare("SELECT email AS identifier FROM users WHERE email IN ({$placeholders}) UNION SELECT login_identifier AS identifier FROM users WHERE login_identifier IN ({$placeholders})");
        $existingQuery->execute([...$emails, ...$nims]);
        $existingIdentifiers = array_fill_keys(array_map('strtolower', $existingQuery->fetchAll(PDO::FETCH_COLUMN)), true);
        foreach ($membersToInsert as $member) {
            if (isset($existingIdentifiers[$member['email']])) {
                $rowErrors[] = "Baris {$member['row']}: email {$member['email']} sudah terdaftar.";
            }
            if (isset($existingIdentifiers[strtolower((string)$member['nim'])])) {
                $rowErrors[] = "Baris {$member['row']}: NIM {$member['nim']} sudah terdaftar.";
            }
        }
        if ($rowErrors) {
            respond(['error' => implode(' ', $rowErrors)], 409);
        }

        $pdo->beginTransaction();
        $memberInsert = $pdo->prepare("INSERT INTO members (name, nim, department, status) VALUES (?, ?, ?, 'Nonaktif')");
        $accountInsert = $pdo->prepare(
            'INSERT INTO users (login_identifier, email, password_hash, role, member_id) VALUES (?, ?, NULL, ?, ?)'
        );
        $activationTokens = [];
        foreach ($membersToInsert as $member) {
            $memberInsert->execute([$member['name'], $member['nim'], $member['department']]);
            $memberId = (int)$pdo->lastInsertId();
            $accountInsert->execute([strtolower((string)$member['nim']), $member['email'], 'member', $memberId]);
            $activationTokens[] = ['email' => $member['email'], 'token' => createActivationToken($pdo, (int)$pdo->lastInsertId())];
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')
            ->execute([count($membersToInsert) . ' anggota ditambahkan melalui impor spreadsheet']);
        $pdo->commit();
        respond(['message' => 'Data anggota berhasil diimpor.', 'imported' => count($membersToInsert), 'activation_tokens' => $activationTokens], 201);
    }
    if ($action === 'schedules' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $memberIds = $data['member_ids'] ?? null;
        $startDate = (string)($data['start_date'] ?? '');
        $endDate = (string)($data['end_date'] ?? '');
        $start = parseIsoDate($startDate);
        $end = parseIsoDate($endDate);
        $maximumEnd = new DateTimeImmutable('today + 2 years');
        if (!is_array($memberIds) || count($memberIds) < 1 || count($memberIds) > 1000 ||
            !$start || !$end || $startDate < date('Y-m-d') || $end < $start || $end > $maximumEnd) {
            respond(['error' => 'Pilih 1-1000 anggota aktif dan rentang tanggal yang valid (maksimal 2 tahun).'], 422);
        }
        $normalizedIds = [];
        foreach ($memberIds as $value) {
            $memberId = filter_var($value, FILTER_VALIDATE_INT);
            if (!$memberId || in_array($memberId, $normalizedIds, true)) {
                respond(['error' => 'Daftar anggota tidak valid.'], 422);
            }
            $normalizedIds[] = $memberId;
        }
        $memberQuery = $pdo->prepare(
            "SELECT m.id FROM members m JOIN users u ON u.member_id = m.id WHERE m.status = 'Aktif' AND m.id IN (" .
            implode(',', array_fill(0, count($normalizedIds), '?')) . ')'
        );
        $memberQuery->execute($normalizedIds);
        $activeIds = array_map('intval', $memberQuery->fetchAll(PDO::FETCH_COLUMN));
        sort($activeIds);
        $sortedIds = $normalizedIds;
        sort($sortedIds);
        if ($activeIds !== $sortedIds) {
            respond(['error' => 'Satu atau beberapa anggota tidak ditemukan atau tidak aktif.'], 422);
        }

        $seriesPlans = [];
        $occurrenceCount = 0;
        foreach ($normalizedIds as $index => $memberId) {
            $offset = (int)floor($index * 14 / count($normalizedIds));
            $memberStart = $start->modify("+{$offset} days");
            if ($memberStart > $end) {
                respond(['error' => 'Rentang tanggal terlalu pendek untuk menjadwalkan seluruh anggota yang dipilih.'], 422);
            }
            $dates = recurringDates($memberStart->format('Y-m-d'), $endDate);
            $occurrenceCount += count($dates);
            $seriesPlans[] = ['member_id' => $memberId, 'start_date' => $memberStart->format('Y-m-d'), 'dates' => $dates];
        }
        if ($occurrenceCount > 10000) {
            respond(['error' => 'Rentang ini menghasilkan lebih dari 10.000 jadwal. Perpendek rentang atau buat beberapa batch.'], 422);
        }

        $pdo->beginTransaction();
        $seriesInsert = $pdo->prepare(
            'INSERT INTO schedule_series (member_id, start_date, end_date, repeat_every_days, created_by) VALUES (?, ?, ?, 14, ?)'
        );
        $scheduleInsert = $pdo->prepare(
            "INSERT INTO schedules (member_id, series_id, duty_date, status) VALUES (?, ?, ?, 'scheduled')"
        );
        foreach ($seriesPlans as $plan) {
            $seriesInsert->execute([$plan['member_id'], $plan['start_date'], $endDate, $user['id']]);
            $seriesId = (int)$pdo->lastInsertId();
            foreach ($plan['dates'] as $date) {
                $scheduleInsert->execute([$plan['member_id'], $seriesId, $date]);
            }
            $accountQuery = $pdo->prepare('SELECT id, email FROM users WHERE member_id = ?');
            $accountQuery->execute([$plan['member_id']]);
            $account = $accountQuery->fetch();
            if ($account) {
                queueEmailNotification($pdo, (int)$account['id'], $account['email'], 'schedule_assigned', [
                    'dates' => $plan['dates'], 'repeat_every_days' => 14,
                ]);
            }
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')
            ->execute([count($normalizedIds) . ' anggota dijadwalkan berulang setiap 2 minggu']);
        $pdo->commit();
        respond(['message' => 'Jadwal dua mingguan berhasil dibuat.', 'members' => count($normalizedIds), 'schedules' => $occurrenceCount], 201);
    }
    if ($action === 'swap-schedules' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $firstId = filter_var($data['schedule_id_1'] ?? null, FILTER_VALIDATE_INT);
        $secondId = filter_var($data['schedule_id_2'] ?? null, FILTER_VALIDATE_INT);
        $mode = (string)($data['mode'] ?? '');
        if (!$firstId || !$secondId || $firstId === $secondId || !in_array($mode, ['once', 'permanent'], true)) {
            respond(['error' => 'Pilih dua jadwal berbeda dan jenis pergantian yang valid.'], 422);
        }

        $pdo->beginTransaction();
        $scheduleQuery = $pdo->prepare(
            'SELECT id, member_id, series_id, duty_date, status FROM schedules WHERE id IN (?, ?) ORDER BY id FOR UPDATE'
        );
        $scheduleQuery->execute([$firstId, $secondId]);
        $selected = $scheduleQuery->fetchAll();
        if (count($selected) !== 2) {
            $pdo->rollBack();
            respond(['error' => 'Jadwal yang dipilih tidak ditemukan.'], 404);
        }
        $byId = [];
        foreach ($selected as $schedule) {
            $byId[(int)$schedule['id']] = $schedule;
        }
        $first = $byId[$firstId];
        $second = $byId[$secondId];
        if ($first['status'] !== 'scheduled' || $second['status'] !== 'scheduled' ||
            $first['duty_date'] <= date('Y-m-d') || $second['duty_date'] <= date('Y-m-d') ||
            (int)$first['member_id'] === (int)$second['member_id'] ||
            $first['duty_date'] === $second['duty_date']) {
            $pdo->rollBack();
            respond(['error' => 'Pergantian hanya dapat dilakukan untuk dua anggota berbeda pada jadwal mendatang yang belum selesai.'], 422);
        }
        if ($mode === 'once') {
            $conflict = $pdo->prepare(
                'SELECT id FROM schedules WHERE ((member_id = ? AND duty_date = ?) OR (member_id = ? AND duty_date = ?)) AND id NOT IN (?, ?) LIMIT 1'
            );
            $conflict->execute([$first['member_id'], $second['duty_date'], $second['member_id'], $first['duty_date'], $firstId, $secondId]);
            if ($conflict->fetch()) {
                $pdo->rollBack();
                respond(['error' => 'Pertukaran akan menimbulkan dua jadwal milik anggota yang sama pada satu tanggal.'], 409);
            }
            $stagingConflict = $pdo->prepare(
                'SELECT id FROM schedules WHERE (member_id = ? AND duty_date IN (?, ?)) OR (member_id = ? AND duty_date IN (?, ?)) LIMIT 1'
            );
            $stagingConflict->execute([
                $first['member_id'], '9999-12-30', '9999-12-31',
                $second['member_id'], '9999-12-30', '9999-12-31',
            ]);
            if ($stagingConflict->fetch()) {
                $pdo->rollBack();
                respond(['error' => 'Tidak dapat menukar tanggal karena batas unik jadwal. Hubungi administrator.'], 409);
            }
            $pdo->prepare('UPDATE schedules SET duty_date = ? WHERE id = ?')->execute(['9999-12-30', $firstId]);
            $pdo->prepare('UPDATE schedules SET duty_date = ? WHERE id = ?')->execute(['9999-12-31', $secondId]);
            $pdo->prepare('UPDATE schedules SET duty_date = ? WHERE id = ?')->execute([$second['duty_date'], $firstId]);
            $pdo->prepare('UPDATE schedules SET duty_date = ? WHERE id = ?')->execute([$first['duty_date'], $secondId]);
            $description = 'Pertukaran piket satu kali pada ' . date('d/m/Y', strtotime($first['duty_date'])) .
                ' dan ' . date('d/m/Y', strtotime($second['duty_date']));
        } else {
            if ($first['series_id'] === null || $second['series_id'] === null || $first['series_id'] === $second['series_id']) {
                $pdo->rollBack();
                respond(['error' => 'Pertukaran permanen memerlukan dua jadwal dari seri berulang yang berbeda.'], 422);
            }
            $seriesQuery = $pdo->prepare(
                'SELECT id, member_id, start_date, end_date, repeat_every_days FROM schedule_series WHERE id IN (?, ?) ORDER BY id FOR UPDATE'
            );
            $seriesQuery->execute([$first['series_id'], $second['series_id']]);
            $seriesRows = $seriesQuery->fetchAll();
            if (count($seriesRows) !== 2) {
                $pdo->rollBack();
                respond(['error' => 'Data seri jadwal tidak ditemukan.'], 404);
            }
            $series = [];
            foreach ($seriesRows as $row) {
                $series[(int)$row['id']] = $row;
            }
            $firstSeries = $series[(int)$first['series_id']];
            $secondSeries = $series[(int)$second['series_id']];
            if ((int)$firstSeries['member_id'] !== (int)$first['member_id'] ||
                (int)$secondSeries['member_id'] !== (int)$second['member_id'] ||
                (int)$firstSeries['repeat_every_days'] !== 14 || (int)$secondSeries['repeat_every_days'] !== 14 ||
                $second['duty_date'] > $firstSeries['end_date'] || $first['duty_date'] > $secondSeries['end_date']) {
                $pdo->rollBack();
                respond(['error' => 'Seri jadwal tidak sesuai atau tidak memiliki rentang berulang yang dapat ditukar.'], 422);
            }
            $completedQuery = $pdo->prepare(
                "SELECT id FROM schedules WHERE series_id IN (?, ?) AND status <> 'scheduled' AND
                 ((series_id = ? AND duty_date >= ?) OR (series_id = ? AND duty_date >= ?)) LIMIT 1"
            );
            $completedQuery->execute([
                $first['series_id'], $second['series_id'],
                $first['series_id'], $first['duty_date'], $second['series_id'], $second['duty_date'],
            ]);
            if ($completedQuery->fetch()) {
                $pdo->rollBack();
                respond(['error' => 'Pertukaran permanen tidak dapat mengubah seri yang sudah memiliki riwayat pada rentang tersebut.'], 409);
            }

            $firstDates = recurringDates($second['duty_date'], $firstSeries['end_date']);
            $secondDates = recurringDates($first['duty_date'], $secondSeries['end_date']);
            $conflictQuery = $pdo->prepare(
                'SELECT id FROM schedules WHERE member_id = ? AND duty_date = ? AND (series_id IS NULL OR series_id NOT IN (?, ?)) LIMIT 1'
            );
            foreach ($firstDates as $date) {
                $conflictQuery->execute([$first['member_id'], $date, $first['series_id'], $second['series_id']]);
                if ($conflictQuery->fetch()) {
                    $pdo->rollBack();
                    respond(['error' => 'Pertukaran permanen bentrok dengan jadwal lain pada ' . date('d/m/Y', strtotime($date)) . '.'], 409);
                }
            }
            foreach ($secondDates as $date) {
                $conflictQuery->execute([$second['member_id'], $date, $first['series_id'], $second['series_id']]);
                if ($conflictQuery->fetch()) {
                    $pdo->rollBack();
                    respond(['error' => 'Pertukaran permanen bentrok dengan jadwal lain pada ' . date('d/m/Y', strtotime($date)) . '.'], 409);
                }
            }

            $oldSeriesIds = [$first['series_id'], $second['series_id']];
            $deleteFuture = $pdo->prepare("DELETE FROM schedules WHERE series_id = ? AND duty_date >= ? AND status = 'scheduled'");
            $deleteFuture->execute([$first['series_id'], $first['duty_date']]);
            $deleteFuture->execute([$second['series_id'], $second['duty_date']]);
            $truncateSeries = $pdo->prepare(
                'UPDATE schedule_series
                 SET end_date = IF(start_date >= ?, start_date, ?),
                     cancelled_at = IF(start_date >= ?, NOW(), cancelled_at)
                 WHERE id = ?'
            );
            $truncateSeries->execute([
                $first['duty_date'],
                (new DateTimeImmutable($first['duty_date']))->modify('-1 day')->format('Y-m-d'),
                $first['duty_date'], $first['series_id'],
            ]);
            $truncateSeries->execute([
                $second['duty_date'],
                (new DateTimeImmutable($second['duty_date']))->modify('-1 day')->format('Y-m-d'),
                $second['duty_date'], $second['series_id'],
            ]);
            $newSeries = $pdo->prepare(
                'INSERT INTO schedule_series (member_id, start_date, end_date, repeat_every_days, created_by) VALUES (?, ?, ?, 14, ?)'
            );
            $newSchedule = $pdo->prepare(
                "INSERT INTO schedules (member_id, series_id, duty_date, status) VALUES (?, ?, ?, 'scheduled')"
            );
            $newSeries->execute([$first['member_id'], $second['duty_date'], $firstSeries['end_date'], $user['id']]);
            $firstNewSeriesId = (int)$pdo->lastInsertId();
            foreach ($firstDates as $date) {
                $newSchedule->execute([$first['member_id'], $firstNewSeriesId, $date]);
            }
            $newSeries->execute([$second['member_id'], $first['duty_date'], $secondSeries['end_date'], $user['id']]);
            $secondNewSeriesId = (int)$pdo->lastInsertId();
            foreach ($secondDates as $date) {
                $newSchedule->execute([$second['member_id'], $secondNewSeriesId, $date]);
            }
            $description = 'Pergantian piket permanen mulai ' . date('d/m/Y', strtotime($first['duty_date'])) .
                ' dan ' . date('d/m/Y', strtotime($second['duty_date']));
        }

        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute([$description]);
        $pdo->commit();
        respond(['message' => $mode === 'once' ? 'Pertukaran satu kali berhasil.' : 'Pertukaran permanen berhasil.']);
    }
    if ($action === 'fines' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $memberId = filter_var($data['member_id'] ?? null, FILTER_VALIDATE_INT);
        $amount = filter_var($data['nominal'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim((string)($data['alasan'] ?? ''));
        if (!$memberId || !$amount || $amount < 1 || $reason === '') {
            respond(['error' => 'Anggota, alasan, dan nominal denda yang valid wajib diisi.'], 422);
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO fines (member_id, reason, amount) VALUES (?, ?, ?)');
        $stmt->execute([$memberId, $reason, $amount]);
        $accountQuery = $pdo->prepare('SELECT u.id, u.email FROM users u JOIN members m ON m.id = u.member_id WHERE m.id = ?');
        $accountQuery->execute([$memberId]);
        $account = $accountQuery->fetch();
        if ($account) {
            queueEmailNotification($pdo, (int)$account['id'], $account['email'], 'fine_created', [
                'reason' => $reason, 'amount' => $amount,
            ]);
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(['Denda baru dicatat']);
        $pdo->commit();
        respond(['message' => 'Denda berhasil dicatat.'], 201);
    }
    if ($action === 'fines' && $method === 'PUT') {
        requireAdmin($user);
        $data = input();
        $fineId = filter_var($data['fine_id'] ?? null, FILTER_VALIDATE_INT);
        $amount = filter_var($data['nominal'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim((string)($data['alasan'] ?? ''));
        if (!$fineId || !$amount || $amount < 1 || $reason === '') {
            respond(['error' => 'Denda, alasan, dan nominal baru yang valid wajib diisi.'], 422);
        }
        $pdo->beginTransaction();
        $fineQuery = $pdo->prepare('SELECT id, amount FROM fines WHERE id = ? FOR UPDATE');
        $fineQuery->execute([$fineId]);
        $fine = $fineQuery->fetch();
        if (!$fine) {
            $pdo->rollBack();
            respond(['error' => 'Denda tidak ditemukan.'], 404);
        }
        $paidQuery = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE fine_id = ?');
        $paidQuery->execute([$fineId]);
        $paid = (int)$paidQuery->fetchColumn();
        if ($amount < $paid) {
            $pdo->rollBack();
            respond(['error' => 'Nominal denda tidak boleh lebih kecil dari total pembayaran Rp' . number_format($paid, 0, ',', '.') . '.'], 422);
        }
        $pdo->prepare('UPDATE fines SET reason = ?, amount = ? WHERE id = ?')->execute([$reason, $amount, $fineId]);
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(['Data denda diperbarui']);
        $pdo->commit();
        respond(['message' => 'Denda berhasil diperbarui.']);
    }
    if ($action === 'fines' && $method === 'DELETE') {
        requireAdmin($user);
        $data = input();
        $fineId = filter_var($data['fine_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$fineId) {
            respond(['error' => 'Denda tidak valid.'], 422);
        }
        $pdo->beginTransaction();
        $paidQuery = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE fine_id = ?');
        $paidQuery->execute([$fineId]);
        if ((int)$paidQuery->fetchColumn() > 0) {
            $pdo->rollBack();
            respond(['error' => 'Denda yang sudah memiliki pembayaran tidak boleh dihapus. Edit nominal atau hapus pembayaran terlebih dahulu.'], 409);
        }
        $deleted = $pdo->prepare('DELETE FROM fines WHERE id = ?');
        $deleted->execute([$fineId]);
        if ($deleted->rowCount() === 0) {
            $pdo->rollBack();
            respond(['error' => 'Denda tidak ditemukan.'], 404);
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(['Denda dibatalkan']);
        $pdo->commit();
        respond(['message' => 'Denda berhasil dihapus.']);
    }
    if ($action === 'payments' && $method === 'POST') {
        requireAdmin($user);
        $data = input();
        $fineId = filter_var($data['fine_id'] ?? null, FILTER_VALIDATE_INT);
        $amount = filter_var($data['jumlah'] ?? null, FILTER_VALIDATE_INT);
        if (!$fineId || !$amount || $amount < 1) {
            respond(['error' => 'Denda dan jumlah pembayaran yang valid wajib dipilih.'], 422);
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT amount FROM fines WHERE id = ? FOR UPDATE');
        $stmt->execute([$fineId]);
        $fine = $stmt->fetch();
        $paidStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE fine_id = ?');
        $paidStmt->execute([$fineId]);
        $paid = (int)$paidStmt->fetchColumn();
        if (!$fine || $amount > (int)$fine['amount'] - $paid) {
            $pdo->rollBack();
            respond(['error' => 'Jumlah pembayaran melebihi sisa denda atau denda tidak ditemukan.'], 422);
        }
        $accountQuery = $pdo->prepare(
            'SELECT u.id, u.email FROM fines f JOIN users u ON u.member_id = f.member_id WHERE f.id = ?'
        );
        $accountQuery->execute([$fineId]);
        $account = $accountQuery->fetch();
        $pdo->prepare('INSERT INTO payments (fine_id, amount, recorded_by) VALUES (?, ?, ?)')->execute([$fineId, $amount, $user['id']]);
        if ($account) {
            queueEmailNotification($pdo, (int)$account['id'], $account['email'], 'payment_confirmed', [
                'fine_id' => $fineId, 'amount' => $amount,
            ]);
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(['Pembayaran denda berhasil dicatat']);
        $pdo->commit();
        respond(['message' => 'Pembayaran berhasil dicatat.']);
    }
    if ($action === 'payments' && $method === 'PUT') {
        requireAdmin($user);
        $data = input();
        $paymentId = filter_var($data['payment_id'] ?? null, FILTER_VALIDATE_INT);
        $amount = filter_var($data['jumlah'] ?? null, FILTER_VALIDATE_INT);
        if (!$paymentId || !$amount || $amount < 1) {
            respond(['error' => 'Pembayaran dan jumlah baru yang valid wajib diisi.'], 422);
        }
        $pdo->beginTransaction();
        $paymentQuery = $pdo->prepare('SELECT fine_id, amount FROM payments WHERE id = ? FOR UPDATE');
        $paymentQuery->execute([$paymentId]);
        $payment = $paymentQuery->fetch();
        if (!$payment) {
            $pdo->rollBack();
            respond(['error' => 'Pembayaran tidak ditemukan.'], 404);
        }
        $fineQuery = $pdo->prepare('SELECT amount FROM fines WHERE id = ?');
        $fineQuery->execute([$payment['fine_id']]);
        $fine = $fineQuery->fetch();
        if (!$fine) {
            $pdo->rollBack();
            respond(['error' => 'Denda terkait tidak ditemukan.'], 404);
        }
        $paidQuery = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE fine_id = ? AND id <> ?');
        $paidQuery->execute([$payment['fine_id'], $paymentId]);
        $otherPaid = (int)$paidQuery->fetchColumn();
        if ($otherPaid + $amount > (int)$fine['amount']) {
            $pdo->rollBack();
            respond(['error' => 'Jumlah pembayaran melebihi total denda terkait.'], 422);
        }
        $pdo->prepare('UPDATE payments SET amount = ? WHERE id = ?')->execute([$amount, $paymentId]);
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(['Catatan pembayaran diperbarui']);
        $pdo->commit();
        respond(['message' => 'Pembayaran berhasil diperbarui.']);
    }
    if ($action === 'payments' && $method === 'DELETE') {
        requireAdmin($user);
        $data = input();
        $paymentId = filter_var($data['payment_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$paymentId) {
            respond(['error' => 'Pembayaran tidak valid.'], 422);
        }
        $pdo->beginTransaction();
        $deleted = $pdo->prepare('DELETE FROM payments WHERE id = ?');
        $deleted->execute([$paymentId]);
        if ($deleted->rowCount() === 0) {
            $pdo->rollBack();
            respond(['error' => 'Pembayaran tidak ditemukan.'], 404);
        }
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute(['Catatan pembayaran dibatalkan']);
        $pdo->commit();
        respond(['message' => 'Pembayaran berhasil dibatalkan.']);
    }
    if ($action === 'complete-duty' && $method === 'POST') {
        if ($user['role'] !== 'member' || empty($user['member_id'])) {
            respond(['error' => 'Hanya akun anggota yang dapat menyelesaikan piket.'], 403);
        }
        if (!isset($_FILES['proof'])) {
            respond(['error' => 'Foto bukti piket wajib diunggah.'], 422);
        }
        if (in_array($_FILES['proof']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            respond(['error' => 'Foto melebihi batas unggahan server. Atur upload_max_filesize dan post_max_size minimal 5M.'], 413);
        }
        if ($_FILES['proof']['error'] !== UPLOAD_ERR_OK) {
            respond(['error' => 'Foto bukti gagal diunggah. Silakan coba kembali.'], 422);
        }
        $file = $_FILES['proof'];
        if ($file['size'] > 5 * 1024 * 1024) {
            respond(['error' => 'Ukuran foto maksimal 5 MB.'], 422);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mime])) {
            respond(['error' => 'Format foto harus JPG, PNG, atau WebP.'], 422);
        }
        $scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT);
        $check = $pdo->prepare("SELECT id FROM schedules WHERE id = ? AND member_id = ? AND duty_date = CURDATE() AND status = 'scheduled'");
        $check->execute([$scheduleId, $user['member_id']]);
        if (!$scheduleId || !$check->fetch()) {
            respond(['error' => 'Jadwal piket aktif tidak ditemukan untuk akun Anda hari ini.'], 404);
        }
        $uploadDirectory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('Folder unggahan tidak dapat dibuat.');
        }
        $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        if (!move_uploaded_file($file['tmp_name'], $uploadDirectory . DIRECTORY_SEPARATOR . $fileName)) {
            throw new RuntimeException('Foto bukti gagal disimpan.');
        }
        $path = 'uploads/' . $fileName;
        $pdo->prepare("UPDATE schedules SET status = 'completed', proof_path = ?, completed_at = NOW() WHERE id = ?")->execute([$path, $scheduleId]);
        $pdo->prepare('INSERT INTO activities (description) VALUES (?)')->execute([$user['name'] . ' menyelesaikan piket']);
        respond(['message' => 'Bukti piket berhasil dikirim.']);
    }

    respond(['error' => 'Endpoint tidak ditemukan.'], 404);
} catch (PDOException $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception->getCode() === '23000') {
        respond(['error' => 'Data duplikat atau tidak valid. Periksa NIM, jadwal, dan relasi data.'], 409);
    }
    error_log($exception->getMessage());
    respond(['error' => 'Terjadi kesalahan database. Periksa konfigurasi dan koneksi MySQL.'], 500);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($exception->getMessage());
    respond(['error' => 'Terjadi kesalahan pada server.'], 500);
}
