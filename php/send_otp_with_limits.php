<?php
/**
 * Example endpoint: send an OTP only when the resend limits allow it.
 *
 * POST mobile=9876543210 to this script. It answers with JSON.
 * Needs: PHP 8+, the curl and pdo_sqlite extensions, DV_OTP_API_KEY in the environment.
 * The send call is the same one as in https://github.com/dvgroup-code/otp-sms-api-examples
 */

declare(strict_types=1);
require __DIR__ . '/OtpRateLimiter.php';

header('Content-Type: application/json');

function reply(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['ok' => false, 'error' => 'Use POST']);
}

$apiKey = getenv('DV_OTP_API_KEY');
if (!$apiKey) {
    reply(500, ['ok' => false, 'error' => 'Server is not configured']);
}

$mobile = preg_replace('/\D/', '', (string) ($_POST['mobile'] ?? ''));
if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
    reply(422, ['ok' => false, 'error' => 'Enter a valid 10-digit Indian mobile number']);
}
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

// Keep the database file outside the public web folder.
$db      = new PDO('sqlite:' . (getenv('OTP_LIMIT_DB') ?: __DIR__ . '/../otp_limits.sqlite'));
$limiter = new OtpRateLimiter($db);

$check = $limiter->check($mobile, $ip);
if (!$check['allowed']) {
    header('Retry-After: ' . $check['retry_after']);
    reply(429, ['ok' => false, 'error' => $check['reason'], 'retry_after' => $check['retry_after']]);
}

$otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

$ch = curl_init('https://dvhosting.in/api-sms-v3.php?' . http_build_query([
    'api_key' => $apiKey,
    'number'  => $mobile,
    'otp'     => $otp,
]));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

// Count the attempt even if it failed, so a broken network can't be used to bypass the limits.
$limiter->record($mobile, $ip);

if ($body === false || $code !== 200) {
    error_log('OTP send failed, HTTP ' . $code);
    reply(502, ['ok' => false, 'error' => 'Could not send the code. Please try again shortly.']);
}

// Store only a hash of the code, with an expiry time (5 minutes is common).
session_start();
$_SESSION['otp_hash']    = password_hash($otp, PASSWORD_DEFAULT);
$_SESSION['otp_mobile']  = $mobile;
$_SESSION['otp_expires'] = time() + 300;
$_SESSION['otp_tries']   = 0;

reply(200, ['ok' => true, 'resend_after' => 60]);
