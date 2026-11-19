CREATE DATABASE IF NOT EXISTS inkwell CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE inkwell;

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin','staff','customer') NOT NULL DEFAULT 'customer'
);

CREATE TABLE IF NOT EXISTS customers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL UNIQUE,
    first_name VARCHAR(50) NOT NULL,
    middle_name VARCHAR(50) NULL,
    last_name VARCHAR(50) NOT NULL,
    phone VARCHAR(20),
    address VARCHAR(255) NOT NULL,
    id_type VARCHAR(50) NOT NULL,
    id_file VARCHAR(100) NOT NULL,
    status ENUM('active','blocked') DEFAULT 'active',
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS books (
    id INT AUTO_INCREMENT PRIMARY KEY,
    isbn VARCHAR(20) UNIQUE,
    title VARCHAR(150) NOT NULL,
    author VARCHAR(100),
    genre VARCHAR(50),
    type ENUM('sale','rent','both') DEFAULT 'both',
    price DECIMAL(10,2) DEFAULT 0,
    rental_per_day DECIMAL(10,2) DEFAULT 0,
    stock INT DEFAULT 0
);

CREATE TABLE IF NOT EXISTS rentals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    book_id INT NOT NULL,
    days INT NOT NULL,
    date_borrowed DATE NOT NULL,
    due_date DATE NOT NULL,
    date_returned DATE NULL,
    deposit DECIMAL(10,2) DEFAULT 0,
    rental_fee DECIMAL(10,2) DEFAULT 0,
    late_fee DECIMAL(10,2) DEFAULT 0,
    payment_method ENUM('cash','gcash') DEFAULT 'cash',
    FOREIGN KEY (customer_id) REFERENCES customers(id),
    FOREIGN KEY (book_id) REFERENCES books(id)
);

CREATE TABLE IF NOT EXISTS sales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NULL,
    book_id INT NOT NULL,
    quantity INT NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    total DECIMAL(10,2) NOT NULL,
    payment_method ENUM('cash','gcash') DEFAULT 'cash',
    sold_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (book_id) REFERENCES books(id)
);

INSERT INTO books (isbn, title, author, genre, type, price, rental_per_day, stock) VALUES
('9780735211292', 'Atomic Habits', 'James Clear', 'Self-help', 'both', 650, 20, 5),
('9780061122415', 'The Alchemist', 'Paulo Coelho', 'Fiction', 'both', 450, 15, 8),
('9780525559474', 'The Midnight Library', 'Matt Haig', 'Fiction', 'both', 595, 20, 3),
('9780143130727', 'Ikigai', 'Héctor García', 'Wellness', 'both', 550, 15, 4);