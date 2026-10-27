<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Search;

use Chatom\Search\Contracts\SearchProjectionSink;
use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionWriteResult;
use Chatom\Search\Exceptions\ProjectionContentConflict;
use PDO;
use RuntimeException;

/** Executable destination contract, not a vendor adapter. Each worker has its own PDO. */
final class AtomicSearchSink implements SearchProjectionSink
{
    public PDO $database;

    public bool $loseResponse = false;

    /** @var list<string> */
    public array $keys = [];

    public function __construct(string $path = ':memory:')
    {
        $this->database = new PDO('sqlite:'.$path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->database->exec('PRAGMA busy_timeout=10000');
        $this->database->exec('CREATE TABLE IF NOT EXISTS generations (destination TEXT, tenant TEXT, space TEXT,
            generation INTEGER, PRIMARY KEY (destination, tenant, space))');
        $this->database->exec('CREATE TABLE IF NOT EXISTS documents (destination TEXT, tenant TEXT, space TEXT, document_id TEXT,
            generation INTEGER, revision INTEGER, content_hash TEXT, kind TEXT, document TEXT,
            PRIMARY KEY (destination, tenant, space, document_id))');
    }

    public function apply(SearchProjectionMutation $mutation): ProjectionWriteResult
    {
        $this->keys[] = $mutation->idempotencyKey;
        $scope = [$mutation->destinationId, $mutation->tenant?->value ?? '', $mutation->space->value];
        $advance = $this->database->prepare('INSERT INTO generations VALUES (?, ?, ?, ?)
            ON CONFLICT (destination, tenant, space) DO UPDATE SET generation=excluded.generation
            WHERE excluded.generation > generations.generation');
        $advance->execute([...$scope, $mutation->generation]);
        $query = $this->database->prepare('INSERT INTO documents
            SELECT ?, ?, ?, ?, ?, ?, ?, ?, ? WHERE EXISTS
                (SELECT 1 FROM generations WHERE destination=? AND tenant=? AND space=? AND generation=?)
            ON CONFLICT (destination, tenant, space, document_id) DO UPDATE SET generation=excluded.generation,
            revision=excluded.revision, content_hash=excluded.content_hash, kind=excluded.kind, document=excluded.document
            WHERE excluded.generation > documents.generation
               OR (excluded.generation = documents.generation AND excluded.revision > documents.revision)');
        $query->execute([$mutation->destinationId, $mutation->tenant?->value ?? '', $mutation->space->value, $mutation->documentId,
            $mutation->generation, $mutation->revision, $mutation->contentHash(), $mutation->kind->value,
            json_encode($mutation->document, JSON_THROW_ON_ERROR), ...$scope, $mutation->generation]);

        if ($query->rowCount() === 1) {
            if ($this->loseResponse) {
                $this->loseResponse = false;

                throw new RuntimeException('response lost after destination committed');
            }

            return ProjectionWriteResult::Applied;
        }
        $row = $this->row($mutation->documentId, $mutation->destinationId, $mutation->tenant?->value ?? '', $mutation->space->value);

        if ($row !== [] && (int) $row['generation'] === $mutation->generation && (int) $row['revision'] === $mutation->revision) {
            if ($row['content_hash'] !== $mutation->contentHash()) {
                throw new ProjectionContentConflict('SEARCH_PROJECTION_CONTENT_CONFLICT');
            }

            return ProjectionWriteResult::AlreadyApplied;
        }

        return ProjectionWriteResult::Superseded;
    }

    /** @return array<string, mixed> */
    public function row(string $documentId, string $destination = 'test.search', string $tenant = '', string $space = 'forum'): array
    {
        $query = $this->database->prepare('SELECT * FROM documents WHERE destination=? AND tenant=? AND space=? AND document_id=?');
        $query->execute([$destination, $tenant, $space, $documentId]);

        return $query->fetch(PDO::FETCH_ASSOC) ?: [];
    }
}
