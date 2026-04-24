-- =====================================================
-- CUEPAY CLOUD DATABASE INSTALLATION SCRIPT
-- Run this in phpMyAdmin or via MySQL command line
-- =====================================================

-- Create database
CREATE DATABASE IF NOT EXISTS cuepay_cloud;
USE cuepay_cloud;

-- =====================================================
-- USERS TABLE
-- =====================================================
CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    username VARCHAR(50) UNIQUE NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    phone VARCHAR(20),
    role ENUM('admin', 'owner', 'viewer') DEFAULT 'viewer',
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_login TIMESTAMP NULL,
    INDEX idx_username (username),
    INDEX idx_email (email)
);

-- =====================================================
-- DEVICES TABLE
-- =====================================================
CREATE TABLE IF NOT EXISTS devices (
    id INT PRIMARY KEY AUTO_INCREMENT,
    device_id VARCHAR(50) UNIQUE NOT NULL,
    device_name VARCHAR(100),
    owner_id INT NOT NULL,
    games_available INT DEFAULT 0,
    game_price INT DEFAULT 10,
    battery_voltage FLOAT DEFAULT 0,
    gsm_connected BOOLEAN DEFAULT FALSE,
    status ENUM('online', 'offline', 'maintenance') DEFAULT 'offline',
    last_sync TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_device_id (device_id),
    INDEX idx_owner (owner_id),
    INDEX idx_status (status)
);

-- =====================================================
-- PAYMENTS TABLE
-- =====================================================
CREATE TABLE IF NOT EXISTS payments (
    id INT PRIMARY KEY AUTO_INCREMENT,
    device_id VARCHAR(50) NOT NULL,
    transaction_id VARCHAR(50) UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    customer_number VARCHAR(20),
    games_earned INT NOT NULL,
    payment_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_device (device_id),
    INDEX idx_time (payment_time),
    INDEX idx_transaction (transaction_id),
    INDEX idx_amount (amount),
    FOREIGN KEY (device_id) REFERENCES devices(device_id) ON DELETE CASCADE
);

-- =====================================================
-- REVENUE SUMMARY TABLE (Daily)
-- =====================================================
CREATE TABLE IF NOT EXISTS revenue_summary (
    id INT PRIMARY KEY AUTO_INCREMENT,
    device_id VARCHAR(50) NOT NULL,
    date DATE NOT NULL,
    total_revenue DECIMAL(10,2) DEFAULT 0,
    total_games INT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY unique_device_date (device_id, date),
    INDEX idx_date (date),
    FOREIGN KEY (device_id) REFERENCES devices(device_id) ON DELETE CASCADE
);

-- =====================================================
-- REMOTE COMMANDS QUEUE
-- =====================================================
CREATE TABLE IF NOT EXISTS remote_commands (
    id INT PRIMARY KEY AUTO_INCREMENT,
    device_id VARCHAR(50) NOT NULL,
    command_type ENUM('add_games', 'set_price', 'reboot', 'reset', 'update_wifi', 'test_servo') NOT NULL,
    command_data JSON,
    status ENUM('pending', 'sent', 'completed', 'failed') DEFAULT 'pending',
    created_by INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    executed_at TIMESTAMP NULL,
    INDEX idx_device_status (device_id, status),
    FOREIGN KEY (device_id) REFERENCES devices(device_id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

-- =====================================================
-- DEVICE LOGS
-- =====================================================
CREATE TABLE IF NOT EXISTS device_logs (
    id INT PRIMARY KEY AUTO_INCREMENT,
    device_id VARCHAR(50) NOT NULL,
    log_type ENUM('info', 'warning', 'error', 'payment') NOT NULL,
    message TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_device_time (device_id, created_at),
    FOREIGN KEY (device_id) REFERENCES devices(device_id) ON DELETE CASCADE
);

-- =====================================================
-- USER SESSIONS
-- =====================================================
CREATE TABLE IF NOT EXISTS user_sessions (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NOT NULL,
    session_token VARCHAR(255) UNIQUE NOT NULL,
    ip_address VARCHAR(45),
    user_agent TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_token (session_token),
    INDEX idx_expires (expires_at)
);

-- =====================================================
-- API KEYS FOR DEVICE AUTHENTICATION
-- =====================================================
CREATE TABLE IF NOT EXISTS api_keys (
    id INT PRIMARY KEY AUTO_INCREMENT,
    device_id VARCHAR(50) NOT NULL,
    api_key VARCHAR(64) UNIQUE NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_used TIMESTAMP NULL,
    FOREIGN KEY (device_id) REFERENCES devices(device_id) ON DELETE CASCADE,
    INDEX idx_api_key (api_key)
);

-- =====================================================
-- INSERT DEFAULT ADMIN USER
-- Password: Admin@123 (change after first login)
-- =====================================================
INSERT INTO users (username, email, password_hash, full_name, role) VALUES 
('admin', 'admin@cuepay.com', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'System Administrator', 'admin');

-- =====================================================
-- INSERT SAMPLE DEVICE (Optional)
-- =====================================================
INSERT INTO devices (device_id, device_name, owner_id, games_available, game_price, status) VALUES 
('CuePay-001', 'Main Hall Table 1', 1, 25, 10, 'online');

-- =====================================================
-- CREATE INDEXES FOR PERFORMANCE
-- =====================================================
CREATE INDEX idx_payments_device_time ON payments(device_id, payment_time);
CREATE INDEX idx_logs_device_time ON device_logs(device_id, created_at);
CREATE INDEX idx_commands_pending ON remote_commands(device_id, status, created_at);

-- =====================================================
-- CREATE DATABASE USER (Run separately in cPanel)
-- =====================================================
-- CREATE USER 'cuepay_user'@'localhost' IDENTIFIED BY 'YourStrongPassword123!';
-- GRANT ALL PRIVILEGES ON cuepay_cloud.* TO 'cuepay_user'@'localhost';
-- FLUSH PRIVILEGES;