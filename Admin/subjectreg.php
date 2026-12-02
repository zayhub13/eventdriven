<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('academic.manage');

$error = '';
$success = '';
$search = trim(isset($_GET['q']) ? $_GET['q'] : '');
$searchTerm = '%' . $search . '%';
$program = strtolower(trim(isset($_GET['program']) ? $_GET['program'] : ''));
$subjectType = isset($_GET['type']) ? trim($_GET['type']) : '';
$programs = app_program_codes($conn);
if ($programs === false) {
    http_response_code(500);
    exit('The subject catalog program filter is currently unavailable.');
}
if (isset($_POST['update_subject_classification'])) {
    app_verify_csrf();
    $subjectId = isset($_POST['subject_id']) ? (int) $_POST['subject_id'] : 0;
    $updatedType = isset($_POST['subject_type']) ? trim($_POST['subject_type']) : '';
    $updatedProgram = strtolower(trim(isset($_POST['course_code']) ? $_POST['course_code'] : ''));
    if ($updatedType === 'minor') {
        $updatedProgram = 'all';
    }

    if (
        $subjectId < 1 ||
        !in_array($updatedType, array('major', 'minor'), true) ||
        ($updatedType === 'major' && !in_array($updatedProgram, $programs, true))
    ) {
        $error = 'Choose a valid subject type and program.';
    } else {
        $update = mysqli_prepare($conn, 'UPDATE subjecttbl SET subject_type = ?, course_con = ? WHERE ID = ?');
        if (!$update) {
            error_log('Could not prepare subject classification update: ' . mysqli_error($conn));
            $error = 'The subject classification could not be updated.';
        } else {
            $update->bind_param('ssi', $updatedType, $updatedProgram, $subjectId);
            if (!$update->execute()) {
                error_log('Could not update subject classification: ' . $update->error);
                $error = 'The subject classification could not be updated.';
            } else {
                app_audit($conn, (int) $_SESSION['userID'], 'update', 'subject', $subjectId, $updatedType . ' · ' . $updatedProgram);
                $success = 'Subject classification updated.';
            }
            $update->close();
        }
    }
}
if ($program !== '' && !in_array($program, $programs, true)) {
    $program = '';
}
if (!in_array($subjectType, array('', 'major', 'minor'), true)) {
    $subjectType = '';
}
$stmt = mysqli_prepare(
    $conn,
    'SELECT ID, subjectcode, subjecttitle, numofunits, description, course_con, subject_type
     FROM subjecttbl
     WHERE (? = "" OR subjectcode LIKE ? OR subjecttitle LIKE ? OR course_con LIKE ?)
       AND (? = "" OR LOWER(course_con) = ? OR subject_type = "minor")
       AND (? = "" OR subject_type = ?)
     ORDER BY subjectcode LIMIT 500'
);
if (!$stmt) {
    error_log('Could not prepare subject catalog: ' . mysqli_error($conn));
    http_response_code(500);
    exit('The subject catalog is currently unavailable.');
}
$stmt->bind_param('ssssssss', $search, $searchTerm, $searchTerm, $searchTerm, $program, $program, $subjectType, $subjectType);
if (!$stmt->execute()) {
    error_log('Could not load subject catalog: ' . $stmt->error);
    http_response_code(500);
    exit('The subject catalog is currently unavailable.');
}
$subjects = $stmt->get_result();

app_page_start('Subject catalog', 'admin', 'subjects');
?>
<section class="card">
    <div class="section-heading"><div><h2>Master subject list</h2><p class="muted">Major subjects are program-specific; minor subjects are shared across programs. Schedule them from Programs.</p></div><a class="button" href="addnewsubj.php">Add subject</a></div>
    <?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
    <?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
    <form method="get" class="filter-form">
        <label for="program">Program</label>
        <select id="program" name="program">
            <option value="">All programs</option>
            <?php foreach ($programs as $programOption): ?>
                <option value="<?php echo app_escape($programOption); ?>" <?php echo $program === $programOption ? 'selected' : ''; ?>><?php echo app_escape(strtoupper($programOption)); ?></option>
            <?php endforeach; ?>
        </select>
        <label for="type">Subject type</label>
        <select id="type" name="type">
            <option value="">All types</option>
            <option value="major" <?php echo $subjectType === 'major' ? 'selected' : ''; ?>>Major</option>
            <option value="minor" <?php echo $subjectType === 'minor' ? 'selected' : ''; ?>>Minor</option>
        </select>
        <label for="q">Search</label><input id="q" name="q" value="<?php echo app_escape($search); ?>" placeholder="Code, title, or course">
        <button type="submit">Apply filters</button>
    </form>
    <div class="table-wrap">
        <table class="subject-catalog-table"><thead><tr><th>Code</th><th>Title</th><th>Classification</th><th>Units</th><th>Description</th><th>Action</th></tr></thead><tbody>
            <?php if ($subjects->num_rows === 0): ?><tr><td colspan="6">No subjects matched these filters.</td></tr>
            <?php else: while ($subject = $subjects->fetch_assoc()): ?>
                <tr>
                    <td><?php echo app_escape($subject['subjectcode']); ?></td>
                    <td><?php echo app_escape($subject['subjecttitle']); ?></td>
                    <td>
                        <div class="subject-classification-controls">
                            <select name="subject_type" form="subject-classification-<?php echo (int) $subject['ID']; ?>" aria-label="Subject type for <?php echo app_escape($subject['subjectcode']); ?>">
                                <option value="major" <?php echo $subject['subject_type'] === 'major' ? 'selected' : ''; ?>>Major</option>
                                <option value="minor" <?php echo $subject['subject_type'] === 'minor' ? 'selected' : ''; ?>>Minor</option>
                            </select>
                            <select name="course_code" form="subject-classification-<?php echo (int) $subject['ID']; ?>" aria-label="Program for <?php echo app_escape($subject['subjectcode']); ?>">
                                <option value="all" <?php echo $subject['subject_type'] === 'minor' ? 'selected' : ''; ?>>All programs</option>
                                <?php foreach ($programs as $programOption): ?>
                                    <option value="<?php echo app_escape($programOption); ?>" <?php echo $subject['subject_type'] === 'major' && strtolower($subject['course_con']) === $programOption ? 'selected' : ''; ?>><?php echo app_escape(strtoupper($programOption)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </td>
                    <td><?php echo app_escape($subject['numofunits']); ?></td>
                    <td><?php echo app_escape($subject['description']); ?></td>
                    <td>
                        <form id="subject-classification-<?php echo (int) $subject['ID']; ?>" method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                            <input type="hidden" name="subject_id" value="<?php echo (int) $subject['ID']; ?>">
                            <button type="submit" name="update_subject_classification" value="1">Save</button>
                        </form>
                    </td>
                </tr>
            <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
