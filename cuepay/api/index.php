<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/jwt.php';
require_once __DIR__ . '/../includes/functions.php';

// Get request method and endpoint
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$endpoint = basename($path);

// Check if this is a device request (has X-Device-Id header)
$headers = getallheaders();
$device_id = $headers['X-Device-Id'] ?? null;
$api_key = $headers['X-API-Key'] ?? null;

// Route to appropriate handler
if ($device_id) {
    // Device API endpoints
    handle_device_request($method, $endpoint, $device_id, $api_key);
} else {
    // User API endpoints (require JWT)
    $user_id = validate_jwt();
    
    // Public endpoints that don't require auth
    $public_endpoints = ['login', 'register', 'health'];
    
    if (!$user_id && !in_array($endpoint, $public_endpoints)) {
        send_error_response('Unauthorized. Please login.', 401);
    }
    
    handle_user_request($method, $endpoint, $user_id);
}

// =====================================================
// DEVICE HANDLERS
// =====================================================

function handle_device_request($method, $endpoint, $device_id, $api_key) {
    $db = Database::getInstance()->getConnection();
    
    // Validate device
    $device = validate_device($device_id, $api_key);
    if (!$device) {
        send_error_response('Invalid device credentials', 401);
    }
    
    // Update last sync time
    $stmt = $db->prepare("UPDATE devices SET last_sync = NOW(), status = 'online' WHERE device_id = ?");
    $stmt->execute([$device_id]);
    
    switch($endpoint) {
        case 'sync.php':
            if ($method === 'POST') {
                handle_device_sync($device_id, $device, $db);
            } else {
                send_error_response('Method not allowed', 405);
            }
            break;
            
        case 'commands.php':
            if ($method === 'GET') {
                get_pending_commands($device_id, $db);
            } else {
                send_error_response('Method not allowed', 405);
            }
            break;
            
        default:
            send_error_response('Endpoint not found', 404);
    }
}

