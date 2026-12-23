"""Resend limits for OTP, backed by SQLite (Python 3.8+, standard library only).

Rules (change them when you create the limiter):
  - one OTP per mobile number every 60 seconds (resend cooldown)
  - at most 5 OTPs per mobile number per hour
  - at most 20 OTPs per IP address per hour

Check BEFORE calling the SMS API, so blocked requests cost you nothing.
"""
import sqlite3
import time
from typing import Optional


class OtpRateLimiter:
    def __init__(self, db_path: str = "otp_limits.sqlite", cooldown_seconds: int = 60,
                 max_per_number_per_hour: int = 5, max_per_ip_per_hour: int = 20):
        self.db = sqlite3.connect(db_path, timeout=5)
        self.cooldown = cooldown_seconds
        self.max_per_number = max_per_number_per_hour
        self.max_per_ip = max_per_ip_per_hour
        with self.db:
            self.db.execute(
                "CREATE TABLE IF NOT EXISTS otp_send_log ("
                " mobile TEXT NOT NULL, ip TEXT NOT NULL, sent_at INTEGER NOT NULL)"
            )
            self.db.execute("CREATE INDEX IF NOT EXISTS idx_mobile ON otp_send_log (mobile, sent_at)")
            self.db.execute("CREATE INDEX IF NOT EXISTS idx_ip ON otp_send_log (ip, sent_at)")

    def _one(self, sql: str, params: tuple):
        return self.db.execute(sql, params).fetchone()[0]

    @staticmethod
    def _deny(seconds: int, reason: str) -> dict:
        return {"allowed": False, "retry_after": max(1, int(seconds)), "reason": reason}

    def check(self, mobile: str, ip: str, now: Optional[int] = None) -> dict:
        """Return {"allowed": True} or {"allowed": False, "retry_after": s, "reason": text}."""
        now = int(now if now is not None else time.time())
        hour_ago = now - 3600

        last = self._one("SELECT MAX(sent_at) FROM otp_send_log WHERE mobile = ?", (mobile,))
        if last is not None and now - last < self.cooldown:
            return self._deny(self.cooldown - (now - last), "Please wait before asking for a new code.")

        count = self._one("SELECT COUNT(*) FROM otp_send_log WHERE mobile = ? AND sent_at > ?", (mobile, hour_ago))
        if count >= self.max_per_number:
            oldest = self._one("SELECT MIN(sent_at) FROM otp_send_log WHERE mobile = ? AND sent_at > ?",
                               (mobile, hour_ago))
            return self._deny(oldest + 3600 - now, "Too many codes for this number. Try again later.")

        count = self._one("SELECT COUNT(*) FROM otp_send_log WHERE ip = ? AND sent_at > ?", (ip, hour_ago))
        if count >= self.max_per_ip:
            oldest = self._one("SELECT MIN(sent_at) FROM otp_send_log WHERE ip = ? AND sent_at > ?", (ip, hour_ago))
            return self._deny(oldest + 3600 - now, "Too many requests from your network. Try again later.")

        return {"allowed": True}

    def record(self, mobile: str, ip: str, now: Optional[int] = None) -> None:
        """Call this only after the SMS API request was made."""
        now = int(now if now is not None else time.time())
        with self.db:
            self.db.execute("INSERT INTO otp_send_log (mobile, ip, sent_at) VALUES (?, ?, ?)", (mobile, ip, now))

    def purge(self, now: Optional[int] = None) -> None:
        """Delete rows older than a day."""
        now = int(now if now is not None else time.time())
        with self.db:
            self.db.execute("DELETE FROM otp_send_log WHERE sent_at < ?", (now - 86400,))
