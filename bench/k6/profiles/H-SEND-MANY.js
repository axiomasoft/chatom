import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(200), 'send', { pre: 100, max: 400 }), summaryTrendStats: thresholds.summaryTrendStats };

export function send() {
  const { id, sender } = channelFor(seq() * 7919 + __VU);
  const res = http.post(`${base}/channels/${id}/messages`, JSON.stringify({ body: `k6 ${__VU}-${seq()}`, client_message_id: `${nonce}-${__VU}-${seq()}` }),
    { headers: headers(sender), tags: { op: 'send' } });
  check(res, { 'status 201': (r) => r.status === 201 });
}
