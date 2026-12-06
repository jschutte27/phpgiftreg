<?php
// This program is free software; you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation; either version 2 of the License, or
// (at your option) any later version.

// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.

// You should have received a copy of the GNU General Public License
// along with this program; if not, write to the Free Software
// Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA

require_once(dirname(__FILE__) . "/config.php");

/**
 * Whether the site is being served over HTTPS, for the session cookie's
 * Secure flag and HSTS.
 *
 * BASE_URL is authoritative when set: an https:// BASE_URL means the cookie is
 * always Secure, even behind a reverse proxy that terminates TLS (where PHP
 * itself only sees plain HTTP). Without BASE_URL, fall back to what the
 * request reports. (X-Forwarded-Proto can be forged, but forging it only makes
 * the forger's own cookie stricter.)
 */
function isHttpsRequest() {
	$base = getConfiguredBaseUrl();
	if ($base != "") {
		return stripos($base, "https://") === 0;
	}
	if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
		return true;
	}
	return strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

/**
 * The configured public base URL of the application (BASE_URL), without a
 * trailing slash, or "" if it hasn't been configured.
 */
function getConfiguredBaseUrl() {
	$opt = getGlobalOptions();
	return rtrim($opt["base_url"] ?? "", "/");
}

/**
 * Build an absolute URL for redirects within the app.
 *
 * Uses BASE_URL when configured. Otherwise falls back to deriving the host from
 * the request, which is fine for redirecting the requester back to themselves
 * but must never be used for links sent to other people (see getEmailUrl()).
 */
function getFullPath($url) {
	$base = getConfiguredBaseUrl();
	if ($base != "") {
		return $base . "/" . $url;
	}

	// Check for X-Forwarded-Proto header (indicates HTTPS behind reverse proxy)
	$scheme = "http://";
	if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
		$scheme = $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https' ? "https://" : "http://";
	} else if ($_SERVER["SERVER_PORT"] == "443") {
		$scheme = "https://";
	}
	
	// Check for X-Forwarded-Host header (original host behind reverse proxy)
	$host = $_SERVER["HTTP_HOST"];
	if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
		$host = $_SERVER['HTTP_X_FORWARDED_HOST'];
	}
	
	$fp = $scheme . $host;
	$dir = dirname($_SERVER["PHP_SELF"]);
	if ($dir != "/")
		$fp .= $dir;
	$fp .= "/" . $url;
	return $fp;
}

/**
 * Build an absolute URL to put in an e-mail (password reset links, etc.).
 *
 * Only BASE_URL is trusted here: the Host and X-Forwarded-Host headers are
 * attacker-controlled, so deriving the link from them would let anyone get a
 * victim's reset token e-mailed to them pointing at the attacker's site.
 *
 * @return string|null The URL, or null if BASE_URL isn't configured.
 */
function getEmailUrl($url) {
	$base = getConfiguredBaseUrl();
	if ($base == "") {
		error_log("BASE_URL is not configured; refusing to build an e-mail link from request headers.");
		return null;
	}
	return $base . "/" . $url;
}

/**
 * Start a secure session with proper configuration
 * This ensures all pages use the same session settings
 */
function startSecureSession($opt = null) {
	// Only configure and start if session hasn't been started yet
	if (session_status() === PHP_SESSION_NONE) {
		configureSecureSession($opt);
		session_start();
	}
	enforceSessionTimeout($opt);
}

/**
 * Log the user out once SESSION_TIMEOUT seconds have passed since login.
 * The cookie lifetime alone isn't enough: a client can keep presenting an
 * old session cookie, so the limit has to be checked on the server.
 * @param array $opt Configuration options array
 */
function enforceSessionTimeout($opt = null) {
	$sessionTimeout = 3600;
	if ($opt && isset($opt['session_timeout'])) {
		$sessionTimeout = (int)$opt['session_timeout'];
	}
	if ($sessionTimeout <= 0 || !isset($_SESSION['userid'])) {
		return;
	}
	if (!isset($_SESSION['login_time']) || time() - $_SESSION['login_time'] > $sessionTimeout) {
		$_SESSION = array();
		session_regenerate_id(true);
	}
}

function jsEscape($s) {
	return str_replace("\"","\\u0022",str_replace("'","\\'",str_replace("\r\n","\\r\\n",$s)));
}

