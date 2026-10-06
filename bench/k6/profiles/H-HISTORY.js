import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(300), 'history', { pre: 100, max: 300 }), summaryTrendStats: thresholds.summaryTrendStats };

export function history() {
  const deep = seq() % 2 === 1;
  const cursor = deep ? `&cursor=${inputs.deep_cursor}` : '';
  const res = http.get(`${base}/channels/${inputs.hot_channel}/messages?limit=50${cursor}`, { headers: headers(actor), tags: { op: deep ? 'history_deep' : 'history_first' } });
  check(res, { 'status 200': (r) => r.status === 200 });
}
