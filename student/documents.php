<?php
require_once __DIR__ . '/../includes/app.php';
app_require_role('student');
$profile = app_student_profile($conn, (int) $_SESSION['userID']);
$error = '';
$success = '';
$allowedMimeTypes = array(
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
);

if (isset($_POST['upload_document']) && $profile) {
    app_verify_csrf();
    $documentType = trim(isset($_POST['document_type']) ? $_POST['document_type'] : '');
    $upload = isset($_FILES['document_file']) ? $_FILES['document_file'] : null;
    if ($documentType === '' || strlen($documentType) > 100 || !$upload || $upload['error'] !== UPLOAD_ERR_OK) {
        $error = 'Choose a document type and select a file to upload.';
    } elseif (!is_uploaded_file($upload['tmp_name']) || $upload['size'] < 1 || $upload['size'] > 5 * 1024 * 1024) {
        $error = 'Files must be no larger than 5 MB.';
    } else {
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file($upload['tmp_name']);
        if (!isset($allowedMimeTypes[$mimeType])) {
            $error = 'Upload a PDF, JPG, or PNG file.';
        } else {
            $storageName = bin2hex(random_bytes(16)) . '.' . $allowedMimeTypes[$mimeType];
            $storageDirectory = app_private_storage_directory();
            if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0750, true) && !is_dir($storageDirectory)) {
                error_log('Could not create private student document directory.');
                $error = 'Document storage is currently unavailable.';
            } elseif (!move_uploaded_file($upload['tmp_name'], $storageDirectory . DIRECTORY_SEPARATOR . $storageName)) {
                error_log('Could not move uploaded student document into private storage.');
                $error = 'The document could not be saved. Please try again.';
            } else {
                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO portal_documents (student_id, document_type, original_name, storage_name, mime_type, status, uploaded_at) VALUES (?, ?, ?, ?, ?, 'submitted', NOW())"
                );
                if (!$stmt) {
                    error_log('Could not prepare document record insert: ' . mysqli_error($conn));
                    $error = 'The document could not be saved. Please try again.';
                } else {
                    $studentId = (int) $profile['ID'];
                    $originalName = basename((string) $upload['name']);
                    $stmt->bind_param('issss', $studentId, $documentType, $originalName, $storageName, $mimeType);
                    if (!$stmt->execute()) {
                        error_log('Could not save uploaded document record: ' . $stmt->error);
                        $error = 'The document could not be saved. Please try again.';
                    } else {
                        $documentId = (int) mysqli_insert_id($conn);
                        app_audit($conn, (int) $_SESSION['userID'], 'upload', 'student_document', $documentId, $documentType);
                        $success = 'Document uploaded and sent for review.';
                    }
                    $stmt->close();
                }
                if ($error !== '') {
                    $storedPath = $storageDirectory . DIRECTORY_SEPARATOR . $storageName;
                    if (is_file($storedPath) && !unlink($storedPath)) {
                        error_log('Could not remove unreferenced private upload: ' . $storedPath);
                    }
                }
            }
        }
    }
}

$documents = false;
$documentRecords = array();
$documentStatusByType = array();
$requiredDocuments = false;
if ($profile) {
    $documents = mysqli_prepare(
        $conn,
        'SELECT id, document_type, original_name, status, review_note, uploaded_at FROM portal_documents WHERE student_id = ? ORDER BY uploaded_at DESC'
    );
    if (!$documents) {
        error_log('Could not prepare student document list: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Your documents are currently unavailable.');
    }
    $studentId = (int) $profile['ID'];
    $documents->bind_param('i', $studentId);
    if (!$documents->execute()) {
        error_log('Could not load student document list: ' . $documents->error);
        http_response_code(500);
        exit('Your documents are currently unavailable.');
    }
    $documentRows = $documents->get_result();
    while ($document = $documentRows->fetch_assoc()) {
        $documentRecords[] = $document;
        $documentKey = strtolower(trim($document['document_type']));
        if (!isset($documentStatusByType[$documentKey])) {
            $documentStatusByType[$documentKey] = $document;
        }
    }
    $requiredDocuments = mysqli_prepare(
        $conn,
        "SELECT id, document_type FROM portal_document_requirements
         WHERE active = 1 AND (course_code = '' OR LOWER(course_code) = LOWER(?))
         ORDER BY document_type"
    );
    if (!$requiredDocuments) {
        error_log('Could not prepare student document checklist: ' . mysqli_error($conn));
        http_response_code(500);
        exit('Your document checklist is currently unavailable.');
    }
    $courseCode = (string) $profile['course'];
    $requiredDocuments->bind_param('s', $courseCode);
    if (!$requiredDocuments->execute()) {
        error_log('Could not load student document checklist: ' . $requiredDocuments->error);
        http_response_code(500);
        exit('Your document checklist is currently unavailable.');
    }
    $requiredRows = $requiredDocuments->get_result();
    $requiredDocumentList = array();
    while ($requirement = $requiredRows->fetch_assoc()) {
        $requiredDocumentList[] = $requirement;
    }
}

