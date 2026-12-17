-- CampusLens database (MySQL 5.7+ / MariaDB 10.2+, e.g. XAMPP)
-- Built from the tables and columns used by api/, controllers/ and models/.
-- Safe to run again: tables are only created when missing, and the settings row uses INSERT IGNORE.
--
-- Import:  phpMyAdmin > Import > choose this file
--     or:  C:\xampp\mysql\bin\mysql.exe -u root < database\campuslens.sql
-- Optional demo timetable and cameras: database\sample_data.sql

CREATE DATABASE IF NOT EXISTS campuslens CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE campuslens;

-- Students and admins. Signup (api/signup.php) creates students; AuthController::login reads them.
CREATE TABLE IF NOT EXISTS users (
  id INT NOT NULL AUTO_INCREMENT,
  university_id VARCHAR(20) NOT NULL,            -- students: 2024/01693
  full_name VARCHAR(160) NOT NULL,
  email VARCHAR(254) NOT NULL,                   -- must end with @miuegypt.edu.eg
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('student','admin') NOT NULL DEFAULT 'student',
  department VARCHAR(100) NOT NULL DEFAULT 'Computer Science',   -- one of FACULTIES in api/common.php
  face_enrolled TINYINT(1) NOT NULL DEFAULT 0,
  face_enrolled_at DATETIME NULL,
  status ENUM('active','suspended') NOT NULL DEFAULT 'active',
  suspended_at DATETIME NULL,
  suspend_reason VARCHAR(255) NULL,
  last_active DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  UNIQUE KEY uq_users_university_id (university_id),
  KEY idx_users_role_status (role, status),
  KEY idx_users_department (department)
) ENGINE=InnoDB;

-- The timetable. Every course meets daily from start_time to end_time, and a student
-- takes every course of their department (see api/student_today.php).
CREATE TABLE IF NOT EXISTS courses (
  id INT NOT NULL AUTO_INCREMENT,
  code VARCHAR(20) NOT NULL,                     -- SWE 320
  name VARCHAR(160) NOT NULL,
  department VARCHAR(100) NOT NULL,
  room VARCHAR(60) NOT NULL,                     -- same text as cameras.room
  instructor VARCHAR(160) NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  enrolled_count INT NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_courses_department_code (department, code),
  KEY idx_courses_start (start_time)
) ENGINE=InnoDB;

-- One row per student, course and day. A row with no check_in_time and status 'absent'
-- is an absence placeholder (written by api/mark_absences.php); checking in later fills it in.
CREATE TABLE IF NOT EXISTS attendance (
  id INT NOT NULL AUTO_INCREMENT,
  student_id INT NOT NULL,
  course_id INT NOT NULL,
  session_date DATE NOT NULL,
  check_in_time TIME NULL,
  check_out_time TIME NULL,
  status ENUM('present','late','absent') NOT NULL DEFAULT 'absent',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_attendance_student_date (student_id, session_date),
  KEY idx_attendance_course_date (course_id, session_date),
  KEY idx_attendance_date (session_date),
  CONSTRAINT fk_attendance_student FOREIGN KEY (student_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Student requests (CorrReq.html) reviewed by admins (AdminCorr.html).
CREATE TABLE IF NOT EXISTS correction_requests (
  id INT NOT NULL AUTO_INCREMENT,
  student_id INT NOT NULL,
  course_id INT NOT NULL,
  session_date DATE NOT NULL,
  requested_status ENUM('Present','Late') NOT NULL,
  reason VARCHAR(400) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at DATETIME NULL,
  resolved_by INT NULL,
  review_note TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_requests_status_submitted (status, submitted_at),
  KEY idx_requests_student_submitted (student_id, submitted_at),
  KEY idx_requests_session (student_id, course_id, session_date),
  CONSTRAINT fk_requests_student FOREIGN KEY (student_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_requests_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
  CONSTRAINT fk_requests_resolved_by FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Notifications for students (Alerts.html) and admins (MangAlerts.html).
-- user_id NULL = broadcast to the whole audience. ref_key + the unique index lets
-- AdminAlertsController::syncRequestAlerts() use INSERT IGNORE without creating duplicates.
CREATE TABLE IF NOT EXISTS alerts (
  id INT NOT NULL AUTO_INCREMENT,
  user_id INT NULL,
  audience ENUM('student','admin') NOT NULL,
  type VARCHAR(30) NOT NULL DEFAULT 'info',      -- info, reminder, emergency, correction, approved, absent, late, request, sla, read-receipt
  title VARCHAR(180) NOT NULL,
  message TEXT NOT NULL,
  tag VARCHAR(180) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  priority ENUM('normal','urgent','emergency') NULL,   -- set on admin announcements only
  created_by INT NULL,                                 -- admin who sent an announcement
  ref_key VARCHAR(40) NULL,                            -- req-12 / sla-12 / read-<alert>-<student> (announcement read by that student)
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_alerts_audience_ref (audience, ref_key),
  KEY idx_alerts_audience_user (audience, user_id, is_read, created_at),
  CONSTRAINT fk_alerts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_alerts_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- SystemSettings.html (single row, id = 1). models/Settings.php inserts it if it is missing.
CREATE TABLE IF NOT EXISTS system_settings (
  id INT NOT NULL,
  camera_source VARCHAR(255) NOT NULL DEFAULT 'doorway-1',
  resolution VARCHAR(20) NOT NULL DEFAULT '1080p',
  fps INT NOT NULL DEFAULT 30,
  confidence_threshold INT NOT NULL DEFAULT 85,
  liveness_enabled TINYINT(1) NOT NULL DEFAULT 1,
  late_cutoff INT NOT NULL DEFAULT 10,           -- minutes after start: check-in counts as late
  absent_cutoff INT NOT NULL DEFAULT 20,         -- minutes after start: no check-in = absent
  operating_mode ENUM('auto','manual') NOT NULL DEFAULT 'auto',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id)
) ENGINE=InnoDB;

INSERT IGNORE INTO system_settings (id) VALUES (1);

-- Encrypted face templates (api/enroll_face.php writes, api/face_verify.php reads). One per user.
CREATE TABLE IF NOT EXISTS face_templates (
  user_id INT NOT NULL,
  template TEXT NOT NULL,                        -- AES-256-GCM, see encrypt_template() in api/common.php
  samples_count TINYINT UNSIGNED NOT NULL DEFAULT 3,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  CONSTRAINT fk_face_templates_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Event log shown on MangAlerts.html and the admin dashboard (SystemLog in models/AdminSupport.php).
CREATE TABLE IF NOT EXISTS system_logs (
  id INT NOT NULL AUTO_INCREMENT,
  level ENUM('success','info','warn','error') NOT NULL DEFAULT 'info',
  source VARCHAR(40) NOT NULL,
  message VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_logs_created (created_at),
  KEY idx_logs_level_created (level, created_at)
) ENGINE=InnoDB;

-- Classroom door cameras (Camera::health in models/AdminSupport.php).
CREATE TABLE IF NOT EXISTS cameras (
  id INT NOT NULL AUTO_INCREMENT,
  code VARCHAR(40) NOT NULL,                     -- CAM-01
  room VARCHAR(60) NOT NULL,                     -- same text as courses.room
  online TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cameras_code (code)
) ENGINE=InnoDB;