function adjustAllocQuantity($itemid, $userid, $bought, $adjust, $dbh, $opt) {
	$howmany = getExistingQuantity($itemid, $userid, $bought, $dbh, $opt);
	if ($howmany == 0) {
		if ($adjust < 0) {
			// can't subtract anything from 0.
			return 0;
		}
		else {
			$stmt = $dbh->prepare("INSERT INTO {$opt["table_prefix"]}allocs(itemid,userid,bought,quantity) VALUES(?, ?, ?, ?)");
			$stmt->bindParam(1, $itemid, PDO::PARAM_INT);
			$stmt->bindParam(2, $userid, PDO::PARAM_INT);
			$stmt->bindParam(3, $bought, PDO::PARAM_BOOL);
			$stmt->bindParam(4, $adjust, PDO::PARAM_INT);
			$stmt->execute();
			return $howmany;
		}
	}
	else {
		/* figure out the real amount to adjust by, in case someone claims to have
			received 3 of something from a buyer when they only bought 2. */
		if ($adjust < 0) {
			if (abs($adjust) > $howmany)
				$actual = -$howmany;
			else
				$actual = $adjust;
		}
		else {
			$actual = $adjust;
		}
		
		if ($howmany + $actual == 0) {
			$stmt = $dbh->prepare("DELETE FROM {$opt["table_prefix"]}allocs WHERE itemid = ? AND userid = ? AND bought = ?");
			$stmt->bindParam(1, $itemid, PDO::PARAM_INT);
			$stmt->bindParam(2, $userid, PDO::PARAM_INT);
			$stmt->bindParam(3, $bought, PDO::PARAM_BOOL);
			$stmt->execute();
		}
		else {
			$stmt = $dbh->prepare("UPDATE {$opt["table_prefix"]}allocs " .
					"SET quantity = quantity + ? " .	// because "quantity + -5" is okay.
					"WHERE itemid = ? AND userid = ? AND bought = ?");
			$stmt->bindParam(1, $actual, PDO::PARAM_INT);
			$stmt->bindParam(2, $itemid, PDO::PARAM_INT);
			$stmt->bindParam(3, $userid, PDO::PARAM_INT);
			$stmt->bindParam(4, $bought, PDO::PARAM_BOOL);
			$stmt->execute();
		}
		return $actual;
	}
}

function getExistingQuantity($itemid, $userid, $bought, $dbh, $opt) {
	$stmt = $dbh->prepare("SELECT quantity FROM {$opt["table_prefix"]}allocs WHERE bought = ? AND userid = ? AND itemid = ?");
	$stmt->bindParam(1, $bought, PDO::PARAM_BOOL);
	$stmt->bindParam(2, $userid, PDO::PARAM_INT);
	$stmt->bindParam(3, $itemid, PDO::PARAM_INT);
	$stmt->execute();
	if ($row = $stmt->fetch()) {
		return $row["quantity"];
	}
	else {
		return 0;
	}
}

function processSubscriptions($publisher, $action, $itemdesc, $dbh, $opt) {
	// join the users table as a cheap way to get the guy's name without having to pass it in.
	$stmt = $dbh->prepare("SELECT subscriber, fullname FROM subscriptions sub INNER JOIN users u ON u.userid = sub.publisher WHERE publisher = ? AND (last_notified IS NULL OR DATE_ADD(last_notified, INTERVAL {$opt["notify_threshold_minutes"]} MINUTE) < NOW())");
	$stmt->bindParam(1, $publisher, PDO::PARAM_INT);
	$stmt->execute();

	$msg = "";
	while ($row = $stmt->fetch()) {
		if ($msg == "") {
			// same message for each user but we need the fullname from the first row before we can assemble it.
			if ($action == "insert") {
				$msg = $row["fullname"] . " has added the item \"$itemdesc\" to their list.";
			}
			else if ($action == "update") {
				$msg = $row["fullname"] . " has updated the item \"$itemdesc\" on their list.";
			}
			else if ($action == "delete") {
				$msg = $row["fullname"] . " has deleted the item \"$itemdesc\" from their list.";
			}
			$msg .= "\r\n\r\nYou are receiving this message because you are subscribed to their updates.  You will not receive another message for their updates for the next " . $opt["notify_threshold_minutes"] . " minutes.";
		}
		sendMessage($publisher, $row["subscriber"], $msg, $dbh, $opt);

		// stamp the subscription.
		$stmt2 = $dbh->prepare("UPDATE subscriptions SET last_notified = NOW() WHERE publisher = ? AND subscriber = ?");
		$stmt2->bindParam(1, $publisher, PDO::PARAM_INT);
		$stmt2->bindParam(2, $row["subscriber"], PDO::PARAM_INT);
		$stmt2->execute();
	}
}

