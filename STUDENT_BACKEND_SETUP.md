# Student pages PHP/MySQL backend setup

## Local XAMPP setup

1. Place this repository at `C:\xampp\htdocs\face-reco` and start Apache and MySQL in XAMPP.
2. Open phpMyAdmin, choose **Import**, and import `database/schema.sql`. The script selects `campuslens` and creates tables when they do not already exist. Inspect pre-existing tables first and reconcile column types before running it if the shared project has since added schema.
3. PHP CLI/XAMPP needs `pdo_mysql` enabled. The default local connection is `127.0.0.1`, database `campuslens`, user `root`, blank password. Configure production values as Apache environment variables `CAMPUSLENS_DB_HOST`, `CAMPUSLENS_DB_NAME`, `CAMPUSLENS_DB_USER`, and `CAMPUSLENS_DB_PASS`; do not commit credentials.
4. Populate `users`, `courses`, `class_sessions`, `course_enrollments`, attendance, and notifications through the project’s normal data flows. History includes sessions for enrolled students; correction requests require an enrolled course (or an existing attendance row) and a matching past session.
5. Open pages through Apache, for example `http://localhost/face-reco/html/History.html`. Do not use `file://`.

## Required login integration

The current `Login.js` only redirects in the browser. A frontend redirect does not authenticate a PHP session. The authentication owner must validate credentials server side against `users.password_hash` using `password_verify`, regenerate the session ID, then set the authenticated identity in the PHP session:

```php
session_regenerate_id(true);
$_SESSION['student_id'] = (int) $user['id'];
```

Use `session_start()` with `HttpOnly`, `SameSite=Lax`, and `Secure` on HTTPS. Clear the session on logout. The student API rejects missing or non-student identities with HTTP 401. `GET ../api/student.php?action=bootstrap` issues a per-session CSRF token; the page JavaScript sends it in `X-CSRF-Token` for write requests. Keep login and API on the same origin.

## Shared schema / Admin integration

`correction_requests` keeps the expected admin-facing fields (`student_id`, `class_session_id`, `requested_status`, `reason`, `status`, `submitted_at`, `resolved_at`, `resolved_by`, `review_note`) and indexes the pending review queue. Admin resolution can update status, resolution time, reviewer, and note directly. A generated nullable key prevents more than one pending request for a student/session while allowing later resubmissions after resolution. Coordinate shared `users` and `courses` column names and ID types with the other team before merging if their schema differs.

## Scope and current limits

The student pages are connected to the API. The shared `CampusPages.js` dashboard and Mark Attendance modules retain their previous behavior and demo storage; they were outside this assignment. The API creates the authenticated student's confirmation notification. Login/session creation, initial user/course/session/enrollment data, attendance ingestion, and admin review remain integrations owned by other team members.
