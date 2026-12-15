<?php
$host = "localhost";
$user = "root";
$pass = "";
$dbname = "nicoledb";

// Development/testing only: FLOWBORN_DB points the app at another local database
// (for example a test copy). Not set in normal use.
if (PHP_SAPI !== 'cli' && getenv('FLOWBORN_DB')) {
    $dbname = getenv('FLOWBORN_DB');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($host, $user, $pass, $dbname);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    // Details go to the server log, never to the visitor.
    error_log('Flowborn database connection failed: ' . $e->getMessage());
    http_response_code(503);
    die('The shop is temporarily unavailable. Please try again shortly.');
}
?>
