<?php
/**
 * Security Configuration File
 *
 * Security headers and helpers for the PHP Gift Registry application.
 * Loaded from funcLib.php, so the headers are sent on every page.
 */

if (defined('SECURITY_CONFIG_LOADED')) {
    return;
}
define('SECURITY_CONFIG_LOADED', true);

/**
 * Security Headers Configuration
 */
function setSecurityHeaders() {
    if (headers_sent()) {
        return;
    }

    // Prevent clickjacking
    header('X-Frame-Options: DENY');

    // Prevent MIME type sniffing
    header('X-Content-Type-Options: nosniff');

    // The legacy XSS auditor is gone from modern browsers and could itself be
    // abused where it still exists; "0" is the current recommendation.
    header('X-XSS-Protection: 0');

    // Referrer Policy
    header('Referrer-Policy: strict-origin-when-cross-origin');

    // Content Security Policy. Allows the third-party origins the templates
    // actually use: jQuery from ajax.googleapis.com and the Lato web font that
    // bootstrap.css imports from Google Fonts. 'unsafe-inline' is still needed
    // for the inline <script> blocks and onClick handlers in the templates.
    header("Content-Security-Policy: default-src 'self'; " .
        "script-src 'self' 'unsafe-inline' https://ajax.googleapis.com; " .
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; " .
        "font-src 'self' https://fonts.gstatic.com; " .
        "img-src 'self' data:; " .
        "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

    // Only send over HTTPS in production
    if (isHttpsRequest()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/**
 * Start the session (with secure settings and timeout enforcement) and report
 * whether a user is logged in.
 * @param array $opt Configuration options array
 */
function validateSession($opt = null) {
    startSecureSession($opt);
    return isset($_SESSION['userid']);
}

/**
 * Require authentication for protected pages
 * @param array $opt Configuration options array
 */
function requireAuth($opt = null) {
    if (!validateSession($opt)) {
        header("Location: " . getFullPath("login.php"));
        exit;
    }
}

/**
 * Require admin privileges
 * @param array $opt Configuration options array
 */
function requireAdmin($opt = null) {
    requireAuth($opt);

    if (!isset($_SESSION['admin']) || $_SESSION['admin'] != 1) {
        header("Location: " . getFullPath("index.php?error=" . urlencode("Access denied. Admin privileges required.")));
        exit;
    }
}

/*
 * Rate limiting.
 *
 * Counts attempts per identifier (e.g. "login:<ip>:<username>") within a fixed
 * time window, in small JSON files in the temp directory. That keeps it
 * dependency-free, but the counts are per server: fine for this app's single
 * container, not shared across several web servers.
 * State is never unserialize()d, since the temp directory may be writable by
 * other processes.
 */

function rateLimitFile($identifier) {
    return sys_get_temp_dir() . '/giftreg_ratelimit_' . hash('sha256', $identifier);
}

/**
 * Read the current attempt count, treating an expired window as empty.
 * @return array [attempts, first_attempt]
 */
function readRateLimit($identifier, $timeWindow) {
    $file = rateLimitFile($identifier);
    if (is_file($file)) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data) && time() - (int) ($data['first_attempt'] ?? 0) <= $timeWindow) {
            return [(int) ($data['attempts'] ?? 0), (int) $data['first_attempt']];
        }
    }
    return [0, time()];
}

/**
 * Whether $identifier has used up its $maxAttempts within the window.
 */
function isRateLimited($identifier, $maxAttempts = 5, $timeWindow = 900) {
    [$attempts] = readRateLimit($identifier, $timeWindow);
    return $attempts >= $maxAttempts;
}

/**
 * Count one attempt against $identifier.
 */
function recordRateLimitAttempt($identifier, $timeWindow = 900) {
    [$attempts, $firstAttempt] = readRateLimit($identifier, $timeWindow);
    file_put_contents(rateLimitFile($identifier), json_encode([
        'attempts' => $attempts + 1,
        'first_attempt' => $firstAttempt
    ]), LOCK_EX);
}

/**
 * Forget all attempts for $identifier (e.g. after a successful login).
 */
function clearRateLimit($identifier) {
    $file = rateLimitFile($identifier);
    if (is_file($file)) {
        unlink($file);
    }
}

/**
 * Check-and-count in one step: returns false if rate limited, otherwise
 * records the attempt and returns true.
 */
function checkRateLimit($identifier, $maxAttempts = 5, $timeWindow = 900) {
    if (isRateLimited($identifier, $maxAttempts, $timeWindow)) {
        return false;
    }
    recordRateLimitAttempt($identifier, $timeWindow);
    return true;
}

/**
 * Log security events to the PHP error log (never to a file under the web
 * root, where it could be downloaded).
 */
function logSecurityEvent($event, $details = '', $severity = 'INFO') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $user = $_SESSION['userid'] ?? 'anonymous';
    // Strip control characters so logged values can't forge extra log lines.
    $clean = function ($s) { return preg_replace('/[\x00-\x1F\x7F]/', ' ', (string) $s); };

    error_log("[SECURITY] [$severity] " . $clean($event) . " | User: $user | IP: $ip | Details: " . $clean($details));
}

/**
 * Validate and sanitize uploaded files
 */
function validateUploadedFile($file, $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'], $maxSize = 5242880) {
    $result = validateFileUpload($file, $allowedTypes, $maxSize);

    if (!$result['valid']) {
        logSecurityEvent('FILE_UPLOAD_REJECTED', $result['error'], 'WARNING');
    }

    return $result;
}

// Initialize security headers on every request
setSecurityHeaders();
?>
