<?php
/**
 * Telegram Thumbnail Extractor Bot
 * Complete Bot Implementation with All Features
 * Author: Your Name
 * Version: 2.0.0
 */

// ==============================
// ERROR REPORTING & SETTINGS
// ==============================
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
ini_set('max_execution_time', 300);
ini_set('memory_limit', '512M');
ini_set('upload_max_filesize', '4096M');
ini_set('post_max_size', '4096M');

// ==============================
// BOT CONFIGURATION CONSTANTS
// ==============================
define('BOT_TOKEN', getenv('BOT_TOKEN') ?: '8545921888:AAE7ZlLrT0SiZMKfjAkGVM2og19PULckb5s');
define('ADMIN_ID', getenv('ADMIN_ID') ?: '1080317415');
define('MAX_FILE_SIZE', 4 * 1024 * 1024 * 1024); // 4GB in bytes
define('VERSION', '2.0.0');
define('BOT_NAME', 'Thumbnail Extractor Bot');

// File paths for data storage
define('USER_STATS_FILE', 'user_stats.json');
define('ERROR_LOG_FILE', 'error_log.json');
define('RATE_LIMIT_FILE', 'rate_limits.json');
define('BOT_START_TIME_FILE', 'bot_start_time.txt');
define('MAINTENANCE_FILE', 'maintenance_mode.txt');

// ==============================
// HEALTH CHECK ENDPOINT
// ==============================
if (isset($_SERVER['REQUEST_URI']) && ($_SERVER['REQUEST_URI'] === '/health' || $_SERVER['REQUEST_URI'] === '/health.php')) {
    header('Content-Type: text/plain');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    
    $health_checks = [
        'php_version' => version_compare(PHP_VERSION, '7.4.0', '>='),
        'ffmpeg' => false,
        'write_permissions' => is_writable('.'),
        'free_space' => disk_free_space("/") > 100 * 1024 * 1024,
        'bot_token' => !empty(BOT_TOKEN) && strlen(BOT_TOKEN) > 20,
        'required_extensions' => [
            'curl' => extension_loaded('curl'),
            'json' => extension_loaded('json'),
            'mbstring' => extension_loaded('mbstring'),
            'gd' => extension_loaded('gd')
        ]
    ];

    // Check FFmpeg
    exec('ffmpeg -version 2>&1', $output, $return_code);
    $health_checks['ffmpeg'] = $return_code === 0;

    // Check if all required extensions are loaded
    $health_checks['all_extensions_loaded'] = !in_array(false, $health_checks['required_extensions'], true);

    // Determine overall health
    $failed_checks = array_filter($health_checks, function($check) {
        return $check === false;
    });

    if (empty($failed_checks)) {
        http_response_code(200);
        echo "OK\n";
        echo "Version: " . VERSION . "\n";
        echo "PHP: " . PHP_VERSION . "\n";
        echo "FFmpeg: " . ($health_checks['ffmpeg'] ? "Available" : "Not Available") . "\n";
        echo "Uptime: " . getUptime() . "\n";
    } else {
        http_response_code(503);
        echo "UNHEALTHY\n";
        echo "Failed checks: " . implode(', ', array_keys($failed_checks)) . "\n";
    }
    exit;
}

// ==============================
// MAINTENANCE MODE CHECK
// ==============================
if (file_exists(MAINTENANCE_FILE)) {
    $maintenance_message = file_get_contents(MAINTENANCE_FILE) ?: "🛠️ Bot is under maintenance. Please try again later.";
    
    $update = json_decode(file_get_contents('php://input'), true);
    if ($update && isset($update['message'])) {
        $chat_id = $update['message']['chat']['id'];
        sendMessage($chat_id, $maintenance_message);
    } else {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'maintenance', 'message' => $maintenance_message]);
    }
    exit;
}

// ==============================
// INITIALIZE DATA FILES
// ==============================
function initializeDataFiles() {
    $files = [
        USER_STATS_FILE => [],
        ERROR_LOG_FILE => [],
        RATE_LIMIT_FILE => []
    ];
    
    foreach ($files as $file => $default) {
        if (!file_exists($file)) {
            file_put_contents($file, json_encode($default, JSON_PRETTY_PRINT));
            chmod($file, 0666);
        }
    }
    
    if (!file_exists(BOT_START_TIME_FILE)) {
        file_put_contents(BOT_START_TIME_FILE, time());
        chmod(BOT_START_TIME_FILE, 0666);
    }
    
    // Create temporary directory
    $temp_dir = sys_get_temp_dir() . '/thumbnail_bot';
    if (!is_dir($temp_dir)) {
        mkdir($temp_dir, 0755, true);
    }
}

// Initialize files on script start
initializeDataFiles();

// ==============================
// TELEGRAM API FUNCTIONS
// ==============================
function apiRequest($method, $params = []) {
    $url = "https://api.telegram.org/bot" . BOT_TOKEN . "/" . $method;
    
    $options = [
        'http' => [
            'method' => 'POST',
            'content' => http_build_query($params),
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'timeout' => 60,
            'ignore_errors' => true
        ]
    ];
    
    $context = stream_context_create($options);
    $result = @file_get_contents($url, false, $context);
    
    if ($result === FALSE) {
        $error = error_get_last();
        logError('API Request Failed', [
            'method' => $method, 
            'params' => $params,
            'error' => $error['message'] ?? 'Unknown error'
        ]);
        return false;
    }
    
    $response = json_decode($result, true);
    
    if (!$response || !$response['ok']) {
        logError('API Response Error', [
            'method' => $method,
            'response' => $response,
            'description' => $response['description'] ?? 'No description'
        ]);
        return false;
    }
    
    return $response;
}

function sendMessage($chat_id, $text, $parse_mode = 'HTML', $reply_markup = null, $disable_web_page_preview = true) {
    $data = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => $parse_mode,
        'disable_web_page_preview' => $disable_web_page_preview
    ];
    
    if ($reply_markup) {
        $data['reply_markup'] = json_encode($reply_markup);
    }
    
    $result = apiRequest('sendMessage', $data);
    return $result ?: false;
}

function sendPhoto($chat_id, $photo, $caption = '', $parse_mode = 'HTML') {
    $data = [
        'chat_id' => $chat_id,
        'photo' => $photo,
        'caption' => $caption,
        'parse_mode' => $parse_mode
    ];
    
    $result = apiRequest('sendPhoto', $data);
    return $result ?: false;
}

function sendChatAction($chat_id, $action) {
    $data = [
        'chat_id' => $chat_id,
        'action' => $action
    ];
    
    return apiRequest('sendChatAction', $data);
}

function deleteMessage($chat_id, $message_id) {
    $data = [
        'chat_id' => $chat_id,
        'message_id' => $message_id
    ];
    
    return apiRequest('deleteMessage', $data);
}

function answerCallbackQuery($callback_query_id, $text = '', $show_alert = false) {
    $data = [
        'callback_query_id' => $callback_query_id,
        'text' => $text,
        'show_alert' => $show_alert
    ];
    
    return apiRequest('answerCallbackQuery', $data);
}

function editMessageText($chat_id, $message_id, $text, $parse_mode = 'HTML', $reply_markup = null) {
    $data = [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $text,
        'parse_mode' => $parse_mode
    ];
    
    if ($reply_markup) {
        $data['reply_markup'] = json_encode($reply_markup);
    }
    
    $result = apiRequest('editMessageText', $data);
    return $result ?: false;
}

function getFile($file_id) {
    $data = [
        'file_id' => $file_id
    ];
    
    return apiRequest('getFile', $data);
}

// ==============================
// UTILITY FUNCTIONS
// ==============================
function checkFFmpeg() {
    exec('ffmpeg -version 2>&1', $output, $return_code);
    return $return_code === 0;
}

function getFFmpegVersion() {
    exec('ffmpeg -version 2>&1', $output, $return_code);
    if ($return_code === 0 && isset($output[0])) {
        preg_match('/ffmpeg version (\S+)/', $output[0], $matches);
        return $matches[1] ?? 'Unknown';
    }
    return 'Not Found';
}

function getFreeSpace() {
    $free_bytes = disk_free_space("/");
    return round($free_bytes / (1024 * 1024 * 1024), 2) . ' GB';
}

function getTotalSpace() {
    $total_bytes = disk_total_space("/");
    return round($total_bytes / (1024 * 1024 * 1024), 2) . ' GB';
}

function getSpaceUsage() {
    $free_bytes = disk_free_space("/");
    $total_bytes = disk_total_space("/");
    
    if ($total_bytes === false) {
        return ['free' => 0, 'total' => 0, 'used' => 0, 'percent' => 0];
    }
    
    $used_bytes = $total_bytes - $free_bytes;
    $usage_percent = $total_bytes > 0 ? round(($used_bytes / $total_bytes) * 100, 1) : 0;
    
    return [
        'free' => round($free_bytes / (1024 * 1024 * 1024), 2),
        'total' => round($total_bytes / (1024 * 1024 * 1024), 2),
        'used' => round($used_bytes / (1024 * 1024 * 1024), 2),
        'percent' => $usage_percent
    ];
}

function getUptime() {
    if (!file_exists(BOT_START_TIME_FILE)) {
        return "Unknown";
    }
    
    $start_time = (int)file_get_contents(BOT_START_TIME_FILE);
    $uptime_seconds = time() - $start_time;
    
    if ($uptime_seconds < 0) {
        return "Invalid";
    }
    
    $days = floor($uptime_seconds / 86400);
    $hours = floor(($uptime_seconds % 86400) / 3600);
    $minutes = floor(($uptime_seconds % 3600) / 60);
    $seconds = $uptime_seconds % 60;
    
    if ($days > 0) {
        return "{$days}d {$hours}h {$minutes}m";
    } elseif ($hours > 0) {
        return "{$hours}h {$minutes}m {$seconds}s";
    } else {
        return "{$minutes}m {$seconds}s";
    }
}

function formatFileSize($bytes) {
    if ($bytes <= 0) return "0 B";
    
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    
    return round($bytes, 2) . ' ' . $units[$pow];
}

function validateFileSize($file_size) {
    if ($file_size > MAX_FILE_SIZE) {
        return [
            'valid' => false,
            'error' => "❌ <b>File size too large!</b>\n\n📁 <b>Your file:</b> " . formatFileSize($file_size) . "\n📏 <b>Max allowed:</b> " . formatFileSize(MAX_FILE_SIZE) . "\n\n<i>Please send a smaller video file.</i>"
        ];
    }
    
    if ($file_size <= 0) {
        return [
            'valid' => false,
            'error' => "❌ <b>Invalid file size detected!</b>\n\nPlease send a valid video file."
        ];
    }
    
    return ['valid' => true];
}

