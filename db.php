<?php
$host = "localhost";
$user = "root";
$pass = "";
$dbname = getenv('FLOWBORN_DB') ?: 'flowborn_dev';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($host, $user, $pass, $dbname);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    error_log('Flowborn database connection failed: ' . $e->getMessage());
    http_response_code(503);
    die('The shop is temporarily unavailable. Please try again shortly.');
}
?>