function handle_device_sync($device_id, $device, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        send_error_response('Invalid JSON data');
    }
    
    try {
        $db->beginTransaction();
        
        // Update device status
        $stmt = $db->prepare("
            UPDATE devices 
            SET games_available = ?, 
                game_price = ?,
                battery_voltage = ?,
                gsm_connected = ?,
                last_sync = NOW(),
                status = 'online'
            WHERE device_id = ?
        ");
        $stmt->execute([
            $input['games_available'] ?? $device['games_available'],
            $input['game_price'] ?? $device['game_price'],
            $input['battery_voltage'] ?? $device['battery_voltage'],
            $input['gsm_connected'] ?? false,
            $device_id
        ]);
        
        // Update daily revenue summary
        $today = date('Y-m-d');
        $stmt = $db->prepare("
            INSERT INTO revenue_summary (device_id, date, total_revenue, total_games)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
            total_revenue = total_revenue + VALUES(total_revenue),
            total_games = total_games + VALUES(total_games)
        ");
        $stmt->execute([
            $device_id, 
            $today, 
            $input['today_revenue'] ?? 0, 
            $input['today_games'] ?? 0
        ]);
        
        // Save payments
        if (isset($input['recent_payments']) && is_array($input['recent_payments'])) {
            foreach ($input['recent_payments'] as $payment) {
                // Check for duplicate
                $stmt = $db->prepare("SELECT id FROM payments WHERE transaction_id = ? AND device_id = ?");
                $stmt->execute([$payment['transaction_id'], $device_id]);
                
                if (!$stmt->fetch()) {
                    $stmt = $db->prepare("
                        INSERT INTO payments (device_id, transaction_id, amount, customer_number, games_earned, payment_time)
                        VALUES (?, ?, ?, ?, ?, NOW())
                    ");
                    $stmt->execute([
                        $device_id,
                        $payment['transaction_id'],
                        $payment['amount'],
                        $payment['customer'],
                        $payment['games']
                    ]);
                    
                    // Log payment
                    log_device_event($device_id, 'payment', "Payment of Ksh {$payment['amount']} from {$payment['customer']}", $db);
                }
            }
        }
        
        $db->commit();
        
        // Check for pending commands
        $stmt = $db->prepare("
            SELECT * FROM remote_commands 
            WHERE device_id = ? AND status = 'pending'
            ORDER BY created_at ASC
            LIMIT 1
        ");
        $stmt->execute([$device_id]);
        $command = $stmt->fetch();
        
        if ($command) {
            // Mark as sent
            $stmt = $db->prepare("UPDATE remote_commands SET status = 'sent', executed_at = NOW() WHERE id = ?");
            $stmt->execute([$command['id']]);
            
            send_success_response([
                'remote_command' => $command['command_type'],
                'command_data' => json_decode($command['command_data'], true)
            ], 'Sync successful with command');
        } else {
            send_success_response([], 'Sync successful');
        }
        
    } catch (Exception $e) {
        $db->rollback();
        error_log("Device sync error: " . $e->getMessage());
        send_error_response('Sync failed: ' . $e->getMessage(), 500);
    }
}

function get_pending_commands($device_id, $db) {
    $stmt = $db->prepare("
        SELECT id, command_type, command_data, created_at 
        FROM remote_commands 
        WHERE device_id = ? AND status = 'pending'
        ORDER BY created_at ASC
    ");
    $stmt->execute([$device_id]);
    $commands = $stmt->fetchAll();
    
    // Mark as sent
    foreach ($commands as $command) {
        $stmt = $db->prepare("UPDATE remote_commands SET status = 'sent', executed_at = NOW() WHERE id = ?");
        $stmt->execute([$command['id']]);
    }
    
    send_success_response($commands);
}

// =====================================================
// USER HANDLERS
// =====================================================

function handle_user_request($method, $endpoint, $user_id) {
    $db = Database::getInstance()->getConnection();
    
    switch($endpoint) {
        case 'health':
            send_success_response(['status' => 'ok', 'timestamp' => date('c')]);
            break;
            
        case 'login':
            if ($method === 'POST') handle_login($db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'register':
            if ($method === 'POST') handle_register($db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'logout':
            if ($method === 'POST') handle_logout($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'profile':
            if ($method === 'GET') get_profile($user_id, $db);
            elseif ($method === 'PUT') update_profile($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'change-password':
            if ($method === 'POST') change_password($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'dashboard':
            if ($method === 'GET') get_dashboard_data($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'devices':
            if ($method === 'GET') get_user_devices_api($user_id, $db);
            elseif ($method === 'POST') add_device($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'device':
            if ($method === 'GET') get_device_details($user_id, $db);
            elseif ($method === 'PUT') update_device($user_id, $db);
            elseif ($method === 'DELETE') delete_device($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'payments':
            if ($method === 'GET') get_payments($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'revenue':
            if ($method === 'GET') get_revenue_data($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        case 'send-command':
            if ($method === 'POST') send_remote_command($user_id, $db);
            else send_error_response('Method not allowed', 405);
            break;
            
        default:
            send_error_response('Endpoint not found', 404);
    }
}

// =====================================================
// AUTHENTICATION FUNCTIONS
// =====================================================

function handle_login($db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!isset($input['username']) || !isset($input['password'])) {
        send_error_response('Username and password required', 400);
    }
    
    $stmt = $db->prepare("SELECT id, username, email, full_name, password_hash, role FROM users WHERE (username = ? OR email = ?) AND is_active = 1");
    $stmt->execute([$input['username'], $input['username']]);
    $user = $stmt->fetch();
    
    if (!$user || !password_verify($input['password'], $user['password_hash'])) {
        send_error_response('Invalid credentials', 401);
    }
    
    // Update last login
    $stmt = $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
    $stmt->execute([$user['id']]);
    
    // Generate JWT
    $token = generate_jwt($user['id'], $user['username'], $user['role']);
    
    // Create session
    $session_token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+7 days'));
    $stmt = $db->prepare("INSERT INTO user_sessions (user_id, session_token, ip_address, user_agent, expires_at) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([
        $user['id'], 
        $session_token, 
        $_SERVER['REMOTE_ADDR'] ?? null, 
        $_SERVER['HTTP_USER_AGENT'] ?? null, 
        $expires
    ]);
    
    unset($user['password_hash']);
    send_success_response([
        'token' => $token,
        'session_token' => $session_token,
        'user' => $user
    ], 'Login successful');
}

function handle_register($db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    $required = ['username', 'email', 'password', 'full_name'];
    foreach ($required as $field) {
        if (!isset($input[$field])) {
            send_error_response("Missing field: $field", 400);
        }
    }
    
    // Validate email
    if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
        send_error_response('Invalid email format', 400);
    }
    
    // Validate password strength
    if (strlen($input['password']) < 6) {
        send_error_response('Password must be at least 6 characters', 400);
    }
    
    // Check if user exists
    $stmt = $db->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
    $stmt->execute([$input['username'], $input['email']]);
    if ($stmt->fetch()) {
        send_error_response('Username or email already exists', 409);
    }
    
    $password_hash = password_hash($input['password'], PASSWORD_DEFAULT);
    
    $stmt = $db->prepare("INSERT INTO users (username, email, password_hash, full_name, role) VALUES (?, ?, ?, ?, 'owner')");
    $stmt->execute([$input['username'], $input['email'], $password_hash, $input['full_name']]);
    
    send_success_response([], 'Registration successful. You can now login.');
}

function handle_logout($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    $session_token = $input['session_token'] ?? null;
    
    if ($session_token) {
        $stmt = $db->prepare("DELETE FROM user_sessions WHERE user_id = ? AND session_token = ?");
        $stmt->execute([$user_id, $session_token]);
    }
    
    send_success_response([], 'Logged out successfully');
}

// =====================================================
// USER PROFILE FUNCTIONS
// =====================================================

function get_profile($user_id, $db) {
    $stmt = $db->prepare("SELECT id, username, email, full_name, phone, role, created_at, last_login FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    
    if (!$user) {
        send_error_response('User not found', 404);
    }
    
    send_success_response($user);
}

function update_profile($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    $updates = [];
    $params = [];
    
    $allowed_fields = ['full_name', 'phone', 'email'];
    foreach ($allowed_fields as $field) {
        if (isset($input[$field])) {
            $updates[] = "$field = ?";
            $params[] = $input[$field];
        }
    }
    
    if (empty($updates)) {
        send_error_response('No fields to update', 400);
    }
    
    $params[] = $user_id;
    $stmt = $db->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?");
    $stmt->execute($params);
    
    send_success_response([], 'Profile updated successfully');
}

function change_password($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!isset($input['current_password']) || !isset($input['new_password'])) {
        send_error_response('Current password and new password required', 400);
    }
    
    // Verify current password
    $stmt = $db->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    
    if (!password_verify($input['current_password'], $user['password_hash'])) {
        send_error_response('Current password is incorrect', 401);
    }
    
    // Validate new password
    if (strlen($input['new_password']) < 6) {
        send_error_response('New password must be at least 6 characters', 400);
    }
    
    $new_hash = password_hash($input['new_password'], PASSWORD_DEFAULT);
    $stmt = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->execute([$new_hash, $user_id]);
    
    // Invalidate all sessions except current
    $stmt = $db->prepare("DELETE FROM user_sessions WHERE user_id = ?");
    $stmt->execute([$user_id]);
    
    send_success_response([], 'Password changed successfully');
}

// =====================================================
// DASHBOARD FUNCTIONS
// =====================================================

function get_dashboard_data($user_id, $db) {
    // Get user's devices
    $devices = get_user_devices($user_id, $db);
    $device_ids = array_column($devices, 'device_id');
    
    if (empty($device_ids)) {
        send_success_response([
            'total_tables' => 0,
            'today_revenue' => 0,
            'total_revenue' => 0,
            'total_games' => 0,
            'recent_payments' => [],
            'devices' => $devices
        ]);
    }
    
    $placeholders = implode(',', array_fill(0, count($device_ids), '?'));
    
    // Get today's revenue
    $stmt = $db->prepare("SELECT SUM(amount) as total FROM payments WHERE device_id IN ($placeholders) AND DATE(payment_time) = CURDATE()");
    $stmt->execute($device_ids);
    $today_revenue = $stmt->fetch()['total'] ?? 0;
    
    // Get total revenue
    $stmt = $db->prepare("SELECT SUM(amount) as total FROM payments WHERE device_id IN ($placeholders)");
    $stmt->execute($device_ids);
    $total_revenue = $stmt->fetch()['total'] ?? 0;
    
    // Get total games today
    $stmt = $db->prepare("SELECT SUM(games_earned) as total FROM payments WHERE device_id IN ($placeholders) AND DATE(payment_time) = CURDATE()");
    $stmt->execute($device_ids);
    $total_games = $stmt->fetch()['total'] ?? 0;
    
    // Get recent payments
    $stmt = $db->prepare("
        SELECT p.*, d.device_name 
        FROM payments p 
        JOIN devices d ON p.device_id = d.device_id 
        WHERE p.device_id IN ($placeholders) 
        ORDER BY p.payment_time DESC 
        LIMIT 20
    ");
    $stmt->execute($device_ids);
    $recent_payments = $stmt->fetchAll();
    
    send_success_response([
        'total_tables' => count($devices),
        'today_revenue' => floatval($today_revenue),
        'total_revenue' => floatval($total_revenue),
        'total_games' => intval($total_games),
        'recent_payments' => $recent_payments,
        'devices' => $devices
    ]);
}

// =====================================================
// DEVICE MANAGEMENT FUNCTIONS
// =====================================================

function get_user_devices_api($user_id, $db) {
    $devices = get_user_devices($user_id, $db);
    send_success_response($devices);
}

function add_device($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!isset($input['device_id']) || !isset($input['device_name'])) {
        send_error_response('Device ID and name required', 400);
    }
    
    // Check if device exists
    $stmt = $db->prepare("SELECT device_id FROM devices WHERE device_id = ?");
    $stmt->execute([$input['device_id']]);
    if ($stmt->fetch()) {
        send_error_response('Device ID already exists', 409);
    }
    
    // Add device
    $stmt = $db->prepare("INSERT INTO devices (device_id, device_name, owner_id, game_price) VALUES (?, ?, ?, ?)");
    $stmt->execute([
        $input['device_id'],
        $input['device_name'],
        $user_id,
        $input['game_price'] ?? 10
    ]);
    
    // Generate API key
    $api_key = generate_api_key();
    $stmt = $db->prepare("INSERT INTO api_keys (device_id, api_key) VALUES (?, ?)");
    $stmt->execute([$input['device_id'], $api_key]);
    
    send_success_response([
        'device_id' => $input['device_id'],
        'api_key' => $api_key
    ], 'Device added successfully');
}

function get_device_details($user_id, $db) {
    $device_id = $_GET['device_id'] ?? null;
    if (!$device_id) {
        send_error_response('Device ID required', 400);
    }
    
    $stmt = $db->prepare("SELECT * FROM devices WHERE device_id = ? AND owner_id = ?");
    $stmt->execute([$device_id, $user_id]);
    $device = $stmt->fetch();
    
    if (!$device) {
        send_error_response('Device not found', 404);
    }
    
    // Get API key
    $stmt = $db->prepare("SELECT api_key FROM api_keys WHERE device_id = ? AND is_active = 1");
    $stmt->execute([$device_id]);
    $api_key = $stmt->fetch();
    
    $device['api_key'] = $api_key['api_key'] ?? null;
    
    send_success_response($device);
}

function update_device($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!isset($input['device_id'])) {
        send_error_response('Device ID required', 400);
    }
    
    // Verify ownership
    $stmt = $db->prepare("SELECT id FROM devices WHERE device_id = ? AND owner_id = ?");
    $stmt->execute([$input['device_id'], $user_id]);
    if (!$stmt->fetch()) {
        send_error_response('Device not found', 404);
    }
    
    $updates = [];
    $params = [];
    
    $allowed_fields = ['device_name', 'game_price'];
    foreach ($allowed_fields as $field) {
        if (isset($input[$field])) {
            $updates[] = "$field = ?";
            $params[] = $input[$field];
        }
    }
    
    if (empty($updates)) {
        send_error_response('No fields to update', 400);
    }
    
    $params[] = $input['device_id'];
    $stmt = $db->prepare("UPDATE devices SET " . implode(', ', $updates) . " WHERE device_id = ?");
    $stmt->execute($params);
    
    send_success_response([], 'Device updated successfully');
}

function delete_device($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    $device_id = $input['device_id'] ?? null;
    
    if (!$device_id) {
        send_error_response('Device ID required', 400);
    }
    
    // Verify ownership
    $stmt = $db->prepare("SELECT id FROM devices WHERE device_id = ? AND owner_id = ?");
    $stmt->execute([$device_id, $user_id]);
    if (!$stmt->fetch()) {
        send_error_response('Device not found', 404);
    }
    
    $stmt = $db->prepare("DELETE FROM devices WHERE device_id = ?");
    $stmt->execute([$device_id]);
    
    send_success_response([], 'Device deleted successfully');
}

// =====================================================
// PAYMENT FUNCTIONS
// =====================================================

function get_payments($user_id, $db) {
    $device_id = $_GET['device_id'] ?? null;
    $limit = min(intval($_GET['limit'] ?? 100), 500);
    $offset = intval($_GET['offset'] ?? 0);
    
    // Get user's devices
    $devices = get_user_devices($user_id, $db);
    $device_ids = array_column($devices, 'device_id');
    
    if (empty($device_ids)) {
        send_success_response(['payments' => [], 'total' => 0]);
    }
    
    $placeholders = implode(',', array_fill(0, count($device_ids), '?'));
    
    // Build query
    $sql = "SELECT p.*, d.device_name FROM payments p 
            JOIN devices d ON p.device_id = d.device_id 
            WHERE p.device_id IN ($placeholders)";
    $params = $device_ids;
    
    if ($device_id) {
        $sql .= " AND p.device_id = ?";
        $params[] = $device_id;
    }
    
    // Get total count
    $count_sql = str_replace('SELECT p.*, d.device_name', 'SELECT COUNT(*) as total', $sql);
    $stmt = $db->prepare($count_sql);
    $stmt->execute($params);
    $total = $stmt->fetch()['total'];
    
    // Get payments
    $sql .= " ORDER BY p.payment_time DESC LIMIT ? OFFSET ?";
    $params[] = $limit;
    $params[] = $offset;
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $payments = $stmt->fetchAll();
    
    send_success_response([
        'payments' => $payments,
        'total' => intval($total),
        'limit' => $limit,
        'offset' => $offset
    ]);
}

function get_revenue_data($user_id, $db) {
    $device_id = $_GET['device_id'] ?? null;
    $days = min(intval($_GET['days'] ?? 30), 90);
    
    // Get user's devices
    $devices = get_user_devices($user_id, $db);
    $device_ids = array_column($devices, 'device_id');
    
    if (empty($device_ids)) {
        send_success_response(['daily' => [], 'total' => 0]);
    }
    
    $placeholders = implode(',', array_fill(0, count($device_ids), '?'));
    
    // Get daily revenue for last N days
    $stmt = $db->prepare("
        SELECT DATE(payment_time) as date, SUM(amount) as revenue, COUNT(*) as count, SUM(games_earned) as games
        FROM payments 
        WHERE device_id IN ($placeholders) 
        AND payment_time >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
        GROUP BY DATE(payment_time)
        ORDER BY date DESC
    ");
    $params = array_merge($device_ids, [$days]);
    $stmt->execute($params);
    $daily = $stmt->fetchAll();
    
    send_success_response([
        'daily' => $daily,
        'total_revenue' => array_sum(array_column($daily, 'revenue')),
        'total_games' => array_sum(array_column($daily, 'games'))
    ]);
}

// =====================================================
// REMOTE COMMAND FUNCTIONS
// =====================================================

function send_remote_command($user_id, $db) {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!isset($input['device_id']) || !isset($input['command'])) {
        send_error_response('Device ID and command required', 400);
    }
    
    // Verify device ownership
    $stmt = $db->prepare("SELECT id FROM devices WHERE device_id = ? AND owner_id = ?");
    $stmt->execute([$input['device_id'], $user_id]);
    if (!$stmt->fetch()) {
        send_error_response('Device not found', 404);
    }
    
    $valid_commands = ['add_games', 'set_price', 'reboot', 'reset', 'update_wifi', 'test_servo'];
    if (!in_array($input['command'], $valid_commands)) {
        send_error_response('Invalid command', 400);
    }
    
    $command_data = json_encode($input['data'] ?? []);
    
    $stmt = $db->prepare("
        INSERT INTO remote_commands (device_id, command_type, command_data, created_by, status)
        VALUES (?, ?, ?, ?, 'pending')
    ");
    $stmt->execute([$input['device_id'], $input['command'], $command_data, $user_id]);
    
    send_success_response(['command_id' => $db->lastInsertId()], 'Command queued successfully');
}
?>