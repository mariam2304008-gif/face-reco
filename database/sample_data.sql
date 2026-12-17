-- Optional demo data for a fresh database: the timetable and door cameras from the old
-- front-end demo (AdminShared.js / CampusPages.js), moved into the database.
-- Run after campuslens.sql. Safe to run again (INSERT IGNORE).
--
-- Accounts are not included: students sign up on Signup.html. To create an admin, sign up
-- through api/auth.php with an MIU email that has no 7-digit number (AuthController::register):
--   Invoke-RestMethod http://localhost/face-reco/api/auth.php -Method Post -ContentType 'application/json' `
--     -Body '{"action":"register","full_name":"Admin Name","email":"admin.name@miuegypt.edu.eg","password":"<8+ chars, letters and digits>"}'

USE campuslens;

INSERT IGNORE INTO courses (code, name, department, room, instructor, start_time, end_time, enrolled_count) VALUES
  ('SWE 320',  'Software Engineering',    'Computer Science',        'Hall NB2', 'Dr. Samir Hassan',  '09:00', '10:45', 92),
  ('CS 305',   'Database Systems',        'Computer Science',        'Lab A14',  'Dr. Karim Fathy',   '11:00', '12:45', 60),
  ('AI 410',   'Artificial Intelligence', 'Computer Science',        'Hall NB1', 'Dr. Nadia Younes',  '13:00', '14:45', 55),
  ('CS 340',   'Computer Networks',       'Computer Science',        'Hall NB2', 'Dr. Laila Nabil',   '15:00', '16:45', 74),
  ('DENT 201', 'Oral Anatomy',            'Dentistry',               'Lab C11',  'Dr. Mona Farid',    '11:00', '12:45', 45),
  ('DENT 315', 'Operative Dentistry',     'Dentistry',               'Lab B06',  'Dr. Hazem Taha',    '13:00', '14:45', 40),
  ('MCOM 101', 'Intro to Media',          'Mass Communication',      'Hall B01', 'Dr. Tarek Nabil',   '14:00', '15:45', 85),
  ('MCOM 210', 'Digital Storytelling',    'Mass Communication',      'Hall A02', 'Dr. Salma Riad',    '16:00', '17:45', 65),
  ('BUS 102',  'Financial Accounting',    'Business Administration', 'Hall NB3', 'Dr. Magdy Youssef', '14:00', '15:45', 95),
  ('BUS 210',  'Principles of Marketing', 'Business Administration', 'Hall C03', 'Dr. Sherif Adel',   '16:00', '17:45', 110);

INSERT IGNORE INTO cameras (code, room, online) VALUES
  ('CAM-01', 'Hall NB2', 1), ('CAM-02', 'Hall C03', 1), ('CAM-03', 'Lab A14', 1),
  ('CAM-04', 'Hall NB1', 1), ('CAM-05', 'Lab B06', 1),  ('CAM-06', 'Hall A02', 1),
  ('CAM-07', 'Lab C11', 1),  ('CAM-08', 'Hall NB3', 1), ('CAM-09', 'Hall B01', 1),
  ('CAM-10', 'Main Gate', 1), ('CAM-11', 'Library Entrance', 1), ('CAM-12', 'Student Center', 1);
