<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('system.manage');

$error = '';
$success = '';
$resetLink = '';
$resetUsername = '';
$expiresAt = '';

if (isset($_POST['issue_reset_link'])) {
    app_verify_csrf();
    $userId = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
    $requestId = isset($_POST['request_id']) ? (int) $_POST['request_id'] : 0;
    $lookup = mysqli_prepare(
        $conn,
        "SELECT ID, username FROM usertbl WHERE ID = ? AND user_type IN ('student', 'staff', 'admin') LIMIT 1"
    );
    if (!$lookup) {
        error_log('Could not prepare password reset account lookup: ' . mysqli_error($conn));
        $error = 'A reset link could not be issued. Please try again.';
    } else {
        $lookup->bind_param('i', $userId);
        if (!$lookup->execute()) {
            error_log('Could not execute password reset account lookup: ' . $lookup->error);
            $error = 'A reset link could not be issued. Please try again.';
        } else {
            $account = $lookup->get_result()->fetch_assoc();
        }
        $lookup->close();
        if ($error === '' && !$account) {
            $error = 'The selected account was not found.';
        }
    }

    if ($error === '') {
        $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
        if (!preg_match('/\A[a-z0-9.-]+(?::[0-9]{1,5})?\z/i', $host)) {
            $error = 'A reset link could not be issued from this host.';
        } else {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $expiresAt = date('Y-m-d H:i:s', time() + 3600);
            $creatorId = (int) $_SESSION['userID'];
            mysqli_begin_transaction($conn);

            $invalidate = mysqli_prepare(
                $conn,
                'UPDATE portal_password_reset_tokens SET used_at = NOW()
                 WHERE user_id = ? AND used_at IS NULL'
            );
            if (!$invalidate) {
                $error = 'A reset link could not be issued. Please try again.';
                error_log('Could not prepare prior reset token invalidation: ' . mysqli_error($conn));
            } else {
                $invalidate->bind_param('i', $userId);
                if (!$invalidate->execute()) {
                    $error = 'A reset link could not be issued. Please try again.';
                    error_log('Could not invalidate prior reset links: ' . $invalidate->error);
                }
                $invalidate->close();
            }

            if ($error === '') {
                $insert = mysqli_prepare(
                    $conn,
                    'INSERT INTO portal_password_reset_tokens (user_id, token_hash, expires_at, created_by, created_at)
                     VALUES (?, ?, ?, ?, NOW())'
                );
                if (!$insert) {
                    $error = 'A reset link could not be issued. Please try again.';
                    error_log('Could not prepare reset token insert: ' . mysqli_error($conn));
                } else {
                    $insert->bind_param('issi', $userId, $tokenHash, $expiresAt, $creatorId);
                    if (!$insert->execute()) {
                        $error = 'A reset link could not be issued. Please try again.';
                        error_log('Could not create reset token: ' . $insert->error);
                    }
                    $insert->close();
                }
            }

            if ($error === '' && $requestId > 0) {
                $handled = mysqli_prepare(
                    $conn,
                    "UPDATE portal_password_reset_requests SET status = 'handled', handled_by = ?, handled_at = NOW()
                     WHERE id = ? AND user_id = ? AND status = 'pending'"
                );
                if (!$handled) {
                    $error = 'A reset link could not be issued. Please try again.';
                    error_log('Could not prepare reset request update: ' . mysqli_error($conn));
                } else {
                    $handled->bind_param('iii', $creatorId, $requestId, $userId);
                    if (!$handled->execute() || $handled->affected_rows !== 1) {
                        $error = 'The reset request is no longer pending. Reload and try again.';
                        error_log('Could not mark reset request handled: ' . $handled->error);
                    }
                    $handled->close();
                }
            }

            if ($error === '') {
                try {
                    app_audit($conn, $creatorId, 'issue_reset_link', 'user_account', $userId, $account['username']);
                    if (!mysqli_commit($conn)) {
                        throw new RuntimeException('Could not commit reset link.');
                    }
                    $resetUsername = $account['username'];
                    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $basePath = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/');
                    $resetLink = $scheme . '://' . $host . $basePath . '/reset-password.php?token=' . rawurlencode($token);
                    $success = 'One-time reset link created. Share it with the account owner through a verified channel.';
                } catch (RuntimeException $exception) {
                    mysqli_rollback($conn);
                    error_log('Could not finish reset link creation: ' . $exception->getMessage());
                    $error = 'A reset link could not be issued. Please try again.';
                }
            } else {
                mysqli_rollback($conn);
            }
        }
    }
}

