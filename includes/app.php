<?php

require_once __DIR__ . '/../conn.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function app_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function app_brand_name()
{
    $name = getenv('ONLINE_ENROLL_SCHOOL_NAME');
    return $name === false || trim($name) === '' ? 'Transylvania University' : trim($name);
}

function app_program_codes($conn)
{
    $sources = array(
        'SELECT DISTINCT course_con AS course_code FROM subjecttbl WHERE TRIM(course_con) <> ""',
        'SELECT DISTINCT course_code FROM portal_sections WHERE active = 1',
        'SELECT DISTINCT course AS course_code FROM studenttbl WHERE TRIM(course) <> ""',
    );
    $programs = array();

    foreach ($sources as $sql) {
        $result = mysqli_query($conn, $sql);
        if (!$result) {
            error_log('Could not load academic programs: ' . mysqli_error($conn));
            return false;
        }
        while ($row = mysqli_fetch_assoc($result)) {
            $program = strtolower(trim($row['course_code']));
            if ($program !== '' && !in_array($program, array('all', '*'), true)) {
                $programs[] = $program;
            }
        }
    }

    $programs = array_values(array_unique($programs));
    sort($programs);
    return $programs;
}

function app_private_storage_directory()
{
    $configured = getenv('ONLINE_ENROLL_PRIVATE_STORAGE');
    $base = $configured === false || trim($configured) === ''
        ? dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'online-enroll-private'
        : trim($configured);

    return rtrim($base, '\\/') . DIRECTORY_SEPARATOR . 'student-documents';
}

function app_page_start($title, $role, $activePage)
{
    $isAdmin = $role === 'admin';
    $links = $isAdmin
        ? array(
            'Dashboard' => array('adminindex.php', 'dashboard', 'dashboard.view'),
            'Enrollments' => array('enrollments.php', 'enrollments', 'enrollment.review'),
            'Payments' => array('payments.php', 'payments', 'payments.manage'),
            'Academic terms' => array('terms.php', 'terms', 'academic.manage'),
            'Subjects' => array('subjectreg.php', 'subjects', 'academic.manage'),
            'Programs' => array('offerings.php', 'offerings', 'academic.manage'),
            'Students' => array('userreg.php', 'students', 'students.manage'),
            'Academic records' => array('academic-records.php', 'records', 'students.manage'),
            'Documents' => array('documents.php', 'documents', 'documents.review'),
            'Reports' => array('reports.php', 'reports', 'reports.view'),
            'Staff & roles' => array('staff.php', 'staff', 'system.manage'),
            'Account access' => array('account-access.php', 'account-access', 'system.manage'),
        )
        : array(
            'Home' => array('studentindex.php', 'dashboard'),
            'Enroll' => array('enroll.php', 'enroll'),
            'My enrollments' => array('history.php', 'history'),
            'Timetable' => array('timetable.php', 'timetable'),
            'Fees' => array('fees.php', 'fees'),
            'Notifications' => array('notifications.php', 'notifications'),
            'Documents' => array('documents.php', 'documents'),
            'Profile' => array('studentprofile.php', 'profile'),
        );
    $brandImage = '../assets/images/transylvania-logo.png';
    $stylesheet = '../style.css?v=20261202-5';

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . app_escape($title) . ' | ' . app_escape(app_brand_name()) . '</title>';
    echo '<link rel="stylesheet" href="' . $stylesheet . '"></head><body class="' . ($isAdmin ? 'portal-admin' : 'portal-student') . '">';
    echo '<header class="portal-header"><a class="portal-brand" href="' . ($isAdmin ? 'adminindex.php' : 'studentindex.php') . '">';
    echo '<img src="' . $brandImage . '" alt=""><span><strong>' . app_escape(app_brand_name()) . '</strong></span></a>';
    echo '<div class="portal-user"><span>' . app_escape(isset($_SESSION['username']) ? $_SESSION['username'] : '') . '</span>';
    echo '<a href="' . ($isAdmin ? 'changepass.php' : 'studentprofile.php') . '">Account</a>';
    echo '<a class="signout-link" href="includes/logout.php">Sign out</a></div></header>';
    echo '<div class="portal-layout ' . ($isAdmin ? 'portal-admin-layout' : 'portal-student-layout') . '">';
    echo '<nav class="portal-nav' . ($isAdmin ? ' admin-sidebar' : '') . '" aria-label="' . ($isAdmin ? 'Administration' : 'Main navigation') . '">';
    if ($isAdmin) {
        echo '<p class="sidebar-label">Workspace</p>';
    }
    echo '<div class="portal-nav-inner">';
    foreach ($links as $label => $item) {
        if ($isAdmin && !app_has_permission($item[2])) {
            continue;
        }
        $isActive = $activePage === $item[1];
        echo '<a href="' . $item[0] . '"' . ($isActive ? ' aria-current="page"' : '') . '>';
        echo app_escape($label) . '</a>';
    }
    echo '</div></nav><div class="portal-content"><main class="portal-main"><div class="page-heading"><p class="eyebrow">'
        . ($isAdmin ? 'Administration' : 'Student portal') . '</p><h1>' . app_escape($title) . '</h1></div>';
}

