<?php
require 'db.php';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $firstname = htmlspecialchars($_POST['firstname']);
    $lastname = htmlspecialchars($_POST['lastname']);
    $email = $_POST['email'];
    $phone = $_POST['phone'];
    $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
    $role = $_POST['role'];

    // Check for duplicate email or phone
    $check = $conn->prepare("SELECT * FROM user_info WHERE email = ? OR phone = ?");
    if (!$check) {
        die("Prepare failed (check): " . $conn->error);
    }
    $check->bind_param("ss", $email, $phone);
    $check->execute();
    $result = $check->get_result();

    if ($result->num_rows > 0) {
        echo "Duplicate data";
    } else {
        // Insert with created_at auto-filled by MySQL
        $stmt = $conn->prepare("INSERT INTO user_info 
            (firstName, lastName, email, phone, password, role, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, NOW())");

        if (!$stmt) {
            die("Prepare failed (insert): " . $conn->error);
        }

        $stmt->bind_param("ssssss", $firstname, $lastname, $email, $phone, $password, $role);

        if ($stmt->execute()) {
            echo '<script>
                alert("SUCCESSFULLY ADDED !!");
                window.location.href = "dashboard.php";
            </script>';
        } else {
            echo "Error: " . $stmt->error . " <a href='register.php'>Try again</a>";
        }
    }
}
?>
