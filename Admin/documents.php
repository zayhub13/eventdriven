<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('documents.review');
$error = '';
$success = '';

if (isset($_POST['save_requirement'])) {
    app_verify_csrf();
    $documentType = trim(isset($_POST['document_type']) ? (string) $_POST['document_type'] : '');
    $courseCode = strtolower(trim(isset($_POST['course_code']) ? (string) $_POST['course_code'] : ''));
    if ($documentType === '' || strlen($documentType) > 100 || strlen($courseCode) > 100) {
        $error = 'Enter a document name and a valid optional course code.';
    } else {
        $insert = mysqli_prepare(
            $conn,
            'INSERT INTO portal_document_requirements (document_type, course_code, active, created_by, created_at)
             VALUES (?, ?, 1, ?, NOW())'
        );
        if (!$insert) {
            error_log('Could not prepare document requirement insert: ' . mysqli_error($conn));
            $error = 'The document requirement could not be saved.';
        } else {
            $actorId = (int) $_SESSION['userID'];
            $insert->bind_param('ssi', $documentType, $courseCode, $actorId);
            if (!$insert->execute()) {
                if (mysqli_errno($conn) === 1062) {
                    $error = 'That document requirement already exists for this scope.';
                } else {
                    error_log('Could not save document requirement: ' . $insert->error);
                    $error = 'The document requirement could not be saved.';
                }
            } else {
                $requirementId = (int) $insert->insert_id;
                app_audit($conn, $actorId, 'create', 'document_requirement', $requirementId, $documentType);
                $success = 'Document requirement saved.';
            }
            $insert->close();
        }
    }
}

if (isset($_POST['toggle_requirement'])) {
    app_verify_csrf();
    $requirementId = isset($_POST['requirement_id']) ? (int) $_POST['requirement_id'] : 0;
    $active = isset($_POST['active']) && $_POST['active'] === '1' ? 1 : 0;
    if ($requirementId < 1) {
        $error = 'Choose a valid document requirement.';
    } else {
        $toggle = mysqli_prepare($conn, 'UPDATE portal_document_requirements SET active = ? WHERE id = ?');
        if (!$toggle) {
            error_log('Could not prepare document requirement update: ' . mysqli_error($conn));
            $error = 'The document requirement could not be updated.';
        } else {
            $toggle->bind_param('ii', $active, $requirementId);
            if (!$toggle->execute() || $toggle->affected_rows > 1) {
                error_log('Could not update document requirement: ' . $toggle->error);
                $error = 'The document requirement could not be updated.';
            } else {
                app_audit($conn, (int) $_SESSION['userID'], 'update', 'document_requirement', $requirementId, $active ? 'active' : 'inactive');
                $success = 'Document requirement updated.';
            }
            $toggle->close();
        }
    }
}

if (isset($_POST['review_document'])) {
    app_verify_csrf();
    $documentId = isset($_POST['document_id']) ? (int) $_POST['document_id'] : 0;
    $decision = isset($_POST['decision']) ? $_POST['decision'] : '';
    $note = trim(isset($_POST['review_note']) ? $_POST['review_note'] : '');
    if ($documentId < 1 || !in_array($decision, array('accepted', 'rejected'), true)) {
        $error = 'Choose a valid document review decision.';
    } else {
        $lookup = mysqli_prepare(
            $conn,
            'SELECT d.student_id, s.accountID FROM portal_documents d JOIN studenttbl s ON s.ID = d.student_id WHERE d.id = ? LIMIT 1'
        );
        if (!$lookup) {
            error_log('Could not prepare document review lookup: ' . mysqli_error($conn));
            $error = 'The document could not be reviewed.';
        } else {
            $lookup->bind_param('i', $documentId);
            $lookup->execute();
            $record = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            if (!$record) {
                $error = 'Document not found.';
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    'UPDATE portal_documents SET status = ?, review_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?'
                );
                if (!$stmt) {
                    error_log('Could not prepare document review update: ' . mysqli_error($conn));
                    $error = 'The document could not be reviewed.';
                } else {
                    $reviewerId = (int) $_SESSION['userID'];
                    $stmt->bind_param('ssii', $decision, $note, $reviewerId, $documentId);
                    if (!$stmt->execute()) {
                        error_log('Could not save document review: ' . $stmt->error);
                        $error = 'The document review could not be saved.';
                    } else {
                        app_notify($conn, (int) $record['accountID'], 'Document review update', 'Your ' . $decision . ' document review is complete.' . ($note !== '' ? ' ' . $note : ''), 'documents.php');
                        app_audit($conn, (int) $_SESSION['userID'], 'review', 'student_document', $documentId, $decision);
                        $success = 'Document review saved.';
                    }
                    $stmt->close();
                }
            }
        }
    }
}