function app_page_end()
{
    echo '</main><footer class="portal-footer">' . app_escape(app_brand_name()) . '</footer></div></div></body></html>';
}

function app_student_profile($conn, $userId)
{
    $stmt = mysqli_prepare($conn, 'SELECT * FROM studenttbl WHERE accountID = ? LIMIT 1');
    if (!$stmt) {
        error_log('Could not prepare student profile query: ' . mysqli_error($conn));
        throw new RuntimeException('Student details are unavailable.');
    }

    $userId = (string) $userId;
    $stmt->bind_param('s', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    $profile = $result ? $result->fetch_assoc() : null;
    $stmt->close();

    return $profile;
}

function app_require_role($role)
{
    if (
        !isset($_SESSION['logcheck'], $_SESSION['type']) ||
        $_SESSION['logcheck'] !== 1 ||
        $_SESSION['type'] !== $role
    ) {
        header('Location: ../index.php');
        exit;
    }

    if (!empty($_SESSION['must_change_password']) && basename($_SERVER['SCRIPT_NAME']) !== 'changepass.php') {
        header('Location: changepass.php');
        exit;
    }
}

function app_has_permission($permission)
{
    $permissionRoles = array(
        'dashboard.view' => array('admin', 'registrar', 'advisor'),
        'enrollment.review' => array('admin', 'registrar', 'advisor'),
        'academic.manage' => array('admin', 'registrar'),
        'students.manage' => array('admin', 'registrar'),
        'documents.review' => array('admin', 'registrar'),
        'reports.view' => array('admin', 'registrar', 'advisor'),
        'payments.manage' => array('admin', 'registrar'),
        'system.manage' => array('admin'),
    );
    if (!isset($permissionRoles[$permission]) || empty($_SESSION['roles']) || !is_array($_SESSION['roles'])) {
        return false;
    }

    return (bool) array_intersect($permissionRoles[$permission], $_SESSION['roles']);
}

function app_require_permission($permission)
{
    if (!empty($_SESSION['must_change_password']) && basename($_SERVER['SCRIPT_NAME']) !== 'changepass.php') {
        header('Location: changepass.php');
        exit;
    }

    if (!app_has_permission($permission)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

function app_csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function app_verify_csrf()
{
    $submittedToken = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    $sessionToken = isset($_SESSION['csrf_token']) ? (string) $_SESSION['csrf_token'] : '';

    if ($submittedToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        http_response_code(400);
        exit('This form expired or could not be verified. Reload the page and try again.');
    }
}

function app_audit($conn, $actorId, $action, $entityType, $entityId, $details = '')
{
    $stmt = mysqli_prepare(
        $conn,
        'INSERT INTO portal_audit_log (actor_user_id, action, entity_type, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, NOW())'
    );

    if (!$stmt) {
        error_log('Could not prepare audit log insert: ' . mysqli_error($conn));
        throw new RuntimeException('Could not record this action.');
    }

    $stmt->bind_param('issis', $actorId, $action, $entityType, $entityId, $details);
    $ok = $stmt->execute();
    $stmt->close();

    if (!$ok) {
        error_log('Could not write audit log entry: ' . mysqli_error($conn));
        throw new RuntimeException('Could not record this action.');
    }
}

function app_notify($conn, $userId, $title, $message, $link = '')
{
    $stmt = mysqli_prepare(
        $conn,
        'INSERT INTO portal_notifications (user_id, title, message, link, is_read, created_at) VALUES (?, ?, ?, ?, 0, NOW())'
    );

    if (!$stmt) {
        error_log('Could not prepare notification insert: ' . mysqli_error($conn));
        throw new RuntimeException('Could not create the notification.');
    }

    $stmt->bind_param('isss', $userId, $title, $message, $link);
    $ok = $stmt->execute();
    $stmt->close();

    if (!$ok) {
        error_log('Could not create notification: ' . mysqli_error($conn));
        throw new RuntimeException('Could not create the notification.');
    }
}

function app_promote_waitlist($conn, $offeringId)
{
    $offering = mysqli_prepare($conn, 'SELECT capacity, active FROM term_offerings WHERE id = ? LIMIT 1 FOR UPDATE');
    if (!$offering) {
        error_log('Could not prepare waitlist capacity lookup: ' . mysqli_error($conn));
        throw new RuntimeException('Could not update the waitlist.');
    }
    $offering->bind_param('i', $offeringId);
    $offering->execute();
    $offeringRow = $offering->get_result()->fetch_assoc();
    $offering->close();
    if (!$offeringRow || (int) $offeringRow['active'] !== 1) {
        return false;
    }

    $count = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS seats_taken FROM enrollment_items WHERE offering_id = ? AND status IN ('pending', 'enrolled')"
    );
    if (!$count) {
        error_log('Could not prepare waitlist seat count: ' . mysqli_error($conn));
        throw new RuntimeException('Could not update the waitlist.');
    }
    $count->bind_param('i', $offeringId);
    $count->execute();
    $seatsTaken = (int) $count->get_result()->fetch_assoc()['seats_taken'];
    $count->close();
    if ($seatsTaken >= (int) $offeringRow['capacity']) {
        return false;
    }

    $nextStmt = mysqli_prepare(
        $conn,
        "SELECT ei.id, e.status AS enrollment_status, s.accountID
         FROM enrollment_items ei JOIN enrollment_records e ON e.id = ei.enrollment_id
         JOIN studenttbl s ON s.ID = e.student_id
         WHERE ei.offering_id = ? AND ei.status = 'waitlisted'
         AND e.status IN ('pending', 'approved')
         ORDER BY ei.created_at ASC, ei.id ASC LIMIT 1 FOR UPDATE"
    );
    if (!$nextStmt) {
        error_log('Could not prepare waitlist promotion lookup: ' . mysqli_error($conn));
        throw new RuntimeException('Could not update the waitlist.');
    }
    $nextStmt->bind_param('i', $offeringId);
    $nextStmt->execute();
    $next = $nextStmt->get_result()->fetch_assoc();
    $nextStmt->close();
    if (!$next) {
        return false;
    }

    $newStatus = $next['enrollment_status'] === 'approved' ? 'enrolled' : 'pending';
    $update = mysqli_prepare($conn, 'UPDATE enrollment_items SET status = ? WHERE id = ? AND status = "waitlisted"');
    if (!$update) {
        error_log('Could not prepare waitlist promotion update: ' . mysqli_error($conn));
        throw new RuntimeException('Could not update the waitlist.');
    }
    $update->bind_param('si', $newStatus, $next['id']);
    if (!$update->execute() || $update->affected_rows !== 1) {
        error_log('Could not promote waitlisted enrollment item: ' . $update->error);
        $update->close();
        throw new RuntimeException('Could not update the waitlist.');
    }
    $update->close();

    app_notify($conn, (int) $next['accountID'], 'Waitlist update', 'A seat became available and your request moved forward from the waitlist.', 'history.php');
    return true;
}
