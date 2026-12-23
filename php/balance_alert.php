<?php
/**
 * Low-balance alert for the DV Connect OTP SMS API.
 * https://dvconnect.in/otp-sms.php
 *
 * Run it from cron, for example every 30 minutes:
 *   0,30 * * * * DV_OTP_API_KEY=your-key OTP_ALERT_THRESHOLD=500 php /path/to/balance_alert.php
 *
 * Environment variables:
 *   DV_OTP_API_KEY        (required) your OTP API key, from the client area
 *   OTP_ALERT_THRESHOLD   (optional) alert when the balance is below this number, default 200
 *   OTP_ALERT_WEBHOOK_URL (optional) HTTPS URL that receives a JSON POST when the balance is low
 *                          (for example an incoming webhook of your chat or monitoring tool)
 *
 * Exit codes: 0 = balance OK, 1 = API or network error, 2 = balance is low.
 */

const DV_BALANCE_URL = 'https://dvhosting.in/otp_count_api.php';

function dv_otp_balance(string $apiKey): array
{
    $ch = curl_init(DV_BALANCE_URL . '?' . http_build_query(['api_key' => $apiKey]));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,   // keep certificate checks on
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body  = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        return ['return' => false, 'message' => 'Network error: ' . $error];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['return' => false, 'message' => 'Unexpected response'];
    }
    return $data;
}

function post_alert(string $webhookUrl, array $payload): bool
{
    if (stripos($webhookUrl, 'https://') !== 0) {
        fwrite(STDERR, "OTP_ALERT_WEBHOOK_URL must start with https://\n");
        return false;
    }
    $ch = curl_init($webhookUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $ok   = curl_exec($ch) !== false;
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $ok && $code >= 200 && $code < 300;
}

if (PHP_SAPI === 'cli' && realpath($argv[0]) === __FILE__) {
    $apiKey = getenv('DV_OTP_API_KEY');
    if (!$apiKey) {
        fwrite(STDERR, "Set DV_OTP_API_KEY first\n");
        exit(1);
    }
    $threshold = filter_var(getenv('OTP_ALERT_THRESHOLD') ?: 200, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($threshold === false) {
        fwrite(STDERR, "OTP_ALERT_THRESHOLD must be a whole number\n");
        exit(1);
    }

    $data = dv_otp_balance($apiKey);
    if (empty($data['return']) || !isset($data['sms_count'])) {
        fwrite(STDERR, 'Balance check failed: ' . ($data['message'] ?? 'unknown') . "\n");
        exit(1);
    }

    $left = (int) $data['sms_count'];
    if ($left >= $threshold) {
        echo "OK: {$left} OTP SMS left (alert below {$threshold})\n";
        exit(0);
    }

    $text = "OTP SMS balance is low: {$left} left (alert below {$threshold}). Top up at https://dvconnect.in/otp-sms.php";
    echo $text . "\n";

    $webhook = getenv('OTP_ALERT_WEBHOOK_URL');
    if ($webhook && !post_alert($webhook, ['text' => $text, 'sms_count' => $left, 'threshold' => $threshold])) {
        fwrite(STDERR, "Could not deliver the alert to the webhook\n");
    }
    exit(2);
}
