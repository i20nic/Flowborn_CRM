<?php
session_start();
require 'db.php';

if(!isset($_SESSION['user_info'])){
    header("Location: log_in.php");
    exit();
}

$roles = [];
$users = [];

$select_result = $conn->query("SELECT * FROM user_info");
if($select_result){
    while($row = $select_result->fetch_assoc()){
        $users[] = $row;
    }
}

$roles_result=$conn->query("SELECT * FROM roles");
if($roles_result){
    while($row=$roles_result->fetch_assoc()){
        $roles[]=$row;
    }
}

?>


<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="stylesheet" href="./styles/styles.css">
  <link rel="stylesheet" type='text/css' href="https://cdn.jsdelivr.net/gh/devicons/devicon@latest/devicon.min.css" />
  <title>Flowborn</title>
</head>

<body>

  <!-- Add form -->
  <form action="user_process.php" method="POST" id="form_user" class="form_container">
    <div class="form_addusers">
      <div>
        <p>Add New User</p>
      </div>
      <div class="form_input">

        <div>
          <label for="firstname">First Name</label>
          <input name="firstname" type="text">
        </div>

        <div>
          <label for="lastname">Last Name</label>
          <input name="lastname" type="text">
        </div>

        <div>
          <label for="email">Email</label>
          <input name="email" type="email">
        </div>

        <div>
          <label for="password">Password</label>
          <input name="password" type="password">
        </div>

        <div>
          <label for="phone">Phone</label>
          <input name="phone" type="text">
        </div>

        <div>
            <label for="role">Role</label>
            <select name="role" id="role">
                <option value="" disabled selected>Select a role</option>
                <option value="admin">Admin</option>
                <option value="customer">Customer</option>
                <option value="editor">Editor</option>
            </select>
        </div>


      </div>
      <div class="form_btn">
        <button type="button" onclick="toggleAddModal()">Cancel</button>
        <button type="submit" class="savebtn">Save</button>
      </div>
    </div>
  </form>

  <!-- Add form -->
  <form action="role_process.php" id="form_role" method="POST" class="form_container">
    <div class="form_addusers">
      <div>
        <p>Add New Role</p>
      </div>
      <div class="form_input">

        <div>
          <label for="role">Role Name</label>
          <input name="role_name" type="text">
        </div>

        <div>
          <label for="ln">Description</label>
          <textarea name="role_desc"></textarea>
        </div>

      </div>
      <div class="form_btn">
        <button type="button" onclick="toggleRoleModal()">Cancel</button>
        <button type="submit" class="savebtn">Save</button>
      </div>
    </div>
  </form>

  <header>
    <h1><a href="">Flowborn</a> <span>Admin</span></h1>
    <div class="nav_container">
      <button type="button" class="button_visitshop"><span class="span_visitshop"><img src="./images/flower.svg" alt=""> Visit Shop</span></button>
      <button type="button" class="button_settings"><img src="./images/settings.svg" alt=""></button>
      <span class="span_userbtn">
        <button type="button" class="button_userbtn" onclick="toggleLogoutModal()">U</button>
        <p>User</p>
        <div id="logout_modal" style="display: none; position: absolute; justify-content:start; background-color:white; width:150px; padding: 15px; right:70px; top: 60px; box-shadow: 2px 2px 5px rgba(0, 0, 0, 0.5); border-radius: 5px">
          <div>
            <a href="./log_in.php"  style="display: flex; align-items:center; gap: 5px">
              <img src="./images/logout.svg" width="20px" height="20px" alt="">
              <p>Logout</p>
            </a>
          </div>
        </div>
      </span>
    </div>
  </header>

  <aside class="sidebar" style="display: flex; flex-direction: column; justify-content:space-between">
    <nav>
      <ul>
        <a style="text-decoration: none; color:#a02c58" href="#dashboard">
          <li>
            <img src="./images/meter-dark.svg" alt="">
            <span>
              <span>Dashboard</span>
            </span>
          </li>
        </a>


        <li style="display: flex; flex-direction:column; align-items:start">
          <div style="display: flex; align-items:center ; justify-content:space-between; width:100%" onclick="toggleUserDropdown()">
            <div style="display: flex; align-items:center">
              <img src="./images/users-dark.svg" alt="">
              <span>
                <span>Users</span>
              </span>
            </div>
            <div>
              <img src="./images/caret-down.svg" style="width: 30px; height:30px" alt="">
            </div>
          </div>
          <a style="text-decoration: none; color:#a02c58" href="#products">
            <div>
              <ul id="userDropdown" class="dropdown">
                <li>Customers</li>
                <li>Administrators</li>
                <li>Roles</li>
              </ul>
            </div>
          </a>
        </li>

        <li style="display: flex; flex-direction:column; align-items:start">
          <div style="display: flex; align-items:center ; justify-content:space-between; width:100%" onclick="toggleProductDropdown()">
            <div style="display: flex; align-items:center">

              <img src="./images/flower-dark.svg" alt="">
              <span>Products</span>
            </div>
            <div>
              <img src="./images/caret-down.svg" style="width: 30px; height:30px" alt="">
            </div>
          </div>
          <a style="text-decoration: none; color:#a02c58" href="#products">
            <div>
              <ul id="productDropdown" class="dropdown">
                <li>Categories</li>
                <li>Product List</li>
                <li>Inventory</li>
              </ul>
            </div>
          </a>
        </li>

        <li>
          <img src="./images/truck.svg" alt="">
          <span>Manage Orders</span>
        </li>
        <li>
          <img src="./images/data.svg" alt="">
          <span>View Reports</span>
        </li>
        <li>
          <img src="./images/settings-dark.svg" style="color:aqua" alt="">
          <span>Shop Settings</span>
        </li>
      </ul>
    </nav>
    <p style="margin-bottom: 30px; margin-left: 20px">Need help?</p>
  </aside>


  <main style="margin-left: 250px; padding: 50px; position: relative; top: 50px; overflow-y:hidden">
    <section id="dashboard">
      <div class="dashboard-header">
        <h2>Dashboard Overview</h2>
        <span>
          <p>Last updated: August 02, 2025</p>
          <img src="/images/relad.svg" alt="Reload">
        </span>
      </div>

      <div class="dashboard-cards">
        <div class="card">
          <p>Total Revenue</p>
          <h3>$24,780</h3>
          <span><img src="./images/arrow-up.svg" alt="Up">
            <p>12.5% from last month</p>
          </span>
        </div>
        <div class="card">
          <p>New Orders</p>
          <h3>1,245</h3>
          <span><img src="./images/arrow-up.svg" alt="Up">
            <p>3.1% from last month</p>
          </span>
        </div>
        <div class="card">
          <p>Active Users</p>
          <h3>8,752</h3>
          <span><img src="./images/arrow-up.svg" alt="Up">
            <p>3.1% from last month</p>
          </span>
        </div>
        <div class="card">
          <p>Conversion Rate</p>
          <h3>3.42%</h3>
          <span><img src="./images/arrow-up.svg" alt="Up">
            <p>3.1% from last month</p>
          </span>
        </div>
      </div>

      <div class="dashboard-main">
        <div class="sales-overview">
          <div class="overview-header">
            <h3>Sales Overview</h3>
            <div class="tabs">
              <span>Week</span>
              <span>Month</span>
              <span>Year</span>
            </div>
          </div>
          <div class="sales-graph"></div>
        </div>
        <div class="recent-orders">
          <h3>Recent Orders</h3>
          <div class="order-card">
            <div class="order-header">
              <div>
                <p><strong>Order #001</strong></p>
                <p>August 02, 2025</p>
              </div>
              <span class="status">Shipped</span>
            </div>
          </div>
          <p class="view-all">
            <a href="#">View all orders</a>
          </p>
        </div>
      </div>
    </section>


    <section id="users">
      <!-- Header -->
      <h2 style="color: #a02c58; margin-bottom: 20px;">Manage Users</h2>

      <!-- Tabs -->
      <div style="display: flex; gap: 30px; border-bottom: 1px solid #a7b47b; margin-bottom: 20px;">
        <span id="user_btn" style="color: #a02c58; cursor:pointer" class="active_tab" onclick="toggleUserTab()">Users</span>
        <span id="role_btn" style="color: #a02c58; cursor:pointer" onclick="toggleRoleTab()">Roles</span>
      </div>

      <section id="user_tab">
        <!-- Top Controls -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
          <h3 style="color: #a02c58;">All Users</h3>
          <div style="display: flex; gap: 10px; align-items: center;">
            <input
              type="text"
              placeholder="Search User..."
              style="padding: 8px 12px; border: none; border-radius: 5px; background-color: #a7b47b20; outline: none;" />

            <button
              onclick="toggleAddModal()"
              style="background-color: #a7b47b; color: white; border: none; padding: 8px 12px; border-radius: 5px; cursor: pointer;">
              + Add
            </button>

          </div>
        </div>


