// Resend limits for OTP (Node.js 18+).
//
// Rules (change them when you create the limiter):
//   - one OTP per mobile number every 60 seconds (resend cooldown)
//   - at most 5 OTPs per mobile number per hour
//   - at most 20 OTPs per IP address per hour
//
// This version keeps its counters in memory, which is fine for a single server process.
// If you run several processes or servers, keep the same timestamps in Redis or your database.

class OtpRateLimiter {
  constructor({ cooldownSeconds = 60, maxPerNumberPerHour = 5, maxPerIpPerHour = 20 } = {}) {
    this.cooldownMs = cooldownSeconds * 1000;
    this.maxPerNumber = maxPerNumberPerHour;
    this.maxPerIp = maxPerIpPerHour;
    this.byNumber = new Map(); // mobile -> [timestamps]
    this.byIp = new Map(); // ip -> [timestamps]
  }

  static recent(map, key, now) {
    const hourAgo = now - 3600 * 1000;
    const list = (map.get(key) || []).filter((t) => t > hourAgo);
    if (list.length) map.set(key, list);
    else map.delete(key);
    return list;
  }

  static deny(ms, reason) {
    return { allowed: false, retryAfter: Math.max(1, Math.ceil(ms / 1000)), reason };
  }

  // Returns { allowed: true } or { allowed: false, retryAfter: seconds, reason }
  check(mobile, ip, now = Date.now()) {
    const numberTimes = OtpRateLimiter.recent(this.byNumber, mobile, now);
    const last = numberTimes[numberTimes.length - 1];
    if (last !== undefined && now - last < this.cooldownMs) {
      return OtpRateLimiter.deny(this.cooldownMs - (now - last), 'Please wait before asking for a new code.');
    }
    if (numberTimes.length >= this.maxPerNumber) {
      return OtpRateLimiter.deny(numberTimes[0] + 3600 * 1000 - now, 'Too many codes for this number. Try again later.');
    }
    const ipTimes = OtpRateLimiter.recent(this.byIp, ip, now);
    if (ipTimes.length >= this.maxPerIp) {
      return OtpRateLimiter.deny(ipTimes[0] + 3600 * 1000 - now, 'Too many requests from your network. Try again later.');
    }
    return { allowed: true };
  }

  // Call this only after the SMS API request was made.
  record(mobile, ip, now = Date.now()) {
    this.byNumber.set(mobile, [...OtpRateLimiter.recent(this.byNumber, mobile, now), now]);
    this.byIp.set(ip, [...OtpRateLimiter.recent(this.byIp, ip, now), now]);
  }
}

module.exports = { OtpRateLimiter };
