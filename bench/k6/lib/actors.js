import { inputs } from './config.js';

// Deterministic picks from the dataset inputs; no randomness, so reruns hit the same rows.
export const actor = inputs.actor;

export function channelFor(i) {
  // Channels 0 (hot) and 1 (roster) are measured by their own profiles.
  const c = 2 + (i % (inputs.channels.length - 2));
  return { id: inputs.channels[c], sender: inputs.senders[c] };
}

export const hotMember = (i) => inputs.hot_members[i % inputs.hot_members.length];
export const stormUser = (i) => inputs.storm_users[i % inputs.storm_users.length];
export const pollVoter = (i) => inputs.poll_voters[i % inputs.poll_voters.length];
