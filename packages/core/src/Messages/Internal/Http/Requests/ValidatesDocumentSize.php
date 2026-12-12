<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Http\Requests;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Closure;
use Packman\Attributes\Internal;

#[Internal]
trait ValidatesDocumentSize
{
    /**
     * Reject oversized sends and edits before the pipeline validates the canonical document.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function contentSizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $limits = $this->container->make(MessageLimits::class);
            if ($limits->unbounded || ! is_array($value)) {
                return;
            }

            $encoded = json_encode($value);
            if ($encoded === false) {
                $fail('The message content must be valid JSON.');

                return;
            }

            if ($limits->exceedsBytes(strlen($encoded))) {
                $fail("The message content may not exceed {$limits->maxContentBytes} bytes.");
            }
        };
    }

    /**
     * Reject multi-megabyte plain-text bodies at the HTTP validation edge before
     * wrapping into a MessageDocument.
     *
     * @return Closure(string, mixed, Closure(string): void): void
     */
    private function bodySizeRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $limits = $this->container->make(MessageLimits::class);

            if ($limits->unbounded || ! is_string($value)) {
                return;
            }

            if ($limits->exceedsBytes(strlen($value))) {
                $fail("The message body may not exceed {$limits->maxContentBytes} bytes.");
            }
        };
    }
}