function sendMessage($sender, $recipient, $message, $dbh, $opt) {
	$stmt = $dbh->prepare("INSERT INTO {$opt["table_prefix"]}messages(sender,recipient,message,created) VALUES(?, ?, ?, ?)");
	$stmt->bindParam(1, $sender, PDO::PARAM_INT);
	$stmt->bindParam(2, $recipient, PDO::PARAM_INT);
	$stmt->bindParam(3, $message, PDO::PARAM_STR);
	$stmt->bindValue(4, date("Y-m-d"), PDO::PARAM_STR);
	$stmt->execute();
	
	// determine if e-mail must be sent.
	$stmt = $dbh->prepare("SELECT ur.email_msgs, ur.email AS remail, us.fullname, us.email AS semail FROM {$opt["table_prefix"]}users ur " .
			"INNER JOIN {$opt["table_prefix"]}users us ON us.userid = ? " .
			"WHERE ur.userid = ?");
	$stmt->bindParam(1, $sender, PDO::PARAM_INT);
	$stmt->bindParam(2, $recipient, PDO::PARAM_INT);
	$stmt->execute();
	if ($row = $stmt->fetch()) {
		if ($row["email_msgs"] == 1) {
			// Use MailService for reliable email delivery
			require_once(dirname(__FILE__) . "/MailService.class.php");
			$mailService = new MailService($opt);
			
			$emailSubject = "Gift Registry message from " . $row["fullname"];
			$emailBody = $row["fullname"] . " <" . $row["semail"] . "> sends:\r\n\r\n" . $message;
			
			$mailSent = $mailService->send($row["remail"], $emailSubject, $emailBody);
			
			if (!$mailSent) {
				error_log("Failed to send message notification email to " . $row["remail"]);
			}
		}
	}
	else {
		die("recipient doesn't exist");
	}
}

function generatePassword($opt) {
	//* borrowed from hitech-password.php - a PHP Message board script
	//* (c) Hitech Scripts 2003
	//* For more information, visit http://www.hitech-scripts.com
	//* modified for phpgiftreg by Chris Clonch
	if ($opt["password_length"] > 10) {
		$length = $opt["password_length"];
	} else {
		$length = 10;
	}
	$bytes = random_bytes($length);
	$newstring = bin2hex($bytes); // Or base64_encode($bytes);
	$hash = password_hash($newstring, PASSWORD_BCRYPT);

	return [$newstring, $hash];
}

/**
 * Create a single-use link that lets $userid choose a password
 * (reset-password.php). Used for "forgot password", admin resets and new
 * accounts, so passwords are never sent by e-mail.
 *
 * Returns null without creating a token if BASE_URL isn't configured
 * (e-mail links are only built from BASE_URL).
 */
function createPasswordLink($dbh, $opt, $userid, $validHours = 24) {
	if (getEmailUrl("") === null) {
		return null;
	}
	$token = bin2hex(random_bytes(32));
	$expiry = date('Y-m-d H:i:s', time() + $validHours * 3600);
	$stmt = $dbh->prepare("INSERT INTO {$opt["table_prefix"]}password_reset_tokens(userid, token, expires_at, used) VALUES(?, ?, ?, 0)");
	$stmt->bindValue(1, (int) $userid, PDO::PARAM_INT);
	$stmt->bindValue(2, $token, PDO::PARAM_STR);
	$stmt->bindValue(3, $expiry, PDO::PARAM_STR);
	$stmt->execute();
	return getEmailUrl("reset-password.php?token=" . urlencode($token));
}

/** How long the set-your-password link in a new-account e-mail stays valid. */
define('NEW_ACCOUNT_LINK_HOURS', 7 * 24);

/**
 * Body of the e-mail sent when an account becomes usable: username plus a
 * link to choose a password (never the password itself).
 */
