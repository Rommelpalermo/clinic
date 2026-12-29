CREATE DATABASE IF NOT EXISTS clinic
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE clinic;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE patients
  ADD COLUMN IF NOT EXISTS first_name VARCHAR(80) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS last_name VARCHAR(80) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS date_of_birth DATE NULL,
  ADD COLUMN IF NOT EXISTS gender VARCHAR(30) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS contact_number VARCHAR(30) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS email VARCHAR(160) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS emergency_contact VARCHAR(160) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS emergency_contact_number VARCHAR(30) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS allergies TEXT NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS existing_conditions TEXT NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(80) NOT NULL UNIQUE,
  full_name VARCHAR(160) NOT NULL DEFAULT '',
  email VARCHAR(160) NOT NULL DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin', 'staff', 'patient') NOT NULL DEFAULT 'staff',
  patient_id VARCHAR(32) NULL UNIQUE,
  status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  last_login DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_users_patient FOREIGN KEY (patient_id) REFERENCES patients(id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users
  MODIFY COLUMN role ENUM('admin', 'staff', 'patient') NOT NULL DEFAULT 'staff',
  ADD COLUMN IF NOT EXISTS full_name VARCHAR(160) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS email VARCHAR(160) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS patient_id VARCHAR(32) NULL,
  ADD COLUMN IF NOT EXISTS status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  ADD COLUMN IF NOT EXISTS last_login DATETIME NULL;

UPDATE patients
SET first_name = CASE
      WHEN LOCATE(' ', name) > 0
        THEN LEFT(name, LENGTH(name) - LENGTH(SUBSTRING_INDEX(name, ' ', -1)) - 1)
      ELSE name
    END,
    last_name = CASE
      WHEN LOCATE(' ', name) > 0 THEN SUBSTRING_INDEX(name, ' ', -1)
      ELSE ''
    END
WHERE first_name = '' AND last_name = '';

CREATE TABLE IF NOT EXISTS inventory (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(160) NOT NULL,
  supplier VARCHAR(160) NOT NULL DEFAULT '',
  category VARCHAR(40) NOT NULL,
  quantity INT UNSIGNED NOT NULL DEFAULT 0,
  unit VARCHAR(40) NOT NULL DEFAULT 'pieces',
  minimum_stock INT UNSIGNED NOT NULL DEFAULT 0,
  unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
  expiry_date DATE NULL,
  location VARCHAR(120) NOT NULL DEFAULT '',
  description TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS visits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(32) NULL UNIQUE,
  patient_id VARCHAR(32) NOT NULL,
  complaint TEXT NOT NULL,
  severity ENUM('mild', 'moderate', 'severe') NOT NULL DEFAULT 'mild',
  visit_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  diagnosis TEXT NOT NULL DEFAULT '',
  status ENUM('inprogress', 'completed', 'followup') NOT NULL DEFAULT 'inprogress',
  attending_staff VARCHAR(160) NOT NULL DEFAULT '',
  temperature DECIMAL(4,1) NULL,
  blood_pressure VARCHAR(20) NOT NULL DEFAULT '',
  pulse SMALLINT UNSIGNED NULL,
  respiratory_rate SMALLINT UNSIGNED NULL,
  weight DECIMAL(5,1) NULL,
  treatment TEXT NOT NULL DEFAULT '',
  medications TEXT NOT NULL DEFAULT '',
  notes TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_visits_patient FOREIGN KEY (patient_id) REFERENCES patients(id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS appointments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(40) NULL UNIQUE,
  patient_id VARCHAR(32) NOT NULL,
  visit_id BIGINT UNSIGNED NULL,
  appointment_type ENUM('checkup', 'followup', 'consultation', 'clearance') NOT NULL DEFAULT 'checkup',
  appointment_date DATETIME NOT NULL,
  reason TEXT NOT NULL,
  attending_staff VARCHAR(160) NOT NULL DEFAULT '',
  status ENUM('pending', 'confirmed', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
  notes TEXT NOT NULL DEFAULT '',
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_appointments_date (appointment_date),
  INDEX idx_appointments_patient (patient_id),
  INDEX idx_appointments_status (status),
  CONSTRAINT fk_appointments_patient FOREIGN KEY (patient_id) REFERENCES patients(id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_appointments_visit FOREIGN KEY (visit_id) REFERENCES visits(id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_appointments_creator FOREIGN KEY (created_by) REFERENCES users(id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dedupe_key VARCHAR(120) NULL UNIQUE,
  recipient_role ENUM('all_staff', 'patient') NOT NULL DEFAULT 'all_staff',
  recipient_user_id INT UNSIGNED NULL,
  patient_id VARCHAR(32) NULL,
  visit_id BIGINT UNSIGNED NULL,
  appointment_id BIGINT UNSIGNED NULL,
  category ENUM('followup_needed', 'followup_upcoming', 'followup_overdue', 'appointment_update') NOT NULL DEFAULT 'followup_needed',
  title VARCHAR(180) NOT NULL,
  message TEXT NOT NULL,
  due_date DATETIME NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notifications_recipient (recipient_role, recipient_user_id, is_read),
  INDEX idx_notifications_patient (patient_id, is_read),
  CONSTRAINT fk_notifications_user FOREIGN KEY (recipient_user_id) REFERENCES users(id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_notifications_patient FOREIGN KEY (patient_id) REFERENCES patients(id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_notifications_visit FOREIGN KEY (visit_id) REFERENCES visits(id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_notifications_appointment FOREIGN KEY (appointment_id) REFERENCES appointments(id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
  id VARCHAR(128) NOT NULL PRIMARY KEY,
  payload TEXT NOT NULL,
  last_activity INT UNSIGNED NOT NULL,
  INDEX idx_sessions_last_activity (last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO patients (id, name, email, course, year_level, blood_type) VALUES
  ('20-0190', 'Gladezel Aubrey Anulat', 'gladezel.anulat@trimex.edu.ph', 'Btte-FSM', '1st Year', 'Unknown'),
  ('TCI-2024-0003', 'Angela Reyes', 'angela.reyes@trimex.edu.ph', 'BS Computer Science', '1st Year', 'B+'),
  ('TCI-2023-0015', 'Carlos Garcia', 'carlos.garcia@trimex.edu.ph', 'BS Accountancy', '4th Year', 'AB+'),
  ('TCI-2023-0020', 'Patricia Mendoza', 'patricia.mendoza@trimex.edu.ph', 'BS Nursing', '3rd Year', 'O-'),
  ('TCI-2024-0002', 'Juan Dela Cruz', 'juan.delacruz@trimex.edu.ph', 'BS Business Administration', '3rd Year', 'A+'),
  ('TCI-2024-0001', 'Maria Santos', 'maria.santos@trimex.edu.ph', 'BS Information Technology', '2nd Year', 'O+');

UPDATE patients
SET first_name = CASE
      WHEN LOCATE(' ', name) > 0
        THEN LEFT(name, LENGTH(name) - LENGTH(SUBSTRING_INDEX(name, ' ', -1)) - 1)
      ELSE name
    END,
    last_name = CASE
      WHEN LOCATE(' ', name) > 0 THEN SUBSTRING_INDEX(name, ' ', -1)
      ELSE ''
    END
WHERE first_name = '' AND last_name = '';

INSERT INTO inventory (name, supplier, category, quantity, unit, minimum_stock, unit_cost, expiry_date)
SELECT seed.name, seed.supplier, seed.category, seed.quantity, seed.unit, seed.minimum_stock, seed.unit_cost, seed.expiry_date
FROM (
  SELECT 'Isopropyl Alcohol 70%' AS name, 'Metro Drug Inc.' AS supplier, 'Consumable' AS category, 3 AS quantity, 'bottles' AS unit, 5 AS minimum_stock, 220.00 AS unit_cost, '2027-04-01' AS expiry_date
  UNION ALL SELECT 'Digital Thermometer', 'TechMed Corp.', 'Equipment', 5, 'pieces', 0, 1097.00, NULL
  UNION ALL SELECT 'Face Masks (Surgical)', 'SafeGuard Med', 'Ppe', 45, 'boxes', 0, 80.00, '2027-08-01'
  UNION ALL SELECT 'Oral Rehydration Salts', 'Metro Drug Inc.', 'Medication', 60, 'packs', 0, 12.00, '2026-12-01'
  UNION ALL SELECT 'Gauze Rolls', 'MedSupply PH', 'First Aid', 30, 'rolls', 0, 45.00, '2027-12-01'
  UNION ALL SELECT 'Disposable Gloves (Medium)', 'SafeGuard Med', 'Ppe', 8, 'boxes', 10, 350.00, '2027-09-01'
  UNION ALL SELECT 'Adhesive Bandages', 'MedSupply PH', 'First Aid', 15, 'boxes', 20, 80.00, '2028-01-01'
  UNION ALL SELECT 'Blood Pressure Monitor', 'TechMed Corp.', 'Equipment', 3, 'pieces', 0, 1600.00, NULL
  UNION ALL SELECT 'Paracetamol 500mg', 'Metro Drug Inc.', 'Medication', 250, 'pieces', 0, 2.00, '2027-06-15'
  UNION ALL SELECT 'Ibuprofen 200mg', 'Metro Drug Inc.', 'Medication', 120, 'pieces', 0, 3.00, '2027-03-20'
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM inventory existing WHERE existing.name = seed.name);

INSERT IGNORE INTO visits (seed_key, patient_id, complaint, severity, visit_date, diagnosis, status)
VALUES
  ('seed-visit-1', 'TCI-2024-0001', 'head acne', 'mild', '2026-05-04 09:00:00', 'tension and stress', 'followup'),
  ('seed-visit-2', 'TCI-2024-0001', 'Headache and dizziness', 'mild', '2026-05-04 09:30:00', 'Tension headache', 'completed'),
  ('seed-visit-3', 'TCI-2024-0002', 'Fever and body malaise', 'moderate', '2026-05-04 10:00:00', 'Viral infection', 'completed'),
  ('seed-visit-4', 'TCI-2023-0020', 'Minor cut on hand', 'mild', '2026-05-04 10:30:00', 'Superficial laceration', 'completed'),
  ('seed-visit-5', 'TCI-2024-0001', 'Asthma attack during PE class', 'severe', '2026-05-04 11:00:00', 'Acute asthma exacerbation', 'completed'),
  ('seed-visit-6', 'TCI-2023-0015', 'High blood pressure episode', 'severe', '2026-05-04 11:30:00', 'Hypertension exacerbation', 'followup'),
  ('seed-visit-7', 'TCI-2024-0003', 'Cough and cold symptoms', 'mild', '2026-05-04 12:00:00', 'Upper respiratory tract infection', 'completed'),
  ('seed-visit-8', '20-0190', 'Sprained ankle', 'moderate', '2026-05-04 12:30:00', 'Ankle sprain', 'completed');

INSERT IGNORE INTO appointments (seed_key, patient_id, visit_id, appointment_type, appointment_date, reason, attending_staff, status, notes)
SELECT
  'seed-appt-1',
  'TCI-2023-0015',
  (SELECT id FROM visits WHERE seed_key = 'seed-visit-6' LIMIT 1),
  'followup',
  DATE_ADD(DATE_ADD(CURDATE(), INTERVAL 1 DAY), INTERVAL 10 HOUR),
  'Blood pressure follow-up check-up',
  'Nurse Elena Cruz',
  'confirmed',
  'Re-check BP and review rest/hydration compliance.'
UNION ALL
SELECT
  'seed-appt-2',
  'TCI-2024-0002',
  NULL,
  'checkup',
  DATE_ADD(DATE_ADD(CURDATE(), INTERVAL 2 DAY), INTERVAL 14 HOUR),
  'General wellness check-up',
  'Dr. Ramon Santos',
  'pending',
  'Requested by student.'
UNION ALL
SELECT
  'seed-appt-3',
  'TCI-2024-0003',
  NULL,
  'clearance',
  DATE_ADD(DATE_ADD(CURDATE(), INTERVAL 4 DAY), INTERVAL 9 HOUR),
  'PE & Sports medical clearance',
  'Nurse Elena Cruz',
  'confirmed',
  'Bring previous lab results if available.';
