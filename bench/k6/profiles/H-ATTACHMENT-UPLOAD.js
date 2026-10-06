import http from 'k6/http';
import { check } from 'k6';
import { base, headers, arrival, scaled, thresholds, seq } from '../lib/config.js';
import { channelFor } from '../lib/actors.js';

export const options = { scenarios: arrival(scaled(20), 'upload', { pre: 20, max: 100 }), summaryTrendStats: thresholds.summaryTrendStats };

// 1 MiB of a PDF-typed body; the S3-compatible storage behind the driver is SeaweedFS.
const body = new Uint8Array(1048576).fill(0x25).buffer;

export function upload() {
  const { id, sender } = channelFor(seq() * 13 + __VU);
  const h = headers(sender);
  delete h['Content-Type'];
  const res = http.post(`${base}/channels/${id}/attachments`, { file: http.file(body, 'bench.pdf', 'application/pdf') }, { headers: h, tags: { op: 'upload' } });
  check(res, { 'status 201': (r) => r.status === 201 });
}