<table style="width: 100%; border-collapse: collapse; font-size: 14px; color: #a02c58;">
  <!-- Table Header -->
  <thead>
    <tr style="border-bottom: 1px solid #a7b47b; font-weight: bold;">
      <th style="text-align: left; padding: 10px 0;">Name</th>
      <th style="text-align: left; padding: 10px 0;">Email</th>
      <th style="text-align: left; padding: 10px 0;">Phone</th>
      <th style="text-align: left; padding: 10px 0;">Joined</th>
      <th style="text-align: left; padding: 10px 0;">Role</th>
      <th style="text-align: right; padding: 10px 0;">Actions</th>
    </tr>
  </thead>

  <!-- Table Body -->
  <tbody>
    <?php if (!empty($users)): ?>
      <?php foreach ($users as $user): ?>
        <tr style="border-bottom: 1px solid #a7b47b;">
          <td style="padding: 10px 0;">
            <?= htmlspecialchars($user['firstname'] . ' ' . $user['lastname']) ?>
          </td>
          <td style="padding: 10px 0;">
            <?= htmlspecialchars($user['email']) ?>
          </td>
          <td style="padding: 10px 0;">
            <?= htmlspecialchars($user['phone']) ?>
          </td>
          <td style="padding: 10px 0;">
            <?= date("M d, Y", strtotime($user['created_at'])) ?>
          </td>
          <td style="padding: 10px 0;">
            <?= htmlspecialchars($user['role']) ?>
          </td>
          <td style="padding: 10px 0; text-align: right;">
            <button style="background-color: #fdd9b5; color: #a02c58; border: none; padding: 6px 12px; border-radius: 6px; margin-right: 5px;">Edit</button>
            <button style="background-color: #a02c58; color: white; border: none; padding: 6px 12px; border-radius: 6px;">Delete</button>
          </td>
        </tr>
      <?php endforeach; ?>
    <?php else: ?>
      <tr>
        <td colspan="6" style="padding: 10px 0; text-align: center;">No users found.</td>
      </tr>
    <?php endif; ?>
  </tbody>
