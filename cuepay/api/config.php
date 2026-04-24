<?php
// =====================================================
// CUEPAY API CONFIGURATION
// =====================================================

// Database Configuration
define('DB_HOST', 'localhost');
define('DB_NAME', 'cuepay_cloud');
define('DB_USER', 'cuepay_user');
define('DB_PASS', 'YourStrongPassword123!');

// JWT Configuration
define('JWT_SECRET', 'your_super_secret_jwt_key_change_this_to_random_string_12345');
define('JWT_ISSUER', 'cuepay.cloud');
define('JWT_AUDIENCE', 'cuepay.api');
define('JWT_EXPIRY', 86400); // 24 hours

// API Configuration
define('API_VERSION', 'v1');
define('API_NAME', 'CuePay Cloud API');

// CORS Settings
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Device-Id, X-API-Key');
header('Content-Type: application/json');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Error Reporting (disable in production)
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', '../logs/error.log');

// Timezone
date_default_timezone_set('Africa/Nairobi');

// Start session if needed
session_start();
?>