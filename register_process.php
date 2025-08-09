<?php
require 'db.php';

if($_SERVER["REQUEST_METHOD"] =="POST"){
    $firstname = htmlspecialchars($_POST['firstname']);
    $lastname = htmlspecialchars($_POST['lastname']);
    $email = $_POST['email'];
    $phone = $_POST['phone'];
    $password = password_hash ($_POST['password'], PASSWORD_DEFAULT);

    $check = $conn->prepare("SELECT * FROM user_info WHERE email = ? OR phone =?");
    $check->bind_param("ss", $email, $phone);
    $check->execute();
    $result = $check->get_result();

    if ($result->num_rows > 0){
        echo "duplicate data";
        return false;
    }else{
        $stmt = $conn->prepare("INSERT INTO user_info (firstname, lastname, email, phone, password) VALUES (?,?,?,?,?)");
        $stmt->bind_param("sssss", $firstname, $lastname, $email, $phone, $password);
        if($stmt->execute()) {
            echo "Registered Successfully.";
        } else {
            echo " <a href = 'register.php'>Try Again.</a>";
        }       
    }
}
?>













?>