</table>


      </section>

      <section id="role_tab" class="hide_tab">
        <!-- Top Controls -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
          <h3 style="color: #a02c58;">All Roles</h3>
          <div style="display: flex; gap: 10px; align-items: center;">
            <input
              type="text"
              placeholder="Search Role..."
              style="padding: 8px 12px; border: none; border-radius: 5px; background-color: #a7b47b20; outline: none;" />

            <button
              onclick="toggleRoleModal()"
              style="background-color: #a7b47b; color: white; border: none; padding: 8px 12px; border-radius: 5px; cursor: pointer;">
              + Add Role
            </button>
          </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; font-size: 14px; color: #a02c58;">
  <!-- Table Header -->
  <thead>
    <tr style="border-bottom: 1px solid #a7b47b; font-weight: bold;">
      <th style="text-align: left; padding: 10px 0;">Role Name</th>
      <th style="text-align: left; padding: 10px 0;">Description</th>
      <th style="text-align: right; padding: 10px 0;">Actions</th>
    </tr>
  </thead>

  <!-- Table Body -->
        <tbody>
            <?php if (!empty($roles)): ?>
            <?php foreach ($roles as $role): ?>
                <tr style="border-bottom: 1px solid #a7b47b;">
                <td style="padding: 10px 0;"><?php echo htmlspecialchars($role['name']); ?></td>
                <td style="padding: 10px 0;"><?php echo htmlspecialchars($role['description']); ?></td>
                <td style="padding: 10px 0; text-align: right;">
                    <button style="background-color: #fdd9b5; color: #a02c58; border: none; padding: 6px 12px; border-radius: 6px; margin-right: 5px;">Edit</button>
                    <button style="background-color: #a02c58; color: white; border: none; padding: 6px 12px; border-radius: 6px;">Delete</button>
                </td>
                </tr>
            <?php endforeach; ?>
            <?php else: ?>
            <tr>
                <td colspan="3" style="padding: 10px 0; text-align: center;">No roles found</td>
            </tr>
            <?php endif; ?>
        </tbody>
        </table>

      </section>
    </section>

    <section id="products">

      <!-- Header -->
      <h2 style="color: #a02c58; margin-bottom: 20px;">Products</h2>

      <!-- Tabs -->
      <div style="display: flex; gap: 30px; border-bottom: 1px solid #a7b47b; margin-bottom: 20px;" onclick="toggleProductsTab(event)">
        <span style="color: #a02c58; cursor:pointer" class="active_tab">Categories</span>
        <span style="color: #a02c58; cursor:pointer">Product List</span>
        <span style="color: #a02c58; cursor:pointer">Inventory</span>
      </div>

      <!-- CategoryTab -->

      <section id="category_tab">
        <!-- Top Controls -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
          <h3 style="color: #a02c58;">Product Categories</h3>
          <div style="display: flex; gap: 10px; align-items: center;">
            <input
              type="text"
              placeholder="Search User..."
              style="padding: 8px 12px; border: none; border-radius: 5px; background-color: #a7b47b20; outline: none;" />

            <button
              onclick="toggleAddModal()"
              style="background-color: #a7b47b; color: white; border: none; padding: 8px 12px; border-radius: 5px; cursor: pointer;">
              + Add
            </button>

          </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; font-size: 14px; color: #a02c58;">
          <!-- Table Header -->
          <thead>
            <tr style="border-bottom: 1px solid #a7b47b; font-weight: bold;">
              <th style="text-align: left; padding: 10px 0;">Category Name</th>
              <th style="text-align: left; padding: 10px 0;">Description</th>
              <th style="text-align: left; padding: 10px 0;">Created</th>
              <th style="text-align: right; padding: 10px 0;">Actions</th>
            </tr>
          </thead>

          <!-- Table Body -->
          <tbody>
            <tr style="border-bottom: 1px solid #a7b47b;">
              <td style="padding: 10px 0;">John Doe</td>
              <td style="padding: 10px 0;">John@gmail.com</td>
              <td style="padding: 10px 0;">1234568788</td>
              <td style="padding: 10px 0; text-align: right;">
                <button style="background-color: #fdd9b5; color: #a02c58; border: none; padding: 6px 12px; border-radius: 6px; margin-right: 5px;">Edit</button>
                <button style="background-color: #a02c58; color: white; border: none; padding: 6px 12px; border-radius: 6px;">Delete</button>
              </td>
            </tr>
          </tbody>
        </table>

      </section>

      <section id="products_tab" class="hide_tab">
        <!-- Top Controls -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
          <h3 style="color: #a02c58;">All Products</h3>
          <div style="display: flex; gap: 10px; align-items: center;">
            <input
              type="text"
              placeholder="Search User..."
              style="padding: 8px 12px; border: none; border-radius: 5px; background-color: #a7b47b20; outline: none;" />

            <button
              onclick="toggleAddModal()"
              style="background-color: #a7b47b; color: white; border: none; padding: 8px 12px; border-radius: 5px; cursor: pointer;">
              + Add
            </button>

          </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; font-size: 14px; color: #a02c58;">
          <!-- Table Header -->
          <thead>
            <tr style="border-bottom: 1px solid #a7b47b; font-weight: bold;">
              <th style="text-align: left; padding: 10px 0;">Product</th>
              <th style="text-align: left; padding: 10px 0;">Category</th>
              <th style="text-align: left; padding: 10px 0;">Price</th>
              <th style="text-align: left; padding: 10px 0;">Qty</th>
              <th style="text-align: right; padding: 10px 0;">Actions</th>
            </tr>
          </thead>

          <!-- Table Body -->
          <tbody>
            <tr style="border-bottom: 1px solid #a7b47b;">
              <td style="padding: 10px 0;">John Doe</td>
              <td style="padding: 10px 0;">John@gmail.com</td>
              <td style="padding: 10px 0;">1234568788</td>
              <td style="padding: 10px 0;">Jan 15, 2025</td>
              <td style="padding: 10px 0; text-align: right;">
                <button style="background-color: #fdd9b5; color: #a02c58; border: none; padding: 6px 12px; border-radius: 6px; margin-right: 5px;">Edit</button>
                <button style="background-color: #a02c58; color: white; border: none; padding: 6px 12px; border-radius: 6px;">Delete</button>
              </td>
            </tr>
          </tbody>
        </table>

      </section>
    </section>

    <section>
      <div class="product-header">
        <h2>Order Management</h2>
      </div>
      <div style="background-color:#a02c58; color:white; padding: 20px 10px;border-radius:10px; margin-top:10px">
        <p>Lorem ipsum dolor sit amet consectetur, adipisicing elit. Verooremque dolores ea facere adipisci, sapiente quibusdam asperiores eos, nesciunt dolorem nam?</p>
      </div>
    </section>

    <section>
      <div class="product-header">
        <h2>Analytics Report</h2>
      </div>

      <div style="background-color:#a02c58; color:white; padding: 20px 10px;border-radius:10px; margin-top:10px">
        <p>Lorem ipsum dolor sit amet consectetur, adipisicing elit. Verooremque dolores ea facere adipisci, sapiente quibusdam asperiores eos, nesciunt dolorem nam?</p>
      </div>
    </section>


  </main>

