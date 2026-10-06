import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(1000), 'beat', { pre: 200, max: 600 }), summaryTrendStats: thresholds.summaryTrendStats };

export function beat() {
  const res = http.post(`${base}/presence/heartbeat`, null, { headers: headers(hotMember(seq() * 31 + __VU)), tags: { op: 'heartbeat' } });
  check(res, { 'status 2xx': (r) => r.status >= 200 && r.status < 300 });
}