$requirements = mysqli_query(
    $conn,
    'SELECT id, document_type, course_code, active FROM portal_document_requirements ORDER BY active DESC, course_code, document_type'
);
$documents = mysqli_query(
    $conn,
    'SELECT d.id, d.student_id, d.document_type, d.original_name, d.storage_name, d.mime_type, d.status, d.review_note, d.uploaded_at,
            s.accountID, s.studnum, s.fname, s.minitial, s.lname
     FROM portal_documents d JOIN studenttbl s ON s.ID = d.student_id
     ORDER BY CASE WHEN d.status = "submitted" THEN 0 ELSE 1 END, d.uploaded_at DESC'
);
if (!$documents || !$requirements) {
    error_log('Could not load document review data: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Student documents are currently unavailable.');
}

app_page_start('Document review', 'admin', 'documents');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<section class="card">
    <h2>Required document checklist</h2>
    <p class="muted">Requirements apply to all students when course is blank, or only to the specified course. Students see missing, submitted, and accepted status in their portal.</p>
    <form method="post" class="portal-form">
        <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
        <div class="form-grid">
            <label>Document name<input name="document_type" required maxlength="100" placeholder="Transcript of records"></label>
            <label>Course code (optional)<input name="course_code" maxlength="100" placeholder="bsit"></label>
        </div>
        <div class="action-row"><button type="submit" name="save_requirement" value="1">Add requirement</button></div>
    </form>
    <div class="table-wrap">
        <table><thead><tr><th>Document</th><th>Applies to</th><th>Status</th><th>Action</th></tr></thead><tbody>
        <?php if ($requirements->num_rows === 0): ?><tr><td colspan="4">No required documents configured.</td></tr>
        <?php else: while ($requirement = $requirements->fetch_assoc()): ?>
            <tr>
                <td><?php echo app_escape($requirement['document_type']); ?></td>
                <td><?php echo $requirement['course_code'] === '' ? 'All courses' : app_escape(strtoupper($requirement['course_code'])); ?></td>
                <td><?php echo (int) $requirement['active'] === 1 ? 'Active' : 'Inactive'; ?></td>
                <td><form method="post" class="filter-form">
                    <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                    <input type="hidden" name="requirement_id" value="<?php echo (int) $requirement['id']; ?>">
                    <input type="hidden" name="active" value="<?php echo (int) $requirement['active'] === 1 ? '0' : '1'; ?>">
                    <button class="secondary-button" type="submit" name="toggle_requirement" value="1"><?php echo (int) $requirement['active'] === 1 ? 'Deactivate' : 'Activate'; ?></button>
                </form></td>
            </tr>
        <?php endwhile; endif; ?>
        </tbody></table>
    </div>
</section>
<section class="card">
    <h2>Student documents</h2>
    <p class="muted">Files are stored outside the public web directory and only downloadable by an administrator.</p>
    <div class="table-wrap">
        <table><thead><tr><th>Student</th><th>Document</th><th>Submitted</th><th>Status</th><th>Review action</th></tr></thead>
            <tbody>
            <?php if ($documents->num_rows === 0): ?><tr><td colspan="5">No documents submitted.</td></tr>
            <?php else: while ($document = mysqli_fetch_assoc($documents)): ?>
                <tr>
                    <td><?php echo app_escape(trim($document['fname'] . ' ' . $document['minitial'] . ' ' . $document['lname'])); ?><br><span class="muted"><?php echo app_escape($document['studnum']); ?></span></td>
                    <td><?php echo app_escape($document['document_type']); ?><br><a href="document-download.php?id=<?php echo (int) $document['id']; ?>"><?php echo app_escape($document['original_name']); ?></a></td>
                    <td><?php echo app_escape($document['uploaded_at']); ?></td>
                    <td><span class="status-badge is-<?php echo app_escape($document['status']); ?>"><?php echo app_escape($document['status']); ?></span></td>
                    <td>
                        <form method="post" class="review-form">
                            <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
                            <input type="hidden" name="document_id" value="<?php echo (int) $document['id']; ?>">
                            <label class="sr-only" for="doc-note-<?php echo (int) $document['id']; ?>">Review note</label>
                            <textarea id="doc-note-<?php echo (int) $document['id']; ?>" name="review_note" rows="2" placeholder="Optional note"><?php echo app_escape($document['review_note']); ?></textarea>
                            <div class="action-row"><button class="small-button" type="submit" name="decision" value="accepted">Accept</button><button class="danger-button" type="submit" name="decision" value="rejected">Request replacement</button></div>
                            <input type="hidden" name="review_document" value="1">
                        </form>
                    </td>
                </tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php app_page_end(); ?>
