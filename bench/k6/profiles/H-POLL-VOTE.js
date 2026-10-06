import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq, arrays, spaceBMembers } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(300), 'vote', { pre: 100, max: 400 }), summaryTrendStats: thresholds.summaryTrendStats };

export function vote() {
  const n = seq() * 1009 + __VU;
  const voter = n % arrays.poll_voters.length;
  const options = inputs.poll_options;
  const option = (voter + 1 + (n % (options - 1))) % options;
  const res = http.post(`${base}/messages/${inputs.poll_message}/nodes/${inputs.poll_instance}/actions`,
    JSON.stringify({ action_id: 'vote', value: `o${option}`, idempotency_key: `${nonce}-${__VU}-${seq()}` }),
    { headers: headers(pollVoter(voter)), tags: { op: 'vote' } });
  check(res, { 'status 2xx': (r) => r.status >= 200 && r.status < 300 });
}
