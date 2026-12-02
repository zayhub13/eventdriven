<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('system.manage');

$error = '';
$success = '';
$username = '';
$fullName = '';

if (isset($_POST['create_staff']) || isset($_POST['update_role'])) {
    app_verify_csrf();
    $role = isset($_POST['role_name']) ? $_POST['role_name'] : '';
    if (!in_array($role, array('registrar', 'advisor'), true)) {
        $error = 'Choose a valid staff role.';
    } elseif (isset($_POST['create_staff'])) {
        $username = trim(isset($_POST['username']) ? $_POST['username'] : '');
        $fullName = trim(isset($_POST['fullname']) ? $_POST['fullname'] : '');
        $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
        $confirmPassword = isset($_POST['confirm_password']) ? (string) $_POST['confirm_password'] : '';
        if (strlen($username) < 3 || strlen($username) > 100 || $fullName === '' ||
            strlen($password) < 12 || !hash_equals($password, $confirmPassword)) {
            $error = 'Enter a username and name, and choose a matching password of at least 12 characters.';
        } else {
            $duplicate = mysqli_prepare($conn, 'SELECT ID FROM usertbl WHERE username = ? LIMIT 1');
            if (!$duplicate) {
                error_log('Could not prepare staff username check: ' . mysqli_error($conn));
                $error = 'Staff account could not be created.';
            } else {
                $duplicate->bind_param('s', $username);
                $duplicate->execute();
                $exists = $duplicate->get_result()->num_rows > 0;
                $duplicate->close();
                if ($exists) {
                    $error = 'That username is already in use.';
                }
            }
            if ($error === '') {
                mysqli_begin_transaction($conn);
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $insert = mysqli_prepare($conn, "INSERT INTO usertbl (username, password, fullname, user_type, must_change_password) VALUES (?, ?, ?, 'staff', 1)");
                if (!$insert) {
                    error_log('Could not prepare staff account insert: ' . mysqli_error($conn));
                    $error = 'Staff account could not be created.';
                } else {
                    $insert->bind_param('sss', $username, $passwordHash, $fullName);
                    if (!$insert->execute()) {
                        error_log('Could not create staff account: ' . $insert->error);
                        $error = 'Staff account could not be created. Check that the username is unique.';
                    } else {
                        $staffId = (int) mysqli_insert_id($conn);
                    }
                    $insert->close();
                }
                if ($error === '') {
                    $roleInsert = mysqli_prepare($conn, 'INSERT INTO portal_user_roles (user_id, role_name) VALUES (?, ?)');
                    if (!$roleInsert) {
                        error_log('Could not prepare staff role insert: ' . mysqli_error($conn));
                        $error = 'The staff account role could not be saved.';
                    } else {
                        $roleInsert->bind_param('is', $staffId, $role);
                        if (!$roleInsert->execute()) {
                            error_log('Could not save staff role: ' . $roleInsert->error);
                            $error = 'The staff account role could not be saved.';
                        }
                        $roleInsert->close();
                    }
                }
                if ($error === '') {
                    try {
                        app_audit($conn, (int) $_SESSION['userID'], 'create', 'staff_account', $staffId, $role);
                        if (!mysqli_commit($conn)) {
                            throw new RuntimeException('Could not commit staff account.');
                        }
                        $success = 'Staff account created with the selected role.';
                        $username = '';
                        $fullName = '';
                    } catch (RuntimeException $exception) {
                        mysqli_rollback($conn);
                        error_log('Could not finish staff account creation: ' . $exception->getMessage());
                        $error = 'Staff account could not be created.';
                    }
                } else {
                    mysqli_rollback($conn);
                }
            }
        }
    } else {
        $staffId = isset($_POST['staff_id']) ? (int) $_POST['staff_id'] : 0;
        $verify = mysqli_prepare($conn, "SELECT ID FROM usertbl WHERE ID = ? AND user_type = 'staff' LIMIT 1");
        if (!$verify) {
            error_log('Could not prepare staff role validation: ' . mysqli_error($conn));
            $error = 'Staff role could not be updated.';
        } else {
            $verify->bind_param('i', $staffId);
            $verify->execute();
            $staffExists = $verify->get_result()->num_rows === 1;
            $verify->close();
            if (!$staffExists) {
                $error = 'Staff account not found.';
            } else {
                mysqli_begin_transaction($conn);
                $remove = mysqli_prepare($conn, 'DELETE FROM portal_user_roles WHERE user_id = ?');
                $add = mysqli_prepare($conn, 'INSERT INTO portal_user_roles (user_id, role_name) VALUES (?, ?)');
                if (!$remove || !$add) {
                    error_log('Could not prepare staff role update: ' . mysqli_error($conn));
                    $error = 'Staff role could not be updated.';
                } else {
                    $remove->bind_param('i', $staffId);
                    if (!$remove->execute()) {
                        $error = 'Staff role could not be updated.';
                        error_log('Could not remove existing staff role: ' . $remove->error);
                    }
                    $add->bind_param('is', $staffId, $role);
                    if ($error === '' && !$add->execute()) {
                        $error = 'Staff role could not be updated.';
                        error_log('Could not assign new staff role: ' . $add->error);
                    }
                    $remove->close();
                    $add->close();
                }
                if ($error === '') {
                    try {
                        app_audit($conn, (int) $_SESSION['userID'], 'change_role', 'staff_account', $staffId, $role);
                        if (!mysqli_commit($conn)) {
                            throw new RuntimeException('Could not commit staff role change.');
                        }
                        $success = 'Staff role updated.';
                    } catch (RuntimeException $exception) {
                        mysqli_rollback($conn);
                        error_log('Could not finish staff role update: ' . $exception->getMessage());
                        $error = 'Staff role could not be updated.';
                    }
                } else {
                    mysqli_rollback($conn);
                }
            }
        }
    }
}

