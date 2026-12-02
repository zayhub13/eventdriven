<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');
$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$schedule = false;
$termLabel = '';
$enrollmentStatus = '';
$classRows = array();

if ($profile) {
    $schedule = mysqli_prepare(
        $conn,
        'SELECT e.id, e.status AS enrollment_status, e.submitted_at, t.school_year, t.semester,
                s.subjectcode, s.subjecttitle, s.numofunits, ei.status AS item_status,
                o.day_name, o.starts_at, o.ends_at, o.room, o.instructor, p.section_name
         FROM enrollment_records e
         JOIN academic_terms t ON t.id = e.term_id
         JOIN enrollment_items ei ON ei.enrollment_id = e.id
         JOIN term_offerings o ON o.id = ei.offering_id
         JOIN subjecttbl s ON s.ID = o.subject_id
         JOIN portal_sections p ON p.id = o.section_id
         WHERE e.student_id = ?
           AND e.id = (
               SELECT e2.id FROM enrollment_records e2
               WHERE e2.student_id = ? AND e2.status IN ("pending", "approved")
               ORDER BY e2.submitted_at DESC LIMIT 1
           )
           AND e.status IN ("pending", "approved")
           AND ei.status IN ("pending", "enrolled")
         ORDER BY FIELD(LOWER(o.day_name), "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"),
                  o.starts_at, s.subjectcode'
    );
    if (!$schedule) {
        error_log('Could not prepare student timetable: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Your timetable is currently unavailable.');
    }
    $studentId = (int) $profile['ID'];
    $schedule->bind_param('ii', $studentId, $studentId);
    if (!$schedule->execute()) {
        error_log('Could not load student timetable: ' . $schedule->error);
        http_response_code(500);
        exit('Your timetable is currently unavailable.');
    }
    $scheduleRows = $schedule->get_result();
}

if ($profile && $scheduleRows->num_rows > 0) {
    while ($class = $scheduleRows->fetch_assoc()) {
        $termLabel = $class['school_year'] . ' · ' . $class['semester'];
        $enrollmentStatus = $class['enrollment_status'];
        $classRows[] = $class;
    }
}

app_page_start('My timetable', 'student', 'timetable');
?>
<?php if (!$profile): ?>
    <p class="form-error" role="alert">Your profile is not linked to this account. Contact the registrar.</p>
<?php elseif ($termLabel === ''): ?>
    <section class="card empty-state"><h2>No timetable yet</h2><p>Your latest pending or approved enrollment schedule will appear here.</p><a class="button" href="enroll.php">View available subjects</a></section>
<?php else: ?>
    <section class="card">
        <div class="section-heading">
            <div><h2><?php echo app_escape($termLabel); ?></h2><p class="muted">Your latest enrollment schedule.</p></div>
            <span class="status-badge is-<?php echo app_escape($enrollmentStatus); ?>"><?php echo $enrollmentStatus === 'approved' ? 'Enrolled' : 'Tentative · pending approval'; ?></span>
        </div>
        <?php if ($enrollmentStatus === 'pending'): ?><p class="muted">These class times are tentative until your enrollment is approved.</p><?php endif; ?>
        <div class="table-wrap timetable-scroll">
            <table class="timetable-table">
                <thead><tr><th>Day</th><th>Time</th><th>Subject</th><th>Section</th><th>Room</th><th>Instructor</th></tr></thead>
                <tbody>
                <?php foreach ($classRows as $class): ?>
                    <?php
                    $startLabel = $class['starts_at'] !== null && $class['starts_at'] !== ''
                        ? date('g:i A', strtotime($class['starts_at']))
                        : '';
                    $endLabel = $class['ends_at'] !== null && $class['ends_at'] !== ''
                        ? date('g:i A', strtotime($class['ends_at']))
                        : '';
                    $timeLabel = $startLabel === ''
                        ? 'Time TBD'
                        : $startLabel . ($endLabel !== '' ? '–' . $endLabel : '');
                    ?>
                    <tr>
                        <td><?php echo app_escape($class['day_name'] !== '' ? $class['day_name'] : 'To be determined'); ?></td>
                        <td><?php echo app_escape($timeLabel); ?></td>
                        <td><strong><?php echo app_escape($class['subjectcode']); ?></strong><br><?php echo app_escape($class['subjecttitle']); ?></td>
                        <td><?php echo app_escape($class['section_name']); ?></td>
                        <td><?php echo app_escape($class['room'] !== '' ? $class['room'] : '—'); ?></td>
                        <td><?php echo app_escape($class['instructor'] !== '' ? $class['instructor'] : '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php
if ($schedule instanceof mysqli_stmt) {
    $schedule->close();
}
app_page_end();
?>
