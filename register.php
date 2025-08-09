<!DOCTYPE html>
<html lang="en">

<head>
    <link rel="stylesheet" type='text/css' href="register.css" />
    <link rel="stylesheet" type='text/css' href="https://cdn.jsdelivr.net/gh/devicons/devicon@latest/devicon.min.css" />
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Document</title>
</head>

<body>

    <div class="img">
        <img src="design.png" width="700px" , height="700px"></img>
    </div>

    <div class="img2">
        <img src="design2.png" width="700px" , height="700px"></img>
    </div>

    <form action="register_process.php" method="POST" onsubmit="return validateForm()">
    <div class="REGISTRATION">

        <div>
            <H1>REGISTER</H1>
        </div>

        <div class="REGISTER">
            <div>
                <label>First Name</label>
                <input type="text" name="firstname" required>
            </div>
            <div>
                <label>Last Name</label>
                <input type="text" name="lastname" required>
            </div>
            <div>
                <label>Email Address</label>
                <input type="email" name="email" required>
            </div>
            <div>
                <label>Phone Number</label>
                <input type="text" name="phone" required>
            </div>
            <div>
                <label>Password</label>
                <input id="password" type="password" name="password" required>
            </div>
            <div>
                <label>Confirm Password</label>
                <input id="cpassword" type="password" name="cpassword" required>
            </div>
            <span style="display: flex; gap: 5px">
                <input type="checkbox" name="terms" required>
                <p style="font-size: 14px;">I agree to the Terms & Conditions</p>
            </span>
        </div>

        <div>
            <button style="padding-block: 15px; font-size: 16px">Lets Get Started!</button>
        </div>
    </div>

    <div class="LOG">
        <p>Already have an account? <a href="log_in.php"><b>Log In</b></a></p>
    </div>


</form>
    <script>
    function validateForm() {
        var password = document.getElementById("password").value;
        var cpassword = document.getElementById("cpassword").value;
        if (password !== cpassword) {
            alert("Password do not match.");
            return false;
        }
        return true;
    }
    </script>

    
</body>
</html>