<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Voice;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Nodes\Shape;

/** Proposed owner-attested snapshot, NOT a Loqum wire event or a heard-material assertion.
 * IDs refer to immutable owner portions, not character offsets. Missing portions stay unknown.
 * Owner persists/merges receipts and fences revisions; adapter stores no second media journal.
 */
final readonly class DeliveryEvidence
{
    /**
     * @param  list<string>  $generated
     * @param  list<string>  $displayed
     * @param  list<string>  $played
     */
    public function __construct(public string $intentKey, public string $intentHash, public string $media,
        public string $revision, public array $generated, public array $displayed, public array $played,
        public bool $interrupted, public string $playoutBasis)
    {
        foreach ([$intentKey, $intentHash, $media, $revision] as $id) {
            Shape::id($id);
        }
        foreach ([$generated, $displayed, $played] as $parts) {
            if (count(array_unique($parts)) !== count($parts)) {
                throw new BridgeFailure('EVIDENCE_INVALID');
            }
            foreach ($parts as $part) {
                Shape::id($part);
            }
        }

        if (array_diff($displayed, $generated) !== [] || array_diff($played, $generated) !== []
            || ! in_array($playoutBasis, ['unknown', 'server-estimate', 'owner-confirmed'], true)
            || ($playoutBasis !== 'owner-confirmed' && $played !== [])) {
            throw new BridgeFailure('EVIDENCE_INVALID');
        }
    }

    /** @return list<string> No inference from display, TTS submission, seq, or maximum offset. */
    public function unknownVoice(): array
    {
        return array_values(array_diff($this->generated, $this->played));
    }

    public function hash(): string
    {
        $generated = $this->generated;
        $displayed = $this->displayed;
        $played = $this->played;
        sort($generated);
        sort($displayed);
        sort($played);

        return BridgeKeys::hash([$this->intentKey, $this->intentHash, $this->media, $this->revision,
            $generated, $displayed, $played, $this->interrupted, $this->playoutBasis]);
    }
}
