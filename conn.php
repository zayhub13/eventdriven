<?php

$host = getenv('ONLINE_ENROLL_DB_HOST') ?: '127.0.0.1';
$db = getenv('ONLINE_ENROLL_DB_NAME') ?: 'online_enroll';
$user = getenv('ONLINE_ENROLL_DB_USER') ?: 'root';
$pass = getenv('ONLINE_ENROLL_DB_PASSWORD');
$pass = $pass === false ? '' : $pass;

mysqli_report(MYSQLI_REPORT_OFF);
$conn = mysqli_connect($host, $user, $pass, $db);

if (!$conn) {
    error_log('Online enrollment database connection failed: ' . mysqli_connect_error());
    http_response_code(500);
    exit('Database connection unavailable. Check the Online Enrollment database settings.');
}

if (!mysqli_set_charset($conn, 'utf8mb4')) {
    error_log('Online enrollment database character set setup failed: ' . mysqli_error($conn));
    http_response_code(500);
    exit('Database connection setup failed. Check the server logs.');
}
