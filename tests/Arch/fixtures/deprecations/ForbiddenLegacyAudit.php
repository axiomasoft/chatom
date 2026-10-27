<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Deprecations;

use Chatom\Audit\Contracts\AuditRecorder;

abstract class ForbiddenLegacyAudit implements AuditRecorder {}
