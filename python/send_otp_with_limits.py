"""Send an OTP only when the resend limits allow it (Python 3.8+, standard library only).

Usage:  DV_OTP_API_KEY=your-key python3 send_otp_with_limits.py 9876543210

The send call is the same one as in https://github.com/dvgroup-code/otp-sms-api-examples
In a web app, call send_with_limits() from your view and pass the visitor's IP address.
"""
import os
import re
import secrets
import sys
import urllib.error
import urllib.parse
import urllib.request

from rate_limiter import OtpRateLimiter

SEND_URL = "https://dvhosting.in/api-sms-v3.php"


def send_otp(mobile: str, otp: str, api_key: str) -> bool:
    query = urllib.parse.urlencode({"api_key": api_key, "number": mobile, "otp": otp})
    with urllib.request.urlopen(f"{SEND_URL}?{query}", timeout=15) as res:
        res.read()
        return res.status == 200


def send_with_limits(mobile: str, ip: str, api_key: str, limiter: OtpRateLimiter) -> dict:
    if not re.fullmatch(r"[6-9]\d{9}", mobile):
        return {"ok": False, "error": "Enter a valid 10-digit Indian mobile number"}

    check = limiter.check(mobile, ip)
    if not check["allowed"]:
        return {"ok": False, "error": check["reason"], "retry_after": check["retry_after"]}

    otp = f"{secrets.randbelow(1_000_000):06d}"
    try:
        sent = send_otp(mobile, otp, api_key)
    except (urllib.error.URLError, TimeoutError):
        sent = False
    limiter.record(mobile, ip)  # count the attempt either way

    if not sent:
        return {"ok": False, "error": "Could not send the code. Please try again shortly."}
    # Store a hash of `otp` with a 5-minute expiry in your session or database,
    # then compare the user's input with hmac.compare_digest().
    return {"ok": True, "resend_after": 60}


if __name__ == "__main__":
    key = os.environ.get("DV_OTP_API_KEY") or sys.exit("Set DV_OTP_API_KEY first")
    if len(sys.argv) != 2:
        sys.exit("Usage: python3 send_otp_with_limits.py <10-digit mobile>")
    print(send_with_limits(sys.argv[1], "127.0.0.1", key, OtpRateLimiter()))
