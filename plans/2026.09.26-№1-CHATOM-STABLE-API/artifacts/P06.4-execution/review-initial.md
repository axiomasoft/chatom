# Independent P06.4 review — initial

Provider: cursor; model selector grok-4.7-high; fresh read-only context. Session: 6f19ae9e-fb09-4e82-890d-53dd58c6ed6a. Product head e98eb57f4cd11f6c93787e258b28ecb1e1c79f84. Process exit 0.

The review will check authorization, finisher outcomes, receipts, and after-commit behavior against the catalog. I will only open code where the diff leaves a concrete uncertainty.The 19 operations follow the catalog for stage order, finisher texts, receipts, outbox payloads, and after-commit dispatch. One lock-ordering bug remains.

`message.edit` takes the same channel lock as `node.act` (`lockMessageTransition` calls `lockChannelForSend`). `ResolveNode` loads the message before that lock. After the edit commits and `node.act` proceeds, `ApplyNodeAction` re-reads the child row but pins the pre-lock message back on:

```28:30:packages/core/src/Documents/Internal/Pipeline/ApplyNodeAction.php
        $instance = $this->nodes->childRow(definition: $node->definition, messageId: $input->messageId, instanceId: $input->instanceId, space: $input->space);
        $this->transactions->assertSame($context->space(), $instance);
        $instance->setRelation('message', $node->message);
```

`PollHandler::config()` then allowlists options from that relation (`packages/poll/src/Internal/Handlers/PollHandler.php` around line 447), not from the child-row aggregate. A vote that waited behind an edit can accept an option the edit removed, or reject one it added, and write that decision onto the post-edit row. If the edit deleted the node, `childRow()` still 404s.

Shared persistence helpers, empty finisher callbacks, `channel.open-direct` with no outbox, and after-commit listener reporting are consistent with the catalog and are not findings.

review: cursor/grok-4.7 findings:1
