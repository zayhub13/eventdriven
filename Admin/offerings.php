<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('academic.manage');

$error = '';
$success = '';
$programs = app_program_codes($conn);
if ($programs === false) {
    http_response_code(500);
    exit('The program list is currently unavailable.');
}
$terms = mysqli_query($conn, "SELECT id, school_year, semester FROM academic_terms WHERE status <> 'closed' ORDER BY id DESC");
$subjects = mysqli_query($conn, 'SELECT ID, subjectcode, subjecttitle, numofunits, course_con, subject_type FROM subjecttbl ORDER BY subjectcode');
$prerequisites = mysqli_query($conn, 'SELECT ID, subjectcode, subjecttitle FROM subjecttbl ORDER BY subjectcode');
if (!$terms || !$subjects || !$prerequisites) {
    error_log('Could not load program schedule form data: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Program schedule data is currently unavailable.');
}
$selectedProgram = isset($_POST['course_code'])
    ? strtolower(trim($_POST['course_code']))
    : (isset($programs[0]) ? $programs[0] : '');
$prerequisiteIds = array();

if (isset($_POST['create_offering'])) {
    app_verify_csrf();
    $termId = isset($_POST['term_id']) ? (int) $_POST['term_id'] : 0;
    $subjectId = isset($_POST['subject_id']) ? (int) $_POST['subject_id'] : 0;
    $courseCode = strtolower(trim(isset($_POST['course_code']) ? $_POST['course_code'] : ''));
    $selectedProgram = $courseCode;
    $yearLevel = trim(isset($_POST['year_level']) ? $_POST['year_level'] : '');
    $sectionName = trim(isset($_POST['section_name']) ? $_POST['section_name'] : '');
    $capacity = isset($_POST['capacity']) ? (int) $_POST['capacity'] : 0;
    $instructor = trim(isset($_POST['instructor']) ? $_POST['instructor'] : '');
    $room = trim(isset($_POST['room']) ? $_POST['room'] : '');
    $dayName = trim(isset($_POST['day_name']) ? $_POST['day_name'] : '');
    $validDays = array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday');
    $startsAt = trim(isset($_POST['starts_at']) ? $_POST['starts_at'] : '');
    $endsAt = trim(isset($_POST['ends_at']) ? $_POST['ends_at'] : '');
    $prerequisiteIds = isset($_POST['prerequisite_ids']) && is_array($_POST['prerequisite_ids'])
        ? array_unique(array_map('intval', $_POST['prerequisite_ids']))
        : array();
    $startsAt = $startsAt === '' ? null : $startsAt;
    $endsAt = $endsAt === '' ? null : $endsAt;

    if ($termId < 1 || $subjectId < 1 || !in_array($courseCode, $programs, true) || $yearLevel === '' ||
        $sectionName === '' || $capacity < 1 || $capacity > 1000 ||
        ($dayName !== '' && !in_array($dayName, $validDays, true)) ||
        ($startsAt !== null && $endsAt !== null && $endsAt <= $startsAt) ||
        in_array($subjectId, $prerequisiteIds, true)) {
        $error = 'Complete the required program details and check that the schedule and prerequisites are valid.';
    } else {
        $subjectCourseStmt = mysqli_prepare($conn, 'SELECT course_con, subject_type FROM subjecttbl WHERE ID = ? LIMIT 1');
        if (!$subjectCourseStmt) {
            error_log('Could not prepare subject course validation: ' . mysqli_error($conn));
            $error = 'The selected subject could not be validated.';
        } else {
            $subjectCourseStmt->bind_param('i', $subjectId);
            $subjectCourseStmt->execute();
            $subjectCourse = $subjectCourseStmt->get_result()->fetch_assoc();
            $subjectCourseStmt->close();
            if (
                !$subjectCourse ||
                !in_array($subjectCourse['subject_type'], array('major', 'minor'), true) ||
                ($subjectCourse['subject_type'] === 'major' && strtolower($subjectCourse['course_con']) !== $courseCode)
            ) {
                $error = 'Choose a subject that is available to the selected program.';
            }
        }

        foreach ($prerequisiteIds as $prerequisiteId) {
            if ($error !== '') {
                break;
            }
            if ($prerequisiteId < 1) {
                $error = 'Choose valid prerequisite subjects.';
                break;
            }
            $prerequisiteCheck = mysqli_prepare($conn, 'SELECT ID FROM subjecttbl WHERE ID = ? LIMIT 1');
            if (!$prerequisiteCheck) {
                error_log('Could not prepare prerequisite validation: ' . mysqli_error($conn));
                $error = 'Prerequisite subjects could not be validated.';
                break;
            }
            $prerequisiteCheck->bind_param('i', $prerequisiteId);
            $prerequisiteCheck->execute();
            $prerequisiteExists = $prerequisiteCheck->get_result()->num_rows === 1;
            $prerequisiteCheck->close();
            if (!$prerequisiteExists) {
                $error = 'Choose valid prerequisite subjects.';
            }
        }
    }

    if ($error === '') {
        mysqli_begin_transaction($conn);
        $sectionLookup = mysqli_prepare(
            $conn,
            'SELECT id FROM portal_sections WHERE course_code = ? AND year_level = ? AND section_name = ? LIMIT 1'
        );
        if (!$sectionLookup) {
            $error = 'Could not save this schedule. Please try again.';
            error_log('Could not prepare section lookup: ' . mysqli_error($conn));
        } else {
            $sectionLookup->bind_param('sss', $courseCode, $yearLevel, $sectionName);
            if (!$sectionLookup->execute()) {
                $error = 'Could not load the selected section. Please try again.';
                error_log('Could not look up section: ' . $sectionLookup->error);
            }
            $sectionResult = $error === '' ? $sectionLookup->get_result() : false;
            $section = $sectionResult ? $sectionResult->fetch_assoc() : null;
            $sectionLookup->close();

            if ($error === '' && $section) {
                $sectionId = (int) $section['id'];
            } elseif ($error === '') {
                $createSection = mysqli_prepare(
                    $conn,
                    'INSERT INTO portal_sections (course_code, year_level, section_name, active, created_at) VALUES (?, ?, ?, 1, NOW())'
                );
                if (!$createSection) {
                    $error = 'Could not create the section. Please try again.';
                    error_log('Could not prepare section insert: ' . mysqli_error($conn));
                } else {
                    $createSection->bind_param('sss', $courseCode, $yearLevel, $sectionName);
                    if (!$createSection->execute()) {
                        $error = 'Could not create the section. Check whether it already exists.';
                        error_log('Could not create section: ' . $createSection->error);
                    }
                    $sectionId = (int) mysqli_insert_id($conn);
                    $createSection->close();
                }
            }

            if ($error === '') {
                $createOffering = mysqli_prepare(
                    $conn,
                    'INSERT INTO term_offerings (term_id, subject_id, section_id, capacity, instructor, room, day_name, starts_at, ends_at, active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())'
                );
                if (!$createOffering) {
                    $error = 'Could not create this program schedule. Please try again.';
                    error_log('Could not prepare program schedule insert: ' . mysqli_error($conn));
                } else {
                    $createOffering->bind_param(
                        'iiiisssss',
                        $termId,
                        $subjectId,
                        $sectionId,
                        $capacity,
                        $instructor,
                        $room,
                        $dayName,
                        $startsAt,
                        $endsAt
                    );
                    if (!$createOffering->execute()) {
                        $error = 'This subject is already scheduled for that section and term.';
                        error_log('Could not create program schedule: ' . $createOffering->error);
                    }
                    $offeringId = (int) mysqli_insert_id($conn);
                    $createOffering->close();
                }
            }

            if ($error === '') {
                $deletePrerequisites = mysqli_prepare($conn, 'DELETE FROM subject_prerequisites WHERE subject_id = ?');
                if (!$deletePrerequisites) {
                    $error = 'Could not save prerequisite requirements.';
                    error_log('Could not prepare prerequisite update: ' . mysqli_error($conn));
                } else {
                    $deletePrerequisites->bind_param('i', $subjectId);
                    if (!$deletePrerequisites->execute()) {
                        $error = 'Could not save prerequisite requirements.';
                        error_log('Could not clear previous prerequisites: ' . $deletePrerequisites->error);
                    }
                    $deletePrerequisites->close();
                    if ($error === '') {
                        $addPrerequisite = mysqli_prepare(
                            $conn,
                            'INSERT INTO subject_prerequisites (subject_id, prerequisite_subject_id) VALUES (?, ?)'
                        );
                        if (!$addPrerequisite) {
                            $error = 'Could not save prerequisite requirements.';
                            error_log('Could not prepare prerequisite insert: ' . mysqli_error($conn));
                        } else {
                            foreach ($prerequisiteIds as $prerequisiteId) {
                                if ($prerequisiteId > 0) {
                                    $addPrerequisite->bind_param('ii', $subjectId, $prerequisiteId);
                                    if (!$addPrerequisite->execute()) {
                                        $error = 'Could not save prerequisite requirements.';
                                        error_log('Could not insert prerequisite: ' . $addPrerequisite->error);
                                        break;
                                    }
                                }
                            }
                            $addPrerequisite->close();
                        }
                    }
                }
            }
        }

        if ($error === '') {
            app_audit($conn, (int) $_SESSION['userID'], 'create', 'term_offering', $offeringId, 'Subject ID ' . $subjectId);
            mysqli_commit($conn);
            $success = 'Program schedule and prerequisite rules saved.';
        } else {
            mysqli_rollback($conn);
        }
    }
}

