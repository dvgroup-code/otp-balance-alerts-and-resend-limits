<?php
/**
 * Resend limits for OTP: a small rate limiter backed by PDO (SQLite or MySQL).
 *
 * Rules (change them in the constructor):
 *   - one OTP per mobile number every 60 seconds (resend cooldown)
 *   - at most 5 OTPs per mobile number per hour
 *   - at most 20 OTPs per IP address per hour (stops one bot cycling through numbers)
 *
 * Every check is done BEFORE you call the SMS API, so blocked requests cost you nothing.
 */

final class OtpRateLimiter
{
    private PDO $db;
    private int $cooldownSeconds;
    private int $maxPerNumberPerHour;
    private int $maxPerIpPerHour;

    public function __construct(PDO $db, int $cooldownSeconds = 60, int $maxPerNumberPerHour = 5, int $maxPerIpPerHour = 20)
    {
        $this->db                  = $db;
        $this->cooldownSeconds     = $cooldownSeconds;
        $this->maxPerNumberPerHour = $maxPerNumberPerHour;
        $this->maxPerIpPerHour     = $maxPerIpPerHour;

        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS otp_send_log (
                mobile  VARCHAR(10) NOT NULL,
                ip      VARCHAR(45) NOT NULL,
                sent_at INTEGER     NOT NULL
            )'
        );
    }

    /**
     * Returns ['allowed' => true] or ['allowed' => false, 'retry_after' => seconds, 'reason' => text].
     */
    public function check(string $mobile, string $ip, ?int $now = null): array
    {
        $now     = $now ?? time();
        $hourAgo = $now - 3600;

        // 1. Resend cooldown for this number
        $last = $this->scalar('SELECT MAX(sent_at) FROM otp_send_log WHERE mobile = ?', [$mobile]);
        if ($last !== null && $now - (int) $last < $this->cooldownSeconds) {
            return $this->deny($this->cooldownSeconds - ($now - (int) $last), 'Please wait before asking for a new code.');
        }

        // 2. Hourly cap for this number
        $count = (int) $this->scalar('SELECT COUNT(*) FROM otp_send_log WHERE mobile = ? AND sent_at > ?', [$mobile, $hourAgo]);
        if ($count >= $this->maxPerNumberPerHour) {
            $oldest = (int) $this->scalar('SELECT MIN(sent_at) FROM otp_send_log WHERE mobile = ? AND sent_at > ?', [$mobile, $hourAgo]);
            return $this->deny($oldest + 3600 - $now, 'Too many codes for this number. Try again later.');
        }

        // 3. Hourly cap for this IP address
        $count = (int) $this->scalar('SELECT COUNT(*) FROM otp_send_log WHERE ip = ? AND sent_at > ?', [$ip, $hourAgo]);
        if ($count >= $this->maxPerIpPerHour) {
            $oldest = (int) $this->scalar('SELECT MIN(sent_at) FROM otp_send_log WHERE ip = ? AND sent_at > ?', [$ip, $hourAgo]);
            return $this->deny($oldest + 3600 - $now, 'Too many requests from your network. Try again later.');
        }

        return ['allowed' => true];
    }

    /** Call this only after the SMS API request was made. */
    public function record(string $mobile, string $ip, ?int $now = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO otp_send_log (mobile, ip, sent_at) VALUES (?, ?, ?)');
        $stmt->execute([$mobile, $ip, $now ?? time()]);
    }

    /** Remove rows older than a day, e.g. from a daily cron job. */
    public function purge(?int $now = null): void
    {
        $stmt = $this->db->prepare('DELETE FROM otp_send_log WHERE sent_at < ?');
        $stmt->execute([($now ?? time()) - 86400]);
    }

    private function scalar(string $sql, array $params)
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    private function deny(int $retryAfter, string $reason): array
    {
        return ['allowed' => false, 'retry_after' => max(1, $retryAfter), 'reason' => $reason];
    }
}