function newAccountEmailBody($intro, $username, $setPasswordLink, $opt) {
	$body = $intro . "\r\n\r\n" .
		"Your username is " . $username . ".\r\n\r\n";
	if ($setPasswordLink !== null) {
		$body .= "Click the link below to choose your password:\r\n" .
			$setPasswordLink . "\r\n\r\n" .
			"This link will expire in " . (NEW_ACCOUNT_LINK_HOURS / 24) . " days. " .
			"After that, use the \"Forgot your password?\" link on the login page.\r\n";
	} else {
		$body .= "To choose your password, use the \"Forgot your password?\" link on the login page.\r\n";
	}
	if (!empty($opt["google_oauth_enabled"])) {
		$body .= "You can also sign in with Google using this e-mail address.\r\n";
	}
	return $body;
}

function formatPrice($price, $opt) {
	if ($price == 0.0 && $opt["hide_zero_price"])
		return "";
	else
		return $opt["currency_symbol"] . number_format($price,2,".",",");
}

function stampUser($userid, $dbh, $opt) {
	$stmt = $dbh->prepare("UPDATE {$opt["table_prefix"]}users SET list_stamp = NOW() WHERE userid = ?");
	$stmt->bindParam(1, $userid, PDO::PARAM_INT);
	$stmt->execute();
}

function deleteImageForItem($itemid, $dbh, $opt) {
	$stmt = $dbh->prepare("SELECT image_filename FROM {$opt["table_prefix"]}items WHERE itemid = ?");
	$stmt->bindParam(1, $itemid, PDO::PARAM_INT);
	$stmt->execute();
	if ($row = $stmt->fetch()) {
		if ($row["image_filename"] != "") {
			unlink($opt["image_subdir"] . "/" . $row["image_filename"]);
		}

		$stmt = $dbh->prepare("UPDATE {$opt["table_prefix"]}items SET image_filename = NULL WHERE itemid = ?");
		$stmt->bindParam(1, $itemid, PDO::PARAM_INT);
		$stmt->execute();
	}
}

function fixForJavaScript($s) {
	$s = htmlentities($s);
	$s = str_replace("'","\\'",$s);
	$s = str_replace("\r\n","<br />",$s);
	$s = str_replace("\n","<br />",$s);
	return $s;
}

/*
 * CSRF protection uses one random token per session (the OWASP "synchronizer
 * token" pattern). It is not rotated on every use, so several open tabs/forms
 * keep working; it is discarded at login and logout along with the session.
 */

/**
 * Get the session's CSRF token, generating one if it doesn't exist yet.
 * @return string The CSRF token
 */
function getCSRFToken() {
	if (session_status() == PHP_SESSION_NONE) {
		session_start();
	}

	if (empty($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}

	return $_SESSION['csrf_token'];
}

/**
 * Validate a submitted CSRF token against the session's token.
 * @param mixed $token The submitted token
 * @return bool True if the token is valid
 */
function validateCSRFToken($token) {
	if (session_status() == PHP_SESSION_NONE) {
		session_start();
	}

	if (empty($_SESSION['csrf_token']) || !is_string($token)) {
		return false;
	}

	return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Stop the request unless it is a POST carrying a valid CSRF token.
 * Call this before performing any action that changes data.
 */
function requireCSRF() {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !validateCSRFToken($_POST['csrf_token'] ?? null)) {
		http_response_code(403);
		die("Invalid request. Please go back, reload the page and try again.");
	}
}

/**
 * Resolve the action and parameters for a page that mixes read-only views
 * (GET) with data changes (POST).
 *
 * A POST must carry a valid CSRF token and its parameters come from $_POST.
 * A GET may only use one of the read-only actions, so a link on another site
 * can never trigger a change.
 *
 * @param array $readOnlyActions Actions that are allowed via GET.
 * @return array [$action, $input] where $input is $_POST or $_GET.
 */
function getActionRequest(array $readOnlyActions = ["", "edit"]) {
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		requireCSRF();
		return [$_POST["action"] ?? "", $_POST];
	}

	$action = $_GET["action"] ?? "";
	if (!in_array($action, $readOnlyActions, true)) {
		http_response_code(405);
		die("That action must be submitted from the application's own pages.");
	}
	return [$action, $_GET];
}

