import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

// Closed model: 100, 500 and 1000 VUs against the hot channel, one after another (warm-up + measure each).
const levels = [100, 500, 1000];
const span = warmup + duration;
const scenarios = {};
levels.forEach((vus, i) => {
  scenarios[`v${vus}`] = { executor: 'constant-vus', vus, duration: `${span}s`, startTime: `${i * (span + 5)}s`, exec: `v${vus}` };
});
export const options = { scenarios, summaryTrendStats: thresholds.summaryTrendStats };

const started = {};
function hot(level) {
  started[level] = started[level] || Date.now();
  const sender = hotMember(__VU * 131 + seq());
  const res = http.post(`${base}/channels/${inputs.hot_channel}/messages`, JSON.stringify({ body: `k6 hot ${__VU}-${seq()}`, client_message_id: `${nonce}-${level}-${__VU}-${seq()}` }),
    { headers: headers(sender), tags: { op: `send:v${level}`, phase: phaseOf(started[level]) } });
  check(res, { 'status 201': (r) => r.status === 201 });
}
export function v100() { hot(100); }
export function v500() { hot(500); }
export function v1000() { hot(1000); }
