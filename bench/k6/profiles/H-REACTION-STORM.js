import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(300), 'toggle', { pre: 100, max: 400 }), summaryTrendStats: thresholds.summaryTrendStats };

// Seeded (user, emoji) pairs exist: an even call removes one, the next call (another VU/iteration) puts a pair back.
export function toggle() {
  const n = seq() * 1009 + __VU;
  const pair = n >> 1;
  const user = stormUser(pair);
  const emoji = inputs.emojis[pair % inputs.emojis.length];
  const url = `${base}/messages/${inputs.storm_message}/reactions`;
  const body = JSON.stringify({ emoji });
  if (n % 2 === 0) {
    const res = http.del(url, body, { headers: headers(user), tags: { op: 'reaction_remove' } });
    check(res, { 'status 204': (r) => r.status === 204 });
  } else {
    const res = http.post(url, body, { headers: headers(user), tags: { op: 'reaction_add' } });
    check(res, { 'status 2xx': (r) => r.status === 201 || r.status === 200 });
  }
}
