import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

// Space B is hammered by 64 closed-loop VUs on one channel while space A serves a steady history load (300 rps).
const span = warmup + duration;
export const options = {
  scenarios: {
    ...arrival(scaled(300), 'history_a', { pre: 100, max: 300 }),
    noise: { executor: 'constant-vus', vus: 64, duration: `${span}s`, exec: 'noise' },
  },
  summaryTrendStats: thresholds.summaryTrendStats,
};

const started = Date.now();
export function history_a() {
  const res = http.get(`${base}/channels/${inputs.hot_channel}/messages?limit=50`, { headers: headers(actor), tags: { op: 'history_a' } });
  check(res, { 'status 200': (r) => r.status === 200 });
}
export function noise() {
  const sender = inputs.space_b.members[__VU % inputs.space_b.members.length];
  const res = http.post(`${base}/channels/${inputs.space_b.channels[0]}/messages?space=bench_b`, JSON.stringify({ body: `k6 noise ${__VU}-${seq()}`, client_message_id: `${nonce}-${__VU}-${seq()}` }),
    { headers: headers(sender), tags: { op: 'send_b', phase: phaseOf(started) } });
  check(res, { 'status 201': (r) => r.status === 201 });
}
