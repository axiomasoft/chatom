<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Platform\IntakeContext;
use AgenTools\Chatom\Platform\PostgresInbox;
use AgenTools\Schema\Canonicalizer;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\CanonicalJson;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\InputPayload;
use AgenToolsPlatform\Core\Common\InstanceId;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Context\ContextSnapshot;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use AgenToolsPlatform\Postgres\Inbox\IntakeRepository;
use AgenToolsPlatform\Postgres\Runtime\Connection;
use AgenToolsPlatform\Postgres\Runtime\ContextRevision;
use AgenToolsPlatform\Postgres\Runtime\RepositoryContext;
use AgenToolsPlatform\Postgres\Runtime\SessionBinding;
use AgenToolsPlatform\Postgres\Runtime\SessionRepository;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use LogicException;
use PDO;
use RuntimeException;

/** Real owner repositories; only host authorization/context/ref hydration remain fixtures. */
final class PlatformIntakeFixture implements CanonicalJson, ContextRevision, HostAuthorization
{
    public bool $denied = false;

    public int $revision = 1;

    public string $policy = 'policy-v1';

    public CanonicalHasher $hasher;

    public RepositoryContext $environment;

    public function __construct(public PDO $pdo, public string $schema)
    {
        $this->hasher = new CanonicalHasher($this);
        $this->environment = new RepositoryContext(new Connection($pdo, $schema), $this->hasher, $this, $this);
    }

    public static function connect(): PDO
    {
        $config = TestDatabaseGuard::connectionConfigFromEnvironment();
        TestDatabaseGuard::assertSafeForDestructiveWork($config);
        $pdo = new PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'],
            $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        if ($pdo->query('select current_database()')->fetchColumn() !== $config['database']) {
            throw new RuntimeException('OWNER_TEST_DATABASE_MISMATCH');
        }

        return $pdo;
    }

    public function authorize(SessionId $session, string $purpose): HostIdentity
    {
        if ($this->pdo->inTransaction() || $this->denied || $session->tenant->value !== 'tenant-a') {
            throw new ContractViolation(ErrorCode::AccessDenied);
        }

        return new HostIdentity($session->tenant, new Ref($session->tenant, 'host-actor'), null,
            new Ref($session->tenant, 'host-authorization'), $this->policy);
    }

    public function current(ExecutionContext $context, Ref $snapshot): int
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Host snapshot lookup under owner transaction');
        }

        return $this->revision;
    }

    public function canonicalize(mixed $value): string
    {
        return (new Canonicalizer)->canonicalize($value);
    }

    public function canonicalizeJson(string $json): string
    {
        return (new Canonicalizer)->canonicalizeJson($json);
    }

    public function context(): ExecutionContext
    {
        return ExecutionContext::fromHost($this, new SessionId(new TenantId('tenant-a'), 'session'),
            'chatom.intake', new Correlation('test-trace', 'test-request'));
    }

    public function bind(): void
    {
        $context = $this->context();
        $tenant = $context->identity->tenant;
        $hash = new PayloadHash('sha-256:'.str_repeat('a', 64));
        (new SessionRepository($this->environment))->bind($context, new SessionBinding($context->session,
            new InstanceId($tenant, OwnerContractsDouble::ASSISTANT), new Ref($tenant, 'config:v1'),
            $hash, $hash, new Ref($tenant, 'bundle:v1'), $hash));
    }

    public function prepare(IncomingInput $input): IntakeContext
    {
        $context = $this->context();
        $tenant = $context->identity->tenant;

        return new IntakeContext($context, new ContextSnapshot(new Ref($tenant, 'snapshot'), 1,
            new PayloadHash('sha-256:'.str_repeat('b', 64)), $context->scopeHash($this->hasher)),
            new InstanceId($tenant, OwnerContractsDouble::ASSISTANT),
            new InputPayload(new Ref($tenant, 'input:'.$input->key()), new PayloadHash('sha-256:'.$input->hash())));
    }

    public function inbox(): PostgresInbox
    {
        return new PostgresInbox(new IntakeRepository($this->environment), $this->hasher, $this->prepare(...));
    }

    public function count(string $table): int
    {
        return (int) $this->environment->db->execute('select count(*) from '.$this->environment->db->table($table))->fetchColumn();
    }
}
