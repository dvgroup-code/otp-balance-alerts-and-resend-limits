# OTP low-balance alerts and resend limits (PHP, Node.js, Python)

Two small safeguards every app that sends OTP SMS should have, written for the [DV Connect OTP SMS API](https://dvconnect.in/otp-sms.php):

1. **A low-balance alert**, so logins never stop because the OTP credits ran out.
2. **Resend limits**, so bots and impatient users can't burn through your credits.

No packages needed: each language uses only its standard library. If you haven't sent an OTP yet, start with [otp-sms-api-examples](https://github.com/dvgroup-code/otp-sms-api-examples).

## Files

| Language | Balance alert (cron) | Resend limiter | Example that uses both |
|---|---|---|---|
| PHP 8+ | [php/balance_alert.php](php/balance_alert.php) | [php/OtpRateLimiter.php](php/OtpRateLimiter.php) (PDO, SQLite or MySQL) | [php/send_otp_with_limits.php](php/send_otp_with_limits.php) |
| Node.js 18+ | [node/balance-alert.js](node/balance-alert.js) | [node/rate-limiter.js](node/rate-limiter.js) (in memory) | [node/server-example.js](node/server-example.js) |
| Python 3.8+ | [python/balance_alert.py](python/balance_alert.py) | [python/rate_limiter.py](python/rate_limiter.py) (SQLite) | [python/send_otp_with_limits.py](python/send_otp_with_limits.py) |

## The two API calls used

| Action | Request |
|---|---|
| Send an OTP | `GET https://dvhosting.in/api-sms-v3.php?api_key=API_KEY&number=MOBILE&otp=CODE` |
| Check balance | `GET https://dvhosting.in/otp_count_api.php?api_key=API_KEY` |

Balance response ([documented here](https://blog.dvhosting.in/blog/how-to-check-otp-sms-count-via-api)):

```json
{ "return": true, "sms_count": 150, "message": "OTP SMS count fetched successfully." }
```

Errors come back as `{ "return": false, "message": "Missing API Key." }` or `"Invalid API Key."`.

## 1. Low-balance alert

Set your key and a threshold, then run the script from cron:

```bash
export DV_OTP_API_KEY="your-key"
export OTP_ALERT_THRESHOLD=500                       # optional, default 200
export OTP_ALERT_WEBHOOK_URL="https://..."           # optional
```

```cron
0,30 * * * * DV_OTP_API_KEY=your-key OTP_ALERT_THRESHOLD=500 php /path/to/balance_alert.php
```

| Exit code | Meaning |
|---|---|
| 0 | Balance is at or above the threshold |
| 1 | API or network error (check the key and the server's internet access) |
| 2 | Balance is low |

When the balance is low and `OTP_ALERT_WEBHOOK_URL` is set, the script POSTs `{"text": "...", "sms_count": N, "threshold": N}` to it. Most chat and monitoring tools accept an incoming webhook like this; otherwise use exit code 2 in your own monitoring.

**Choosing the threshold:** take your busiest day's OTP count and multiply by 2 or 3. That gives you time to top up before you run out. DV Connect credits don't expire, so buying a larger pack early costs nothing extra later.

## 2. Resend limits

Default rules (all configurable):

- one OTP per mobile number every **60 seconds**
- at most **5 OTPs per number per hour**
- at most **20 OTPs per IP address per hour**

Always call `check()` **before** the SMS API, and `record()` **after** the request, even if it failed. Blocked requests then cost you nothing, and a flaky network can't be used to get around the limits.

When a request is blocked, return HTTP `429` with a `Retry-After` header and show the user a countdown instead of an error.

Notes:

- The Node.js limiter keeps counters in memory. That's fine for one process; with several servers, store the same timestamps in Redis or your database.
- Behind a proxy or load balancer, take the visitor's IP from the header your proxy sets, not the proxy's own address.
- Purge old rows once a day (`purge()` in PHP and Python).

## Good OTP practice

- Codes live for 5 minutes and work once.
- Allow 3–5 wrong attempts, then ask for a new code.
- Store only a hash of the code and compare in constant time.
- Keep the API key on your server, never in browser JavaScript or a mobile app.

## Support

DV Group · [dvconnect.in/otp-sms.php](https://dvconnect.in/otp-sms.php) · support@dvhosting.in · +91-11-6965-3983 (call or WhatsApp)

## License

MIT. See [LICENSE](LICENSE).
