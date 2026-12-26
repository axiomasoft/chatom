/**
 * Buffers live presence transitions while an async presence snapshot is in
 * flight, then replays them onto the resolved snapshot in arrival order.
 */

import type { ChannelId, UserId } from "../types.js";
import type { Unsubscribe } from "../signal.js";

export class PresenceBuffer {
  private readonly snapshots = new Map<
    ChannelId,
    Set<Map<UserId, boolean>>
  >();

  clearChannel(channelId: ChannelId): void {
    this.snapshots.get(channelId)?.clear();
    this.snapshots.delete(channelId);
  }

  recordLiveChange(
    channelId: ChannelId,
    userId: UserId,
    online: boolean,
  ): void {
    for (const changes of this.snapshots.get(channelId) ?? []) {
      changes.set(userId, online);
    }
  }

  seed(
    channelId: ChannelId,
    snapshot: Promise<readonly UserId[]>,
    onApply: (merged: UserId[]) => void,
  ): Unsubscribe {
    const pending =
      this.snapshots.get(channelId) ?? new Set<Map<UserId, boolean>>();
    this.snapshots.set(channelId, pending);
    const changes = new Map<UserId, boolean>();
    pending.add(changes);

    const cancel = () => {
      if (!pending.delete(changes)) return;
      if (pending.size === 0) this.snapshots.delete(channelId);
    };

    void snapshot
      .then((online) => {
        if (!pending.has(changes)) return;
        const merged = new Set(online);
        for (const [id, present] of changes) {
          if (present) merged.add(id);
          else merged.delete(id);
        }
        cancel();
        onApply([...merged]);
      })
      .catch(cancel);

    return cancel;
  }
}