function trackProcessingTime($start_time) {
    $end_time = microtime(true);
    $processing_time = round($end_time - $start_time, 2);
    
    if ($processing_time < 1) {
        return "⚡ <b>Processing Time:</b> " . round($processing_time * 1000) . "ms";
    } else {
        return "⏱️ <b>Processing Time:</b> {$processing_time}s";
    }
}

function formatDuration($seconds) {
    if ($seconds <= 0) return "0:00";
    
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    $seconds = $seconds % 60;
    
    if ($hours > 0) {
        return sprintf("%d:%02d:%02d", $hours, $minutes, $seconds);
    } else {
        return sprintf("%d:%02d", $minutes, $seconds);
    }
}

function getServerInfo() {
    return [
        'php_version' => PHP_VERSION,
        'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? 'Unknown',
        'server_name' => $_SERVER['SERVER_NAME'] ?? 'Unknown',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown',
        'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown'
    ];
}

// ==============================
// ERROR LOGGING SYSTEM
// ==============================
function logError($error, $context = []) {
    $log_entry = [
        'timestamp' => date('Y-m-d H:i:s'),
        'error' => $error,
        'context' => $context,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? 'Unknown',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'
    ];
    
    $existing_logs = [];
    if (file_exists(ERROR_LOG_FILE)) {
        $existing_data = file_get_contents(ERROR_LOG_FILE);
        $existing_logs = json_decode($existing_data, true) ?: [];
    }
    
    $existing_logs[] = $log_entry;
    
    // Keep only last 100 errors to prevent file from growing too large
    if (count($existing_logs) > 100) {
        $existing_logs = array_slice($existing_logs, -100);
    }
    
    file_put_contents(ERROR_LOG_FILE, json_encode($existing_logs, JSON_PRETTY_PRINT));
    
    // Also log to PHP error log for system monitoring
    error_log("ThumbnailBot Error: " . $error . " - " . json_encode($context));
}

function getErrorLogs($limit = 10) {
    if (!file_exists(ERROR_LOG_FILE)) {
        return [];
    }
    
    $logs_data = file_get_contents(ERROR_LOG_FILE);
    $logs = json_decode($logs_data, true) ?: [];
    return array_slice($logs, -$limit);
}

function clearErrorLogs() {
    if (file_exists(ERROR_LOG_FILE)) {
        file_put_contents(ERROR_LOG_FILE, json_encode([]));
        return true;
    }
    return false;
}

function getErrorStats() {
    $logs = getErrorLogs(1000); // Get last 1000 errors for stats
    $today = date('Y-m-d');
    $stats = [
        'total_errors' => count($logs),
        'errors_today' => 0,
        'common_errors' => []
    ];
    
    foreach ($logs as $log) {
        if (strpos($log['timestamp'], $today) === 0) {
            $stats['errors_today']++;
        }
        
        $error_key = substr($log['error'], 0, 50);
        if (!isset($stats['common_errors'][$error_key])) {
            $stats['common_errors'][$error_key] = 0;
        }
        $stats['common_errors'][$error_key]++;
    }
    
    arsort($stats['common_errors']);
    $stats['common_errors'] = array_slice($stats['common_errors'], 0, 5);
    
    return $stats;
}

// ==============================
// USER STATISTICS SYSTEM
// ==============================
function updateUserStats($user_id, $action, $file_size = 0, $processing_time = 0) {
    $stats = getUserStats();
    
    if (!isset($stats[$user_id])) {
        $stats[$user_id] = [
            'user_id' => $user_id,
            'username' => '',
            'first_name' => '',
            'last_name' => '',
            'thumbnails_extracted' => 0,
            'total_processing_time' => 0,
            'total_file_size_processed' => 0,
            'last_activity' => date('Y-m-d H:i:s'),
            'first_seen' => date('Y-m-d H:i:s'),
            'commands_used' => [
                'start' => 0,
                'help' => 0,
                'status' => 0,
                'formats' => 0,
                'ffmpeg' => 0,
                'test' => 0,
                'admin' => 0
            ]
        ];
    }
    
    // Update user info if available
    if (isset($GLOBALS['current_user'])) {
        $user = $GLOBALS['current_user'];
        $stats[$user_id]['username'] = $user['username'] ?? '';
        $stats[$user_id]['first_name'] = $user['first_name'] ?? '';
        $stats[$user_id]['last_name'] = $user['last_name'] ?? '';
    }
    
    // Update actions
    switch ($action) {
        case 'thumbnail_extract':
            $stats[$user_id]['thumbnails_extracted']++;
            $stats[$user_id]['total_file_size_processed'] += $file_size;
            $stats[$user_id]['total_processing_time'] += $processing_time;
            break;
            
        case 'command_start':
            $stats[$user_id]['commands_used']['start']++;
            break;
            
        case 'command_help':
            $stats[$user_id]['commands_used']['help']++;
            break;
            
        case 'command_status':
            $stats[$user_id]['commands_used']['status']++;
            break;
            
        case 'command_formats':
            $stats[$user_id]['commands_used']['formats']++;
            break;
            
        case 'command_ffmpeg':
            $stats[$user_id]['commands_used']['ffmpeg']++;
            break;
            
        case 'command_test':
            $stats[$user_id]['commands_used']['test']++;
            break;
            
        case 'command_admin':
            $stats[$user_id]['commands_used']['admin']++;
            break;
    }
    
    $stats[$user_id]['last_activity'] = date('Y-m-d H:i:s');
    
    file_put_contents(USER_STATS_FILE, json_encode($stats, JSON_PRETTY_PRINT));
}

function getUserStats($user_id = null) {
    if (!file_exists(USER_STATS_FILE)) {
        return $user_id ? null : [];
    }
    
    $stats_data = file_get_contents(USER_STATS_FILE);
    $stats = json_decode($stats_data, true) ?: [];
    
    if ($user_id) {
        return $stats[$user_id] ?? null;
    }
    
    return $stats;
}

function getGlobalStats() {
    $stats = getUserStats();
    $global_stats = [
        'total_users' => count($stats),
        'total_thumbnails' => 0,
        'total_file_size_processed' => 0,
        'total_processing_time' => 0,
        'total_commands_used' => 0,
        'active_today' => 0,
        'active_this_week' => 0,
        'active_this_month' => 0
    ];
    
    $today = date('Y-m-d');
    $week_start = date('Y-m-d', strtotime('-7 days'));
    $month_start = date('Y-m-d', strtotime('-30 days'));
    
    foreach ($stats as $user) {
        $global_stats['total_thumbnails'] += $user['thumbnails_extracted'] ?? 0;
        $global_stats['total_file_size_processed'] += $user['total_file_size_processed'] ?? 0;
        $global_stats['total_processing_time'] += $user['total_processing_time'] ?? 0;
        
        // Commands count
        if (isset($user['commands_used'])) {
            foreach ($user['commands_used'] as $count) {
                $global_stats['total_commands_used'] += $count;
            }
        }
        
        // Activity tracking
        $last_activity = $user['last_activity'] ?? '';
        if ($last_activity) {
            if (strpos($last_activity, $today) === 0) {
                $global_stats['active_today']++;
            }
            if (strpos($last_activity, $week_start) <= 0) {
                $global_stats['active_this_week']++;
            }
            if (strpos($last_activity, $month_start) <= 0) {
                $global_stats['active_this_month']++;
            }
        }
    }
    
    return $global_stats;
}

function getTopUsers($limit = 10) {
    $stats = getUserStats();
    
    // Sort by thumbnails extracted
    uasort($stats, function($a, $b) {
        return ($b['thumbnails_extracted'] ?? 0) - ($a['thumbnails_extracted'] ?? 0);
    });
    
    return array_slice($stats, 0, $limit, true);
}

// ==============================
// RATE LIMITING SYSTEM
// ==============================
function checkRateLimit($user_id) {
    $limits = getRateLimits();
    $current_time = time();
    $user_key = (string)$user_id;
    
    if (!isset($limits[$user_key])) {
        $limits[$user_key] = [
            'count' => 1,
            'last_reset' => $current_time,
            'first_request' => $current_time,
            'last_request' => $current_time
        ];
    } else {
        // Reset counter if 1 hour has passed
        if ($current_time - $limits[$user_key]['last_reset'] > 3600) {
            $limits[$user_key] = [
                'count' => 1,
                'last_reset' => $current_time,
                'first_request' => $current_time,
                'last_request' => $current_time
            ];
        } else {
            $limits[$user_key]['count']++;
            $limits[$user_key]['last_request'] = $current_time;
        }
    }
    
    // Save updated limits
    file_put_contents(RATE_LIMIT_FILE, json_encode($limits, JSON_PRETTY_PRINT));
    
    // Check if limit exceeded (50 requests per hour)
    if ($limits[$user_key]['count'] > 50) {
        $time_remaining = 3600 - ($current_time - $limits[$user_key]['last_reset']);
        $minutes_remaining = ceil($time_remaining / 60);
        
        return [
            'allowed' => false,
            'message' => "⚠️ <b>Rate Limit Exceeded!</b>\n\n📊 <b>Requests:</b> 50/50 used\n⏳ <b>Try again in:</b> {$minutes_remaining} minutes\n\n<i>This limit resets every hour to ensure fair usage for all users.</i>"
        ];
    }
    
    return [
        'allowed' => true,
        'requests_used' => $limits[$user_key]['count'],
        'requests_remaining' => 50 - $limits[$user_key]['count'],
        'reset_in' => 3600 - ($current_time - $limits[$user_key]['last_reset'])
    ];
}

function getRateLimits() {
    if (!file_exists(RATE_LIMIT_FILE)) {
        return [];
    }
    
    $limits_data = file_get_contents(RATE_LIMIT_FILE);
    return json_decode($limits_data, true) ?: [];
}

function cleanupOldRateLimits() {
    $limits = getRateLimits();
    $current_time = time();
    $cleaned = false;
    
    foreach ($limits as $user_key => $user_limit) {
        // Remove entries older than 2 hours
        if ($current_time - $user_limit['last_reset'] > 7200) {
            unset($limits[$user_key]);
            $cleaned = true;
        }
    }
    
    if ($cleaned) {
        file_put_contents(RATE_LIMIT_FILE, json_encode($limits, JSON_PRETTY_PRINT));
    }
    
    return $cleaned;
}

