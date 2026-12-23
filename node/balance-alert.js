// Low-balance alert for the DV Connect OTP SMS API (Node.js 18+, no packages needed).
// https://dvconnect.in/otp-sms.php
//
// Run it from cron, for example every 30 minutes:
//   0,30 * * * * DV_OTP_API_KEY=your-key OTP_ALERT_THRESHOLD=500 node /path/to/balance-alert.js
//
// Environment variables:
//   DV_OTP_API_KEY        (required) your OTP API key
//   OTP_ALERT_THRESHOLD   (optional) alert below this balance, default 200
//   OTP_ALERT_WEBHOOK_URL (optional) HTTPS URL that receives a JSON POST when the balance is low
//
// Exit codes: 0 = balance OK, 1 = API or network error, 2 = balance is low.

const BALANCE_URL = 'https://dvhosting.in/otp_count_api.php';

async function otpBalance(apiKey) {
  const params = new URLSearchParams({ api_key: apiKey });
  const res = await fetch(`${BALANCE_URL}?${params}`, { signal: AbortSignal.timeout(15000) });
  const text = await res.text();
  try {
    return JSON.parse(text);
  } catch {
    return { return: false, message: 'Unexpected response' };
  }
}

async function postAlert(webhookUrl, payload) {
  if (!webhookUrl.startsWith('https://')) {
    console.error('OTP_ALERT_WEBHOOK_URL must start with https://');
    return false;
  }
  const res = await fetch(webhookUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
    signal: AbortSignal.timeout(10000),
  });
  return res.ok;
}

async function main() {
  const apiKey = process.env.DV_OTP_API_KEY;
  if (!apiKey) {
    console.error('Set DV_OTP_API_KEY first');
    return 1;
  }
  const threshold = Number.parseInt(process.env.OTP_ALERT_THRESHOLD ?? '200', 10);
  if (!Number.isInteger(threshold) || threshold < 0) {
    console.error('OTP_ALERT_THRESHOLD must be a whole number');
    return 1;
  }

  let data;
  try {
    data = await otpBalance(apiKey);
  } catch (err) {
    console.error(`Balance check failed: ${err.message}`);
    return 1;
  }
  if (!data.return || typeof data.sms_count === 'undefined') {
    console.error(`Balance check failed: ${data.message ?? 'unknown'}`);
    return 1;
  }

  const left = Number(data.sms_count);
  if (left >= threshold) {
    console.log(`OK: ${left} OTP SMS left (alert below ${threshold})`);
    return 0;
  }

  const text = `OTP SMS balance is low: ${left} left (alert below ${threshold}). Top up at https://dvconnect.in/otp-sms.php`;
  console.log(text);
  const webhook = process.env.OTP_ALERT_WEBHOOK_URL;
  if (webhook) {
    try {
      if (!(await postAlert(webhook, { text, sms_count: left, threshold }))) {
        console.error('Could not deliver the alert to the webhook');
      }
    } catch (err) {
      console.error(`Could not deliver the alert to the webhook: ${err.message}`);
    }
  }
  return 2;
}

module.exports = { otpBalance };

if (require.main === module) {
  main().then((code) => { process.exitCode = code; });
}