app_page_start('Enrollment documents', 'student', 'documents');
?>
<?php if ($error !== ''): ?><p class="form-error" role="alert"><?php echo app_escape($error); ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="notice-success" role="status"><?php echo app_escape($success); ?></p><?php endif; ?>
<?php if (!$profile): ?>
    <p class="form-error" role="alert">Your profile is not linked to this account. Contact the registrar.</p>
<?php else: ?>
    <section class="card">
        <h2>Required document checklist</h2>
        <?php if (!$requiredDocumentList): ?>
            <p class="muted">The registrar has not configured required documents for your course yet.</p>
        <?php else: ?>
            <div class="table-wrap"><table><thead><tr><th>Required document</th><th>Status</th><th>Latest review note</th></tr></thead><tbody>
                <?php foreach ($requiredDocumentList as $requirement): ?>
                    <?php
                    $requirementKey = strtolower(trim($requirement['document_type']));
                    $submittedDocument = isset($documentStatusByType[$requirementKey]) ? $documentStatusByType[$requirementKey] : null;
                    $requirementStatus = !$submittedDocument
                        ? 'missing'
                        : ($submittedDocument['status'] === 'accepted' ? 'accepted' : ($submittedDocument['status'] === 'submitted' ? 'in review' : 'replacement needed'));
                    ?>
                    <tr><td><?php echo app_escape($requirement['document_type']); ?></td>
                        <td><span class="status-badge is-<?php echo $requirementStatus === 'accepted' ? 'approved' : ($requirementStatus === 'missing' ? 'pending' : 'changes_requested'); ?>"><?php echo app_escape($requirementStatus); ?></span></td>
                        <td><?php echo $submittedDocument ? app_escape($submittedDocument['review_note']) : 'Upload this document to complete your checklist.'; ?></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <section class="card">
        <h2>Submit a document</h2>
        <p>Accepted formats: PDF, JPG, or PNG. Maximum file size: 5 MB. Avoid uploading documents that were not requested by the school.</p>
        <form method="post" enctype="multipart/form-data" class="portal-form">
            <input type="hidden" name="csrf_token" value="<?php echo app_escape(app_csrf_token()); ?>">
            <div class="form-grid">
                <label>Document type<input name="document_type" required maxlength="100" placeholder="e.g. Transcript of records"></label>
                <label>Choose file<input type="file" name="document_file" required accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></label>
            </div>
            <div class="action-row"><button type="submit" name="upload_document" value="1">Upload for review</button></div>
        </form>
    </section>
    <section class="card">
        <h2>Submitted documents</h2>
        <div class="table-wrap">
            <table><thead><tr><th>Type</th><th>File</th><th>Submitted</th><th>Status</th><th>Review note</th></tr></thead>
                <tbody>
                    <?php if (!$documentRecords): ?><tr><td colspan="5">No documents submitted yet.</td></tr>
                    <?php else: foreach ($documentRecords as $document): ?>
                    <tr><td><?php echo app_escape($document['document_type']); ?></td><td><?php echo app_escape($document['original_name']); ?></td><td><?php echo app_escape($document['uploaded_at']); ?></td>
                        <td><span class="status-badge is-<?php echo app_escape($document['status']); ?>"><?php echo app_escape($document['status']); ?></span></td><td><?php echo app_escape($document['review_note']); ?></td></tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>
<?php
if ($documents instanceof mysqli_stmt) {
    $documents->close();
}
if ($requiredDocuments instanceof mysqli_stmt) {
    $requiredDocuments->close();
}
?>
<?php app_page_end(); ?>
