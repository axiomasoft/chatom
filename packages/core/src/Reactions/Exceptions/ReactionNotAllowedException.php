<?php

declare(strict_types=1);

namespace Chatom\Reactions\Exceptions;

use Chatom\Errors\Exceptions\ChatomException;

/**
 * Raised when an actor may not react to a message: they are not an active member,
 * the channel type disables reactions, or their role lacks the AddReaction grant
 * (the rule lives in SenderAuthorization::canReact — both flag AND grant, F4).
 */
final class ReactionNotAllowedException extends ChatomException {}
