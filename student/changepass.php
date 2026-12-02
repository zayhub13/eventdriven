<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');
$error = '';
$success = '';
$accountId = (int) $_SESSION['userID'];

if (isset($_POST['change_password'])) {
    app_verify_csrf();
    $currentPassword = isset($_POST['current_password']) ? (string) $_POST['current_password'] : '';
    $newPassword = isset($_POST['new_password']) ? (string) $_POST['new_password'] : '';
    $confirmPassword = isset($_POST['confirm_password']) ? (string) $_POST['confirm_password'] : '';

    $stmt = mysqli_prepare($conn, 'SELECT password FROM usertbl WHERE ID = ? LIMIT 1');
    if (!$stmt) {
        error_log('Could not prepare password verification query: ' . mysqli_error($conn));
        $error = 'Password update is currently unavailable.';
    } else {
        $stmt->bind_param('i', $accountId);
        $stmt->execute();
        $account = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $currentIsValid = $account && (
            password_verify($currentPassword, (string) $account['password']) ||
            hash_equals((string) $account['password'], $currentPassword)
        );

        if (!$currentIsValid) {
            $error = 'Your current password is incorrect.';
        } elseif (strlen($newPassword) < 12) {
            $error = 'Choose a new password with at least 12 characters.';
        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $error = 'The new password and confirmation do not match.';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $update = mysqli_prepare($conn, 'UPDATE usertbl SET password = ?, must_change_password = 0 WHERE ID = ?');
            if (!$update) {
                error_log('Could not prepare password update: ' . mysqli_error($conn));
                $error = 'Password update is currently unavailable.';
            } else {
                $update->bind_param('si', $newHash, $accountId);
                if (!$update->execute()) {
                    error_log('Could not save new password: ' . $update->error);
                    $error = 'Your password could not be updated. Please try again.';
                } else {
                    $_SESSION['must_change_password'] = false;
                    $success = 'Your password has been updated.';
                }
                $update->close();
            }
        }
    }
}

app_page_start('Change password', 'student', 'profile');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card narrow-card">
    <h2>Update your password</h2>
    <?php if (!empty($_SESSION['must_change_password'])): ?><p class="notice-success" role="status">Set a personal password before continuing.</p><?php endif; ?>
    <p>Use at least 12 characters. A longer unique passphrase is easier to remember and safer to reuse nowhere else.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
        <label>New password<input type="password" name="new_password" required minlength="12" autocomplete="new-password"></label>
        <label>Confirm new password<input type="password" name="confirm_password" required minlength="12" autocomplete="new-password"></label>
        <div class="action-row"><button type="submit" name="change_password" value="1">Update password</button><a class="secondary-button" href="studentprofile.php">Cancel</a></div>
    </form>
</section>
<?php app_page_end(); ?>