$offerings = mysqli_query(
    $conn,
    'SELECT o.id, t.school_year, t.semester, s.subjectcode, s.subjecttitle, s.numofunits, p.course_code, p.year_level, p.section_name, o.capacity, o.instructor, o.room, o.day_name, o.starts_at, o.ends_at,
        (SELECT COUNT(*) FROM enrollment_items ei WHERE ei.offering_id = o.id AND ei.status IN ("pending", "enrolled")) AS seats_taken
     FROM term_offerings o
     JOIN academic_terms t ON t.id = o.term_id
     JOIN subjecttbl s ON s.ID = o.subject_id
     JOIN portal_sections p ON p.id = o.section_id
     WHERE o.active = 1 ORDER BY t.id DESC, p.course_code, p.year_level, p.section_name, s.subjectcode'
);
if (!$offerings) {
    error_log('Could not load program schedules: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Program schedules are currently unavailable.');
}

app_page_start('Programs, sections & schedules', 'admin', 'offerings');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Schedule a subject</h2>
    <p class="muted">Choose a program and subject, then set the section, schedule, capacity, and prerequisites.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <div class="form-grid">
            <label>Academic term<select name="term_id" required>
                <?php while ($term = mysqli_fetch_assoc($terms)): ?>
                    <option value="<?php echo (int) $term['id']; ?>"><?php echo app_escape($term['school_year'] . ' · ' . $term['semester']); ?></option>
                <?php endwhile; ?>
            </select></label>
            <label>Program<select name="course_code" id="program-code" required>
                <option value="">Choose a program</option>
                <?php foreach ($programs as $program): ?>
                    <option value="<?php echo app_escape($program); ?>" <?php echo $selectedProgram === $program ? 'selected' : ''; ?>><?php echo app_escape(strtoupper($program)); ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Subject<select name="subject_id" id="program-subject" required>
                <option value="">Choose a subject</option>
                <?php while ($subject = mysqli_fetch_assoc($subjects)): ?>
                    <option value="<?php echo (int) $subject['ID']; ?>"
                        data-program="<?php echo app_escape(strtolower($subject['course_con'])); ?>"
                        data-subject-type="<?php echo app_escape($subject['subject_type']); ?>">
                        <?php echo app_escape($subject['subjectcode'] . ' — ' . $subject['subjecttitle'] . ' (' . ucfirst($subject['subject_type']) . ')'); ?>
                    </option>
                <?php endwhile; ?>
            </select></label>
            <label>Year level<input name="year_level" required maxlength="30" placeholder="1"></label>
            <label>Section<input name="section_name" required maxlength="100" placeholder="A"></label>
            <label>Seat capacity<input type="number" name="capacity" min="1" max="1000" required value="40"></label>
            <label>Instructor<input name="instructor" maxlength="100"></label>
            <label>Room<input name="room" maxlength="100"></label>
            <label>Day<select name="day_name">
                <option value="">To be determined</option>
                <?php foreach (array('Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday') as $day): ?>
                    <option value="<?php echo app_escape($day); ?>"><?php echo app_escape($day); ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Starts at<input type="time" name="starts_at"></label>
            <label>Ends at<input type="time" name="ends_at"></label>
            <fieldset class="prerequisite-list">
                <legend>Prerequisites (select all that apply)</legend>
                <div class="prerequisite-options">
                    <?php if ($prerequisites->num_rows === 0): ?>
                        <p class="muted">Add subjects to the catalog before setting prerequisites.</p>
                    <?php else: ?>
                        <?php while ($prerequisite = mysqli_fetch_assoc($prerequisites)): ?>
                            <label class="checkbox-label prerequisite-option">
                                <input type="checkbox" name="prerequisite_ids[]" value="<?php echo (int) $prerequisite['ID']; ?>"
                                    <?php echo in_array((int) $prerequisite['ID'], $prerequisiteIds, true) ? 'checked' : ''; ?>>
                                <span><?php echo app_escape($prerequisite['subjectcode'] . ' — ' . $prerequisite['subjecttitle']); ?></span>
                            </label>
                        <?php endwhile; ?>
                    <?php endif; ?>
                </div>
                <small class="muted">Students need a recorded completion before selecting a subject with prerequisites.</small>
            </fieldset>
        </div>
        <div class="action-row"><button type="submit" name="create_offering" value="1">Save schedule</button></div>
    </form>
