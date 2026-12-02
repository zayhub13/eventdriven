<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');
$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$records = false;
if ($profile) {
    $records = mysqli_prepare(
        $conn,
        'SELECT e.id, e.status, e.total_fee, e.total_units, e.submitted_at, t.school_year, t.semester,
                COALESCE(SUM(CASE WHEN p.voided_at IS NULL THEN p.amount ELSE 0 END), 0) AS paid_total
         FROM enrollment_records e
         JOIN academic_terms t ON t.id = e.term_id
         LEFT JOIN portal_payments p ON p.enrollment_id = e.id
         WHERE e.student_id = ?
         GROUP BY e.id, e.status, e.total_fee, e.total_units, e.submitted_at, t.school_year, t.semester
         ORDER BY e.submitted_at DESC'
    );
    if (!$records) {
        error_log('Could not prepare student fee summary: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Fee information is currently unavailable.');
    }
    $studentId = (int) $profile['ID'];
    $records->bind_param('i', $studentId);
    if (!$records->execute()) {
        error_log('Could not load student fee summary: ' . $records->error);
        http_response_code(500);
        exit('Fee information is currently unavailable.');
    }
    $recordRows = $records->get_result();
}

app_page_start('Fees & payments', 'student', 'fees');
?>
<?php if (!$profile): ?>
    <p class="form-error" role="alert">Your profile is not linked to this account. Contact the registrar.</p>
<?php elseif ($recordRows->num_rows === 0): ?>
    <section class="card empty-state"><h2>No fee statement yet</h2><p>Your fee estimate will appear after you submit an enrollment request.</p><a class="button" href="enroll.php">View available subjects</a></section>
<?php else: ?>
    <p class="muted">Amounts are estimates until your enrollment is approved. Manual payments are recorded by the registrar; no online payment is processed here.</p>
    <?php while ($record = $recordRows->fetch_assoc()): ?>
        <?php
        $paidTotal = (float) $record['paid_total'];
        $totalFee = (float) $record['total_fee'];
        $balance = max(0, round($totalFee - $paidTotal, 2));
        $paymentRows = mysqli_prepare(
            $conn,
            'SELECT reference_code, amount, payment_method, external_reference, paid_at
             FROM portal_payments WHERE enrollment_id = ? AND voided_at IS NULL ORDER BY paid_at DESC'
        );
        if (!$paymentRows) {
            error_log('Could not prepare student payment history: ' . mysqli_error($conn));
            http_response_code(500);
            exit('Payment history is currently unavailable.');
        }
        $paymentRows->bind_param('i', $record['id']);
        if (!$paymentRows->execute()) {
            error_log('Could not load student payment history: ' . $paymentRows->error);
            http_response_code(500);
            exit('Payment history is currently unavailable.');
        }
        $paymentResults = $paymentRows->get_result();
        ?>
        <section class="card">
            <div class="section-heading">
                <div><h2><?php echo app_escape($record['school_year'] . ' · ' . $record['semester']); ?></h2><p class="muted"><?php echo app_escape($record['total_units']); ?> units · submitted <?php echo app_escape($record['submitted_at']); ?></p></div>
                <span class="status-badge is-<?php echo app_escape($record['status']); ?>"><?php echo app_escape(str_replace('_', ' ', $record['status'])); ?></span>
            </div>
            <div class="stat-grid">
                <div class="stat-card"><strong><?php echo number_format($totalFee, 2); ?></strong><span>Estimated total</span></div>
                <div class="stat-card"><strong><?php echo number_format($paidTotal, 2); ?></strong><span>Payments recorded</span></div>
                <div class="stat-card"><strong><?php echo number_format($balance, 2); ?></strong><span>Remaining balance</span></div>
            </div>
            <?php if ($record['status'] !== 'approved'): ?><p class="muted">Payment recording becomes available after approval.</p><?php endif; ?>
            <?php if ($paymentResults->num_rows > 0): ?>
                <h3>Receipts</h3>
                <div class="table-wrap"><table><thead><tr><th>Receipt</th><th>Amount</th><th>Method</th><th>Paid at</th></tr></thead><tbody>
                    <?php while ($payment = $paymentResults->fetch_assoc()): ?>
                        <tr><td><?php echo app_escape($payment['reference_code']); ?><?php if ($payment['external_reference'] !== ''): ?><br><span class="muted"><?php echo app_escape($payment['external_reference']); ?></span><?php endif; ?></td>
                            <td><?php echo number_format((float) $payment['amount'], 2); ?></td><td><?php echo app_escape(str_replace('_', ' ', $payment['payment_method'])); ?></td><td><?php echo app_escape($payment['paid_at']); ?></td></tr>
                    <?php endwhile; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <?php $paymentRows->close(); ?>
    <?php endwhile; ?>
<?php endif; ?>
<?php
if ($records instanceof mysqli_stmt) {
    $records->close();
}
app_page_end();
?>
