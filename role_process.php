<?php
session_start();
require 'db.php';

if (!isset($_SESSION['user_info'])) {
    header("Location: log_in.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $role_name = trim($_POST['role_name']);
    $role_description = trim($_POST['role_desc']);
    
    if (empty($role_name) || empty($role_description)) {
        $_SESSION['error'] = "All fields are required.";
        header("Location: dashboard.php");
        exit();
    }
    
    $check_role = $conn->prepare("SELECT id FROM roles WHERE name = ?");
    $check_role->bind_param("s", $role_name);
    $check_role->execute();
    $result = $check_role->get_result();
    
    if ($result->num_rows > 0) {
        $_SESSION['error'] = "Role already exists.";
        header("Location: dashboard.php");
        exit();
    }
    
    $stmt = $conn->prepare("INSERT INTO roles (name, description, created_at) VALUES (?, ?, NOW())");
    $stmt->bind_param("ss", $role_name, $role_description);
    
    if ($stmt->execute()) {
        $_SESSION['success'] = "Role added successfully!";
    } else {
        $_SESSION['error'] = "Error adding role: " . $conn->error;
    }
    
    $stmt->close();
    $check_role->close();
}

header("Location: dashboard.php");
exit();
?>