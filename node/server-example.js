// Example HTTP endpoint: send an OTP only when the resend limits allow it.
// Node.js 18+, no packages needed.
//
//   DV_OTP_API_KEY=your-key node server-example.js
//   curl -X POST -d "mobile=9876543210" http://localhost:3000/send-otp
//
// The send call is the same one as in https://github.com/dvgroup-code/otp-sms-api-examples

const http = require('node:http');
const crypto = require('node:crypto');
const { OtpRateLimiter } = require('./rate-limiter');

const apiKey = process.env.DV_OTP_API_KEY;
if (!apiKey) throw new Error('Set DV_OTP_API_KEY first');

const limiter = new OtpRateLimiter();
const pending = new Map(); // mobile -> { hash, expires, tries } (use your database in production)

function hashOtp(otp) {
  return crypto.createHash('sha256').update(otp).digest('hex');
}

async function sendOtp(mobile, otp) {
  const params = new URLSearchParams({ api_key: apiKey, number: mobile, otp });
  const res = await fetch(`https://dvhosting.in/api-sms-v3.php?${params}`, {
    signal: AbortSignal.timeout(15000),
  });
  await res.text();
  return res.ok;
}

function reply(res, status, body, headers = {}) {
  res.writeHead(status, { 'Content-Type': 'application/json', ...headers });
  res.end(JSON.stringify(body));
}

const server = http.createServer((req, res) => {
  if (req.method !== 'POST' || req.url !== '/send-otp') return reply(res, 404, { ok: false });

  let raw = '';
  req.on('data', (chunk) => {
    raw += chunk;
    if (raw.length > 1000) req.destroy(); // tiny bodies only
  });
  req.on('end', async () => {
    const mobile = (new URLSearchParams(raw).get('mobile') || '').replace(/\D/g, '');
    if (!/^[6-9]\d{9}$/.test(mobile)) {
      return reply(res, 422, { ok: false, error: 'Enter a valid 10-digit Indian mobile number' });
    }
    const ip = req.socket.remoteAddress || 'unknown';

    const check = limiter.check(mobile, ip);
    if (!check.allowed) {
      return reply(res, 429, { ok: false, error: check.reason, retry_after: check.retryAfter },
        { 'Retry-After': String(check.retryAfter) });
    }

    const otp = crypto.randomInt(0, 1000000).toString().padStart(6, '0');
    let sent = false;
    try {
      sent = await sendOtp(mobile, otp);
    } catch (err) {
      console.error('OTP send failed:', err.message);
    }
    limiter.record(mobile, ip); // count the attempt either way

    if (!sent) return reply(res, 502, { ok: false, error: 'Could not send the code. Please try again shortly.' });

    pending.set(mobile, { hash: hashOtp(otp), expires: Date.now() + 5 * 60 * 1000, tries: 0 });
    return reply(res, 200, { ok: true, resend_after: 60 });
  });
});

server.listen(3000, '127.0.0.1', () =>console.log('Listening on http://localhost:3000'));