$staffList = mysqli_query(
    $conn,
    "SELECT u.ID, u.username, u.fullname, r.role_name
     FROM usertbl u LEFT JOIN portal_user_roles r ON r.user_id = u.ID
     WHERE u.user_type = 'staff' ORDER BY u.fullname"
);
if (!$staffList) {
    error_log('Could not load staff directory: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Staff accounts are currently unavailable.');
}

app_page_start('Staff accounts & roles', 'admin', 'staff');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Create a staff account</h2>
    <p>Registrar accounts manage academic setup and student records. Adviser accounts can review enrollments and view reports.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <div class="form-grid">
            <label>Full name<input name="fullname" required maxlength="200" value="<?php echo app_escape($fullName); ?>"></label>
            <label>Username<input name="username" required minlength="3" maxlength="100" value="<?php echo app_escape($username); ?>"></label>
            <label>Password<input type="password" name="password" required minlength="12" autocomplete="new-password"></label>
            <label>Confirm password<input type="password" name="confirm_password" required minlength="12" autocomplete="new-password"></label>
            <label>Role<select name="role_name"><option value="registrar">Registrar</option><option value="advisor">Adviser</option></select></label>
        </div>
        <div class="action-row"><button type="submit" name="create_staff" value="1">Create staff account</button></div>
    </form>
</section>
<section class="card">
    <h2>Manage roles</h2>
    <div class="table-wrap">
        <table><thead><tr><th>Staff member</th><th>Username</th><th>Assigned role</th><th>Update</th></tr></thead><tbody>
            <?php if ($staffList->num_rows === 0): ?><tr><td colspan="4">No staff accounts configured.</td></tr>
            <?php else: while ($staff = mysqli_fetch_assoc($staffList)): ?>
                <tr><td><?php echo app_escape($staff['fullname']); ?></td><td><?php echo app_escape($staff['username']); ?></td><td><?php echo app_escape($staff['role_name'] ? $staff['role_name'] : 'No role'); ?></td>
                    <td><form method="post" class="filter-form">
                        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                        <input type="hidden" name="staff_id" value="<?php echo (int) $staff['ID']; ?>">
                        <select name="role_name"><option value="registrar" <?php echo $staff['role_name'] === 'registrar' ? 'selected' : ''; ?>>Registrar</option><option value="advisor" <?php echo $staff['role_name'] === 'advisor' ? 'selected' : ''; ?>>Adviser</option></select>
                        <button class="secondary-button" type="submit" name="update_role" value="1">Save role</button>
                    </form></td></tr>
            <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
