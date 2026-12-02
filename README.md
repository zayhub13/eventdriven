# Online Enrollment

## Setup

1. Back up the `online_enroll` database before changing it.
2. Start the MySQL service and import `database/online_enroll.sql` into the `online_enroll` database using phpMyAdmin or the MySQL command line.
3. Apply `database/migrations/2026_12_02_enrollment_portal.sql` once using phpMyAdmin or the MySQL command line. The migration is additive, but its unique indexes require existing usernames, student numbers, account links, and subject codes to be unique. Resolve any duplicates before applying it.
4. Apply `database/migrations/2026_12_02_portal_improvements.sql` once after the enrollment portal migration. Back up the database first; this adds account recovery, payment, document requirement, and first-login password-change fields without replacing existing records.
5. Apply `database/migrations/2026_12_02_program_subject_types.sql` once after the portal improvements migration. Existing subjects default to major; new minor subjects are shared across programs.
6. Configure these environment variables for the Apache/PHP process. Do not put database credentials back into `conn.php`.

   - `ONLINE_ENROLL_DB_HOST` (defaults to `127.0.0.1`)
   - `ONLINE_ENROLL_DB_NAME` (defaults to `online_enroll`)
   - `ONLINE_ENROLL_DB_USER` (defaults to `root`)
   - `ONLINE_ENROLL_DB_PASSWORD` (defaults to an empty password)
   - `ONLINE_ENROLL_SCHOOL_NAME` (optional; defaults to `Transylvania University`)
   - `ONLINE_ENROLL_PRIVATE_STORAGE` (optional; defaults to a directory outside `htdocs`)

7. Restart Apache after setting environment variables. The private document directory must be writable by PHP and must remain outside the public web root.

Legacy plain-text passwords are upgraded to password hashes on the first successful login after the migration expands the password column.

## Project layout

- `Admin/` contains administrator and registrar pages.
- `student/` contains the student portal.
- `includes/` contains shared PHP application code.
- `assets/` contains shared styles and images.
- `database/` contains the base SQL import and schema migrations.
- `legacy/` contains archived, non-running source retained for reference.
- Root-level PHP files are the public sign-in and account-recovery entry points.

## Branding

- Replace `assets/images/transylvania-logo.png` with the school logo, keeping the same filename. The theme colors and shared layout are in `assets/css/brand.css` and `assets/css/portal.css`.
- The castle photography and decorative enrollment artwork are in `assets/images/`; the admin navigation becomes a left sidebar on desktop and a horizontal scroller on small screens.
- Change the school name with `ONLINE_ENROLL_SCHOOL_NAME`.

## Enrollment workflow

- Admins configure academic terms, fees, master subjects, program schedules, capacities, and prerequisite rules. The subject catalog filters by program and type; schedule forms filter subjects by program, use weekday choices, and support multiple prerequisites. Major subjects belong to one program; minor subjects are shared across programs.
- Administrators and registrars can edit student login usernames and profile records from the student directory, and maintain completion records. Password resets remain in Account access. Advisers can review enrollment submissions and view reports.
- Students choose subjects, review server-calculated units and estimated fees, and submit requests. During the configured add/drop window, approved students can add eligible subjects immediately; available seats are enrolled and full sections are waitlisted. Dropping a seat can promote the next eligible student.
- Enrollment and document updates appear as in-portal notifications. Student documents are restricted to PDF/JPG/PNG files up to 5 MB and stored outside `htdocs`.

Run PHP syntax checks with `php -l` for changed PHP files. Database-backed workflow testing requires MySQL to be running with the migration applied.

## Portal tools

- **Account recovery:** Students submit a request from the sign-in page. An administrator verifies the request and issues a single-use reset link from **Account access**; links expire after one hour. No email sender is configured, so reset links are issued manually and should only be shared with the verified account owner.
- **First sign-in:** Newly created accounts and accounts created by roster import must change their temporary password after signing in.
- **Payments:** After an enrollment is approved, staff can record or void manual payments from **Payments**. The student **Fees & payments** page shows recorded receipts and the remaining balance. The portal does not process online payments.
- **Student roster CSV:** Use the template and import/export actions on the **Students** page. Imports require the template headers, accept up to 500 records / 2 MB, and are all-or-nothing. Each imported account must change its supplied temporary password at first sign-in.
- **Timetable:** Students can view the schedule for their latest pending or approved enrollment in a day-and-time table. Pending schedules are marked tentative.
- **Document checklist:** Configure required document types in **Documents**, globally or for a specific course. Students see outstanding requirements in their checklist; no requirement types are assumed by default.
- **Reports:** Administrators can filter enrollment, payment, outstanding balance, pending-review, section-capacity, and waitlist metrics by academic term, and export enrollment summaries as CSV.
