import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(200), 'list', { pre: 50, max: 200 }), summaryTrendStats: thresholds.summaryTrendStats };

export function list() {
  const res = http.get(`${base}/channels`, { headers: headers(actor), tags: { op: 'channel_list' } });
  check(res, { 'status 200': (r) => r.status === 200 });
}
