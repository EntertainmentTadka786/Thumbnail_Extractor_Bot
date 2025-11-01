<?php
header('Content-Type: text/plain');
http_response_code(200);

// Basic health checks
$checks = [
    'php_version' => version_compare(PHP_VERSION, '7.4.0', '>='),
    'ffmpeg' => false,
    'write_permissions' => is_writable('.'),
    'free_space' => disk_free_space("/") > 100 * 1024 * 1024 // 100MB
];

// Check FFmpeg
exec('ffmpeg -version 2>&1', $output, $return_code);
$checks['ffmpeg'] = $return_code === 0;

// Determine overall health
$healthy = !in_array(false, $checks, true);

if ($healthy) {
    echo "OK";
} else {
    http_response_code(503);
    echo "UNHEALTHY";
}
?>