</section>

<section class="card">
    <h2>Current program schedules</h2>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Term</th><th>Subject</th><th>Program / section</th><th>Schedule</th><th>Seats</th></tr></thead>
            <tbody>
            <?php while ($offering = mysqli_fetch_assoc($offerings)): ?>
                <tr>
                    <td><?php echo app_escape($offering['school_year'] . ' · ' . $offering['semester']); ?></td>
                    <td><?php echo app_escape($offering['subjectcode'] . ' — ' . $offering['subjecttitle']); ?><br><span class="muted"><?php echo app_escape($offering['numofunits']); ?> units</span></td>
                    <td><?php echo app_escape(strtoupper($offering['course_code']) . ' · ' . $offering['year_level'] . ' · ' . $offering['section_name']); ?></td>
                    <td><?php echo app_escape(trim($offering['day_name'] . ' ' . $offering['starts_at'] . '–' . $offering['ends_at'] . ' ' . $offering['room'])); ?></td>
                    <td><?php echo (int) $offering['seats_taken']; ?> / <?php echo (int) $offering['capacity']; ?></td>
                </tr>
            <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</section>
<script>
    const programSelect = document.getElementById('program-code');
    const subjectSelect = document.getElementById('program-subject');
    const subjectOptions = Array.from(subjectSelect.options).slice(1);
    function filterSubjectsByProgram() {
        const selectedSubject = subjectSelect.value;
        let selectedSubjectVisible = false;
        subjectOptions.forEach(function (option) {
            const isMinor = option.dataset.subjectType === 'minor';
            const matchesProgram = option.dataset.program === programSelect.value;
            const isVisible = isMinor || matchesProgram;
            option.hidden = !isVisible;
            option.disabled = !isVisible;
            if (option.value === selectedSubject && isVisible) {
                selectedSubjectVisible = true;
            }
        });
        if (selectedSubject !== '' && !selectedSubjectVisible) {
            subjectSelect.value = '';
        }
    }
    programSelect.addEventListener('change', filterSubjectsByProgram);
    filterSubjectsByProgram();
</script>
<?php app_page_end(); ?>