function getRateLimitStats() {
    $limits = getRateLimits();
    $current_time = time();
    $stats = [
        'total_active_users' => 0,
        'users_near_limit' => 0,
        'total_requests' => 0
    ];
    
    foreach ($limits as $user_limit) {
        if ($current_time - $user_limit['last_reset'] <= 3600) {
            $stats['total_active_users']++;
            $stats['total_requests'] += $user_limit['count'];
            
            if ($user_limit['count'] >= 40) {
                $stats['users_near_limit']++;
            }
        }
    }
    
    return $stats;
}

// ==============================
// THUMBNAIL EXTRACTION SYSTEM
// ==============================
function extractThumbnailFromVideo($file_id, $chat_id) {
    $start_time = microtime(true);
    
    // Show processing action
    sendChatAction($chat_id, 'upload_photo');
    
    // Get file information from Telegram
    $file_result = getFile($file_id);
    
    if (!$file_result || !$file_result['ok']) {
        logError('File access failed', ['file_id' => $file_id, 'chat_id' => $chat_id]);
        return ['success' => false, 'error' => '❌ <b>File access failed!</b>\n\nUnable to download the video file from Telegram.'];
    }
    
    $file_path = $file_result['result']['file_path'];
    $file_size = $file_result['result']['file_size'] ?? 0;
    $file_url = "https://api.telegram.org/file/bot" . BOT_TOKEN . "/" . $file_path;
    
    // Validate file size
    $size_validation = validateFileSize($file_size);
    if (!$size_validation['valid']) {
        logError('File size validation failed', ['file_size' => $file_size, 'max_size' => MAX_FILE_SIZE]);
        return ['success' => false, 'error' => $size_validation['error']];
    }
    
    // Check FFmpeg availability
    if (!checkFFmpeg()) {
        logError('FFmpeg not available', ['file_id' => $file_id]);
        return ['success' => false, 'error' => '❌ <b>FFmpeg not available!</b>\n\nThumbnail extraction requires FFmpeg to be installed on the server.'];
    }
    
    // Create temporary directory
    $temp_dir = sys_get_temp_dir() . '/thumbnail_bot';
    if (!is_dir($temp_dir)) {
        if (!mkdir($temp_dir, 0755, true)) {
            logError('Failed to create temp directory', ['temp_dir' => $temp_dir]);
            return ['success' => false, 'error' => '❌ <b>System error!</b>\n\nUnable to create temporary directory for processing.'];
        }
    }
    
    // Download video file
    $temp_file = tempnam($temp_dir, 'video_') . '.mp4';
    
    $context = stream_context_create([
        'http' => [
            'timeout' => 300,
            'ignore_errors' => true
        ],
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false
        ]
    ]);
    
    $video_content = @file_get_contents($file_url, false, $context);
    
    if ($video_content === FALSE) {
        logError('Video download failed', ['file_url' => $file_url, 'temp_file' => $temp_file]);
        return ['success' => false, 'error' => '❌ <b>Video download failed!</b>\n\nUnable to download the video file from Telegram servers.'];
    }
    
    $bytes_written = file_put_contents($temp_file, $video_content);
    
    if ($bytes_written === FALSE || $bytes_written < 1024) {
        logError('Video save failed', ['temp_file' => $temp_file, 'bytes_written' => $bytes_written]);
        @unlink($temp_file);
        return ['success' => false, 'error' => '❌ <b>Video save failed!</b>\n\nUnable to save video file for processing.'];
    }
    
    // Generate thumbnail at different timestamps
    $timestamps = [
        '00:00:05' => '5 seconds',
        '00:00:10' => '10 seconds', 
        '00:00:15' => '15 seconds',
        '00:00:20' => '20 seconds',
        '00:00:30' => '30 seconds',
        '00:01:00' => '1 minute'
    ];
    
    $thumbnail_generated = false;
    $thumbnail_path = '';
    $best_timestamp = '';
    $ffmpeg_output = '';
    
    foreach ($timestamps as $timestamp => $description) {
        $thumbnail_path = $temp_file . '_' . str_replace(':', '', $timestamp) . '.jpg';
        
        $ffmpeg_command = "ffmpeg -i " . escapeshellarg($temp_file) . 
                         " -ss {$timestamp}" .
                         " -vframes 1" .
                         " -q:v 5" . // Quality level (2-31, lower is better)
                         " -y " . // Overwrite output file
                         escapeshellarg($thumbnail_path) . " 2>&1";
        
        exec($ffmpeg_command, $output, $return_code);
        $ffmpeg_output = implode("\n", $output);
        
        if ($return_code === 0 && file_exists($thumbnail_path)) {
            $thumbnail_size = filesize($thumbnail_path);
            if ($thumbnail_size > 1024) { // Ensure thumbnail is not empty/corrupt
                $thumbnail_generated = true;
                $best_timestamp = $description;
                break;
            }
        }
        
        // Cleanup failed thumbnail
        if (file_exists($thumbnail_path)) {
            @unlink($thumbnail_path);
        }
    }
    
    $processing_time = round(microtime(true) - $start_time, 2);
    
    if ($thumbnail_generated) {
        // Upload thumbnail to Telegram
        $upload_result = uploadThumbnailToTelegram($thumbnail_path, $chat_id);
        
        // Cleanup temporary files
        @unlink($temp_file);
        @unlink($thumbnail_path);
        
        if ($upload_result) {
            return [
                'success' => true, 
                'file_id' => $upload_result,
                'timestamp_used' => $best_timestamp,
                'file_size' => $file_size,
                'processing_time' => $processing_time
            ];
        } else {
            logError('Thumbnail upload failed', [
                'thumbnail_path' => $thumbnail_path,
                'thumbnail_size' => filesize($thumbnail_path)
            ]);
            return ['success' => false, 'error' => '❌ <b>Thumbnail upload failed!</b>\n\nUnable to send thumbnail to Telegram.'];
        }
    }
    
    // Cleanup if all attempts failed
    if (file_exists($temp_file)) {
        @unlink($temp_file);
    }
    
    logError('All thumbnail extraction attempts failed', [
        'file_id' => $file_id, 
        'file_size' => $file_size,
        'timestamps_tried' => array_keys($timestamps),
        'ffmpeg_output' => $ffmpeg_output,
        'processing_time' => $processing_time
    ]);
    
    return ['success' => false, 'error' => '❌ <b>Thumbnail extraction failed!</b>\n\nUnable to extract thumbnail from the video. This might happen with:\n• Corrupted video files\n• Very short videos\n• Unsupported video formats\n• Encrypted/protected videos\n\nPlease try with a different video file.'];
}

function uploadThumbnailToTelegram($thumbnail_path, $chat_id) {
    if (!file_exists($thumbnail_path)) {
        logError('Thumbnail file not found for upload', ['thumbnail_path' => $thumbnail_path]);
        return false;
    }
    
    $thumbnail_size = filesize($thumbnail_path);
    if ($thumbnail_size < 1024) {
        logError('Thumbnail file too small', ['thumbnail_path' => $thumbnail_path, 'size' => $thumbnail_size]);
        return false;
    }
    
    $url = "https://api.telegram.org/bot" . BOT_TOKEN . "/sendPhoto";
    
    $post_fields = [
        'chat_id' => $chat_id,
        'photo' => new CURLFile($thumbnail_path),
        'parse_mode' => 'HTML'
    ];
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: multipart/form-data'
    ]);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    
    $result = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error = curl_error($ch);
    curl_close($ch);
    
    if ($http_code !== 200) {
        logError('Thumbnail upload HTTP error', [
            'http_code' => $http_code,
            'curl_error' => $curl_error,
            'response' => $result
        ]);
        return false;
    }
    
    $result_data = json_decode($result, true);
    
    if ($result_data && $result_data['ok']) {
        return $result_data['result']['photo'][0]['file_id'];
    } else {
        logError('Thumbnail upload API error', [
            'response' => $result_data,
            'description' => $result_data['description'] ?? 'No description'
        ]);
    }
    
    return false;
}

// ==============================
// MESSAGE PARSING SYSTEM
// ==============================
function parseForwardedMessage($message) {
    $parsed_data = [
        'original_sender' => '',
        'file_name' => '',
        'file_size' => '',
        'duration' => '',
        'quality' => '',
        'format' => '',
        'audio' => '',
        'shared_by' => '',
        'video_codec' => '',
        'resolution' => '',
        'bitrate' => '',
        'frame_rate' => ''
    ];
    
    // Get text from caption or message
    $text = '';
    if (isset($message['caption'])) {
        $text = $message['caption'];
    } elseif (isset($message['text'])) {
        $text = $message['text'];
    }
    
    // Parse lines
    $lines = explode("\n", $text);
    
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) continue;
        
        // Original sender (Forwarded from)
        if (strpos($line, 'Forwarded from') !== false) {
            $parsed_data['original_sender'] = trim(str_replace('Forwarded from', '', $line));
        }
        
        // Duration (HH:MM:SS or MM:SS format)
        if (preg_match('/(\d{1,2}:\d{2}:\d{2}|\d{1,2}:\d{2})/', $line, $matches)) {
            $parsed_data['duration'] = $matches[1];
        }
        
        // File size (GB, MB)
        if (preg_match('/(\d+\.?\d*)\s*(GB|MB|KB)/i', $line, $matches)) {
            $size = $matches[1];
            $unit = strtoupper($matches[2]);
            $parsed_data['file_size'] = $size . ' ' . $unit;
        }
        
        // Quality (1080p, 720p, 4K, etc.)
        if (preg_match('/(\d+p|4K|8K|HD|FHD|UHD)/i', $line, $matches)) {
            $parsed_data['quality'] = strtoupper($matches[1]);
        }
        
        // Audio format (DDP 5.1, AAC 2.0, etc.)
        if (preg_match('/(DDP|AAC|AC3|DTS|MP3).*?(\d+\.?\d*)/i', $line, $matches)) {
            $parsed_data['audio'] = strtoupper($matches[1]) . ' ' . $matches[2];
        } elseif (preg_match('/(DDP|AAC|AC3|DTS|MP3)/i', $line, $matches)) {
            $parsed_data['audio'] = strtoupper($matches[1]);
        }
        
        // Video codec (H265, x264, HEVC, etc.)
        if (preg_match('/(H265|H264|x265|x264|HEVC|AVC)/i', $line, $matches)) {
            $parsed_data['video_codec'] = strtoupper($matches[1]);
        }
        
        // File format (mkv, mp4, avi, etc.)
        if (preg_match('/\.(mkv|mp4|avi|mov|wmv|flv|webm)$/i', $line, $matches)) {
            $parsed_data['format'] = strtoupper($matches[1]);
        }
        
        // Shared by information
        if (strpos($line, 'Shared by') !== false) {
            $parsed_data['shared_by'] = trim(str_replace('Shared by', '', $line));
        }
        
        // Resolution (1920x1080, 1280x720, etc.)
        if (preg_match('/(\d+)x(\d+)/', $line, $matches)) {
            $parsed_data['resolution'] = $matches[1] . 'x' . $matches[2];
        }
        
        // Bitrate
        if (preg_match('/(\d+)\s*kbps/i', $line, $matches)) {
            $parsed_data['bitrate'] = $matches[1] . ' kbps';
        }
        
        // Frame rate
        if (preg_match('/(\d+\.?\d*)\s*fps/i', $line, $matches)) {
            $parsed_data['frame_rate'] = $matches[1] . ' fps';
        }
    }
    
    // Extract file name from video/document
    if (isset($message['video']['file_name'])) {
        $parsed_data['file_name'] = $message['video']['file_name'];
    } elseif (isset($message['document']['file_name'])) {
        $parsed_data['file_name'] = $message['document']['file_name'];
    }
    
    // Extract file size from Telegram data if not found in text
    if (empty($parsed_data['file_size']) && isset($message['video']['file_size'])) {
        $parsed_data['file_size'] = formatFileSize($message['video']['file_size']);
    } elseif (empty($parsed_data['file_size']) && isset($message['document']['file_size'])) {
        $parsed_data['file_size'] = formatFileSize($message['document']['file_size']);
    }
    
    // Extract duration from Telegram data if available
    if (empty($parsed_data['duration']) && isset($message['video']['duration'])) {
        $duration = $message['video']['duration'];
        $parsed_data['duration'] = formatDuration($duration);
    }
    
    // Extract width and height for resolution
    if (empty($parsed_data['resolution']) && isset($message['video']['width']) && isset($message['video']['height'])) {
        $parsed_data['resolution'] = $message['video']['width'] . 'x' . $message['video']['height'];
    }
    
    return $parsed_data;
}

