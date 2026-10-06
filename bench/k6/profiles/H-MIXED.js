import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq, arrays, spaceBMembers } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(400), 'mixed', { pre: 150, max: 500 }), summaryTrendStats: thresholds.summaryTrendStats };

// 70% history, 15% send, 5% reaction, 5% read, 5% unread of one acting user across its own channels.
export function mixed() {
  const slot = seq() % 20;
  const channel = arrays.actor_channels[(seq() * 31 + __VU) % arrays.actor_channels.length];
  const h = headers(actor);
  let res;
  if (slot < 14) {
    res = http.get(`${base}/channels/${channel}/messages?limit=50`, { headers: h, tags: { op: 'history' } });
  } else if (slot < 17) {
    res = http.post(`${base}/channels/${channel}/messages`, JSON.stringify({ body: `k6 mixed ${__VU}-${seq()}`, client_message_id: `${nonce}-${__VU}-${seq()}` }), { headers: h, tags: { op: 'send' } });
  } else if (slot === 17) {
    res = http.post(`${base}/messages/${inputs.storm_message}/reactions`, JSON.stringify({ emoji: inputs.emojis[seq() % inputs.emojis.length] }), { headers: headers(stormUser(seq())), tags: { op: 'reaction' } });
  } else if (slot === 18) {
    res = http.post(`${base}/channels/${channel}/read`, JSON.stringify({}), { headers: h, tags: { op: 'read' } });
  } else {
    res = http.get(`${base}/channels/${channel}/unread`, { headers: h, tags: { op: 'unread' } });
  }
  check(res, { 'status 2xx': (r) => r.status >= 200 && r.status < 300 });
}
