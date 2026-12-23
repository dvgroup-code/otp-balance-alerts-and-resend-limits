"""Low-balance alert for the DV Connect OTP SMS API (Python 3.8+, standard library only).

https://dvconnect.in/otp-sms.php

Run it from cron, for example every 30 minutes:
    0,30 * * * * DV_OTP_API_KEY=your-key OTP_ALERT_THRESHOLD=500 python3 /path/to/balance_alert.py

Environment variables:
    DV_OTP_API_KEY        (required) your OTP API key
    OTP_ALERT_THRESHOLD   (optional) alert below this balance, default 200
    OTP_ALERT_WEBHOOK_URL (optional) HTTPS URL that receives a JSON POST when the balance is low

Exit codes: 0 = balance OK, 1 = API or network error, 2 = balance is low.
"""
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request

BALANCE_URL = "https://dvhosting.in/otp_count_api.php"


def otp_balance(api_key: str) -> dict:
    query = urllib.parse.urlencode({"api_key": api_key})
    with urllib.request.urlopen(f"{BALANCE_URL}?{query}", timeout=15) as res:
        try:
            return json.loads(res.read().decode())
        except ValueError:
            return {"return": False, "message": "Unexpected response"}


def post_alert(webhook_url: str, payload: dict) -> bool:
    if not webhook_url.startswith("https://"):
        print("OTP_ALERT_WEBHOOK_URL must start with https://", file=sys.stderr)
        return False
    req = urllib.request.Request(
        webhook_url,
        data=json.dumps(payload).encode(),
        headers={"Content-Type": "application/json"},
        method="POST",
    )
    with urllib.request.urlopen(req, timeout=10) as res:
        return 200 <= res.status < 300


def main() -> int:
    api_key = os.environ.get("DV_OTP_API_KEY")
    if not api_key:
        print("Set DV_OTP_API_KEY first", file=sys.stderr)
        return 1
    try:
        threshold = int(os.environ.get("OTP_ALERT_THRESHOLD", "200"))
        if threshold < 0:
            raise ValueError
    except ValueError:
        print("OTP_ALERT_THRESHOLD must be a whole number", file=sys.stderr)
        return 1

    try:
        data = otp_balance(api_key)
    except (urllib.error.URLError, TimeoutError) as err:
        print(f"Balance check failed: {err}", file=sys.stderr)
        return 1
    if not data.get("return") or "sms_count" not in data:
        print(f"Balance check failed: {data.get('message', 'unknown')}", file=sys.stderr)
        return 1

    left = int(data["sms_count"])
    if left >= threshold:
        print(f"OK: {left} OTP SMS left (alert below {threshold})")
        return 0

    text = (f"OTP SMS balance is low: {left} left (alert below {threshold}). "
            "Top up at https://dvconnect.in/otp-sms.php")
    print(text)
    webhook = os.environ.get("OTP_ALERT_WEBHOOK_URL")
    if webhook:
        try:
            if not post_alert(webhook, {"text": text, "sms_count": left, "threshold": threshold}):
                print("Could not deliver the alert to the webhook", file=sys.stderr)
        except (urllib.error.URLError, TimeoutError) as err:
            print(f"Could not deliver the alert to the webhook: {err}", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main())
