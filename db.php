<?php
/**
 * Database connection template.
 * Replace with your actual database credentials.
 */

// Example connection using mysqli
/*
$host = 'localhost';
$user = 'your_username';
$pass = 'your_password';
$db   = 'your_database';

$conn = new mysqli($host, $user, $pass, $db);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
*/

// Placeholder for development/demo
if (!isset($conn)) {
    class MockConn {
        public function prepare($sql) { return new MockStmt(); }
    }
    class MockStmt {
        public function bind_param($types, ...$vars) { return true; }
        public function execute() { return true; }
    }
    $conn = new MockConn();
}
?>
