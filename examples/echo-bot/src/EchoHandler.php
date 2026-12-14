<?php

declare(strict_types=1);

namespace Acme\EchoBot;

use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Documents\Data\MessageDocument;

final readonly class EchoHandler implements DurableAgentHandler
{
    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void
    {
        $reply->send('reply', MessageDocument::fromPlainText('echo: '.$this->plainText($invocation->message->content)));
    }

    private function plainText(MessageDocument $document): string
    {
        $blocks = [];

        foreach ($document->content as $block) {
            $inline = $this->renderBlock($block);

            if ($inline !== '') {
                $blocks[] = $inline;
            }
        }

        return trim(implode("\n\n", $blocks));
    }

    /** @param  array<string, mixed>  $node */
    private function renderBlock(array $node): string
    {
        $type = $node['type'] ?? null;

        if ($type === 'text' && is_string($node['text'] ?? null)) {
            return $node['text'];
        }

        if ($type === 'mention' && is_array($node['attrs'] ?? null)) {
            $label = $node['attrs']['label'] ?? null;

            return is_string($label) ? $label : '';
        }

        $out = '';

        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (is_array($child)) {
                $out .= $this->renderBlock($child);
            }
        }

        return $out;
    }
}
