<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');
$userId = (int) $_SESSION['userID'];
$error = '';

if (isset($_POST['mark_read'])) {
    app_verify_csrf();
    $notificationId = isset($_POST['notification_id']) ? (int) $_POST['notification_id'] : 0;
    $stmt = mysqli_prepare($conn, 'UPDATE portal_notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
    if (!$stmt) {
        error_log('Could not prepare notification update: ' . mysqli_error($conn));
        $error = 'The notification could not be updated.';
    } else {
        $stmt->bind_param('ii', $notificationId, $userId);
        if (!$stmt->execute()) {
            error_log('Could not update notification: ' . $stmt->error);
            $error = 'The notification could not be updated.';
        }
        $stmt->close();
    }
}

$notifications = mysqli_prepare(
    $conn,
    'SELECT id, title, message, link, is_read, created_at FROM portal_notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100'
);
if (!$notifications) {
    error_log('Could not prepare notifications query: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Notifications are currently unavailable.');
}
$notifications->bind_param('i', $userId);
$notifications->execute();
$rows = $notifications->get_result();

app_page_start('Notifications', 'student', 'notifications');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($rows->num_rows === 0): ?>
    <section class="card empty-state"><h2>You’re all caught up</h2><p>Important enrollment updates will appear here.</p></section>
<?php else: ?>
    <div class="notification-list">
        <?php while ($notification = $rows->fetch_assoc()): ?>
            <article class="card notification-card <?php echo (int) $notification['is_read'] === 0 ? 'is-unread' : ''; ?>">
                <div class="section-heading"><h2><?php echo app_escape($notification['title']); ?><small class="muted"><?php echo app_escape($notification['created_at']); ?></small></h2>
                    <?php if ((int) $notification['is_read'] === 0): ?><span class="status-badge is-pending">New</span><?php endif; ?>
                </div>
                <p><?php echo app_escape($notification['message']); ?></p>
                <?php if ($notification['link'] !== ''): ?><a class="text-action" href="<?php echo app_escape($notification['link']); ?>">Open related page</a><?php endif; ?>
                <?php if ((int) $notification['is_read'] === 0): ?>
                    <form method="post" class="inline-form">
                        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                        <input type="hidden" name="notification_id" value="<?php echo (int) $notification['id']; ?>">
                        <button class="secondary-button" type="submit" name="mark_read" value="1">Mark as read</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endwhile; ?>
    </div>
<?php endif; ?>
<?php app_page_end(); ?>
