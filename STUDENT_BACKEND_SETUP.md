# Student pages backend setup

Use the shared CampusLens database schema supplied by the team. Do not import a separate schema over it. The student API is written for the existing `users`, `courses`, `attendance`, `correction_requests`, and `alerts` tables; user/course keys are `INT`.

## XAMPP

1. Place this repository under `C:\xampp\htdocs\face-reco`; start Apache and MySQL.
2. Configure `CAMPUSLENS_DB_HOST`, `CAMPUSLENS_DB_NAME`, `CAMPUSLENS_DB_USER`, and `CAMPUSLENS_DB_PASS` in Apache for non-default credentials. Never commit credentials. Enable PDO MySQL.
3. Open pages through Apache, for example `http://localhost/face-reco/html/History.html`.

## Login integration still required

The current Login.js only redirects. The authentication owner must verify credentials server-side with `password_verify`, regenerate the PHP session ID, and set `$_SESSION['student_id']` to the authenticated `users.id` (INT). Set HttpOnly/SameSite cookies and Secure on HTTPS. The student API checks that ID maps to an active student on every call. Bootstrap returns a CSRF token used by write requests.

## Schema boundary and review requirements

No team-owned table is changed by this branch. History reads `attendance` joined to `courses`. Course choices are limited to courses for which that student has attendance rows. Request submission requires a matching student/course/date attendance row, rejects future dates, and inserts only existing `correction_requests` columns. Requested status is restricted to the schema enum values `Present` and `Late`.

`correction_requests` has no review timestamp, reviewer, or review-note columns. The API reports existing status and submission details; review details remain unavailable until the team approves adding nullable `resolved_at DATETIME`, `resolved_by INT NULL` (FK to `users.id`), and `review_note TEXT NULL`. AdminCorr's current frontend uses localStorage; backend-driven admin resolution needs its own integration against the existing request IDs/status and approved review fields.

Broadcast alerts (`user_id IS NULL`) are displayed to students but are never marked read by student actions. The current schema stores only one `is_read` bit per alert, so per-student read state for broadcasts cannot be safely represented. `mark all read` affects only personal alerts for that student. To support independent broadcast read state, the team must approve a separate per-user alert-read table keyed by `(alert_id INT, user_id INT)` with `is_read` and timestamps, both foreign keys referencing existing INT keys. The API reports this broadcast limitation.

## Shared JavaScript scope

Only the History, Alerts, and Correction Requests branches in CampusPages.js use these endpoints. Dashboard and Mark Attendance retain their pre-existing behavior.