/**
 * Sanitize output to prevent XSS attacks
 * @param string $string The string to sanitize
 * @param bool $allowHTML Whether to allow basic HTML tags
 * @return string The sanitized string
 */
function sanitizeOutput($string, $allowHTML = false) {
	if ($allowHTML) {
		// Allow only safe HTML tags
		$allowedTags = '<p><br><strong><em><u><a><ul><ol><li>';
		$string = strip_tags($string, $allowedTags);
		// Additional filtering for allowed tags
		$string = preg_replace('/<a[^>]*href=["\']javascript:[^"\']*["\'][^>]*>/i', '<a>', $string);
	} else {
		$string = htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
	
	return $string;
}

/**
 * Secure session configuration
 * @param array $opt Configuration options array
 */
function configureSecureSession($opt = null) {
	// Get session timeout from config, default to 1 hour
	$sessionTimeout = 3600; // Default 1 hour
	if ($opt && isset($opt['session_timeout'])) {
		$sessionTimeout = (int)$opt['session_timeout'];
	}
	
	// Configure secure session settings
	ini_set('session.cookie_httponly', 1);
	ini_set('session.use_only_cookies', 1);
	ini_set('session.cookie_secure', isHttpsRequest() ? 1 : 0);
	ini_set('session.cookie_samesite', 'Lax');
	
	// Set session cookie parameters
	$cookieParams = [
		'lifetime' => $sessionTimeout,
		'path' => '/',
		'domain' => '', // Let PHP handle domain automatically
		'secure' => isHttpsRequest(),
		'httponly' => true,
		'samesite' => 'Lax'
	];
	
	session_set_cookie_params(lifetime_or_options: $cookieParams);
}

/**
 * Validate file upload security
 * @param array $file The $_FILES array element
 * @param array $allowedTypes Array of allowed MIME types
 * @param int $maxSize Maximum file size in bytes
 * @return array Array with 'valid' boolean and 'error' message
 */
function validateFileUpload($file, $allowedTypes = ['image/jpeg', 'image/png', 'image/gif'], $maxSize = 5242880) {
	$result = ['valid' => false, 'error' => ''];
	
	// Check if file was uploaded
	if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
		$result['error'] = 'File upload error occurred.';
		return $result;
	}
	
	// Check file size
	if ($file['size'] > $maxSize) {
		$result['error'] = 'File size exceeds maximum allowed size.';
		return $result;
	}
	
	// Verify MIME type
	$finfo = finfo_open(FILEINFO_MIME_TYPE);
	$mimeType = finfo_file($finfo, $file['tmp_name']);
	finfo_close($finfo);
	
	if (!in_array($mimeType, $allowedTypes)) {
		$result['error'] = 'File type not allowed.';
		return $result;
	}
	
	// Additional checks for images
	if (strpos($mimeType, 'image/') === 0) {
		$imageInfo = getimagesize($file['tmp_name']);
		if ($imageInfo === false) {
			$result['error'] = 'Invalid image file.';
			return $result;
		}
	}
	
	$result['valid'] = true;
	return $result;
}

/**
 * Generate safe filename for uploads
 * @param string $originalName The original filename
 * @return string Safe filename
 */
function generateSafeFilename($originalName) {
	$pathInfo = pathinfo($originalName);
	$extension = isset($pathInfo['extension']) ? strtolower($pathInfo['extension']) : '';
	
	// Generate random filename
	$filename = bin2hex(random_bytes(16));
	
	// Add extension if valid
	$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
	if (in_array($extension, $allowedExtensions)) {
		$filename .= '.' . $extension;
	}
	
	return $filename;
}

/**
 * Validate password meets minimum requirements
 * @param string $password The password to validate
 * @param array $opt Configuration options array
 * @return array Array with 'valid' boolean and 'error' message
 */
function validatePassword($password, $opt) {
	$result = ['valid' => false, 'error' => ''];
	
	$minLength = isset($opt['min_password_length']) ? (int)$opt['min_password_length'] : 8;
	
	if (strlen($password) < $minLength) {
		$result['error'] = "Password must be at least {$minLength} characters long.";
		return $result;
	}

	$result['valid'] = true;
	return $result;
}

// Security headers (and auth helpers) for every page that loads funcLib.
require_once(dirname(__FILE__) . "/security.php");
?>