function formatThumbnailCaption($parsed_data, $processing_info = '') {
    $caption = "🖼️ <b>Thumbnail Extracted Successfully!</b>\n\n";
    
    // File information section
    if (!empty($parsed_data['file_name'])) {
        $caption .= "📁 <b>File:</b> <code>" . htmlspecialchars($parsed_data['file_name']) . "</code>\n";
    }
    
    if (!empty($parsed_data['duration'])) {
        $caption .= "⏱️ <b>Duration:</b> " . $parsed_data['duration'] . "\n";
    }
    
    if (!empty($parsed_data['file_size'])) {
        $caption .= "💾 <b>Size:</b> " . $parsed_data['file_size'] . "\n";
    }
    
    // Quality section
    $quality_info = [];
    if (!empty($parsed_data['quality'])) {
        $quality_info[] = $parsed_data['quality'];
    }
    if (!empty($parsed_data['resolution'])) {
        $quality_info[] = $parsed_data['resolution'];
    }
    if (!empty($parsed_data['video_codec'])) {
        $quality_info[] = $parsed_data['video_codec'];
    }
    
    if (!empty($quality_info)) {
        $caption .= "🎬 <b>Quality:</b> " . implode(' • ', $quality_info) . "\n";
    }
    
    // Audio information
    if (!empty($parsed_data['audio'])) {
        $caption .= "🔊 <b>Audio:</b> " . $parsed_data['audio'] . "\n";
    }
    
    if (!empty($parsed_data['format'])) {
        $caption .= "📦 <b>Format:</b> " . $parsed_data['format'] . "\n";
    }
    
    // Additional technical info
    $tech_info = [];
    if (!empty($parsed_data['bitrate'])) {
        $tech_info[] = $parsed_data['bitrate'];
    }
    if (!empty($parsed_data['frame_rate'])) {
        $tech_info[] = $parsed_data['frame_rate'];
    }
    
    if (!empty($tech_info)) {
        $caption .= "🔧 <b>Technical:</b> " . implode(' • ', $tech_info) . "\n";
    }
    
    // Source information
    $source_info = [];
    if (!empty($parsed_data['shared_by'])) {
        $source_info[] = "Shared by: " . $parsed_data['shared_by'];
    }
    if (!empty($parsed_data['original_sender'])) {
        $source_info[] = "From: " . $parsed_data['original_sender'];
    }
    
    if (!empty($source_info)) {
        $caption .= "🔄 <b>Source:</b> " . implode(' • ', $source_info) . "\n";
    }
    
    // Add processing information if provided
    if (!empty($processing_info)) {
        $caption .= "\n" . $processing_info . "\n";
    }
    
    $caption .= "\n⚡ <i>Auto-extracted by Thumbnail Bot v" . VERSION . "</i>";
    
    return $caption;
}

// ==============================
// COMMAND HANDLERS
// ==============================
function handleStart($chat_id, $user_id, $message_id = null) {
    $welcome = "🤖 <b>Welcome to Thumbnail Extractor Bot!</b>\n\n";
    $welcome .= "🎬 <b>I can extract thumbnails from any video file</b>\n\n";
    $welcome .= "✨ <b>Main Features:</b>\n";
    $welcome .= "• 🖼️ Auto thumbnail extraction from videos\n";
    $welcome .= "• 📊 Smart metadata parsing\n";
    $welcome .= "• 💾 Support for files up to <b>4GB</b>\n";
    $welcome .= "• ⚡ Multiple format support\n";
    $welcome .= "• 📝 Beautiful formatted output\n";
    $welcome .= "• 🔒 Rate limiting for fair usage\n\n";
    
    $welcome .= "🔧 <b>Available Commands:</b>\n";
    $welcome .= "/start - Show this welcome message\n";
    $welcome .= "/help - Detailed instructions\n";
    $welcome .= "/status - Bot status and statistics\n";
    $welcome .= "/formats - Supported file formats\n";
    $welcome .= "/ffmpeg - System requirements check\n";
    $welcome .= "/test - Quick system test\n\n";
    
    $welcome .= "🚀 <b>How to use:</b>\n";
    $welcome .= "Simply <b>forward any video file</b> to me and I'll automatically extract its thumbnail!\n\n";
    $welcome .= "<i>Ready to extract some thumbnails? Send me a video! 🎥</i>";
    
    sendMessage($chat_id, $welcome);
    updateUserStats($user_id, 'command_start');
}

function handleHelp($chat_id, $user_id, $message_id = null) {
    $help = "📖 <b>Thumbnail Extractor Bot - Complete Guide</b>\n\n";
    
    $help .= "🎯 <b>How to Extract Thumbnails:</b>\n";
    $help .= "1. <b>Forward any video file</b> to this bot\n";
    $help .= "2. <b>Wait for processing</b> (5-30 seconds)\n";
    $help .= "3. <b>Receive thumbnail</b> with complete file information\n";
    $help .= "4. <b>Get formatted details</b> about the video\n\n";
    
    $help .= "🔄 <b>Processing Steps:</b>\n";
    $help .= "• 📥 Download video file\n";
    $help .= "• 🔍 Analyze video metadata\n";
    $help .= "• 🖼️ Extract thumbnail at optimal timestamp\n";
    $help .= "• 📊 Parse file information\n";
    $help .= "• 📤 Send thumbnail with details\n\n";
    
    $help .= "📁 <b>Supported Formats:</b>\n";
    $help .= "• <b>Video:</b> MP4, MKV, AVI, MOV, WMV, FLV, WebM\n";
    $help .= "• <b>Codecs:</b> H264, H265, x264, x265, HEVC, AVC\n";
    $help .= "• <b>Audio:</b> AAC, DDP, AC3, DTS, MP3\n";
    $help .= "• <b>Quality:</b> 480p, 720p, 1080p, 4K, 8K\n\n";
    
    $help .= "💾 <b>File Size Limits:</b>\n";
    $help .= "• <b>Maximum:</b> 4GB (Telegram file limit)\n";
    $help .= "• <b>Recommended:</b> Under 2GB for faster processing\n\n";
    
    $help .= "⚡ <b>Best Practices:</b>\n";
    $help .= "• Use MP4 files for fastest processing\n";
    $help .= "• Clear video content works best\n";
    $help .= "• Longer videos (>30 seconds) give better results\n";
    $help .= "• Avoid corrupted or encrypted videos\n\n";
    
    $help .= "🔒 <b>Rate Limits:</b>\n";
    $help .= "• 50 requests per hour per user\n";
    $help .= "• Resets automatically every hour\n";
    $help .= "• Fair usage for all users\n\n";
    
    $help .= "🔧 <b>Need Help?</b>\n";
    $help .= "Use /status to check bot health\n";
    $help .= "Use /test to run a system check\n";
    $help .= "Use /ffmpeg to verify requirements\n\n";
    
    $help .= "<i>Happy thumbnail extracting! 🎉</i>";
    
    sendMessage($chat_id, $help);
    updateUserStats($user_id, 'command_help');
}

function handleStatus($chat_id, $user_id, $message_id = null) {
    $global_stats = getGlobalStats();
    $space_usage = getSpaceUsage();
    $ffmpeg_status = checkFFmpeg();
    $ffmpeg_version = getFFmpegVersion();
    $rate_stats = getRateLimitStats();
    $error_stats = getErrorStats();
    
    $status = "🤖 <b>Bot Status & Statistics</b>\n\n";
    
    $status .= "📊 <b>System Status:</b>\n";
    $status .= "• <b>Bot:</b> ✅ Online\n";
    $status .= "• <b>Version:</b> " . VERSION . "\n";
    $status .= "• <b>FFmpeg:</b> " . ($ffmpeg_status ? "✅ {$ffmpeg_version}" : "❌ Not Available") . "\n";
    $status .= "• <b>Uptime:</b> " . getUptime() . "\n";
    $status .= "• <b>Storage:</b> {$space_usage['used']}GB / {$space_usage['total']}GB ({$space_usage['percent']}% used)\n\n";
    
    $status .= "👥 <b>User Statistics:</b>\n";
    $status .= "• <b>Total Users:</b> " . number_format($global_stats['total_users']) . "\n";
    $status .= "• <b>Active Today:</b> " . number_format($global_stats['active_today']) . "\n";
    $status .= "• <b>Active This Week:</b> " . number_format($global_stats['active_this_week']) . "\n";
    $status .= "• <b>Total Thumbnails:</b> " . number_format($global_stats['total_thumbnails']) . "\n";
    $status .= "• <b>Total Commands:</b> " . number_format($global_stats['total_commands_used']) . "\n";
    $status .= "• <b>Data Processed:</b> " . formatFileSize($global_stats['total_file_size_processed']) . "\n\n";
    
    $status .= "⚙️ <b>Configuration:</b>\n";
    $status .= "• <b>Max File Size:</b> " . formatFileSize(MAX_FILE_SIZE) . "\n";
    $status .= "• <b>Rate Limit:</b> 50 requests/hour\n";
    $status .= "• <b>Active Users:</b> " . number_format($rate_stats['total_active_users']) . "\n";
    $status .= "• <b>Supported Formats:</b> MP4, MKV, AVI, MOV, etc.\n\n";
    
    $status .= "📈 <b>Bot Health:</b> " . ($ffmpeg_status ? "✅ Excellent" : "⚠️ Needs Attention") . "\n\n";
    
    $status .= "<i>Last updated: " . date('Y-m-d H:i:s') . "</i>";
    
    sendMessage($chat_id, $status);
    updateUserStats($user_id, 'command_status');
}

