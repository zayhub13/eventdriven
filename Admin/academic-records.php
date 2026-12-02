<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('students.manage');
$error = '';
$success = '';
$studentNumber = '';
$completionDate = date('Y-m-d');

if (isset($_POST['record_completion'])) {
    app_verify_csrf();
    $studentNumber = trim(isset($_POST['student_number']) ? $_POST['student_number'] : '');
    $subjectId = isset($_POST['subject_id']) ? (int) $_POST['subject_id'] : 0;
    $completionDate = isset($_POST['completed_at']) ? $_POST['completed_at'] : '';
    $dateValid = DateTime::createFromFormat('Y-m-d', $completionDate);
    if ($studentNumber === '' || $subjectId < 1 || !$dateValid || $dateValid->format('Y-m-d') !== $completionDate) {
        $error = 'Choose a student, subject, and valid completion date.';
    } else {
        $studentStmt = mysqli_prepare($conn, 'SELECT ID FROM studenttbl WHERE studnum = ? LIMIT 1');
        if (!$studentStmt) {
            error_log('Could not prepare completed-subject student lookup: ' . mysqli_error($conn));
            $error = 'Academic record could not be saved.';
        } else {
            $studentStmt->bind_param('s', $studentNumber);
            $studentStmt->execute();
            $student = $studentStmt->get_result()->fetch_assoc();
            $studentStmt->close();
            if (!$student) {
                $error = 'No student has that student number.';
            } else {
                $studentId = (int) $student['ID'];
                $recorderId = (int) $_SESSION['userID'];
                $stmt = mysqli_prepare(
                    $conn,
                    'INSERT INTO completed_subjects (student_id, subject_id, completed_at, recorded_by)
                     VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE completed_at = VALUES(completed_at), recorded_by = VALUES(recorded_by)'
                );
                if (!$stmt) {
                    error_log('Could not prepare completed-subject record: ' . mysqli_error($conn));
                    $error = 'Academic record could not be saved.';
                } else {
                    $stmt->bind_param('iisi', $studentId, $subjectId, $completionDate, $recorderId);
                    if (!$stmt->execute()) {
                        error_log('Could not save completed-subject record: ' . $stmt->error);
                        $error = 'Academic record could not be saved.';
                    } else {
                        app_audit($conn, $recorderId, 'record_completion', 'completed_subject', $subjectId, $studentNumber);
                        $success = 'Completed subject record saved. The student can now meet this prerequisite.';
                    }
                    $stmt->close();
                }
            }
        }
    }
}

$subjects = mysqli_query($conn, 'SELECT ID, subjectcode, subjecttitle FROM subjecttbl ORDER BY subjectcode');
$recent = mysqli_query(
    $conn,
    'SELECT c.completed_at, s.studnum, s.fname, s.lname, sub.subjectcode, sub.subjecttitle
     FROM completed_subjects c JOIN studenttbl s ON s.ID = c.student_id
     JOIN subjecttbl sub ON sub.ID = c.subject_id
     ORDER BY c.completed_at DESC LIMIT 50'
);
if (!$subjects || !$recent) {
    error_log('Could not load academic records: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Academic records are currently unavailable.');
}

app_page_start('Prerequisite records', 'admin', 'records');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Record completed subjects</h2>
    <p>Only record completions confirmed by the registrar. Students need a recorded completion to select a subject with a prerequisite.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <div class="form-grid">
            <label>Student number<input name="student_number" required value="<?php echo app_escape($studentNumber); ?>"></label>
            <label>Completed subject<select name="subject_id" required>
                <?php while ($subject = mysqli_fetch_assoc($subjects)): ?>
                    <option value="<?php echo (int) $subject['ID']; ?>"><?php echo app_escape($subject['subjectcode'] . ' — ' . $subject['subjecttitle']); ?></option>
                <?php endwhile; ?>
            </select></label>
            <label>Completion date<input type="date" name="completed_at" required value="<?php echo app_escape($completionDate); ?>"></label>
        </div>
        <div class="action-row"><button type="submit" name="record_completion" value="1">Save academic record</button></div>
    </form>
</section>
<section class="card">
    <h2>Recently recorded completions</h2>
    <div class="table-wrap">
        <table><thead><tr><th>Student</th><th>Subject</th><th>Completed</th></tr></thead><tbody>
            <?php if ($recent->num_rows === 0): ?><tr><td colspan="3">No completed subjects recorded.</td></tr>
            <?php else: while ($row = mysqli_fetch_assoc($recent)): ?>
                <tr><td><?php echo app_escape(trim($row['fname'] . ' ' . $row['lname'])); ?><br><span class="muted"><?php echo app_escape($row['studnum']); ?></span></td>
                    <td><?php echo app_escape($row['subjectcode'] . ' — ' . $row['subjecttitle']); ?></td><td><?php echo app_escape($row['completed_at']); ?></td></tr>
            <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
