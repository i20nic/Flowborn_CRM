<?php
session_start();
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST'){
    $identifier = $_POST['identifier'];
    $password = $_POST['password'];

    $stmt = $conn->prepare("SELECT * FROM user_info WHERE email = ? OR phone = ?");
    $stmt->bind_param("ss", $identifier, $identifier);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($user_info = $result->fetch_assoc()){
        if(password_verify($password, $user_info['password'])) {
            $_SESSION['user_info'] = $user_info['firstname'];
            header("Location: dashboard.php");
            exit();
        }else{
            echo "Incorrect Password";
            header('Location: log_in.php');
        }
    }else {
        echo "<a href='log_in.php'>Try Again!</a>";
    }
}
?>