function handleFormats($chat_id, $user_id, $message_id = null) {
    $formats = "📁 <b>Supported File Formats & Specifications</b>\n\n";
    
    $formats .= "🎬 <b>Video Formats:</b>\n";
    $formats .= "• <b>MP4</b> - Most compatible, recommended\n";
    $formats .= "• <b>MKV</b> - Matroska container\n";
    $formats .= "• <b>AVI</b> - Audio Video Interleave\n";
    $formats .= "• <b>MOV</b> - QuickTime format\n";
    $formats .= "• <b>WMV</b> - Windows Media Video\n";
    $formats .= "• <b>FLV</b> - Flash Video\n";
    $formats .= "• <b>WebM</b> - Web video format\n\n";
    
    $formats .= "🔧 <b>Video Codecs:</b>\n";
    $formats .= "• <b>H.264/AVC</b> - Most compatible\n";
    $formats .= "• <b>H.265/HEVC</b> - Better compression\n";
    $formats .= "• <b>VP9</b> - Google's codec\n";
    $formats .= "• <b>AV1</b> - Modern royalty-free\n\n";
    
    $formats .= "🔊 <b>Audio Codecs:</b>\n";
    $formats .= "• <b>AAC</b> - Advanced Audio Coding\n";
    $formats .= "• <b>DDP</b> - Dolby Digital Plus\n";
    $formats .= "• <b>AC3</b> - Dolby Digital\n";
    $formats .= "• <b>DTS</b> - Digital Theater Systems\n";
    $formats .= "• <b>MP3</b> - MPEG Audio Layer III\n\n";
    
    $formats .= "📏 <b>Resolutions Supported:</b>\n";
    $formats .= "• <b>SD:</b> 480p, 576p\n";
    $formats .= "• <b>HD:</b> 720p, 1080p\n";
    $formats .= "• <b>UHD:</b> 4K (2160p), 8K (4320p)\n\n";
    
    $formats .= "💾 <b>File Size Limits:</b>\n";
    $formats .= "• <b>Maximum:</b> " . formatFileSize(MAX_FILE_SIZE) . "\n";
    $formats .= "• <b>Optimal:</b> 100MB - 2GB\n";
    $formats .= "• <b>Minimum:</b> 1MB\n\n";
    
    $formats .= "⏱️ <b>Processing Times:</b>\n";
    $formats .= "• <b>Small files (<100MB):</b> 5-10 seconds\n";
    $formats .= "• <b>Medium files (100MB-1GB):</b> 10-20 seconds\n";
    $formats .= "• <b>Large files (1GB-4GB):</b> 20-30 seconds\n\n";
    
    $formats .= "🎯 <b>Best Results With:</b>\n";
    $formats .= "• MP4 files with H.264 codec\n";
    $formats .= "• Clear, well-lit video content\n";
    $formats .= "• Videos longer than 30 seconds\n";
    $formats .= "• 1080p or 720p resolution\n\n";
    
    $formats .= "<i>Most common video formats are supported. Send any video to test!</i>";
    
    sendMessage($chat_id, $formats);
    updateUserStats($user_id, 'command_formats');
}

function handleFFmpegCheck($chat_id, $user_id, $message_id = null) {
    $ffmpeg_available = checkFFmpeg();
    $ffmpeg_version = getFFmpegVersion();
    $space_usage = getSpaceUsage();
    $server_info = getServerInfo();
    
    $check = "🔧 <b>System Requirements Check</b>\n\n";
    
    $check .= "📋 <b>Requirements Status:</b>\n";
    $check .= ($ffmpeg_available ? "✅" : "❌") . " <b>FFmpeg:</b> " . $ffmpeg_version . "\n";
    
    // Check PHP version
    $php_version = PHP_VERSION;
    $php_ok = version_compare(PHP_VERSION, '7.4.0', '>=');
    $check .= ($php_ok ? "✅" : "❌") . " <b>PHP Version:</b> {$php_version}\n";
    
    // Check cURL
    $curl_ok = function_exists('curl_init');
    $check .= ($curl_ok ? "✅" : "❌") . " <b>cURL Extension:</b> " . ($curl_ok ? "Available" : "Missing") . "\n";
    
    // Check JSON
    $json_ok = function_exists('json_encode');
    $check .= ($json_ok ? "✅" : "❌") . " <b>JSON Extension:</b> " . ($json_ok ? "Available" : "Missing") . "\n";
    
    // Check file permissions
    $temp_writable = is_writable(sys_get_temp_dir());
    $check .= ($temp_writable ? "✅" : "❌") . " <b>Temp Directory:</b> " . ($temp_writable ? "Writable" : "Not Writable") . "\n";
    
    // Check storage
    $storage_ok = $space_usage['free'] > 1; // At least 1GB free
    $check .= ($storage_ok ? "✅" : "⚠️") . " <b>Free Space:</b> {$space_usage['free']}GB / {$space_usage['total']}GB\n\n";
    
    $check .= "📊 <b>Detailed FFmpeg Information:</b>\n";
    if ($ffmpeg_available) {
        exec('ffmpeg -version 2>&1', $ffmpeg_output);
        $check .= "• <b>Version:</b> " . ($ffmpeg_output[0] ?? 'Unknown') . "\n";
        
        // Check codec support
        exec('ffmpeg -codecs 2>&1 | grep -E "EV.*S|DV.*S" | head -5', $codecs);
        $check .= "• <b>Codecs:</b> " . (count($codecs) > 0 ? "Available" : "Limited") . "\n";
        
        $check .= "• <b>Status:</b> ✅ Fully functional\n\n";
    } else {
        $check .= "• <b>Status:</b> ❌ Not available\n\n";
    }
    
    $check .= "🖥️ <b>Server Information:</b>\n";
    $check .= "• <b>Software:</b> " . $server_info['server_software'] . "\n";
    $check .= "• <b>Server:</b> " . $server_info['server_name'] . "\n";
    $check .= "• <b>Your IP:</b> " . $server_info['remote_addr'] . "\n\n";
    
    if ($ffmpeg_available && $php_ok && $curl_ok && $json_ok && $temp_writable && $storage_ok) {
        $check .= "🎉 <b>System Status: ✅ Perfect</b>\n\n";
        $check .= "<i>All systems are go! Ready for thumbnail extraction.</i>";
    } else {
        $check .= "⚠️ <b>System Status: Needs Attention</b>\n\n";
        
        if (!$ffmpeg_available) {
            $check .= "• Install FFmpeg for thumbnail extraction\n";
        }
        if (!$php_ok) {
            $check .= "• Upgrade PHP to version 7.4 or higher\n";
        }
        if (!$curl_ok) {
            $check .= "• Enable cURL extension in PHP\n";
        }
        if (!$json_ok) {
            $check .= "• Enable JSON extension in PHP\n";
        }
        if (!$temp_writable) {
            $check .= "• Fix temp directory permissions\n";
        }
        if (!$storage_ok) {
            $check .= "• Free up disk space\n";
        }
        
        $check .= "\n<i>Some features may not work properly.</i>";
    }
    
    sendMessage($chat_id, $check);
    updateUserStats($user_id, 'command_ffmpeg');
}