<script>
    function toggleAddModal() {
      document.getElementById("form_user").classList.toggle("showCreateUserModal")
    }

    function toggleRoleModal() {
      document.getElementById("form_role").classList.toggle("showCreateUserModal")
    }

    function toggleRoleTab() {
      document.getElementById("user_tab").classList.add("hide_tab")
      document.getElementById("role_tab").classList.remove("hide_tab")
      document.getElementById("role_btn").classList.add("active_tab")
      document.getElementById("user_btn").classList.remove("active_tab")
    }

    function toggleUserTab() {
      document.getElementById("user_tab").classList.remove("hide_tab")
      document.getElementById("role_tab").classList.add("hide_tab")
      document.getElementById("user_btn").classList.add("active_tab")
      document.getElementById("role_btn").classList.remove("active_tab")
    }

    function toggleProductsTab(e) {
      const children = e.currentTarget.children;

      for (let child of children) {
        child.classList.remove("active_tab")
      }
      
      if (e.target.innerHTML == "Categories") {
        e.target.classList.add("active_tab")
        document.getElementById("category_tab").classList.remove("hide_tab")
        document.getElementById("products_tab").classList.add("hide_tab")
      } else if (e.target.innerHTML == "Product List")  {
        e.target.classList.add("active_tab")
        document.getElementById("category_tab").classList.add("hide_tab")
        document.getElementById("products_tab").classList.remove("hide_tab")
      } else if (e.target.innerHTML == "Inventory")  {
        e.target.classList.add("active_tab")
      }
    }

    function toggleUserDropdown() {
      document.getElementById("userDropdown").classList.toggle('dropdown-active')
    }

    function toggleLogoutModal() {
      let modal = document.getElementById("logout_modal")

      if (modal.style.display == "none") {
        modal.style.display="flex"
      } else {
        modal.style.display="none"
      }
    }

    function toggleProductDropdown() {
      document.getElementById("productDropdown").classList.toggle('dropdown-active')
    }

    function handleSave() {
        
    }
</script>
</body>

</html>