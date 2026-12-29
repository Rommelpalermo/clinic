<?php
declare(strict_types=1);

$forwardedProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || $forwardedProto === 'https';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

function isPg(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
}

function insertAndGetId(PDO $pdo, string $sql, array $params): int
{
    if (isPg($pdo)) {
        $stmt = $pdo->prepare($sql . ' RETURNING id');
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$pdo->lastInsertId();
}

final class ClinicPdoSessionHandler implements SessionHandlerInterface
{
    public function __construct(private PDO $pdo) {}

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $stmt = $this->pdo->prepare('SELECT payload FROM sessions WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ? (string)$row['payload'] : '';
    }

    public function write(string $id, string $data): bool
    {
        $now = time();
        if (isPg($this->pdo)) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO sessions (id, payload, last_activity)
                 VALUES (:id, :payload, :last_activity)
                 ON CONFLICT (id) DO UPDATE
                 SET payload = EXCLUDED.payload, last_activity = EXCLUDED.last_activity'
            );
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO sessions (id, payload, last_activity)
                 VALUES (:id, :payload, :last_activity)
                 ON DUPLICATE KEY UPDATE
                 payload = VALUES(payload), last_activity = VALUES(last_activity)'
            );
        }
        return $stmt->execute([
            'id' => $id,
            'payload' => $data,
            'last_activity' => $now,
        ]);
    }

    public function destroy(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE id = :id');
        return $stmt->execute(['id' => $id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = $this->pdo->prepare('DELETE FROM sessions WHERE last_activity < :cutoff');
        $stmt->execute(['cutoff' => time() - $max_lifetime]);
        return $stmt->rowCount();
    }
}

function ensureDatabaseReady(PDO $pdo): void
{
    if (!isPg($pdo)) {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS sessions (
               id VARCHAR(128) NOT NULL PRIMARY KEY,
               payload TEXT NOT NULL,
               last_activity INT UNSIGNED NOT NULL,
               INDEX idx_sessions_last_activity (last_activity)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        return;
    }

    // PostgreSQL (Neon / Supabase): auto-initialize schema once if empty
    $exists = (bool)$pdo->query(
        "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = 'users')"
    )->fetchColumn();

    if (!$exists) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS patients (
              id VARCHAR(32) PRIMARY KEY,
              name VARCHAR(160) NOT NULL,
              first_name VARCHAR(80) NOT NULL DEFAULT '',
              last_name VARCHAR(80) NOT NULL DEFAULT '',
              date_of_birth DATE NULL,
              gender VARCHAR(30) NOT NULL DEFAULT '',
              contact_number VARCHAR(30) NOT NULL DEFAULT '',
              email VARCHAR(160) NOT NULL DEFAULT '',
              course VARCHAR(120) NOT NULL,
              year_level VARCHAR(30) NOT NULL,
              blood_type VARCHAR(8) NOT NULL DEFAULT 'Unknown',
              emergency_contact VARCHAR(160) NOT NULL DEFAULT '',
              emergency_contact_number VARCHAR(30) NOT NULL DEFAULT '',
              allergies TEXT NOT NULL DEFAULT '',
              existing_conditions TEXT NOT NULL DEFAULT '',
              status VARCHAR(20) NOT NULL DEFAULT 'active',
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS users (
              id SERIAL PRIMARY KEY,
              username VARCHAR(80) NOT NULL UNIQUE,
              full_name VARCHAR(160) NOT NULL DEFAULT '',
              email VARCHAR(160) NOT NULL DEFAULT '',
              password_hash VARCHAR(255) NOT NULL,
              role VARCHAR(20) NOT NULL DEFAULT 'staff',
              patient_id VARCHAR(32) NULL UNIQUE REFERENCES patients(id) ON UPDATE CASCADE ON DELETE SET NULL,
              status VARCHAR(20) NOT NULL DEFAULT 'active',
              last_login TIMESTAMP NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS inventory (
              id SERIAL PRIMARY KEY,
              name VARCHAR(160) NOT NULL,
              supplier VARCHAR(160) NOT NULL DEFAULT '',
              category VARCHAR(40) NOT NULL,
              quantity INTEGER NOT NULL DEFAULT 0,
              unit VARCHAR(40) NOT NULL DEFAULT 'pieces',
              minimum_stock INTEGER NOT NULL DEFAULT 0,
              unit_cost NUMERIC(12,2) NOT NULL DEFAULT 0,
              expiry_date DATE NULL,
              location VARCHAR(120) NOT NULL DEFAULT '',
              description TEXT NOT NULL DEFAULT '',
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS visits (
              id BIGSERIAL PRIMARY KEY,
              seed_key VARCHAR(32) NULL UNIQUE,
              patient_id VARCHAR(32) NOT NULL REFERENCES patients(id) ON UPDATE CASCADE ON DELETE RESTRICT,
              complaint TEXT NOT NULL,
              severity VARCHAR(20) NOT NULL DEFAULT 'mild',
              visit_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              diagnosis TEXT NOT NULL DEFAULT '',
              status VARCHAR(20) NOT NULL DEFAULT 'inprogress',
              attending_staff VARCHAR(160) NOT NULL DEFAULT '',
              temperature NUMERIC(4,1) NULL,
              blood_pressure VARCHAR(20) NOT NULL DEFAULT '',
              pulse SMALLINT NULL,
              respiratory_rate SMALLINT NULL,
              weight NUMERIC(5,1) NULL,
              treatment TEXT NOT NULL DEFAULT '',
              medications TEXT NOT NULL DEFAULT '',
              notes TEXT NOT NULL DEFAULT '',
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS appointments (
              id BIGSERIAL PRIMARY KEY,
              seed_key VARCHAR(40) NULL UNIQUE,
              patient_id VARCHAR(32) NOT NULL REFERENCES patients(id) ON UPDATE CASCADE ON DELETE RESTRICT,
              visit_id BIGINT NULL REFERENCES visits(id) ON UPDATE CASCADE ON DELETE SET NULL,
              appointment_type VARCHAR(30) NOT NULL DEFAULT 'checkup',
              appointment_date TIMESTAMP NOT NULL,
              reason TEXT NOT NULL,
              attending_staff VARCHAR(160) NOT NULL DEFAULT '',
              status VARCHAR(20) NOT NULL DEFAULT 'pending',
              notes TEXT NOT NULL DEFAULT '',
              created_by INTEGER NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE SET NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS notifications (
              id BIGSERIAL PRIMARY KEY,
              dedupe_key VARCHAR(120) NULL UNIQUE,
              recipient_role VARCHAR(20) NOT NULL DEFAULT 'all_staff',
              recipient_user_id INTEGER NULL REFERENCES users(id) ON UPDATE CASCADE ON DELETE CASCADE,
              patient_id VARCHAR(32) NULL REFERENCES patients(id) ON UPDATE CASCADE ON DELETE CASCADE,
              visit_id BIGINT NULL REFERENCES visits(id) ON UPDATE CASCADE ON DELETE CASCADE,
              appointment_id BIGINT NULL REFERENCES appointments(id) ON UPDATE CASCADE ON DELETE CASCADE,
              category VARCHAR(30) NOT NULL DEFAULT 'followup_needed',
              title VARCHAR(180) NOT NULL,
              message TEXT NOT NULL,
              due_date TIMESTAMP NULL,
              is_read SMALLINT NOT NULL DEFAULT 0,
              read_at TIMESTAMP NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS sessions (
              id VARCHAR(128) PRIMARY KEY,
              payload TEXT NOT NULL,
              last_activity INTEGER NOT NULL
            );

            ALTER TABLE patients ENABLE ROW LEVEL SECURITY;
            ALTER TABLE users ENABLE ROW LEVEL SECURITY;
            ALTER TABLE inventory ENABLE ROW LEVEL SECURITY;
            ALTER TABLE visits ENABLE ROW LEVEL SECURITY;
            ALTER TABLE appointments ENABLE ROW LEVEL SECURITY;
            ALTER TABLE notifications ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sessions ENABLE ROW LEVEL SECURITY;

            INSERT INTO patients (id, name, first_name, last_name, email, course, year_level, blood_type) VALUES
              ('20-0190', 'Gladezel Aubrey Anulat', 'Gladezel Aubrey', 'Anulat', 'gladezel.anulat@trimex.edu.ph', 'Btte-FSM', '1st Year', 'Unknown'),
              ('TCI-2024-0003', 'Angela Reyes', 'Angela', 'Reyes', 'angela.reyes@trimex.edu.ph', 'BS Computer Science', '1st Year', 'B+'),
              ('TCI-2023-0015', 'Carlos Garcia', 'Carlos', 'Garcia', 'carlos.garcia@trimex.edu.ph', 'BS Accountancy', '4th Year', 'AB+'),
              ('TCI-2023-0020', 'Patricia Mendoza', 'Patricia', 'Mendoza', 'patricia.mendoza@trimex.edu.ph', 'BS Nursing', '3rd Year', 'O-'),
              ('TCI-2024-0002', 'Juan Dela Cruz', 'Juan Dela', 'Cruz', 'juan.delacruz@trimex.edu.ph', 'BS Business Administration', '3rd Year', 'A+'),
              ('TCI-2024-0001', 'Maria Santos', 'Maria', 'Santos', 'maria.santos@trimex.edu.ph', 'BS Information Technology', '2nd Year', 'O+')
            ON CONFLICT (id) DO NOTHING;

            INSERT INTO inventory (name, supplier, category, quantity, unit, minimum_stock, unit_cost, expiry_date)
            SELECT * FROM (VALUES
              ('Isopropyl Alcohol 70%', 'Metro Drug Inc.', 'Consumable', 3, 'bottles', 5, 220.00, DATE '2027-04-01'),
              ('Digital Thermometer', 'TechMed Corp.', 'Equipment', 5, 'pieces', 0, 1097.00, NULL::DATE),
              ('Face Masks (Surgical)', 'SafeGuard Med', 'Ppe', 45, 'boxes', 0, 80.00, DATE '2027-08-01'),
              ('Oral Rehydration Salts', 'Metro Drug Inc.', 'Medication', 60, 'packs', 0, 12.00, DATE '2026-12-01'),
              ('Gauze Rolls', 'MedSupply PH', 'First Aid', 30, 'rolls', 0, 45.00, DATE '2027-12-01'),
              ('Disposable Gloves (Medium)', 'SafeGuard Med', 'Ppe', 8, 'boxes', 10, 350.00, DATE '2027-09-01'),
              ('Adhesive Bandages', 'MedSupply PH', 'First Aid', 15, 'boxes', 20, 80.00, DATE '2028-01-01'),
              ('Blood Pressure Monitor', 'TechMed Corp.', 'Equipment', 3, 'pieces', 0, 1600.00, NULL::DATE),
              ('Paracetamol 500mg', 'Metro Drug Inc.', 'Medication', 250, 'pieces', 0, 2.00, DATE '2027-06-15'),
              ('Ibuprofen 200mg', 'Metro Drug Inc.', 'Medication', 120, 'pieces', 0, 3.00, DATE '2027-03-20')
            ) AS seed(name, supplier, category, quantity, unit, minimum_stock, unit_cost, expiry_date)
            WHERE NOT EXISTS (SELECT 1 FROM inventory existing WHERE existing.name = seed.name);

            INSERT INTO visits (seed_key, patient_id, complaint, severity, visit_date, diagnosis, status) VALUES
              ('seed-visit-1', 'TCI-2024-0001', 'head acne', 'mild', '2026-05-04 09:00:00', 'tension and stress', 'followup'),
              ('seed-visit-2', 'TCI-2024-0001', 'Headache and dizziness', 'mild', '2026-05-04 09:30:00', 'Tension headache', 'completed'),
              ('seed-visit-3', 'TCI-2024-0002', 'Fever and body malaise', 'moderate', '2026-05-04 10:00:00', 'Viral infection', 'completed'),
              ('seed-visit-4', 'TCI-2023-0020', 'Minor cut on hand', 'mild', '2026-05-04 10:30:00', 'Superficial laceration', 'completed'),
              ('seed-visit-5', 'TCI-2024-0001', 'Asthma attack during PE class', 'severe', '2026-05-04 11:00:00', 'Acute asthma exacerbation', 'completed'),
              ('seed-visit-6', 'TCI-2023-0015', 'High blood pressure episode', 'severe', '2026-05-04 11:30:00', 'Hypertension exacerbation', 'followup'),
              ('seed-visit-7', 'TCI-2024-0003', 'Cough and cold symptoms', 'mild', '2026-05-04 12:00:00', 'Upper respiratory tract infection', 'completed'),
              ('seed-visit-8', '20-0190', 'Sprained ankle', 'moderate', '2026-05-04 12:30:00', 'Ankle sprain', 'completed')
            ON CONFLICT (seed_key) DO NOTHING;

            INSERT INTO appointments (seed_key, patient_id, visit_id, appointment_type, appointment_date, reason, attending_staff, status, notes)
            SELECT 'seed-appt-1', 'TCI-2023-0015', (SELECT id FROM visits WHERE seed_key = 'seed-visit-6' LIMIT 1), 'followup',
                   DATE_TRUNC('day', NOW()) + INTERVAL '1 day 10 hours', 'Blood pressure follow-up check-up', 'Nurse Elena Cruz', 'confirmed', 'Re-check BP and review rest/hydration compliance.'
            UNION ALL
            SELECT 'seed-appt-2', 'TCI-2024-0002', NULL, 'checkup',
                   DATE_TRUNC('day', NOW()) + INTERVAL '2 days 14 hours', 'General wellness check-up', 'Dr. Ramon Santos', 'pending', 'Requested by student.'
            UNION ALL
            SELECT 'seed-appt-3', 'TCI-2024-0003', NULL, 'clearance',
                   DATE_TRUNC('day', NOW()) + INTERVAL '4 days 9 hours', 'PE & Sports medical clearance', 'Nurse Elena Cruz', 'confirmed', 'Bring previous lab results if available.'
            ON CONFLICT (seed_key) DO NOTHING;
        ");
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS sessions (
               id VARCHAR(128) PRIMARY KEY,
               payload TEXT NOT NULL,
               last_activity INTEGER NOT NULL
             )'
        );
    }
}

function sendJson(mixed $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function readText(array $input, string $key, string $default = ''): string
{
    return trim((string)($input[$key] ?? $default));
}

function optionalNumber(array $input, string $key): int|float|null
{
    $value = $input[$key] ?? '';
    if ($value === '' || $value === null) {
        return null;
    }
    if (!is_numeric($value) || (float)$value < 0) {
        sendJson(['error' => "Invalid value for {$key}."], 422);
    }
    return str_contains((string)$value, '.') ? (float)$value : (int)$value;
}

function parseDateTimeInput(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $normalized = str_replace('T', ' ', $value);
    $formats = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'];
    foreach ($formats as $format) {
        $dt = DateTimeImmutable::createFromFormat($format, $normalized);
        if ($dt !== false) {
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                return $format === 'Y-m-d' ? $dt->format('Y-m-d 09:00:00') : $dt->format('Y-m-d H:i:s');
            }
        }
    }
    return null;
}

function getAuthenticatedUser(PDO $pdo): ?array
{
    $sessionUser = $_SESSION['user'] ?? null;
    $username = null;
    if (is_array($sessionUser) && !empty($sessionUser['id'])) {
        $stmt = $pdo->prepare(
            'SELECT id, username, full_name, email, role, patient_id, status
             FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => (int)$sessionUser['id']]);
        $row = $stmt->fetch();
    } elseif (isset($_SESSION['admin']['username'])) {
        $username = $_SESSION['admin']['username'];
        $stmt = $pdo->prepare(
            'SELECT id, username, full_name, email, role, patient_id, status
             FROM users WHERE username = :username LIMIT 1'
        );
        $stmt->execute(['username' => $username]);
        $row = $stmt->fetch();
    } else {
        return null;
    }

    if (!$row || $row['status'] !== 'active') {
        $_SESSION = [];
        return null;
    }

    $user = [
        'id' => (int)$row['id'],
        'username' => $row['username'],
        'fullName' => $row['full_name'] !== '' ? $row['full_name'] : $row['username'],
        'email' => $row['email'],
        'role' => $row['role'],
        'patientId' => $row['patient_id'],
    ];
    $_SESSION['user'] = $user;
    if ($user['role'] === 'admin') {
        $_SESSION['admin'] = ['username' => $user['username']];
    } else {
        unset($_SESSION['admin']);
    }
    return $user;
}

function requireAuth(PDO $pdo): array
{
    $user = getAuthenticatedUser($pdo);
    if ($user === null) {
        sendJson(['error' => 'Authentication required.'], 401);
    }
    return $user;
}

function requireStaff(PDO $pdo): array
{
    $user = requireAuth($pdo);
    if (!in_array($user['role'], ['admin', 'staff'], true)) {
        sendJson(['error' => 'Clinic staff privileges are required for this action.'], 403);
    }
    return $user;
}

function requireAdmin(PDO $pdo): array
{
    $user = requireAuth($pdo);
    if ($user['role'] !== 'admin') {
        sendJson(['error' => 'Administrator privileges are required for this action.'], 403);
    }
    return $user;
}

function findPatientUserId(PDO $pdo, ?string $patientId): ?int
{
    if ($patientId === null || $patientId === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        "SELECT id FROM users WHERE patient_id = :patient_id AND role = 'patient' AND status = 'active' LIMIT 1"
    );
    $stmt->execute(['patient_id' => $patientId]);
    $id = $stmt->fetchColumn();
    return $id !== false ? (int)$id : null;
}

function createNotification(PDO $pdo, array $data): void
{
    $recipientRole = $data['recipient_role'] ?? 'all_staff';
    $patientId = $data['patient_id'] ?? null;
    $recipientUserId = $data['recipient_user_id'] ?? null;
    if ($recipientRole === 'patient' && $recipientUserId === null && $patientId !== null) {
        $recipientUserId = findPatientUserId($pdo, $patientId);
    }

    if (!empty($data['dedupe_key'])) {
        $sql = isPg($pdo)
            ? 'INSERT INTO notifications
               (dedupe_key, recipient_role, recipient_user_id, patient_id, visit_id, appointment_id,
                category, title, message, due_date)
               VALUES (:dedupe_key, :recipient_role, :recipient_user_id, :patient_id, :visit_id,
                       :appointment_id, :category, :title, :message, :due_date)
               ON CONFLICT (dedupe_key) DO NOTHING'
            : 'INSERT IGNORE INTO notifications
               (dedupe_key, recipient_role, recipient_user_id, patient_id, visit_id, appointment_id,
                category, title, message, due_date)
               VALUES (:dedupe_key, :recipient_role, :recipient_user_id, :patient_id, :visit_id,
                       :appointment_id, :category, :title, :message, :due_date)';
    } else {
        $sql = 'INSERT INTO notifications
                (dedupe_key, recipient_role, recipient_user_id, patient_id, visit_id, appointment_id,
                 category, title, message, due_date)
                VALUES (:dedupe_key, :recipient_role, :recipient_user_id, :patient_id, :visit_id,
                        :appointment_id, :category, :title, :message, :due_date)';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'dedupe_key' => $data['dedupe_key'] ?? null,
        'recipient_role' => $recipientRole,
        'recipient_user_id' => $recipientUserId,
        'patient_id' => $patientId,
        'visit_id' => $data['visit_id'] ?? null,
        'appointment_id' => $data['appointment_id'] ?? null,
        'category' => $data['category'] ?? 'followup_needed',
        'title' => $data['title'],
        'message' => $data['message'],
        'due_date' => $data['due_date'] ?? null,
    ]);
}

function syncFollowupNotifications(PDO $pdo): void
{
    // 1. Visits marked as follow-up needed without an active scheduled appointment
    $followupVisits = $pdo->query(
        "SELECT v.id, v.patient_id, p.name AS patient_name, v.complaint, v.diagnosis, v.visit_date
         FROM visits v
         JOIN patients p ON p.id = v.patient_id
         WHERE v.status = 'followup'
           AND NOT EXISTS (
             SELECT 1 FROM appointments a
             WHERE a.visit_id = v.id AND a.status IN ('pending', 'confirmed')
           )"
    )->fetchAll();

    foreach ($followupVisits as $visit) {
        $visitId = (int)$visit['id'];
        $visitDateText = date('M j, Y', strtotime($visit['visit_date']));
        $patientName = $visit['patient_name'];
        $patientId = $visit['patient_id'];
        $complaint = $visit['complaint'];

        createNotification($pdo, [
            'dedupe_key' => "staff-visit-followup-{$visitId}",
            'recipient_role' => 'all_staff',
            'patient_id' => $patientId,
            'visit_id' => $visitId,
            'category' => 'followup_needed',
            'title' => "Follow-up check-up needed: {$patientName}",
            'message' => "{$patientName} ({$patientId}) needs a follow-up check-up for \"{$complaint}\" (visit on {$visitDateText}). Schedule an appointment or notify the patient.",
            'due_date' => $visit['visit_date'],
        ]);

        createNotification($pdo, [
            'dedupe_key' => "patient-visit-followup-{$visitId}",
            'recipient_role' => 'patient',
            'patient_id' => $patientId,
            'visit_id' => $visitId,
            'category' => 'followup_needed',
            'title' => 'Follow-up check-up recommended',
            'message' => "Trimex Colleges Clinic recommended a follow-up check-up for your {$visitDateText} visit ({$complaint}). Please book your follow-up appointment.",
            'due_date' => $visit['visit_date'],
        ]);
    }

    // 2. Scheduled follow-up check-up appointments that are overdue or due within 3 days
    $windowExpr = isPg($pdo) ? "NOW() + INTERVAL '3 days'" : 'DATE_ADD(NOW(), INTERVAL 3 DAY)';
    $dueFollowups = $pdo->query(
        "SELECT a.id, a.patient_id, p.name AS patient_name, a.visit_id, a.appointment_date,
                a.reason, a.status, a.attending_staff
         FROM appointments a
         JOIN patients p ON p.id = a.patient_id
         WHERE a.appointment_type = 'followup'
           AND a.status IN ('pending', 'confirmed')
           AND a.appointment_date <= {$windowExpr}"
    )->fetchAll();

    $now = time();
    foreach ($dueFollowups as $appt) {
        $apptId = (int)$appt['id'];
        $apptTime = strtotime($appt['appointment_date']);
        $formattedDate = date('M j, Y \a\t g:i A', $apptTime);
        $isOverdue = $apptTime < $now;
        $patientName = $appt['patient_name'];
        $patientId = $appt['patient_id'];
        $reason = $appt['reason'];

        if ($isOverdue) {
            createNotification($pdo, [
                'dedupe_key' => "staff-appt-overdue-{$apptId}",
                'recipient_role' => 'all_staff',
                'patient_id' => $patientId,
                'visit_id' => $appt['visit_id'] ? (int)$appt['visit_id'] : null,
                'appointment_id' => $apptId,
                'category' => 'followup_overdue',
                'title' => "Overdue follow-up check-up: {$patientName}",
                'message' => "{$patientName} ({$patientId}) had a follow-up check-up scheduled for {$formattedDate} ({$reason}). Please follow up, reschedule, or mark completed.",
                'due_date' => $appt['appointment_date'],
            ]);

            createNotification($pdo, [
                'dedupe_key' => "patient-appt-overdue-{$apptId}",
                'recipient_role' => 'patient',
                'patient_id' => $patientId,
                'visit_id' => $appt['visit_id'] ? (int)$appt['visit_id'] : null,
                'appointment_id' => $apptId,
                'category' => 'followup_overdue',
                'title' => 'Missed follow-up check-up',
                'message' => "Your follow-up check-up scheduled for {$formattedDate} ({$reason}) is overdue. Please reschedule or visit the clinic.",
                'due_date' => $appt['appointment_date'],
            ]);
        } else {
            createNotification($pdo, [
                'dedupe_key' => "staff-appt-upcoming-{$apptId}",
                'recipient_role' => 'all_staff',
                'patient_id' => $patientId,
                'visit_id' => $appt['visit_id'] ? (int)$appt['visit_id'] : null,
                'appointment_id' => $apptId,
                'category' => 'followup_upcoming',
                'title' => "Upcoming follow-up check-up: {$patientName}",
                'message' => "{$patientName} ({$patientId}) is scheduled for a follow-up check-up on {$formattedDate} ({$reason}).",
                'due_date' => $appt['appointment_date'],
            ]);

            createNotification($pdo, [
                'dedupe_key' => "patient-appt-upcoming-{$apptId}",
                'recipient_role' => 'patient',
                'patient_id' => $patientId,
                'visit_id' => $appt['visit_id'] ? (int)$appt['visit_id'] : null,
                'appointment_id' => $apptId,
                'category' => 'followup_upcoming',
                'title' => 'Upcoming follow-up check-up reminder',
                'message' => "Reminder: You have a follow-up check-up on {$formattedDate} ({$reason}). Please arrive 10 minutes early at Trimex Colleges Clinic.",
                'due_date' => $appt['appointment_date'],
            ]);
        }
    }
}

function formatAppointmentRow(array $row): array
{
    $ts = strtotime($row['appointment_date']);
    $now = time();
    $isActive = in_array($row['status'], ['pending', 'confirmed'], true);
    $isOverdue = $isActive && $ts < $now;
    $isDueSoon = $isActive && !$isOverdue && $ts <= $now + (3 * 86400);

    return [
        'id' => (int)$row['id'],
        'patientId' => $row['patient_id'],
        'patientName' => $row['patient_name'],
        'patientEmail' => $row['patient_email'] ?? '',
        'visitId' => $row['visit_id'] !== null ? (int)$row['visit_id'] : null,
        'type' => $row['appointment_type'],
        'appointmentDate' => $row['appointment_date'],
        'inputDateTime' => date('Y-m-d\TH:i', $ts),
        'dateLabel' => date('M j, Y', $ts),
        'timeLabel' => date('g:i A', $ts),
        'dateKey' => date('Y-m-d', $ts),
        'reason' => $row['reason'],
        'attendingStaff' => $row['attending_staff'],
        'status' => $row['status'],
        'notes' => $row['notes'],
        'isOverdue' => $isOverdue,
        'isDueSoon' => $isDueSoon,
    ];
}

function formatNotificationRow(array $row): array
{
    $createdTs = strtotime($row['created_at']);
    $dueTs = !empty($row['due_date']) ? strtotime($row['due_date']) : false;
    return [
        'id' => (int)$row['id'],
        'recipientRole' => $row['recipient_role'],
        'patientId' => $row['patient_id'],
        'patientName' => $row['patient_name'] ?? '',
        'patientEmail' => $row['patient_email'] ?? '',
        'visitId' => $row['visit_id'] !== null ? (int)$row['visit_id'] : null,
        'appointmentId' => $row['appointment_id'] !== null ? (int)$row['appointment_id'] : null,
        'category' => $row['category'],
        'title' => $row['title'],
        'message' => $row['message'],
        'dueDate' => $row['due_date'],
        'dueDateLabel' => $dueTs !== false ? date('M j, Y g:i A', $dueTs) : '',
        'isRead' => (bool)$row['is_read'],
        'createdAt' => $row['created_at'],
        'createdLabel' => date('M j, Y g:i A', $createdTs),
    ];
}

function formatVisitRow(array $row): array
{
    $visitTime = strtotime($row['visit_date']);
    return [
        'id' => (int)$row['id'],
        'name' => $row['name'],
        'patientId' => $row['patient_id'],
        'reason' => $row['complaint'],
        'severity' => $row['severity'],
        'date' => date('M j', $visitTime),
        'fullDate' => date('M j, Y', $visitTime),
        'dateKey' => date('Y-m-d', $visitTime),
        'dx' => $row['diagnosis'],
        'status' => $row['status'],
        'attendingStaff' => $row['attending_staff'],
        'vitals' => [
            'temperature' => $row['temperature'],
            'bloodPressure' => $row['blood_pressure'],
            'pulse' => $row['pulse'],
            'respiratoryRate' => $row['respiratory_rate'],
            'weight' => $row['weight'],
        ],
        'treatment' => $row['treatment'],
        'medications' => $row['medications'],
        'notes' => $row['notes'],
    ];
}

try {
    $pdo = require __DIR__ . '/db.php';
    ensureDatabaseReady($pdo);

    session_set_save_handler(new ClinicPdoSessionHandler($pdo), true);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET' && ($_GET['action'] ?? '') === 'auth-status') {
        $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        $user = getAuthenticatedUser($pdo);
        sendJson([
            'setupRequired' => $adminCount === 0,
            'authenticated' => $user !== null,
            'username' => $user['username'] ?? null,
            'user' => $user,
        ]);
    }

    if ($method === 'GET') {
        $user = requireAuth($pdo);
        syncFollowupNotifications($pdo);

        if ($user['role'] === 'patient') {
            $patientId = $user['patientId'];
            if (!$patientId) {
                sendJson(['error' => 'Your account is not linked to a student patient record. Contact the clinic administrator.'], 403);
            }

            $patientStmt = $pdo->prepare(
                'SELECT id, name, first_name AS firstName, last_name AS lastName,
                        date_of_birth AS dateOfBirth, gender, contact_number AS contactNumber,
                        email, course, year_level AS year, blood_type AS blood,
                        emergency_contact AS emergencyContact,
                        emergency_contact_number AS emergencyContactNumber,
                        allergies, existing_conditions AS existingConditions, status
                 FROM patients WHERE id = :id LIMIT 1'
            );
            $patientStmt->execute(['id' => $patientId]);
            $patient = $patientStmt->fetch();

            $visitStmt = $pdo->prepare(
                'SELECT v.id, v.patient_id, p.name, v.complaint, v.severity, v.visit_date,
                        v.diagnosis, v.status, v.attending_staff, v.temperature,
                        v.blood_pressure, v.pulse, v.respiratory_rate, v.weight,
                        v.treatment, v.medications, v.notes
                 FROM visits v JOIN patients p ON p.id = v.patient_id
                 WHERE v.patient_id = :patient_id
                 ORDER BY v.visit_date DESC, v.id DESC'
            );
            $visitStmt->execute(['patient_id' => $patientId]);
            $visits = array_map('formatVisitRow', $visitStmt->fetchAll());

            $apptStmt = $pdo->prepare(
                'SELECT a.id, a.patient_id, p.name AS patient_name, p.email AS patient_email,
                        a.visit_id, a.appointment_type, a.appointment_date, a.reason,
                        a.attending_staff, a.status, a.notes
                 FROM appointments a JOIN patients p ON p.id = a.patient_id
                 WHERE a.patient_id = :patient_id
                 ORDER BY a.appointment_date ASC, a.id DESC'
            );
            $apptStmt->execute(['patient_id' => $patientId]);
            $appointments = array_map('formatAppointmentRow', $apptStmt->fetchAll());

            $notifStmt = $pdo->prepare(
                "SELECT n.id, n.recipient_role, n.patient_id, p.name AS patient_name, p.email AS patient_email,
                        n.visit_id, n.appointment_id, n.category, n.title, n.message,
                        n.due_date, n.is_read, n.created_at
                 FROM notifications n
                 LEFT JOIN patients p ON p.id = n.patient_id
                 WHERE n.recipient_role = 'patient'
                   AND (n.recipient_user_id = :user_id OR n.patient_id = :patient_id)
                 ORDER BY n.is_read ASC, n.created_at DESC, n.id DESC
                 LIMIT 100"
            );
            $notifStmt->execute(['user_id' => $user['id'], 'patient_id' => $patientId]);
            $notifications = array_map('formatNotificationRow', $notifStmt->fetchAll());
            $unreadCount = count(array_filter($notifications, static fn(array $n): bool => !$n['isRead']));

            sendJson([
                'currentUser' => $user,
                'patient' => $patient ?: null,
                'patients' => $patient ? [$patient] : [],
                'visits' => $visits,
                'appointments' => $appointments,
                'notifications' => $notifications,
                'unreadNotificationCount' => $unreadCount,
                'inventory' => [],
                'inventoryValue' => 0,
                'users' => [],
            ]);
        }

        // Admin & Staff response
        $patients = $pdo->query(
            'SELECT id, name, first_name AS firstName, last_name AS lastName,
                    date_of_birth AS dateOfBirth, gender, contact_number AS contactNumber,
                    email, course, year_level AS year, blood_type AS blood,
                    emergency_contact AS emergencyContact,
                    emergency_contact_number AS emergencyContactNumber,
                    allergies, existing_conditions AS existingConditions, status
             FROM patients ORDER BY name'
        )->fetchAll();

        $inventoryRows = $pdo->query(
            'SELECT id, name, supplier, category, quantity, unit, minimum_stock,
                    unit_cost, expiry_date, location, description
             FROM inventory ORDER BY id'
        )->fetchAll();
        $inventory = array_map(static function (array $row): array {
            $expiryDate = $row['expiry_date'];
            $expiryTime = $expiryDate ? strtotime($expiryDate) : false;
            $warn = $expiryTime !== false
                && $expiryTime >= strtotime('today')
                && $expiryTime <= strtotime('+90 days');

            return [
                'id' => (int)$row['id'],
                'name' => $row['name'],
                'supplier' => $row['supplier'],
                'category' => $row['category'],
                'qty' => (int)$row['quantity'],
                'unit' => $row['unit'],
                'min' => (int)$row['minimum_stock'],
                'unitCost' => (float)$row['unit_cost'],
                'expiry' => $expiryTime === false ? '—' : date('M j, Y', $expiryTime),
                'expiryDate' => $expiryDate,
                'location' => $row['location'],
                'description' => $row['description'],
                'warn' => $warn,
                'status' => (int)$row['quantity'] <= (int)$row['minimum_stock'] ? 'lowstock' : 'instock',
            ];
        }, $inventoryRows);

        $visitRows = $pdo->query(
            'SELECT v.id, v.patient_id, p.name, v.complaint, v.severity, v.visit_date,
                    v.diagnosis, v.status, v.attending_staff, v.temperature,
                    v.blood_pressure, v.pulse, v.respiratory_rate, v.weight,
                    v.treatment, v.medications, v.notes
             FROM visits v JOIN patients p ON p.id = v.patient_id
             ORDER BY v.visit_date DESC, v.id DESC'
        )->fetchAll();
        $visits = array_map('formatVisitRow', $visitRows);

        $apptRows = $pdo->query(
            "SELECT a.id, a.patient_id, p.name AS patient_name, p.email AS patient_email,
                    a.visit_id, a.appointment_type, a.appointment_date, a.reason,
                    a.attending_staff, a.status, a.notes
             FROM appointments a JOIN patients p ON p.id = a.patient_id
             ORDER BY CASE a.status
                        WHEN 'pending' THEN 1
                        WHEN 'confirmed' THEN 2
                        WHEN 'completed' THEN 3
                        WHEN 'cancelled' THEN 4
                        ELSE 5
                      END,
                      a.appointment_date ASC, a.id DESC"
        )->fetchAll();
        $appointments = array_map('formatAppointmentRow', $apptRows);

        $notifRows = $pdo->query(
            "SELECT n.id, n.recipient_role, n.patient_id, p.name AS patient_name, p.email AS patient_email,
                    n.visit_id, n.appointment_id, n.category, n.title, n.message,
                    n.due_date, n.is_read, n.created_at
             FROM notifications n
             LEFT JOIN patients p ON p.id = n.patient_id
             WHERE n.recipient_role = 'all_staff'
             ORDER BY n.is_read ASC, n.created_at DESC, n.id DESC
             LIMIT 100"
        )->fetchAll();
        $notifications = array_map('formatNotificationRow', $notifRows);
        $unreadCount = count(array_filter($notifications, static fn(array $n): bool => !$n['isRead']));

        $users = [];
        if ($user['role'] === 'admin') {
            $userRows = $pdo->query(
                "SELECT u.id, u.username, u.full_name, u.email, u.role, u.patient_id,
                        p.name AS patient_name, u.status, u.last_login, u.created_at
                 FROM users u
                 LEFT JOIN patients p ON p.id = u.patient_id
                 ORDER BY CASE u.role
                            WHEN 'admin' THEN 1
                            WHEN 'staff' THEN 2
                            WHEN 'patient' THEN 3
                            ELSE 4
                          END, u.username ASC"
            )->fetchAll();
            $users = array_map(static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'username' => $row['username'],
                    'fullName' => $row['full_name'],
                    'email' => $row['email'],
                    'role' => $row['role'],
                    'patientId' => $row['patient_id'],
                    'patientName' => $row['patient_name'] ?? '',
                    'status' => $row['status'],
                    'lastLogin' => $row['last_login'] ? date('M j, Y g:i A', strtotime($row['last_login'])) : 'Never',
                    'createdAt' => date('M j, Y', strtotime($row['created_at'])),
                ];
            }, $userRows);
        }

        $inventoryValue = (float)$pdo->query(
            'SELECT COALESCE(SUM(quantity * unit_cost), 0) FROM inventory'
        )->fetchColumn();

        sendJson([
            'currentUser' => $user,
            'patients' => $patients,
            'inventory' => $inventory,
            'visits' => $visits,
            'appointments' => $appointments,
            'notifications' => $notifications,
            'unreadNotificationCount' => $unreadCount,
            'users' => $users,
            'inventoryValue' => $inventoryValue,
        ]);
    }

    if ($method !== 'POST') {
        sendJson(['error' => 'Method not allowed.'], 405);
    }

    try {
        $input = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        sendJson(['error' => 'Request body must be valid JSON.'], 400);
    }
    if (!is_array($input)) {
        sendJson(['error' => 'Request body must be a JSON object.'], 400);
    }

    $type = readText($input, 'type');

    if ($type === 'auth') {
        $action = readText($input, 'action');

        if ($action === 'setup') {
            $username = strtolower(readText($input, 'username'));
            $fullName = readText($input, 'fullName', $username);
            $email = readText($input, 'email');
            $password = (string)($input['password'] ?? '');
            if (!preg_match('/^[a-z0-9._@-]{3,80}$/', $username)
                || strlen($password) < 12 || strlen($password) > 72) {
                sendJson(['error' => 'Use a valid username and a password between 12 and 72 characters.'], 422);
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                sendJson(['error' => 'Please enter a valid email address.'], 422);
            }

            $setupError = null;
            $newUserId = 0;
            $existingLogin = null;

            if (isPg($pdo)) {
                $pdo->beginTransaction();
                $pdo->query('SELECT pg_advisory_xact_lock(8421001)');
                $lockAcquired = true;
            } else {
                $lockAcquired = (int)$pdo->query("SELECT GET_LOCK('clinic_admin_setup', 5)")->fetchColumn() === 1;
            }
            if (!$lockAcquired) {
                sendJson(['error' => 'Admin setup is busy. Please try again.'], 503);
            }

            try {
                if ((int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0) {
                    $existingStmt = $pdo->prepare(
                        'SELECT id, username, full_name, email, password_hash, role, patient_id, status
                         FROM users WHERE username = :username LIMIT 1'
                    );
                    $existingStmt->execute(['username' => $username]);
                    $existingAccount = $existingStmt->fetch();
                    if ($existingAccount && $existingAccount['status'] === 'active'
                        && password_verify($password, $existingAccount['password_hash'])) {
                        $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = :id')
                            ->execute(['id' => (int)$existingAccount['id']]);
                        $existingLogin = [
                            'id' => (int)$existingAccount['id'],
                            'username' => $existingAccount['username'],
                            'fullName' => $existingAccount['full_name'] !== '' ? $existingAccount['full_name'] : $existingAccount['username'],
                            'email' => $existingAccount['email'],
                            'role' => $existingAccount['role'],
                            'patientId' => $existingAccount['patient_id'],
                        ];
                    } else {
                        $setupError = 'An admin account already exists. Refresh the page and sign in instead.';
                    }
                } else {
                    $newUserId = insertAndGetId(
                        $pdo,
                        "INSERT INTO users (username, full_name, email, password_hash, role, status, last_login)
                         VALUES (:username, :full_name, :email, :password_hash, 'admin', 'active', NOW())",
                        [
                            'username' => $username,
                            'full_name' => $fullName,
                            'email' => $email,
                            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        ]
                    );
                }

                if (isPg($pdo)) {
                    $pdo->commit();
                } else {
                    $pdo->query("SELECT RELEASE_LOCK('clinic_admin_setup')");
                }
            } catch (Throwable $setupThrowable) {
                if (isPg($pdo) && $pdo->inTransaction()) {
                    $pdo->rollBack();
                } elseif (!isPg($pdo)) {
                    $pdo->query("SELECT RELEASE_LOCK('clinic_admin_setup')");
                }
                throw $setupThrowable;
            }

            if ($existingLogin !== null) {
                session_regenerate_id(true);
                $_SESSION['user'] = $existingLogin;
                if ($existingLogin['role'] === 'admin') {
                    $_SESSION['admin'] = ['username' => $existingLogin['username']];
                } else {
                    unset($_SESSION['admin']);
                }
                sendJson(['authenticated' => true, 'username' => $existingLogin['username'], 'user' => $existingLogin]);
            }

            if ($setupError !== null) {
                sendJson(['error' => $setupError], 409);
            }
            session_regenerate_id(true);
            $sessionUser = [
                'id' => $newUserId,
                'username' => $username,
                'fullName' => $fullName,
                'email' => $email,
                'role' => 'admin',
                'patientId' => null,
            ];
            $_SESSION['user'] = $sessionUser;
            $_SESSION['admin'] = ['username' => $username];
            sendJson(['authenticated' => true, 'username' => $username, 'user' => $sessionUser], 201);
        }

        if ($action === 'login') {
            $username = strtolower(readText($input, 'username'));
            $password = (string)($input['password'] ?? '');
            $statement = $pdo->prepare(
                'SELECT id, username, full_name, email, password_hash, role, patient_id, status
                 FROM users WHERE username = :username LIMIT 1'
            );
            $statement->execute(['username' => $username]);
            $account = $statement->fetch();
            if (!$account || !password_verify($password, $account['password_hash'])) {
                sendJson(['error' => 'Incorrect username or password.'], 401);
            }
            if ($account['status'] !== 'active') {
                sendJson(['error' => 'This account is inactive. Contact the clinic administrator.'], 403);
            }
            $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = :id')
                ->execute(['id' => (int)$account['id']]);

            session_regenerate_id(true);
            $sessionUser = [
                'id' => (int)$account['id'],
                'username' => $account['username'],
                'fullName' => $account['full_name'] !== '' ? $account['full_name'] : $account['username'],
                'email' => $account['email'],
                'role' => $account['role'],
                'patientId' => $account['patient_id'],
            ];
            $_SESSION['user'] = $sessionUser;
            if ($account['role'] === 'admin') {
                $_SESSION['admin'] = ['username' => $account['username']];
            } else {
                unset($_SESSION['admin']);
            }
            sendJson(['authenticated' => true, 'username' => $account['username'], 'user' => $sessionUser]);
        }

        if ($action === 'register-patient') {
            $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ($adminCount === 0) {
                sendJson(['error' => 'The clinic admin account must be created first.'], 409);
            }
            $patientId = readText($input, 'patientId');
            $username = strtolower(readText($input, 'username'));
            $password = (string)($input['password'] ?? '');
            $passwordConfirm = (string)($input['passwordConfirm'] ?? '');

            if ($patientId === '') {
                sendJson(['error' => 'Student ID is required.'], 422);
            }
            if (!preg_match('/^[a-z0-9._@-]{3,80}$/', $username)) {
                sendJson(['error' => 'Username must be 3–80 characters (letters, numbers, ., _, @, -).'], 422);
            }
            if ($password !== $passwordConfirm) {
                sendJson(['error' => 'Passwords do not match.'], 422);
            }
            if (strlen($password) < 8 || strlen($password) > 72) {
                sendJson(['error' => 'Password must be between 8 and 72 characters.'], 422);
            }

            $patientStmt = $pdo->prepare('SELECT id, name, email FROM patients WHERE id = :id LIMIT 1');
            $patientStmt->execute(['id' => $patientId]);
            $patient = $patientStmt->fetch();
            if (!$patient) {
                sendJson(['error' => 'Student ID not found in clinic records. Ask clinic staff to register you first.'], 404);
            }

            $existingUserStmt = $pdo->prepare(
                'SELECT id FROM users WHERE username = :username OR patient_id = :patient_id LIMIT 1'
            );
            $existingUserStmt->execute(['username' => $username, 'patient_id' => $patient['id']]);
            if ($existingUserStmt->fetch()) {
                sendJson(['error' => 'That username or Student ID already has an account. Try signing in instead.'], 409);
            }

            $newUserId = insertAndGetId(
                $pdo,
                "INSERT INTO users (username, full_name, email, password_hash, role, patient_id, status, last_login)
                 VALUES (:username, :full_name, :email, :password_hash, 'patient', :patient_id, 'active', NOW())",
                [
                    'username' => $username,
                    'full_name' => $patient['name'],
                    'email' => $patient['email'],
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'patient_id' => $patient['id'],
                ]
            );

            // Attach any existing notifications for this patient to the new user account
            $pdo->prepare(
                "UPDATE notifications SET recipient_user_id = :user_id
                 WHERE recipient_role = 'patient' AND patient_id = :patient_id AND recipient_user_id IS NULL"
            )->execute(['user_id' => $newUserId, 'patient_id' => $patient['id']]);

            session_regenerate_id(true);
            $sessionUser = [
                'id' => $newUserId,
                'username' => $username,
                'fullName' => $patient['name'],
                'email' => $patient['email'],
                'role' => 'patient',
                'patientId' => $patient['id'],
            ];
            $_SESSION['user'] = $sessionUser;
            unset($_SESSION['admin']);
            sendJson(['authenticated' => true, 'username' => $username, 'user' => $sessionUser], 201);
        }

        if ($action === 'change-password') {
            $user = requireAuth($pdo);

            $currentPassword = (string)($input['currentPassword'] ?? '');
            $newPassword = (string)($input['password'] ?? '');
            $passwordConfirm = (string)($input['passwordConfirm'] ?? '');
            if ($newPassword !== $passwordConfirm) {
                sendJson(['error' => 'The new passwords do not match.'], 422);
            }
            $minLen = $user['role'] === 'admin' ? 12 : 8;
            if (strlen($newPassword) < $minLen || strlen($newPassword) > 72) {
                sendJson(['error' => "Use a password between {$minLen} and 72 characters."], 422);
            }

            $statement = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
            $statement->execute(['id' => $user['id']]);
            $account = $statement->fetch();
            if (!$account || !password_verify($currentPassword, $account['password_hash'])) {
                sendJson(['error' => 'The current password is incorrect.'], 422);
            }

            $statement = $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
            $statement->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id' => $user['id'],
            ]);
            session_regenerate_id(true);
            sendJson(['passwordChanged' => true]);
        }

        if ($action === 'logout') {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                setcookie(session_name(), '', [
                    'expires' => time() - 42000,
                    'path' => '/',
                    'secure' => $isHttps,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
            session_destroy();
            sendJson(['authenticated' => false]);
        }

        sendJson(['error' => 'Unknown authentication action.'], 422);
    }

    // All remaining endpoints require authentication
    $currentUser = requireAuth($pdo);

    // Notifications (accessible by all authenticated users, scoped by role)
    if ($type === 'notification') {
        $action = readText($input, 'action');

        if ($action === 'mark-read') {
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                sendJson(['error' => 'A valid notification ID is required.'], 422);
            }
            if ($currentUser['role'] === 'patient') {
                $stmt = $pdo->prepare(
                    "UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE id = :id AND recipient_role = 'patient'
                       AND (recipient_user_id = :user_id OR patient_id = :patient_id)"
                );
                $stmt->execute([
                    'id' => $id,
                    'user_id' => $currentUser['id'],
                    'patient_id' => $currentUser['patientId'],
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE id = :id AND recipient_role = 'all_staff'"
                );
                $stmt->execute(['id' => $id]);
            }
            sendJson(['markedRead' => true, 'id' => $id]);
        }

        if ($action === 'mark-all-read') {
            if ($currentUser['role'] === 'patient') {
                $stmt = $pdo->prepare(
                    "UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE is_read = 0 AND recipient_role = 'patient'
                       AND (recipient_user_id = :user_id OR patient_id = :patient_id)"
                );
                $stmt->execute([
                    'user_id' => $currentUser['id'],
                    'patient_id' => $currentUser['patientId'],
                ]);
            } else {
                $pdo->exec(
                    "UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE is_read = 0 AND recipient_role = 'all_staff'"
                );
            }
            sendJson(['markedAllRead' => true]);
        }

        if ($action === 'send-followup') {
            requireStaff($pdo);
            $patientId = readText($input, 'patientId');
            $title = readText($input, 'title', 'Follow-up check-up reminder');
            $message = readText($input, 'message');
            $dueDateRaw = readText($input, 'dueDate');
            $dueDate = $dueDateRaw !== '' ? parseDateTimeInput($dueDateRaw) : null;
            if ($dueDateRaw !== '' && $dueDate === null) {
                sendJson(['error' => 'Invalid follow-up due date format.'], 422);
            }
            $visitId = filter_var($input['visitId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
            $appointmentId = filter_var($input['appointmentId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

            if ($patientId === '' || $title === '' || $message === '') {
                sendJson(['error' => 'Patient, title, and message are required.'], 422);
            }
            if (strlen($title) > 180 || strlen($message) > 2000) {
                sendJson(['error' => 'Title or message is too long.'], 422);
            }

            $patientStmt = $pdo->prepare('SELECT id, name FROM patients WHERE id = :id LIMIT 1');
            $patientStmt->execute(['id' => $patientId]);
            $patient = $patientStmt->fetch();
            if (!$patient) {
                sendJson(['error' => 'Patient not found.'], 404);
            }

            createNotification($pdo, [
                'recipient_role' => 'patient',
                'patient_id' => $patient['id'],
                'visit_id' => $visitId,
                'appointment_id' => $appointmentId,
                'category' => $appointmentId ? 'followup_upcoming' : 'followup_needed',
                'title' => $title,
                'message' => $message,
                'due_date' => $dueDate,
            ]);

            sendJson(['sent' => true, 'patient' => $patient['name']], 201);
        }

        sendJson(['error' => 'Unknown notification action.'], 422);
    }

    // Appointments (both staff/admin and patient portal users)
    if ($type === 'appointment') {
        $action = readText($input, 'action', 'create');
        $allowedTypes = ['checkup', 'followup', 'consultation', 'clearance'];
        $allowedStatuses = ['pending', 'confirmed', 'completed', 'cancelled'];
        $isPatientUser = $currentUser['role'] === 'patient';

        if ($action === 'create') {
            $patientId = $isPatientUser ? (string)$currentUser['patientId'] : readText($input, 'patientId');
            $apptType = readText($input, 'appointmentType', 'checkup');
            $apptDate = parseDateTimeInput(readText($input, 'appointmentDate'));
            $reason = readText($input, 'reason');
            $attendingStaff = $isPatientUser ? '' : readText($input, 'attendingStaff');
            $status = $isPatientUser ? 'pending' : readText($input, 'status', 'confirmed');
            $notes = readText($input, 'notes');
            $visitId = filter_var($input['visitId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

            if ($patientId === '' || $reason === '' || $apptDate === null) {
                sendJson(['error' => 'Patient, valid date/time, and reason are required.'], 422);
            }
            if (!in_array($apptType, $allowedTypes, true) || !in_array($status, $allowedStatuses, true)) {
                sendJson(['error' => 'Invalid appointment type or status.'], 422);
            }

            $patientStmt = $pdo->prepare('SELECT id, name FROM patients WHERE id = :id LIMIT 1');
            $patientStmt->execute(['id' => $patientId]);
            $patient = $patientStmt->fetch();
            if (!$patient) {
                sendJson(['error' => 'Patient not found.'], 404);
            }

            if ($visitId !== null) {
                $visitCheck = $pdo->prepare('SELECT id FROM visits WHERE id = :id AND patient_id = :patient_id LIMIT 1');
                $visitCheck->execute(['id' => $visitId, 'patient_id' => $patientId]);
                if (!$visitCheck->fetch()) {
                    $visitId = null;
                }
            }

            $appointmentId = insertAndGetId(
                $pdo,
                'INSERT INTO appointments
                 (patient_id, visit_id, appointment_type, appointment_date, reason, attending_staff, status, notes, created_by)
                 VALUES (:patient_id, :visit_id, :appointment_type, :appointment_date, :reason,
                         :attending_staff, :status, :notes, :created_by)',
                [
                    'patient_id' => $patientId,
                    'visit_id' => $visitId,
                    'appointment_type' => $apptType,
                    'appointment_date' => $apptDate,
                    'reason' => $reason,
                    'attending_staff' => $attendingStaff,
                    'status' => $status,
                    'notes' => $notes,
                    'created_by' => $currentUser['id'],
                ]
            );
            $formattedDate = date('M j, Y \a\t g:i A', strtotime($apptDate));

            if ($visitId !== null && $apptType === 'followup') {
                $pdo->prepare(
                    "UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE visit_id = :visit_id AND category = 'followup_needed' AND is_read = 0"
                )->execute(['visit_id' => $visitId]);
            }

            if ($isPatientUser) {
                $typeLabel = $apptType === 'followup' ? 'follow-up check-up' : $apptType;
                createNotification($pdo, [
                    'recipient_role' => 'all_staff',
                    'patient_id' => $patientId,
                    'visit_id' => $visitId,
                    'appointment_id' => $appointmentId,
                    'category' => $apptType === 'followup' ? 'followup_upcoming' : 'appointment_update',
                    'title' => "New {$typeLabel} request: {$patient['name']}",
                    'message' => "{$patient['name']} ({$patientId}) requested a {$typeLabel} appointment on {$formattedDate} for \"{$reason}\".",
                    'due_date' => $apptDate,
                ]);
            } else {
                $isFollowup = $apptType === 'followup';
                createNotification($pdo, [
                    'recipient_role' => 'patient',
                    'patient_id' => $patientId,
                    'visit_id' => $visitId,
                    'appointment_id' => $appointmentId,
                    'category' => $isFollowup ? 'followup_upcoming' : 'appointment_update',
                    'title' => $isFollowup ? 'Follow-up check-up scheduled' : 'Clinic appointment scheduled',
                    'message' => "Trimex Colleges Clinic scheduled your " . ($isFollowup ? 'follow-up check-up' : 'appointment') . " for {$formattedDate} ({$reason}).",
                    'due_date' => $apptDate,
                ]);
            }

            sendJson(['id' => $appointmentId], 201);
        }

        if ($action === 'update') {
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                sendJson(['error' => 'A valid appointment ID is required.'], 422);
            }
            $existingStmt = $pdo->prepare(
                'SELECT a.*, p.name AS patient_name FROM appointments a
                 JOIN patients p ON p.id = a.patient_id WHERE a.id = :id LIMIT 1'
            );
            $existingStmt->execute(['id' => $id]);
            $existing = $existingStmt->fetch();
            if (!$existing) {
                sendJson(['error' => 'Appointment not found.'], 404);
            }
            if ($isPatientUser && $existing['patient_id'] !== $currentUser['patientId']) {
                sendJson(['error' => 'You can only manage your own appointments.'], 403);
            }
            if ($isPatientUser && !in_array($existing['status'], ['pending', 'confirmed'], true)) {
                sendJson(['error' => 'Completed or cancelled appointments cannot be rescheduled.'], 422);
            }

            $apptType = readText($input, 'appointmentType', $existing['appointment_type']);
            $apptDate = parseDateTimeInput(readText($input, 'appointmentDate', $existing['appointment_date']));
            $reason = readText($input, 'reason', $existing['reason']);
            $attendingStaff = $isPatientUser ? $existing['attending_staff'] : readText($input, 'attendingStaff', $existing['attending_staff']);
            $status = $isPatientUser ? 'pending' : readText($input, 'status', $existing['status']);
            $notes = readText($input, 'notes', $existing['notes']);

            if ($reason === '' || $apptDate === null) {
                sendJson(['error' => 'A valid date/time and reason are required.'], 422);
            }
            if (!in_array($apptType, $allowedTypes, true) || !in_array($status, $allowedStatuses, true)) {
                sendJson(['error' => 'Invalid appointment type or status.'], 422);
            }

            $stmt = $pdo->prepare(
                'UPDATE appointments
                 SET appointment_type = :appointment_type, appointment_date = :appointment_date,
                     reason = :reason, attending_staff = :attending_staff, status = :status, notes = :notes
                 WHERE id = :id'
            );
            $stmt->execute([
                'appointment_type' => $apptType,
                'appointment_date' => $apptDate,
                'reason' => $reason,
                'attending_staff' => $attendingStaff,
                'status' => $status,
                'notes' => $notes,
                'id' => $id,
            ]);

            // Reset deduped upcoming/overdue reminders if schedule changed
            if ($apptDate !== $existing['appointment_date']) {
                $pdo->prepare(
                    'DELETE FROM notifications WHERE dedupe_key IN (:k1, :k2, :k3, :k4)'
                )->execute([
                    'k1' => "staff-appt-upcoming-{$id}",
                    'k2' => "patient-appt-upcoming-{$id}",
                    'k3' => "staff-appt-overdue-{$id}",
                    'k4' => "patient-appt-overdue-{$id}",
                ]);
            }

            $formattedDate = date('M j, Y \a\t g:i A', strtotime($apptDate));
            if ($isPatientUser) {
                createNotification($pdo, [
                    'recipient_role' => 'all_staff',
                    'patient_id' => $existing['patient_id'],
                    'appointment_id' => $id,
                    'category' => 'appointment_update',
                    'title' => "Appointment rescheduled: {$existing['patient_name']}",
                    'message' => "{$existing['patient_name']} requested to reschedule their appointment to {$formattedDate} ({$reason}).",
                    'due_date' => $apptDate,
                ]);
            } else {
                createNotification($pdo, [
                    'recipient_role' => 'patient',
                    'patient_id' => $existing['patient_id'],
                    'appointment_id' => $id,
                    'category' => $apptType === 'followup' ? 'followup_upcoming' : 'appointment_update',
                    'title' => $apptType === 'followup' ? 'Follow-up check-up updated' : 'Appointment updated',
                    'message' => "Your clinic appointment has been updated to {$formattedDate} (Status: {$status}).",
                    'due_date' => $apptDate,
                ]);
            }

            sendJson(['id' => $id]);
        }

        if ($action === 'status') {
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $status = readText($input, 'status');
            if ($id === false || !in_array($status, $allowedStatuses, true)) {
                sendJson(['error' => 'A valid appointment ID and status are required.'], 422);
            }

            $existingStmt = $pdo->prepare(
                'SELECT a.*, p.name AS patient_name FROM appointments a
                 JOIN patients p ON p.id = a.patient_id WHERE a.id = :id LIMIT 1'
            );
            $existingStmt->execute(['id' => $id]);
            $existing = $existingStmt->fetch();
            if (!$existing) {
                sendJson(['error' => 'Appointment not found.'], 404);
            }
            if ($isPatientUser) {
                if ($existing['patient_id'] !== $currentUser['patientId']) {
                    sendJson(['error' => 'You can only manage your own appointments.'], 403);
                }
                if ($status !== 'cancelled') {
                    sendJson(['error' => 'Patients can only cancel their own appointments.'], 403);
                }
            }

            $pdo->prepare('UPDATE appointments SET status = :status WHERE id = :id')
                ->execute(['status' => $status, 'id' => $id]);

            if (in_array($status, ['completed', 'cancelled'], true)) {
                $pdo->prepare(
                    'UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE appointment_id = :id AND is_read = 0'
                )->execute(['id' => $id]);
            }

            if ($status === 'completed' && $existing['appointment_type'] === 'followup' && !empty($existing['visit_id'])) {
                $pdo->prepare("UPDATE visits SET status = 'completed' WHERE id = :visit_id AND status = 'followup'")
                    ->execute(['visit_id' => (int)$existing['visit_id']]);
            }

            $formattedDate = date('M j, Y \a\t g:i A', strtotime($existing['appointment_date']));
            if ($isPatientUser) {
                createNotification($pdo, [
                    'recipient_role' => 'all_staff',
                    'patient_id' => $existing['patient_id'],
                    'appointment_id' => $id,
                    'category' => 'appointment_update',
                    'title' => "Appointment cancelled: {$existing['patient_name']}",
                    'message' => "{$existing['patient_name']} cancelled their appointment scheduled for {$formattedDate}.",
                    'due_date' => $existing['appointment_date'],
                ]);
            } else {
                createNotification($pdo, [
                    'recipient_role' => 'patient',
                    'patient_id' => $existing['patient_id'],
                    'appointment_id' => $id,
                    'category' => 'appointment_update',
                    'title' => "Appointment {$status}",
                    'message' => "Your clinic appointment for {$formattedDate} ({$existing['reason']}) is now marked as {$status}.",
                    'due_date' => $existing['appointment_date'],
                ]);
            }

            sendJson(['id' => $id, 'status' => $status]);
        }

        sendJson(['error' => 'Unknown appointment action.'], 422);
    }

    // User Management (Admin only)
    if ($type === 'user') {
        $admin = requireAdmin($pdo);
        $action = readText($input, 'action', 'create');
        $allowedRoles = ['admin', 'staff', 'patient'];
        $allowedStatuses = ['active', 'inactive'];

        if ($action === 'create') {
            $username = strtolower(readText($input, 'username'));
            $fullName = readText($input, 'fullName');
            $email = readText($input, 'email');
            $role = readText($input, 'role', 'staff');
            $status = readText($input, 'status', 'active');
            $patientId = readText($input, 'patientId') ?: null;
            $password = (string)($input['password'] ?? '');

            if (!preg_match('/^[a-z0-9._@-]{3,80}$/', $username)) {
                sendJson(['error' => 'Username must be 3–80 characters (letters, numbers, ., _, @, -).'], 422);
            }
            if (!in_array($role, $allowedRoles, true) || !in_array($status, $allowedStatuses, true)) {
                sendJson(['error' => 'Invalid role or account status.'], 422);
            }
            $minLen = $role === 'admin' ? 12 : 8;
            if (strlen($password) < $minLen || strlen($password) > 72) {
                sendJson(['error' => "Password must be between {$minLen} and 72 characters for {$role} accounts."], 422);
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                sendJson(['error' => 'Please provide a valid email address.'], 422);
            }

            if ($role === 'patient') {
                if ($patientId === null) {
                    sendJson(['error' => 'Select a patient record to link this student/patient account.'], 422);
                }
                $pStmt = $pdo->prepare('SELECT id, name, email FROM patients WHERE id = :id LIMIT 1');
                $pStmt->execute(['id' => $patientId]);
                $patient = $pStmt->fetch();
                if (!$patient) {
                    sendJson(['error' => 'Selected patient record was not found.'], 404);
                }
                if ($fullName === '') {
                    $fullName = $patient['name'];
                }
                if ($email === '' && $patient['email'] !== '') {
                    $email = $patient['email'];
                }
            } else {
                $patientId = null;
            }

            if ($patientId !== null) {
                $dupStmt = $pdo->prepare(
                    'SELECT id FROM users WHERE username = :username OR patient_id = :patient_id LIMIT 1'
                );
                $dupStmt->execute(['username' => $username, 'patient_id' => $patientId]);
            } else {
                $dupStmt = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
                $dupStmt->execute(['username' => $username]);
            }
            if ($dupStmt->fetch()) {
                sendJson(['error' => 'That username or linked patient already has an account.'], 409);
            }

            $newId = insertAndGetId(
                $pdo,
                'INSERT INTO users (username, full_name, email, password_hash, role, patient_id, status)
                 VALUES (:username, :full_name, :email, :password_hash, :role, :patient_id, :status)',
                [
                    'username' => $username,
                    'full_name' => $fullName !== '' ? $fullName : $username,
                    'email' => $email,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'role' => $role,
                    'patient_id' => $patientId,
                    'status' => $status,
                ]
            );

            if ($role === 'patient' && $patientId !== null) {
                $pdo->prepare(
                    "UPDATE notifications SET recipient_user_id = :user_id
                     WHERE recipient_role = 'patient' AND patient_id = :patient_id AND recipient_user_id IS NULL"
                )->execute(['user_id' => $newId, 'patient_id' => $patientId]);
            }

            sendJson(['id' => $newId], 201);
        }

        if ($action === 'update') {
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                sendJson(['error' => 'A valid user ID is required.'], 422);
            }
            $existingStmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
            $existingStmt->execute(['id' => $id]);
            $existing = $existingStmt->fetch();
            if (!$existing) {
                sendJson(['error' => 'User account not found.'], 404);
            }

            $fullName = readText($input, 'fullName', $existing['full_name']);
            $email = readText($input, 'email', $existing['email']);
            $role = readText($input, 'role', $existing['role']);
            $status = readText($input, 'status', $existing['status']);
            $patientId = readText($input, 'patientId') ?: null;
            $password = (string)($input['password'] ?? '');

            if (!in_array($role, $allowedRoles, true) || !in_array($status, $allowedStatuses, true)) {
                sendJson(['error' => 'Invalid role or account status.'], 422);
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                sendJson(['error' => 'Please provide a valid email address.'], 422);
            }
            if ($id === $admin['id'] && ($role !== 'admin' || $status !== 'active')) {
                sendJson(['error' => 'You cannot demote or deactivate your own signed-in admin account.'], 422);
            }

            if ($existing['role'] === 'admin' && ($role !== 'admin' || $status !== 'active')) {
                $otherAdmins = (int)$pdo->query(
                    "SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id != {$id}"
                )->fetchColumn();
                if ($otherAdmins === 0) {
                    sendJson(['error' => 'At least one active administrator account must remain.'], 422);
                }
            }

            if ($role === 'patient') {
                if ($patientId === null) {
                    sendJson(['error' => 'Select a patient record to link this student/patient account.'], 422);
                }
                $pStmt = $pdo->prepare('SELECT id FROM patients WHERE id = :id LIMIT 1');
                $pStmt->execute(['id' => $patientId]);
                if (!$pStmt->fetch()) {
                    sendJson(['error' => 'Selected patient record was not found.'], 404);
                }
                $dupPatient = $pdo->prepare('SELECT id FROM users WHERE patient_id = :pid AND id != :id LIMIT 1');
                $dupPatient->execute(['pid' => $patientId, 'id' => $id]);
                if ($dupPatient->fetch()) {
                    sendJson(['error' => 'Another user account is already linked to that Student ID.'], 409);
                }
            } else {
                $patientId = null;
            }

            if ($password !== '') {
                $minLen = $role === 'admin' ? 12 : 8;
                if (strlen($password) < $minLen || strlen($password) > 72) {
                    sendJson(['error' => "New password must be between {$minLen} and 72 characters."], 422);
                }
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET full_name = :full_name, email = :email, role = :role,
                         patient_id = :patient_id, status = :status, password_hash = :password_hash
                     WHERE id = :id'
                );
                $stmt->execute([
                    'full_name' => $fullName,
                    'email' => $email,
                    'role' => $role,
                    'patient_id' => $patientId,
                    'status' => $status,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'id' => $id,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET full_name = :full_name, email = :email, role = :role,
                         patient_id = :patient_id, status = :status
                     WHERE id = :id'
                );
                $stmt->execute([
                    'full_name' => $fullName,
                    'email' => $email,
                    'role' => $role,
                    'patient_id' => $patientId,
                    'status' => $status,
                    'id' => $id,
                ]);
            }

            sendJson(['id' => $id]);
        }

        if ($action === 'delete') {
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                sendJson(['error' => 'A valid user ID is required.'], 422);
            }
            if ($id === $admin['id']) {
                sendJson(['error' => 'You cannot delete your own signed-in admin account.'], 422);
            }
            $existingStmt = $pdo->prepare('SELECT role, status FROM users WHERE id = :id LIMIT 1');
            $existingStmt->execute(['id' => $id]);
            $existing = $existingStmt->fetch();
            if (!$existing) {
                sendJson(['error' => 'User account not found.'], 404);
            }
            if ($existing['role'] === 'admin' && $existing['status'] === 'active') {
                $otherAdmins = (int)$pdo->query(
                    "SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id != {$id}"
                )->fetchColumn();
                if ($otherAdmins === 0) {
                    sendJson(['error' => 'Cannot delete the last active administrator account.'], 422);
                }
            }
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $id]);
            sendJson(['deleted' => true, 'id' => $id]);
        }

        sendJson(['error' => 'Unknown user action.'], 422);
    }

    // All remaining actions require Clinic Staff or Admin
    $staffUser = requireStaff($pdo);

    if ($type === 'email_notification') {
        $patientId = readText($input, 'patientId');
        $subject = readText($input, 'subject');
        $message = readText($input, 'message');
        if ($patientId === '' || $subject === '' || $message === '') {
            sendJson(['error' => 'Patient, subject, and message are required.'], 422);
        }
        if (strlen($subject) > 180 || preg_match('/[\r\n]/', $subject) || strlen($message) > 5000) {
            sendJson(['error' => 'The subject or message is too long or invalid.'], 422);
        }

        $statement = $pdo->prepare('SELECT name, email FROM patients WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $patientId]);
        $patient = $statement->fetch();
        if (!$patient) {
            sendJson(['error' => 'Patient not found.'], 404);
        }
        if (!filter_var($patient['email'], FILTER_VALIDATE_EMAIL)) {
            sendJson(['error' => 'This patient does not have a valid email address on file.'], 422);
        }

        $sender = getenv('CLINIC_MAIL_FROM') ?: '';
        if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            sendJson(['error' => 'Email sending is not configured. Set CLINIC_MAIL_FROM and configure PHP mail on the server.'], 503);
        }
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = "From: {$sender}\r\nContent-Type: text/plain; charset=UTF-8";
        if (!@mail($patient['email'], $encodedSubject, $message, $headers)) {
            sendJson(['error' => 'The email could not be sent. Check the PHP mail server configuration.'], 503);
        }
        sendJson(['sent' => true, 'patient' => $patient['name']]);
    }

    if ($type === 'patient') {
        $action = readText($input, 'action', 'create');
        $id = readText($input, 'id');
        $firstName = readText($input, 'firstName');
        $lastName = readText($input, 'lastName');
        $name = readText($input, 'name', trim("{$firstName} {$lastName}"));
        $course = readText($input, 'course');
        $year = readText($input, 'year');
        $blood = readText($input, 'blood', 'Unknown');
        if ($id === '' || $name === '' || $course === '' || $year === '') {
            sendJson(['error' => 'Patient ID, name, course, and year are required.'], 422);
        }
        $dateOfBirth = readText($input, 'dateOfBirth') ?: null;
        $gender = readText($input, 'gender');
        $contactNumber = readText($input, 'contactNumber');
        $email = readText($input, 'email');
        $emergencyContact = readText($input, 'emergencyContact');
        $emergencyContactNumber = readText($input, 'emergencyContactNumber');
        $allergies = readText($input, 'allergies');
        $existingConditions = readText($input, 'existingConditions');
        $patientData = compact(
            'id', 'name', 'firstName', 'lastName', 'dateOfBirth', 'gender',
            'contactNumber', 'email', 'course', 'year', 'blood',
            'emergencyContact', 'emergencyContactNumber', 'allergies', 'existingConditions'
        );
        if ($action === 'update') {
            $statement = $pdo->prepare(
                'UPDATE patients
                 SET name = :name, first_name = :firstName, last_name = :lastName,
                     date_of_birth = :dateOfBirth, gender = :gender,
                     contact_number = :contactNumber, email = :email,
                     course = :course, year_level = :year, blood_type = :blood,
                     emergency_contact = :emergencyContact,
                     emergency_contact_number = :emergencyContactNumber,
                     allergies = :allergies, existing_conditions = :existingConditions
                 WHERE id = :id'
            );
            $statement->execute($patientData);
            sendJson(['id' => $id]);
        }
        if ($action !== 'create') {
            sendJson(['error' => 'Unknown patient action.'], 422);
        }
        $statement = $pdo->prepare(
            'INSERT INTO patients
             (id, name, first_name, last_name, date_of_birth, gender, contact_number, email,
              course, year_level, blood_type, emergency_contact, emergency_contact_number,
              allergies, existing_conditions)
             VALUES (:id, :name, :firstName, :lastName, :dateOfBirth, :gender, :contactNumber,
                     :email, :course, :year, :blood, :emergencyContact,
                     :emergencyContactNumber, :allergies, :existingConditions)'
        );
        $statement->execute($patientData);
        sendJson(['id' => $id], 201);
    }

    if ($type === 'inventory') {
        $action = readText($input, 'action', 'create');
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = readText($input, 'name');
        $category = readText($input, 'category');
        $unit = readText($input, 'unit', 'pieces');
        $allowedCategories = ['Consumable', 'Equipment', 'Ppe', 'Medication', 'First Aid'];
        $allowedUnits = ['pieces', 'boxes', 'bottles', 'packs', 'rolls'];
        $quantity = optionalNumber($input, 'qty') ?? 0;
        $minimumStock = optionalNumber($input, 'min') ?? 0;
        $unitCost = optionalNumber($input, 'unitCost') ?? 0;
        $expiryDate = readText($input, 'expiryDate') ?: null;
        if ($name === '' || !in_array($category, $allowedCategories, true)
            || !in_array($unit, $allowedUnits, true)) {
            sendJson(['error' => 'Provide an item name, valid category, and valid unit.'], 422);
        }
        $itemData = [
            'name' => $name,
            'supplier' => readText($input, 'supplier'),
            'category' => $category,
            'quantity' => $quantity,
            'unit' => $unit,
            'minimum_stock' => $minimumStock,
            'unit_cost' => $unitCost,
            'expiry_date' => $expiryDate,
            'location' => readText($input, 'location'),
            'description' => readText($input, 'description'),
        ];
        if ($action === 'update') {
            if ($id === false) {
                sendJson(['error' => 'A valid inventory item ID is required.'], 422);
            }
            $statement = $pdo->prepare(
                'UPDATE inventory
                 SET name = :name, supplier = :supplier, category = :category,
                     quantity = :quantity, unit = :unit, minimum_stock = :minimum_stock,
                     unit_cost = :unit_cost, expiry_date = :expiry_date,
                     location = :location, description = :description
                 WHERE id = :id'
            );
            $statement->execute($itemData + ['id' => $id]);
            sendJson(['id' => $id]);
        }
        if ($action !== 'create') {
            sendJson(['error' => 'Unknown inventory action.'], 422);
        }
        $inventoryId = insertAndGetId(
            $pdo,
            'INSERT INTO inventory
             (name, supplier, category, quantity, unit, minimum_stock, unit_cost, expiry_date, location, description)
             VALUES (:name, :supplier, :category, :quantity, :unit, :minimum_stock,
                     :unit_cost, :expiry_date, :location, :description)',
            $itemData
        );
        sendJson(['id' => $inventoryId], 201);
    }

    if ($type === 'visit') {
        $action = readText($input, 'action', 'create');

        if ($action === 'update-status') {
            $visitId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $status = readText($input, 'status');
            if ($visitId === false || !in_array($status, ['inprogress', 'completed', 'followup'], true)) {
                sendJson(['error' => 'A valid visit ID and status are required.'], 422);
            }
            $pdo->prepare('UPDATE visits SET status = :status WHERE id = :id')
                ->execute(['status' => $status, 'id' => $visitId]);
            if ($status === 'completed') {
                $pdo->prepare(
                    "UPDATE notifications SET is_read = 1, read_at = NOW()
                     WHERE visit_id = :visit_id AND category = 'followup_needed' AND is_read = 0"
                )->execute(['visit_id' => $visitId]);
            }
            sendJson(['id' => $visitId, 'status' => $status]);
        }

        $patientId = readText($input, 'patientId');
        $complaint = readText($input, 'reason');
        $severity = readText($input, 'severity', 'mild');
        $status = readText($input, 'status', 'inprogress');
        $followupDateRaw = readText($input, 'followupDate');
        $followupDate = $followupDateRaw !== '' ? parseDateTimeInput($followupDateRaw) : null;
        if ($followupDateRaw !== '' && $followupDate === null) {
            sendJson(['error' => 'Invalid follow-up check-up date/time.'], 422);
        }

        if ($patientId === '' || $complaint === '') {
            sendJson(['error' => 'Patient and chief complaint are required.'], 422);
        }
        if (!in_array($severity, ['mild', 'moderate', 'severe'], true)
            || !in_array($status, ['inprogress', 'completed', 'followup'], true)) {
            sendJson(['error' => 'Invalid severity or visit status.'], 422);
        }
        $requestedItems = $input['medicationRequests'] ?? [];
        if (!is_array($requestedItems)) {
            sendJson(['error' => 'Medication requests must be a list.'], 422);
        }
        $medicationTotals = [];
        foreach ($requestedItems as $requestedItem) {
            if (!is_array($requestedItem)) {
                sendJson(['error' => 'Each medication request must include an item and quantity.'], 422);
            }
            $itemId = filter_var($requestedItem['itemId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $quantity = filter_var($requestedItem['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($itemId === false || $quantity === false) {
                sendJson(['error' => 'Medication item and quantity must be valid positive whole numbers.'], 422);
            }
            $medicationTotals[$itemId] = ($medicationTotals[$itemId] ?? 0) + $quantity;
        }
        $vitals = is_array($input['vitals'] ?? null) ? $input['vitals'] : [];
        $medicationSummary = [];
        $pdo->beginTransaction();
        try {
            $lockItem = $pdo->prepare(
                'SELECT id, name, category, quantity FROM inventory WHERE id = :id FOR UPDATE'
            );
            $deductStock = $pdo->prepare(
                'UPDATE inventory SET quantity = quantity - :quantity
                 WHERE id = :id AND quantity >= :quantity'
            );
            $stockError = null;
            foreach ($medicationTotals as $itemId => $quantity) {
                $lockItem->execute(['id' => $itemId]);
                $item = $lockItem->fetch();
                if (!$item || $item['category'] !== 'Medication') {
                    $stockError = 'A requested medication is not available in the medication inventory.';
                    break;
                }
                if ((int)$item['quantity'] < $quantity) {
                    $stockError = "Not enough stock for {$item['name']}. Available: {$item['quantity']}.";
                    break;
                }
                $deductStock->execute(['quantity' => $quantity, 'id' => $itemId]);
                if ($deductStock->rowCount() !== 1) {
                    $stockError = "Could not reserve stock for {$item['name']}. Please try again.";
                    break;
                }
                $medicationSummary[] = "{$item['name']} x{$quantity}";
            }
            if ($stockError !== null) {
                $pdo->rollBack();
                sendJson(['error' => $stockError], 422);
            }

            $attendingStaff = readText($input, 'attendingStaff');
            $diagnosis = readText($input, 'dx', 'Not recorded') ?: 'Not recorded';

            $visitId = insertAndGetId(
                $pdo,
                'INSERT INTO visits
                 (patient_id, complaint, severity, diagnosis, status, attending_staff, temperature,
                  blood_pressure, pulse, respiratory_rate, weight, treatment, medications, notes)
                 VALUES (:patient_id, :complaint, :severity, :diagnosis, :status, :attending_staff,
                         :temperature, :blood_pressure, :pulse, :respiratory_rate, :weight,
                         :treatment, :medications, :notes)',
                [
                    'patient_id' => $patientId,
                    'complaint' => $complaint,
                    'severity' => $severity,
                    'diagnosis' => $diagnosis,
                    'status' => $status,
                    'attending_staff' => $attendingStaff,
                    'temperature' => optionalNumber($vitals, 'temperature'),
                    'blood_pressure' => readText($vitals, 'bloodPressure'),
                    'pulse' => optionalNumber($vitals, 'pulse'),
                    'respiratory_rate' => optionalNumber($vitals, 'respiratoryRate'),
                    'weight' => optionalNumber($vitals, 'weight'),
                    'treatment' => readText($input, 'treatment'),
                    'medications' => implode(', ', $medicationSummary),
                    'notes' => readText($input, 'notes'),
                ]
            );

            $appointmentId = null;
            if ($followupDate !== null) {
                $appointmentId = insertAndGetId(
                    $pdo,
                    "INSERT INTO appointments
                     (patient_id, visit_id, appointment_type, appointment_date, reason, attending_staff, status, notes, created_by)
                     VALUES (:patient_id, :visit_id, 'followup', :appointment_date, :reason, :attending_staff, 'confirmed', :notes, :created_by)",
                    [
                        'patient_id' => $patientId,
                        'visit_id' => $visitId,
                        'appointment_date' => $followupDate,
                        'reason' => "Follow-up check-up: {$complaint}",
                        'attending_staff' => $attendingStaff,
                        'notes' => readText($input, 'followupNotes') ?: "Follow-up for diagnosis: {$diagnosis}",
                        'created_by' => $staffUser['id'],
                    ]
                );
                $formattedDate = date('M j, Y \a\t g:i A', strtotime($followupDate));

                createNotification($pdo, [
                    'recipient_role' => 'patient',
                    'patient_id' => $patientId,
                    'visit_id' => $visitId,
                    'appointment_id' => $appointmentId,
                    'category' => 'followup_upcoming',
                    'title' => 'Follow-up check-up scheduled',
                    'message' => "A follow-up check-up for \"{$complaint}\" has been scheduled for {$formattedDate}.",
                    'due_date' => $followupDate,
                ]);
            }

            $pdo->commit();
            if ($status === 'followup') {
                syncFollowupNotifications($pdo);
            }
            sendJson(['id' => $visitId, 'appointmentId' => $appointmentId], 201);
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    sendJson(['error' => 'Unknown record type.'], 422);
} catch (RuntimeException $error) {
    error_log($error->getMessage());
    sendJson(['error' => $error->getMessage()], 503);
} catch (Throwable $error) {
    error_log($error->getMessage());
    sendJson(['error' => 'The database request could not be completed.'], 500);
}