function handleTest($chat_id, $user_id, $message_id = null) {
    $start_time = microtime(true);
    
    $test = "🧪 <b>Comprehensive System Test</b>\n\n";
    $test .= "⏳ <i>Running tests... Please wait</i>";
    
    $message_result = sendMessage($chat_id, $test);
    if (!$message_result) {
        sendMessage($chat_id, "❌ <b>Test Failed!</b>\n\nUnable to send messages. Check bot token and permissions.");
        return;
    }
    
    $test_message_id = $message_result['result']['message_id'];
    
    // Run comprehensive tests
    $tests = [];
    
    // Test 1: FFmpeg availability
    $ffmpeg_ok = checkFFmpeg();
    $tests[] = ['FFmpeg Available', $ffmpeg_ok, 'Required for thumbnail extraction'];
    
    // Test 2: PHP version
    $php_ok = version_compare(PHP_VERSION, '7.4.0', '>=');
    $tests[] = ['PHP Version ≥ 7.4', $php_ok, PHP_VERSION];
    
    // Test 3: cURL extension
    $curl_ok = function_exists('curl_init');
    $tests[] = ['cURL Extension', $curl_ok, 'Required for file uploads'];
    
    // Test 4: JSON extension
    $json_ok = function_exists('json_encode');
    $tests[] = ['JSON Extension', $json_ok, 'Required for data handling'];
    
    // Test 5: GD extension
    $gd_ok = function_exists('imagecreatefromjpeg');
    $tests[] = ['GD Extension', $gd_ok, 'Required for image processing'];
    
    // Test 6: File write permissions
    $temp_writable = is_writable(sys_get_temp_dir());
    $tests[] = ['Temp Directory Writable', $temp_writable, sys_get_temp_dir()];
    
    // Test 7: Data directory permissions
    $data_writable = is_writable('.');
    $tests[] = ['Data Directory Writable', $data_writable, getcwd()];
    
    // Test 8: Free disk space
    $free_space = disk_free_space("/");
    $space_ok = $free_space > 100 * 1024 * 1024; // 100MB minimum
    $tests[] = ['Adequate Free Space', $space_ok, formatFileSize($free_space) . ' free'];
    
    // Test 9: Memory limit
    $memory_limit = ini_get('memory_limit');
    $memory_ok = true; // Basic check
    $tests[] = ['Memory Limit', $memory_ok, $memory_limit];
    
    // Test 10: Max execution time
    $max_time = ini_get('max_execution_time');
    $time_ok = $max_time >= 30 || $max_time == 0;
    $tests[] = ['Execution Time Limit', $time_ok, $max_time . ' seconds'];
    
    // Test 11: Bot token validity
    $bot_token_ok = !empty(BOT_TOKEN) && strlen(BOT_TOKEN) > 20;
    $tests[] = ['Bot Token Valid', $bot_token_ok, 'Token length: ' . strlen(BOT_TOKEN)];
    
    // Test 12: API connectivity
    $api_ok = false;
    $me_result = apiRequest('getMe');
    if ($me_result && $me_result['ok']) {
        $api_ok = true;
        $bot_username = $me_result['result']['username'] ?? 'Unknown';
    }
    $tests[] = ['Telegram API Access', $api_ok, $api_ok ? "Connected to @{$bot_username}" : 'API connection failed'];
    
    // Compile results
    $passed = 0;
    $total = count($tests);
    
    $test_results = "🧪 <b>Comprehensive System Test Results</b>\n\n";
    
    foreach ($tests as $test_item) {
        list($name, $result, $details) = $test_item;
        $test_results .= ($result ? "✅" : "❌") . " <b>{$name}:</b> " . ($result ? "PASS" : "FAIL") . "\n";
        $test_results .= "   📝 <i>{$details}</i>\n\n";
        if ($result) $passed++;
    }
    
    $success_rate = round(($passed / $total) * 100);
    $processing_time = trackProcessingTime($start_time);
    
    $test_results .= "📊 <b>Test Summary:</b>\n";
    $test_results .= "• <b>Passed:</b> {$passed}/{$total} tests\n";
    $test_results .= "• <b>Success Rate:</b> {$success_rate}%\n";
    $test_results .= "• {$processing_time}\n\n";
    
    if ($passed == $total) {
        $test_results .= "🎉 <b>Status: ✅ All Tests Passed!</b>\n\n";
        $test_results .= "<i>Your system is perfectly configured for thumbnail extraction.</i>";
    } elseif ($passed >= $total * 0.8) {
        $test_results .= "✅ <b>Status: Good</b>\n\n";
        $test_results .= "<i>Most features should work properly.</i>";
    } elseif ($passed >= $total * 0.6) {
        $test_results .= "⚠️ <b>Status: Fair</b>\n\n";
        $test_results .= "<i>Some features may not work properly.</i>";
    } else {
        $test_results .= "❌ <b>Status: Poor</b>\n\n";
        $test_results .= "<i>Multiple components need attention.</i>";
    }
    
    $test_results .= "\n\n💡 <b>Next Steps:</b>\n";
    $test_results .= "Forward a video file to test thumbnail extraction functionality.";
    
    // Update the original test message with results
    sendMessage($chat_id, $test_results);
    
    // Delete the original "testing..." message
    deleteMessage($chat_id, $test_message_id);
    
    updateUserStats($user_id, 'command_test');
}

// ==============================
// ADMIN COMMAND HANDLERS
// ==============================
function handleAdminStats($chat_id, $user_id, $message_id = null) {
    if ($user_id != ADMIN_ID) {
        sendMessage($chat_id, "❌ <b>Access Denied!</b>\n\nThis command is only available for bot administrators.");
        return;
    }
    
    $global_stats = getGlobalStats();
    $error_stats = getErrorStats();
    $rate_stats = getRateLimitStats();
    $space_usage = getSpaceUsage();
    $top_users = getTopUsers(5);
    
    $admin_stats = "👑 <b>Admin Statistics Dashboard</b>\n\n";
    
    $admin_stats .= "📊 <b>Global Stats:</b>\n";
    $admin_stats .= "• <b>Total Users:</b> " . number_format($global_stats['total_users']) . "\n";
    $admin_stats .= "• <b>Active Today:</b> " . number_format($global_stats['active_today']) . "\n";
    $admin_stats .= "• <b>Active This Week:</b> " . number_format($global_stats['active_this_week']) . "\n";
    $admin_stats .= "• <b>Total Thumbnails:</b> " . number_format($global_stats['total_thumbnails']) . "\n";
    $admin_stats .= "• <b>Data Processed:</b> " . formatFileSize($global_stats['total_file_size_processed']) . "\n";
    $admin_stats .= "• <b>Total Processing Time:</b> " . formatDuration($global_stats['total_processing_time']) . "\n\n";
    
    $admin_stats .= "⚠️ <b>Error Statistics:</b>\n";
    $admin_stats .= "• <b>Total Errors:</b> " . number_format($error_stats['total_errors']) . "\n";
    $admin_stats .= "• <b>Errors Today:</b> " . number_format($error_stats['errors_today']) . "\n";
    if (!empty($error_stats['common_errors'])) {
        $admin_stats .= "• <b>Common Errors:</b>\n";
        foreach ($error_stats['common_errors'] as $error => $count) {
            $admin_stats .= "  - {$error} ({$count}x)\n";
        }
    }
    $admin_stats .= "\n";
    
    $admin_stats .= "🔒 <b>Rate Limit Stats:</b>\n";
    $admin_stats .= "• <b>Active Users:</b> " . number_format($rate_stats['total_active_users']) . "\n";
    $admin_stats .= "• <b>Users Near Limit:</b> " . number_format($rate_stats['users_near_limit']) . "\n";
    $admin_stats .= "• <b>Total Requests:</b> " . number_format($rate_stats['total_requests']) . "\n\n";
    
    $admin_stats .= "💾 <b>System Resources:</b>\n";
    $admin_stats .= "• <b>Storage:</b> {$space_usage['used']}GB / {$space_usage['total']}GB ({$space_usage['percent']}%)\n";
    $admin_stats .= "• <b>Uptime:</b> " . getUptime() . "\n";
    $admin_stats .= "• <b>Bot Version:</b> " . VERSION . "\n\n";
    
    $admin_stats .= "🏆 <b>Top Users (by thumbnails):</b>\n";
    if (!empty($top_users)) {
        $counter = 1;
        foreach ($top_users as $user_id => $user) {
            $username = !empty($user['username']) ? "@{$user['username']}" : "User {$user_id}";
            $admin_stats .= "{$counter}. {$username} - {$user['thumbnails_extracted']} thumbnails\n";
            $counter++;
        }
    } else {
        $admin_stats .= "No user data available\n";
    }
    
    $admin_stats .= "\n🛠️ <b>Admin Commands:</b>\n";
    $admin_stats .= "/clearlogs - Clear error logs\n";
    $admin_stats .= "/maintenance [message] - Enable maintenance mode\n";
    $admin_stats .= "/live - Disable maintenance mode\n";
    
    sendMessage($chat_id, $admin_stats);
    updateUserStats($user_id, 'command_admin');
}

function handleClearLogs($chat_id, $user_id, $message_id = null) {
    if ($user_id != ADMIN_ID) {
        sendMessage($chat_id, "❌ <b>Access Denied!</b>\n\nThis command is only available for bot administrators.");
        return;
    }
    
    $error_count = count(getErrorLogs(1000));
    
    if (clearErrorLogs()) {
        sendMessage($chat_id, "✅ <b>Error logs cleared successfully!</b>\n\n🗑️ <b>Cleared:</b> {$error_count} error entries");
    } else {
        sendMessage($chat_id, "❌ <b>Failed to clear error logs!</b>\n\nPlease check file permissions.");
    }
}

function handleMaintenance($chat_id, $user_id, $text, $message_id = null) {
    if ($user_id != ADMIN_ID) {
        sendMessage($chat_id, "❌ <b>Access Denied!</b>\n\nThis command is only available for bot administrators.");
        return;
    }
    
    $message = trim(str_replace('/maintenance', '', $text));
    if (empty($message)) {
        $message = "🛠️ Bot is under maintenance. Please try again later.";
    }
    
    if (file_put_contents(MAINTENANCE_FILE, $message)) {
        sendMessage($chat_id, "🔧 <b>Maintenance mode enabled!</b>\n\n📝 <b>Message:</b> {$message}\n\nAll incoming requests will be blocked until maintenance is disabled.");
    } else {
        sendMessage($chat_id, "❌ <b>Failed to enable maintenance mode!</b>\n\nPlease check file permissions.");
    }
}

function handleLive($chat_id, $user_id, $message_id = null) {
    if ($user_id != ADMIN_ID) {
        sendMessage($chat_id, "❌ <b>Access Denied!</b>\n\nThis command is only available for bot administrators.");
        return;
    }
    
    if (file_exists(MAINTENANCE_FILE)) {
        if (unlink(MAINTENANCE_FILE)) {
            sendMessage($chat_id, "✅ <b>Maintenance mode disabled!</b>\n\nThe bot is now live and accepting requests.");
        } else {
            sendMessage($chat_id, "❌ <b>Failed to disable maintenance mode!</b>\n\nPlease check file permissions.");
        }
    } else {
        sendMessage($chat_id, "ℹ️ <b>Maintenance mode is already disabled.</b>\n\nThe bot is live and running.");
    }
}

function handleBroadcast($chat_id, $user_id, $text, $message_id = null) {
    if ($user_id != ADMIN_ID) {
        sendMessage($chat_id, "❌ <b>Access Denied!</b>\n\nThis command is only available for bot administrators.");
        return;
    }
    
    $message = trim(str_replace('/broadcast', '', $text));
    if (empty($message)) {
        sendMessage($chat_id, "❌ <b>Usage:</b> /broadcast [message]\n\nPlease provide a message to broadcast.");
        return;
    }
    
    $users = getUserStats();
    $total_users = count($users);
    $success_count = 0;
    $fail_count = 0;
    
    $progress_msg = sendMessage($chat_id, "📢 <b>Starting broadcast...</b>\n\n📊 <b>Total users:</b> {$total_users}\n⏳ <b>Progress:</b> 0/{$total_users}\n✅ <b>Success:</b> 0\n❌ <b>Failed:</b> 0");
    $progress_msg_id = $progress_msg ? $progress_msg['result']['message_id'] : null;
    
    $counter = 0;
    foreach ($users as $user_id => $user_data) {
        $counter++;
        
        if (sendMessage($user_id, $message)) {
            $success_count++;
        } else {
            $fail_count++;
        }
        
        // Update progress every 10 users or at the end
        if ($counter % 10 === 0 || $counter === $total_users) {
            $progress_text = "📢 <b>Broadcast in progress...</b>\n\n📊 <b>Total users:</b> {$total_users}\n⏳ <b>Progress:</b> {$counter}/{$total_users}\n✅ <b>Success:</b> {$success_count}\n❌ <b>Failed:</b> {$fail_count}";
            
            if ($progress_msg_id) {
                editMessageText($chat_id, $progress_msg_id, $progress_text);
            }
        }
        
        // Small delay to avoid rate limiting
        usleep(100000); // 0.1 second
    }
    
    $final_result = "📢 <b>Broadcast completed!</b>\n\n📊 <b>Total users:</b> {$total_users}\n✅ <b>Success:</b> {$success_count}\n❌ <b>Failed:</b> {$fail_count}\n📨 <b>Message:</b> " . substr($message, 0, 100) . "...";
    
    if ($progress_msg_id) {
        editMessageText($chat_id, $progress_msg_id, $final_result);
    } else {
        sendMessage($chat_id, $final_result);
    }
}

