<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('academic.manage');

$error = '';
$success = '';
$subjectCode = '';
$subjectTitle = '';
$courseCode = '';
$subjectType = 'major';
$units = '';
$description = '';
$programs = app_program_codes($conn);
if ($programs === false) {
    http_response_code(500);
    exit('The program list is currently unavailable.');
}

if (isset($_POST['create_subject'])) {
    app_verify_csrf();
    $subjectCode = strtoupper(trim(isset($_POST['subject_code']) ? $_POST['subject_code'] : ''));
    $subjectTitle = trim(isset($_POST['subject_title']) ? $_POST['subject_title'] : '');
    $courseCode = strtolower(trim(isset($_POST['course_code']) ? $_POST['course_code'] : ''));
    $subjectType = isset($_POST['subject_type']) ? $_POST['subject_type'] : '';
    $units = trim(isset($_POST['units']) ? $_POST['units'] : '');
    $description = trim(isset($_POST['description']) ? $_POST['description'] : '');
    if ($subjectType === 'minor') {
        $courseCode = 'all';
    }
    if (
        $subjectCode === '' || $subjectTitle === '' ||
        !in_array($subjectType, array('major', 'minor'), true) ||
        ($subjectType === 'major' && !in_array($courseCode, $programs, true)) ||
        !is_numeric($units) || (float) $units <= 0 || (float) $units > 30
    ) {
        $error = 'Enter a code, title, subject type, valid program for major subjects, and positive unit count.';
    } else {
        $check = mysqli_prepare($conn, 'SELECT ID FROM subjecttbl WHERE subjectcode = ? LIMIT 1');
        if (!$check) {
            error_log('Could not prepare subject code check: ' . mysqli_error($conn));
            $error = 'The subject could not be saved.';
        } else {
            $check->bind_param('s', $subjectCode);
            $check->execute();
            $exists = $check->get_result()->num_rows > 0;
            $check->close();
            if ($exists) {
                $error = 'That subject code already exists.';
            }
        }

        if ($error === '') {
            $lab = isset($_POST['has_lab']) ? 1 : 0;
            $tutorial = isset($_POST['has_tutorial']) ? 1 : 0;
            $empty = '';
            $stmt = mysqli_prepare(
                $conn,
                'INSERT INTO subjecttbl (subjectcode, subjecttitle, numofunits, room, time, instructor, day, islab, istutorial, description, course_con, subject_type)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if (!$stmt) {
                error_log('Could not prepare new subject insert: ' . mysqli_error($conn));
                $error = 'The subject could not be saved.';
            } else {
                $stmt->bind_param('sssssssiisss', $subjectCode, $subjectTitle, $units, $empty, $empty, $empty, $empty, $lab, $tutorial, $description, $courseCode, $subjectType);
                if (!$stmt->execute()) {
                    error_log('Could not create subject: ' . $stmt->error);
                    $error = 'The subject could not be saved. Check that the code is unique.';
                } else {
                    $subjectId = (int) mysqli_insert_id($conn);
                    app_audit($conn, (int) $_SESSION['userID'], 'create', 'subject', $subjectId, $subjectCode);
                    $success = 'Subject added to the catalog.';
                    $subjectCode = '';
                    $subjectTitle = '';
                    $courseCode = '';
                    $units = '';
                    $description = '';
                }
                $stmt->close();
            }
        }
    }
}

app_page_start('Add subject', 'admin', 'subjects');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card narrow-card">
    <h2>Subject details</h2>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <label>Subject code<input name="subject_code" required maxlength="100" value="<?php echo app_escape($subjectCode); ?>"></label>
        <label>Subject title<input name="subject_title" required maxlength="100" value="<?php echo app_escape($subjectTitle); ?>"></label>
        <label>Subject type<select name="subject_type" id="subject-type" required>
            <option value="major" <?php echo $subjectType === 'major' ? 'selected' : ''; ?>>Major — program-focused</option>
            <option value="minor" <?php echo $subjectType === 'minor' ? 'selected' : ''; ?>>Minor — shared by all programs</option>
        </select></label>
        <label id="subject-program-field">Program<select name="course_code" id="subject-program">
            <option value="">Choose a program</option>
            <?php foreach ($programs as $program): ?>
                <option value="<?php echo app_escape($program); ?>" <?php echo $courseCode === $program ? 'selected' : ''; ?>><?php echo app_escape(strtoupper($program)); ?></option>
            <?php endforeach; ?>
        </select></label>
        <label>Units<input type="number" name="units" required min="0.5" max="30" step="0.5" value="<?php echo app_escape($units); ?>"></label>
        <label>Description<textarea name="description" maxlength="100"><?php echo app_escape($description); ?></textarea></label>
        <label class="checkbox-label"><input type="checkbox" name="has_lab" value="1"> Includes a lab component</label>
        <label class="checkbox-label"><input type="checkbox" name="has_tutorial" value="1"> Includes a tutorial component</label>
        <div class="action-row"><button type="submit" name="create_subject" value="1">Save subject</button><a class="secondary-button" href="subjectreg.php">Cancel</a></div>
    </form>
</section>
<script>
    const subjectType = document.getElementById('subject-type');
    const programField = document.getElementById('subject-program-field');
    const subjectProgram = document.getElementById('subject-program');
    function updateSubjectProgramVisibility() {
        const isMajor = subjectType.value === 'major';
        programField.hidden = !isMajor;
        subjectProgram.required = isMajor;
    }
    subjectType.addEventListener('change', updateSubjectProgramVisibility);
    updateSubjectProgramVisibility();
</script>
<?php app_page_end(); ?>
