// Shared configuration of the HTTP profiles. Everything comes from the environment the Makefile/compose set.
import { SharedArray } from 'k6/data';
import exec from 'k6/execution';

export const base = __ENV.BENCH_BASE_URL;
export const tier = __ENV.TIER || 'ci';
export const nonce = __ENV.RUN || String(Date.now());
export const warmup = parseInt(__ENV.WARMUP || (tier === 'ref' ? '30' : '5'), 10);
export const duration = parseInt(__ENV.DURATION || (tier === 'ref' ? '120' : '20'), 10);

// `bench:seed` writes the ids of the dataset (same layout as the generator) next to the manifest. Every large array is its
// own SharedArray (one copy for all VUs, read lazily); `inputs` holds only the small scalars. Parsing the 3 MB file of the
// `ref` tier into every VU would need gigabytes at 1000+ VUs.
const file = `/results/inputs-${tier}.json`;
const read = () => JSON.parse(open(file));
export const arrays = {};
['channels', 'senders', 'actor_channels', 'hot_members', 'storm_users', 'poll_voters', 'readers'].forEach((name) => {
  arrays[name] = new SharedArray(name, () => read()[name]);
});
export const spaceBMembers = new SharedArray('space_b_members', () => read().space_b.members);
const scalars = new SharedArray('scalars', () => {
  const data = read();
  const small = { ...data };
  Object.keys(arrays).forEach((name) => delete small[name]);
  small.space_b = { channels: data.space_b.channels.slice(0, 1) };
  return [small];
});
export const inputs = scalars[0];

export const headers = (actor) => ({ 'Content-Type': 'application/json', Accept: 'application/json', 'X-Bench-Actor': actor });

// Time-based phase: requests of the first `warmup` seconds of a scenario are tagged `warmup` and ignored by the reader.
export function phaseOf(startedMs) {
  return Date.now() - startedMs < warmup * 1000 ? 'warmup' : 'measure';
}

// Open-model scenario pair (warm-up + measure), Ex-10 shape: `rate` per second, tags carry the phase.
export function arrival(rate, exec, extra = {}) {
  const common = { executor: 'constant-arrival-rate', rate, timeUnit: '1s', preAllocatedVUs: extra.pre || 100, maxVUs: extra.max || 400, exec };
  return {
    [`${exec}_warmup`]: { ...common, duration: `${warmup}s`, tags: { phase: 'warmup' } },
    [`${exec}_measure`]: { ...common, duration: `${duration}s`, startTime: `${warmup}s`, tags: { phase: 'measure' } },
  };
}

// The arrival rates of D26 §5 are the design values; the app container of the stand saturates well below them, so a
// baseline run scales them (RATE_SCALE, recorded in the result) instead of measuring a queue.
export const rateScale = parseFloat(__ENV.RATE_SCALE || '1');
export const scaled = (rate) => Math.max(1, Math.round(rate * rateScale));

export const thresholds = { summaryTrendStats: ['p(50)', 'p(95)', 'p(99)', 'max'] };

// Iteration counter of the whole scenario (not of one VU): drives alternation and dataset indexing deterministically.
export const seq = () => exec.scenario.iterationInTest;
