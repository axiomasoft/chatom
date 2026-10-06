import http from 'k6/http';
import { check } from 'k6';
import { base, inputs, headers, nonce, arrival, scaled, warmup, duration, phaseOf, thresholds, seq } from '../lib/config.js';
import { actor, channelFor, hotMember, stormUser, pollVoter } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(20), 'large', { pre: 20, max: 100 }), summaryTrendStats: thresholds.summaryTrendStats };

// The largest document that fits max_content_bytes (65 536) with the 64-deep link chain; the node ceiling (5 000)
// cannot be reached together with the byte ceiling because a text node alone costs about 25 bytes.
function largeDoc() {
  let chain = { type: 'text', text: 'deep' };
  for (let i = 0; i < 60; i++) chain = { type: 'link', attrs: { href: 'https://example.test/' }, content: [chain] };
  const content = [{ type: 'paragraph', content: [chain] }];
  let bytes = JSON.stringify(content).length;
  while (bytes < 62000) {
    const para = { type: 'paragraph', content: [] };
    for (let i = 0; i < 40; i++) para.content.push({ type: 'text', text: 'x' });
    content.push(para);
    bytes += JSON.stringify(para).length + 1;
  }
  return { type: 'doc', content };
}
const doc = largeDoc();

export function large() {
  const { id, sender } = channelFor(2);
  if (seq() % 2 === 0) {
    const res = http.post(`${base}/channels/${id}/messages`, JSON.stringify({ content: doc, client_message_id: `${nonce}-${__VU}-${seq()}` }), { headers: headers(sender), tags: { op: 'send_large' } });
    check(res, { 'status 201': (r) => r.status === 201 });
  } else {
    const res = http.get(`${base}/channels/${id}/messages?limit=50`, { headers: headers(sender), tags: { op: 'history_large' } });
    check(res, { 'status 200': (r) => r.status === 200 });
  }
}