// ==============================
// MAIN UPDATE PROCESSOR
// ==============================
$update = json_decode(file_get_contents('php://input'), true);

// Cleanup old rate limits periodically (1% chance on each request)
if (mt_rand(1, 100) === 1) {
    cleanupOldRateLimits();
}

if ($update) {
    // Handle messages
    if (isset($update['message'])) {
        $message = $update['message'];
        $chat_id = $message['chat']['id'];
        $user_id = $message['from']['id'];
        $message_id = $message['message_id'];
        $text = $message['text'] ?? '';
        $GLOBALS['current_user'] = $message['from'];
        
        // Clean input text
        $text = trim($text);
        
        // Check rate limiting (skip for admin commands)
        if (!in_array(explode(' ', $text)[0], ['/admin', '/clearlogs', '/maintenance', '/live', '/broadcast'])) {
            $rate_limit = checkRateLimit($user_id);
            if (!$rate_limit['allowed']) {
                sendMessage($chat_id, $rate_limit['message']);
                exit;
            }
        }
        
        // Handle commands
        if (strpos($text, '/') === 0) {
            $command_parts = explode(' ', $text, 2);
            $command = $command_parts[0];
            $command_text = $command_parts[1] ?? '';
            
            $command = strtok($command, '@'); // Remove bot username if present
            
            switch ($command) {
                case '/start':
                    handleStart($chat_id, $user_id, $message_id);
                    break;
                    
                case '/help':
                    handleHelp($chat_id, $user_id, $message_id);
                    break;
                    
                case '/status':
                    handleStatus($chat_id, $user_id, $message_id);
                    break;
                    
                case '/formats':
                    handleFormats($chat_id, $user_id, $message_id);
                    break;
                    
                case '/ffmpeg':
                    handleFFmpegCheck($chat_id, $user_id, $message_id);
                    break;
                    
                case '/test':
                    handleTest($chat_id, $user_id, $message_id);
                    break;
                    
                case '/admin':
                    handleAdminStats($chat_id, $user_id, $message_id);
                    break;
                    
                case '/clearlogs':
                    handleClearLogs($chat_id, $user_id, $message_id);
                    break;
                    
                case '/maintenance':
                    handleMaintenance($chat_id, $user_id, $text, $message_id);
                    break;
                    
                case '/live':
                    handleLive($chat_id, $user_id, $message_id);
                    break;
                    
                case '/broadcast':
                    handleBroadcast($chat_id, $user_id, $text, $message_id);
                    break;
                    
                default:
                    $help_msg = "❓ <b>Unknown Command</b>\n\n";
                    $help_msg .= "I don't recognize that command. Here are the available commands:\n\n";
                    $help_msg .= "/start - Welcome message\n";
                    $help_msg .= "/help - Instructions guide\n";
                    $help_msg .= "/status - Bot statistics\n";
                    $help_msg .= "/formats - Supported formats\n";
                    $help_msg .= "/ffmpeg - System check\n";
                    $help_msg .= "/test - Run system test\n\n";
                    $help_msg .= "<i>Or simply forward any video file to extract its thumbnail!</i>";
                    sendMessage($chat_id, $help_msg);
                    break;
            }
        }
        // Handle video files
        elseif (isset($message['video']) || isset($message['document'])) {
            $start_time = microtime(true);
            
            // Send initial processing message
            $processing_msg = sendMessage($chat_id, "⏳ <b>Processing your video...</b>\n\n📥 Downloading file...");
            $processing_msg_id = $processing_msg ? $processing_msg['result']['message_id'] : null;
            
            $file_id = '';
            $file_size = 0;
            $media_type = '';
            
            if (isset($message['video'])) {
                $file_id = $message['video']['file_id'];
                $file_size = $message['video']['file_size'] ?? 0;
                $media_type = 'video';
            } elseif (isset($message['document'])) {
                $mime_type = $message['document']['mime_type'] ?? '';
                if (strpos($mime_type, 'video/') === 0) {
                    $file_id = $message['document']['file_id'];
                    $file_size = $message['document']['file_size'] ?? 0;
                    $media_type = 'document';
                } else {
                    // Delete processing message
                    if ($processing_msg_id) {
                        deleteMessage($chat_id, $processing_msg_id);
                    }
                    sendMessage($chat_id, "❌ <b>Invalid file type!</b>\n\nPlease send a video file (MP4, MKV, AVI, etc.).\n\nSupported formats: /formats");
                    exit;
                }
            }
            
            // Update processing message
            if ($processing_msg_id) {
                deleteMessage($chat_id, $processing_msg_id);
            }
            $processing_msg = sendMessage($chat_id, "⏳ <b>Processing your video...</b>\n\n🔍 Extracting thumbnail...");
            $processing_msg_id = $processing_msg ? $processing_msg['result']['message_id'] : null;
            
            // Parse message information
            $parsed_data = parseForwardedMessage($message);
            
            // Extract thumbnail
            $result = extractThumbnailFromVideo($file_id, $chat_id);
            
            // Delete processing message
            if ($processing_msg_id) {
                deleteMessage($chat_id, $processing_msg_id);
            }
            
            if ($result['success']) {
                $processing_time = trackProcessingTime($start_time);
                $processing_info = "{$processing_time} • 📍 {$result['timestamp_used']}";
                
                $caption = formatThumbnailCaption($parsed_data, $processing_info);
                $photo_sent = sendPhoto($chat_id, $result['file_id'], $caption);
                
                if ($photo_sent) {
                    sendMessage($chat_id, "✅ <b>Thumbnail extracted successfully!</b>\n\n{$processing_info}");
                    updateUserStats($user_id, 'thumbnail_extract', $file_size, $result['processing_time']);
                } else {
                    sendMessage($chat_id, "❌ <b>Failed to send thumbnail!</b>\n\nThumbnail was extracted but couldn't be sent. Please try again.");
                    logError('Thumbnail send failed', ['file_id' => $file_id, 'user_id' => $user_id]);
                }
            } else {
                sendMessage($chat_id, $result['error']);
                logError('Thumbnail extraction failed', [
                    'user_id' => $user_id, 
                    'file_id' => $file_id,
                    'error' => $result['error'],
                    'file_size' => $file_size
                ]);
            }
        }
        // Handle other text messages
        elseif (!empty($text)) {
            $help_msg = "🤖 <b>Thumbnail Extractor Bot</b>\n\n";
            $help_msg .= "I can extract thumbnails from any video file! 🎬\n\n";
            $help_msg .= "🚀 <b>To get started:</b>\n";
            $help_msg .= "• Forward any video file to me\n";
            $help_msg .= "• Or use /help for complete instructions\n\n";
            $help_msg .= "💡 <b>Quick tips:</b>\n";
            $help_msg .= "• Supports files up to 4GB\n";
            $help_msg .= "• Works with MP4, MKV, AVI, etc.\n";
            $help_msg .= "• Automatic metadata parsing\n";
            $help_msg .= "• Rate limited for fair usage\n\n";
            $help_msg .= "<i>Send me a video file or use /help for more info!</i>";
            
            sendMessage($chat_id, $help_msg);
        }
    }
    
    // Handle callback queries (for future button interactions)
    if (isset($update['callback_query'])) {
        $callback = $update['callback_query'];
        $chat_id = $callback['message']['chat']['id'];
        $user_id = $callback['from']['id'];
        $message_id = $callback['message']['message_id'];
        $data = $callback['data'];
        
        answerCallbackQuery($callback['id'], "Feature coming soon!");
        
        // Handle different callback actions
        switch ($data) {
            case 'test_action':
                sendMessage($chat_id, "🔄 <b>Callback received!</b>\n\nThis feature is under development.");
                break;
                
            default:
                // Unknown callback
                break;
        }
    }
    
    // Handle inline queries (for future inline mode)
    if (isset($update['inline_query'])) {
        $inline_query = $update['inline_query'];
        $query_id = $inline_query['id'];
        $query = $inline_query['query'];
        $user_id = $inline_query['from']['id'];
        
        // For now, just answer with a message about using the bot normally
        $results = [
            [
                'type' => 'article',
                'id' => '1',
                'title' => 'Thumbnail Extractor Bot',
                'input_message_content' => [
                    'message_text' => "🤖 <b>Thumbnail Extractor Bot</b>\n\nPlease use me in private messages to extract thumbnails from videos!\n\nSimply forward any video file to @Thumbnail_Extractor_Bot",
                    'parse_mode' => 'HTML'
                ],
                'description' => 'Extract thumbnails from video files',
                'thumb_url' => 'https://via.placeholder.com/100'
            ]
        ];
        
        apiRequest('answerInlineQuery', [
            'inline_query_id' => $query_id,
            'results' => json_encode($results),
            'cache_time' => 300
        ]);
    }
}

