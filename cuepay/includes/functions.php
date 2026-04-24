<?php
function send_json_response($data, $status_code = 200) {
    http_response_code($status_code);
    echo json_encode($data);
    exit;
}

function send_error_response($message, $status_code = 400) {
    send_json_response(['error' => $message, 'status' => 'error'], $status_code);
}

function send_success_response($data = [], $message = 'Success') {
    send_json_response(['success' => true, 'message' => $message, 'data' => $data]);
}

function generate_api_key() {
    return bin2hex(random_bytes(32));
}

function log_device_event($device_id, $type, $message, $db) {
    $stmt = $db->prepare("INSERT INTO device_logs (device_id, log_type, message) VALUES (?, ?, ?)");
    return $stmt->execute([$device_id, $type, $message]);
}

function validate_device($device_id, $api_key = null) {
    $db = Database::getInstance()->getConnection();
    
    if ($api_key) {
        $stmt = $db->prepare("SELECT d.* FROM devices d JOIN api_keys k ON d.device_id = k.device_id WHERE d.device_id = ? AND k.api_key = ? AND k.is_active = 1");
        $stmt->execute([$device_id, $api_key]);
    } else {
        $stmt = $db->prepare("SELECT * FROM devices WHERE device_id = ?");
        $stmt->execute([$device_id]);
    }
    
    return $stmt->fetch();
}

function get_user_devices($user_id, $db) {
    $stmt = $db->prepare("SELECT * FROM devices WHERE owner_id = ? ORDER BY created_at DESC");
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

function format_currency($amount) {
    return 'Ksh ' . number_format($amount, 2);
}

function get_time_ago($timestamp) {
    $time_ago = strtotime($timestamp);
    $current_time = time();
    $time_difference = $current_time - $time_ago;
    $seconds = $time_difference;
    
    $minutes = round($seconds / 60);
    $hours = round($seconds / 3600);
    $days = round($seconds / 86400);
    $weeks = round($seconds / 604800);
    $months = round($seconds / 2629440);
    $years = round($seconds / 31553280);
    
    if ($seconds <= 60) {
        return "Just Now";
    } else if ($minutes <= 60) {
        return ($minutes == 1) ? "1 minute ago" : "$minutes minutes ago";
    } else if ($hours <= 24) {
        return ($hours == 1) ? "1 hour ago" : "$hours hours ago";
    } else if ($days <= 7) {
        return ($days == 1) ? "yesterday" : "$days days ago";
    } else if ($weeks <= 4.3) {
        return ($weeks == 1) ? "1 week ago" : "$weeks weeks ago";
    } else if ($months <= 12) {
        return ($months == 1) ? "1 month ago" : "$months months ago";
    } else {
        return ($years == 1) ? "1 year ago" : "$years years ago";
    }
}
?>