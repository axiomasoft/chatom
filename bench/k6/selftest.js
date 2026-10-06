// X3: records the shape of the k6 summary object; archived only, no parser depends on it.
import http from 'k6/http';

export const options = { vus: 1, iterations: 3 };

export default function () {
  http.get(`${__ENV.BENCH_BASE_URL.replace('/api/v1/chatom', '')}/up`);
}

export function handleSummary(data) {
  return { '/results/summary-raw.json': JSON.stringify(data) };
}
