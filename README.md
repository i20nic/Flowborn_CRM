## Project Information

- **Project Type:** Academic Project
- **Development Period:** Midyear, 2nd Year College
- **Project:** Flower Shop Management System
- **Project Name:** Flowborn CRM

# Flowborn CRM
### Flower Shop Management System

Flowborn CRM is a web-based flower shop management system designed to help streamline daily shop operations, organize product information, and manage business activities through a centralized platform.

The system provides an organized interface for managing flower arrangements, shop products, and administrative tasks while supporting efficient store operations.

## Features

- **Dashboard** – Provides an overview of shop activities and important information.
- **Product Management** – Manage flower arrangements, product descriptions, prices, and images.
- **Inventory Management** – Organize and monitor available products and stock information.
- **Order Management** – Manage and monitor customer orders.
- **Account Management** – Manage system users and their assigned roles.
- **Role-Based Access** – Separate access and responsibilities for Super Admin, Admin, and Staff.
- **Storefront** – Displays available flower arrangements and products to customers.
- **Account Security** – Includes login authentication and password management.

## User Roles

| Role | Responsibilities |
|---|---|
| Super Admin | Manages system accounts, roles, permissions, and configurations. |
| Admin | Handles shop administration and daily management activities. |
| Staff | Accesses assigned functions for shop operations. |

## Technologies Used

- PHP
- MySQL
- HTML5
- CSS3
- JavaScript
- Bootstrap

## Installation and Setup

### Requirements
- XAMPP
- PHP
- MySQL
- Web Browser
- Visual Studio Code (optional)

### Local Installation

1. Clone the repository:

   ```bash
   git clone https://github.com/i20nic/Flowborn_CRM.git
   ```

2. Move the project folder into your XAMPP `htdocs` directory.

3. Start Apache and MySQL using XAMPP.

4. Open phpMyAdmin and create a database named:

   ```text
   flowborn_dev
   ```

5. Import the project's SQL database file.

6. Configure the database connection in `db.php` according to your local environment.

7. Open the system in your browser:

   ```text
   http://localhost/Flowborn_CRM/
   ```

## Project Structure

```text
Flowborn_CRM/
│
├── admin/
├── assets/
│   ├── css/
│   ├── js/
│   └── images/
│
├── includes/
├── uploads/
├── db.php
├── log_in.php
└── README.md
```

## Project Purpose

Flowborn CRM aims to provide a more organized and accessible way of handling flower shop operations through a centralized web-based management system. It is designed to support efficient product organization, administrative tasks, and overall shop management.

## Developer

**Flowborn CRM**

GitHub Repository:  
https://github.com/i20nic/Flowborn_CRM

---

*This project is developed for flower shop management and operational organization.*
