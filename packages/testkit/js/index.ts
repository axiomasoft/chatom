import {
  ChatomChat,
  ChatomClient,
  type Attachment,
  type ChatomExtensionNode,
  type ChatomPlugin,
  type MessageDocument,
  type MessageExtension,
} from "@axiomasoft/chatom";

export interface NodesManifest {
  schema: "chatom-nodes/v1";
  plugin: string;
  nodes: readonly {
    slug: string;
    version: number;
    kind: string;
    storage: string;
    interactive: boolean;
  }[];
}

/** Compare both directions, so a missing declaration cannot silently pass. */
export function nodeVersionMatches(
  plugin: ChatomPlugin,
  manifest: NodesManifest,
): string[] {
  const mismatches: string[] = [];
  if (plugin.id !== manifest.plugin)
    mismatches.push(`plugin: js ${plugin.id} ≠ php ${manifest.plugin}`);
  const php = new Map(manifest.nodes.map((node) => [node.slug, node.version]));
  const seen = new Set<string>();
  for (const node of plugin.nodes ?? []) {
    if (seen.has(node.slug))
      mismatches.push(`${node.slug}: duplicate js declaration`);
    seen.add(node.slug);
    const version = php.get(node.slug);
    if (node.version !== version)
      mismatches.push(
        `${node.slug}: js ${String(node.version)} ≠ php ${String(version ?? "missing")}`,
      );
  }
  for (const [slug, version] of php) {
    if (!seen.has(slug))
      mismatches.push(`${slug}: js missing ≠ php ${String(version)}`);
  }
  return mismatches;
}

/** Wire envelopes only: supply your node's valid payload in current.attrs.data. */
export function nodeFixtures(slug: string): {
  current: ChatomExtensionNode;
  future: ChatomExtensionNode;
  unknown: ChatomExtensionNode;
} {
  const node = (ext: string, version: number): ChatomExtensionNode => ({
    type: "extension",
    attrs: {
      ext,
      instanceId: "contract-node",
      version,
      data: {},
      fallbackText: `[${slug}]`,
    },
  });
  return {
    current: node(slug, 1),
    future: node(slug, Number.MAX_SAFE_INTEGER),
    unknown: node("contract.unknown", 1),
  };
}

export interface RenderNodeOptions {
  framework: "vue" | "react";
  /** Inject a fake chat when testing interactive actions; the default refuses network calls. */
  chat?: ChatomChat;
  nodes?: readonly MessageExtension[];
  attachments?: readonly Attachment[];
  channelId?: string;
  messageId?: string;
}

export interface RenderedNode {
  element: HTMLElement;
  unmount(): void;
}

/** Load only the selected framework and its test peer. No companions are required. */
export async function renderNode(
  plugin: ChatomPlugin,
  node: ChatomExtensionNode,
  options: RenderNodeOptions,
): Promise<RenderedNode> {
  const ownedChat = options.chat
    ? undefined
    : new ChatomChat({
        client: new ChatomClient({
          baseUrl: "https://contract.test/api/v1/chatom",
          fetch:  () => {
            throw new Error("renderNode: inject options.chat to test actions");
          },
        }),
      });
  const chat = options.chat ?? required(ownedChat);
  const document: MessageDocument = {
    schemaVersion: 1,
    type: "doc",
    content: [node],
  };
  // Mirror the server's opaque-node standing for missing/future versions.
  // Old-version upgrades need real server fixtures supplied via options.nodes.
  const definition = plugin.nodes?.find((item) => item.slug === node.attrs.ext);
  const unknown =
    !definition ||
    node.attrs.version > definition.version ||
    node.attrs.version < 1;
  const nodes: readonly MessageExtension[] = options.nodes ?? [
    {
      type: node.attrs.ext,
      instanceId: node.attrs.instanceId,
      version: node.attrs.version,
      data: node.attrs.data,
      fallbackText: node.attrs.fallbackText,
      status: unknown ? "unknown" : "ok",
      reason: unknown ? "unregistered" : null,
    },
  ];
  let unmount: () => void;
  let element: HTMLElement;
  if (options.framework === "vue") {
    const [{ mount }, { ChatomContent, createChatom }] = await Promise.all([
      import("@vue/test-utils"),
      import("@axiomasoft/chatom/vue"),
    ]);
    const wrapper = mount(ChatomContent, {
      props: {
        doc: document,
        nodes: [...nodes],
        attachments: [...(options.attachments ?? [])],
        channelId: options.channelId ?? "contract-channel",
        messageId: options.messageId ?? "contract-message",
      },
      global: {
        plugins: [
          createChatom({
            chat,
            plugins: [
              plugin as import("@axiomasoft/chatom").ChatomPlugin<
                import("vue").Component
              >,
            ],
          }),
        ],
      },
      attachTo: globalThis.document.body,
    });
    element = wrapper.element as HTMLElement;
    const container = element.parentElement;
    unmount = () => {
      wrapper.unmount();
      container?.remove();
    };
  } else {
    const [{ createElement }, { render }, { ChatomContent, ChatomProvider }] =
      await Promise.all([
        import("react"),
        import("@testing-library/react"),
        import("@axiomasoft/chatom/react"),
      ]);
    const view = render(
      createElement(
        ChatomProvider,
        {
          chat,
          plugins: [
            plugin as import("@axiomasoft/chatom/react").ReactChatomPlugin,
          ],
        },
        createElement(ChatomContent, {
          document,
          nodes,
          attachments: options.attachments ?? [],
          channelId: options.channelId ?? "contract-channel",
          messageId: options.messageId ?? "contract-message",
        }),
      ),
    );
    element = view.container;
    unmount = () => {
      view.unmount();
      view.container.remove();
    };
  }
  let mounted = true;
  return {
    element,
    unmount() {
      if (!mounted) return;
      mounted = false;
      unmount();
      ownedChat?.disconnect();
    },
  };
}

/** Narrow an expected value and fail at the owning boundary if absent. */
function required<T>(value: T | null | undefined): T {
  if (value === null || value === undefined) throw new Error("Expected a present value.");
  return value;
}