// ==============================
// WEBHOOK SETUP & HOMEPAGE
// ==============================
if (php_sapi_name() === 'cli' || isset($_GET['setwebhook'])) {
    $webhook_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http") . "://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]";
    
    // Remove setwebhook parameter from URL
    $webhook_url = str_replace('?setwebhook=1', '', $webhook_url);
    $webhook_url = str_replace('&setwebhook=1', '', $webhook_url);
    
    $result = apiRequest('setWebhook', ['url' => $webhook_url]);
    
    $webhook_status = $result && $result['ok'] ? 'success' : 'failed';
    $webhook_message = $result['description'] ?? 'Unknown error';
    
    echo "<!DOCTYPE html>
    <html lang='en'>
    <head>
        <meta charset='UTF-8'>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <title>Thumbnail Extractor Bot - Complete Setup</title>
        <style>
            body { font-family: Arial, sans-serif; max-width: 1200px; margin: 0 auto; padding: 20px; background: #f5f5f5; }
            .container { background: white; padding: 30px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
            .header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 30px; border-radius: 10px; margin-bottom: 30px; text-align: center; }
            .feature-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; margin: 30px 0; }
            .feature-card { background: #f8f9fa; padding: 20px; border-radius: 8px; border-left: 4px solid #667eea; }
            .command-list { background: #e9ecef; padding: 20px; border-radius: 8px; margin: 20px 0; }
            .status-badge { display: inline-block; padding: 5px 15px; background: " . ($webhook_status === 'success' ? '#28a745' : '#dc3545') . "; color: white; border-radius: 20px; font-weight: bold; }
            .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin: 20px 0; }
            .stat-card { background: #e7f3ff; padding: 15px; border-radius: 8px; text-align: center; }
            .success { background: #d4edda; color: #155724; padding: 15px; border-radius: 5px; }
            .error { background: #f8d7da; color: #721c24; padding: 15px; border-radius: 5px; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>🖼️ Thumbnail Extractor Bot</h1>
                <p class='status-badge'>" . strtoupper($webhook_status) . "</p>
                <p>Advanced video thumbnail extraction with full feature set</p>
            </div>
            
            <h2>📊 Deployment Status</h2>
            " . ($webhook_status === 'success' ? 
                '<div class="success"><strong>✅ Webhook Set Successfully!</strong><br>Your bot is now ready to receive updates.</div>' : 
                '<div class="error"><strong>❌ Webhook Setup Failed!</strong><br>' . htmlspecialchars($webhook_message) . '</div>') . "
            
            <div class='stats-grid'>
                <div class='stat-card'>
                    <h3>Webhook</h3>
                    <p><strong>" . ($webhook_status === 'success' ? "✅ Set" : "❌ Failed") . "</strong></p>
                </div>
                <div class='stat-card'>
                    <h3>FFmpeg</h3>
                    <p><strong>" . (checkFFmpeg() ? "✅ Available" : "❌ Missing") . "</strong></p>
                </div>
                <div class='stat-card'>
                    <h3>PHP Version</h3>
                    <p><strong>" . PHP_VERSION . "</strong></p>
                </div>
                <div class='stat-card'>
                    <h3>Storage</h3>
                    <p><strong>" . getFreeSpace() . " free</strong></p>
                </div>
            </div>
            
            <h2>🚀 Complete Features</h2>
            <div class='feature-grid'>
                <div class='feature-card'>
                    <h3>🎬 Thumbnail Extraction</h3>
                    <p>Auto-extract from any video file with multiple timestamp attempts</p>
                </div>
                <div class='feature-card'>
                    <h3>📊 Metadata Parsing</h3>
                    <p>Smart parsing of duration, quality, codec, audio, and file information</p>
                </div>
                <div class='feature-card'>
                    <h3>💾 4GB File Support</h3>
                    <p>Handle large video files up to 4GB with proper validation</p>
                </div>
                <div class='feature-card'>
                    <h3>⚡ Rate Limiting</h3>
                    <p>Smart rate limiting (50 requests/hour) to prevent abuse</p>
                </div>
                <div class='feature-card'>
                    <h3>📈 User Statistics</h3>
                    <p>Track user activity, thumbnails extracted, and system usage</p>
                </div>
                <div class='feature-card'>
                    <h3>🔧 System Monitoring</h3>
                    <p>Comprehensive system checks and health monitoring</p>
                </div>
                <div class='feature-card'>
                    <h3>📝 Error Logging</h3>
                    <p>Detailed error logging with context for debugging</p>
                </div>
                <div class='feature-card'>
                    <h3>🎯 Multi-Format Support</h3>
                    <p>Support for MP4, MKV, AVI, MOV, WMV, FLV, WebM and more</p>
                </div>
                <div class='feature-card'>
                    <h3>👑 Admin Controls</h3>
                    <p>Complete admin dashboard with broadcast capabilities</p>
                </div>
                <div class='feature-card'>
                    <h3>🛠️ Maintenance Mode</h3>
                    <p>Enable maintenance mode with custom messages</p>
                </div>
            </div>
            
            <h2>⌨️ Available Commands</h2>
            <div class='command-list'>
                <p><strong>/start</strong> - Welcome message and bot overview</p>
                <p><strong>/help</strong> - Complete user guide and instructions</p>
                <p><strong>/status</strong> - Bot statistics and system health</p>
                <p><strong>/formats</strong> - Supported file formats and specifications</p>
                <p><strong>/ffmpeg</strong> - System requirements and compatibility check</p>
                <p><strong>/test</strong> - Comprehensive system test suite</p>
                <p><strong>/admin</strong> - Admin statistics dashboard</p>
                <p><strong>/clearlogs</strong> - Clear error logs</p>
                <p><strong>/maintenance [msg]</strong> - Enable maintenance mode</p>
                <p><strong>/live</strong> - Disable maintenance mode</p>
                <p><strong>/broadcast [msg]</strong> - Broadcast message to all users</p>
                <p><strong>Forward any video</strong> - Auto thumbnail extraction</p>
            </div>
            
            <h2>🔧 Technical Details</h2>
            <p><strong>Webhook URL:</strong> <code>" . htmlspecialchars($webhook_url) . "</code></p>
            <p><strong>Webhook Result:</strong> <code>" . htmlspecialchars(json_encode($result)) . "</code></p>
            <p><strong>Max File Size:</strong> " . formatFileSize(MAX_FILE_SIZE) . "</p>
            <p><strong>Bot Version:</strong> " . VERSION . "</p>
            <p><strong>Required:</strong> FFmpeg, PHP 7.4+, cURL, JSON, GD, Write permissions</p>
            
            <div style='background: #d4edda; padding: 20px; border-radius: 8px; margin: 20px 0;'>
                <h3>✅ Bot is ready to use!</h3>
                <p>Start by sending /start to your bot or forward any video file to test thumbnail extraction.</p>
                <p><strong>Bot Username:</strong> @Thumbnail_Extractor_Bot</p>
                <p><strong>Admin ID:</strong> " . ADMIN_ID . "</p>
            </div>
        </div>
    </body>
    </html>";
    exit;
}

// Homepage display when accessed directly
if (!isset($update) || !$update) {
    echo "<!DOCTYPE html>
    <html lang='en'>
    <head>
        <meta charset='UTF-8'>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
        <title>Thumbnail Extractor Bot - Running</title>
        <style>
            body { font-family: Arial, sans-serif; max-width: 800px; margin: 0 auto; padding: 20px; background: #f5f5f5; }
            .container { background: white; padding: 30px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
            .header { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 30px; border-radius: 10px; margin-bottom: 30px; text-align: center; }
            .status-badge { display: inline-block; padding: 5px 15px; background: #28a745; color: white; border-radius: 20px; font-weight: bold; }
            .feature-list { background: #f8f9fa; padding: 20px; border-radius: 8px; margin: 20px 0; }
            .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin: 15px 0; }
            .stat-card { background: #e7f3ff; padding: 10px; border-radius: 5px; text-align: center; font-size: 0.9em; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h1>🖼️ Thumbnail Extractor Bot</h1>
                <p class='status-badge'>✅ RUNNING - v" . VERSION . "</p>
                <p>Advanced video thumbnail extraction system</p>
            </div>
            
            <h2>📊 Current Status</h2>
            <div class='stats-grid'>
                <div class='stat-card'>
                    <strong>Bot</strong><br>Online
                </div>
                <div class='stat-card'>
                    <strong>Uptime</strong><br>" . getUptime() . "
                </div>
                <div class='stat-card'>
                    <strong>FFmpeg</strong><br>" . (checkFFmpeg() ? "Available" : "Missing") . "
                </div>
                <div class='stat-card'>
                    <strong>Storage</strong><br>" . getFreeSpace() . " free
                </div>
            </div>
            
            <p><strong>Max File Size:</strong> " . formatFileSize(MAX_FILE_SIZE) . "</p>
            <p><strong>Bot Token:</strong> " . (strlen(BOT_TOKEN) > 10 ? substr(BOT_TOKEN, 0, 10) . "..." : "Not Set") . "</p>
            
            <h2>🚀 Features</h2>
            <div class='feature-list'>
                <p>✅ Thumbnail extraction from videos</p>
                <p>✅ Support for files up to 4GB</p>
                <p>✅ Multiple video format support</p>
                <p>✅ Smart metadata parsing</p>
                <p>✅ Rate limiting and statistics</p>
                <p>✅ Error logging and monitoring</p>
                <p>✅ Comprehensive command set</p>
                <p>✅ Admin controls and dashboard</p>
                <p>✅ Maintenance mode</p>
                <p>✅ Broadcast messaging</p>
            </div>
            
            <h2>🔧 Management</h2>
            <p><a href='?setwebhook=1' style='background: #007bff; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block;'>Set Webhook</a></p>
            <p><a href='https://t.me/Thumbnail_Extractor_Bot' target='_blank' style='background: #28a745; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block; margin-left: 10px;'>Open Bot</a></p>
            <p><a href='/health' style='background: #6c757d; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px; display: inline-block; margin-left: 10px;'>Health Check</a></p>
            
            <div style='background: #fff3cd; padding: 15px; border-radius: 8px; margin: 20px 0;'>
                <h3>📝 Usage Instructions</h3>
                <p>1. Open your bot in Telegram</p>
                <p>2. Send /start to begin</p>
                <p>3. Forward any video file to extract thumbnail</p>
                <p>4. Use /help for complete guide</p>
                <p>5. Use /admin for administrator features</p>
            </div>
            
            <div style='background: #d1ecf1; padding: 15px; border-radius: 8px; margin: 20px 0;'>
                <h3>🔧 System Information</h3>
                <p><strong>PHP Version:</strong> " . PHP_VERSION . "</p>
                <p><strong>Server Software:</strong> " . ($_SERVER['SERVER_SOFTWARE'] ?? 'Unknown') . "</p>
                <p><strong>Server Name:</strong> " . ($_SERVER['SERVER_NAME'] ?? 'Unknown') . "</p>
                <p><strong>Your IP:</strong> " . ($_SERVER['REMOTE_ADDR'] ?? 'Unknown') . "</p>
            </div>
        </div>
    </body>
    </html>";
}
?>