$requests = mysqli_query(
    $conn,
    "SELECT r.id, r.user_id, r.requested_at, u.username, u.fullname
     FROM portal_password_reset_requests r JOIN usertbl u ON u.ID = r.user_id
     WHERE r.status = 'pending' ORDER BY r.requested_at ASC LIMIT 100"
);
$accounts = mysqli_query(
    $conn,
    "SELECT u.ID, u.username, u.fullname, u.user_type, u.must_change_password,
            GROUP_CONCAT(r.role_name ORDER BY r.role_name SEPARATOR ', ') AS roles
     FROM usertbl u LEFT JOIN portal_user_roles r ON r.user_id = u.ID
     WHERE u.user_type IN ('student', 'staff', 'admin')
     GROUP BY u.ID, u.username, u.fullname, u.user_type, u.must_change_password
     ORDER BY u.fullname LIMIT 500"
);
if (!$requests || !$accounts) {
    error_log('Could not load account access page: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Account access information is currently unavailable.');
}

app_page_start('Account access', 'admin', 'account-access');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<?php if ($resetLink !== ''): ?>
    <section class="card">
        <h2>One-time reset link for <?php echo app_escape($resetUsername); ?></h2>
        <p>This link expires at <?php echo app_escape($expiresAt); ?> and can be used once. It is not emailed; share it through a verified channel. Do not add it to notes or screenshots.</p>
        <label>Reset link<input type="url" readonly value="<?php echo app_escape($resetLink); ?>" onclick="this.select()"></label>
    </section>
<?php endif; ?>
<section class="card">
    <h2>Pending recovery requests</h2>
    <p class="muted">The sign-in recovery form records requests without revealing whether a username exists. Verify the requester before issuing a link.</p>
    <div class="table-wrap">
        <table><thead><tr><th>Requested</th><th>Account</th><th>Action</th></tr></thead><tbody>
        <?php if ($requests->num_rows === 0): ?><tr><td colspan="3">No pending requests.</td></tr>
        <?php else: while ($request = $requests->fetch_assoc()): ?>
            <tr>
                <td><?php echo app_escape($request['requested_at']); ?></td>
                <td><?php echo app_escape($request['fullname'] . ' · ' . $request['username']); ?></td>
                <td><form method="post" class="filter-form">
                    <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                    <input type="hidden" name="user_id" value="<?php echo (int) $request['user_id']; ?>">
                    <input type="hidden" name="request_id" value="<?php echo (int) $request['id']; ?>">
                    <button class="secondary-button" type="submit" name="issue_reset_link" value="1">Verify &amp; issue link</button>
                </form></td>
            </tr>
        <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<section class="card">
    <h2>Issue a one-time reset link</h2>
    <p class="muted">Use this only after verifying the account owner. A new link invalidates all earlier links for that account.</p>
    <div class="table-wrap">
        <table><thead><tr><th>Name</th><th>Username</th><th>Account type</th><th>Password status</th><th>Action</th></tr></thead><tbody>
        <?php if ($accounts->num_rows === 0): ?><tr><td colspan="5">No accounts available.</td></tr>
        <?php else: while ($account = $accounts->fetch_assoc()): ?>
            <tr>
                <td><?php echo app_escape($account['fullname']); ?></td>
                <td><?php echo app_escape($account['username']); ?></td>
                <td><?php echo app_escape($account['user_type'] === 'staff' ? ($account['roles'] ? $account['roles'] : 'staff') : $account['user_type']); ?></td>
                <td><?php echo (int) $account['must_change_password'] === 1 ? 'Change required' : 'No change required'; ?></td>
                <td><form method="post" class="filter-form">
                    <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                    <input type="hidden" name="user_id" value="<?php echo (int) $account['ID']; ?>">
                    <button class="secondary-button" type="submit" name="issue_reset_link" value="1">Generate link</button>
                </form></td>
            </tr>
        <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<?php app_page_end(); ?>
