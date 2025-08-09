<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <link rel="stylesheet" type='text/css' href="log_in.css" />
    <link rel="stylesheet" type='text/css' href="https://cdn.jsdelivr.net/gh/devicons/devicon@latest/devicon.min.css" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Document</title>
</head>


<body>
        <form action="login_process.php" method="POST">
        <div class="img">
            <img src="design.png" width="700px" , height="700px"></img>
        </div>

        <div class="img2">
            <img src="design2.png" width="700px" , height="700px"></img>
        </div>

        <div class="LOG_IN">

        <div>
            <H1>LOG IN</H1>
        </div>
        <div class="LOG">
            <div>
                <label>Email or Phone</label>
                <input name="identifier" type="text" required>
            </div>
            <div>
                <label>Password</label>
                <input name="password" type="password" required>
            </div>
            <div>
                <button>Log In</button>
            </div>
            <div>


                <div class="SIGN">
                    <p>Don't have an account yet? <a href="register.php"><b>Sign Up</b></a></p>
                </div>


            </div>
</form>
</body>

</html>