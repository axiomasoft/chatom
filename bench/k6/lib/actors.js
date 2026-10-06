import { arrays, inputs } from './config.js';

// Deterministic picks from the dataset inputs; no randomness, so reruns hit the same rows.
export const actor = inputs.actor;

export function channelFor(i) {
  // Channels 0 (hot) and 1 (roster) are measured by their own profiles.
  const c = 2 + (i % (arrays.channels.length - 2));
  return { id: arrays.channels[c], sender: arrays.senders[c] };
}

export const hotMember = (i) => arrays.hot_members[i % arrays.hot_members.length];
export const stormUser = (i) => arrays.storm_users[i % arrays.storm_users.length];
export const pollVoter = (i) => arrays.poll_voters[i % arrays.poll_voters.length];
