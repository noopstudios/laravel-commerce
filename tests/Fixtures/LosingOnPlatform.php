<?php

namespace Noop\Commerce\Tests\Fixtures;

use Carbon\CarbonImmutable;
use Closure;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Data\RemoteDocument;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\On\OnPlatform;

/**
 * Moloni ON without HTTP, for Moloni's real issuing job: the first insert never arrives and its
 * answer is lost; the others are issued.
 */
class LosingOnPlatform extends OnPlatform
{
    public int $inserts = 0;

    /** @var array<int, int> Id => total in cents. */
    public array $issued = [];

    private int $total = 0;

    public function prepare(InvoiceDocument $document, CarbonImmutable $today): array
    {
        $this->total = $document->expected_total_cents;
        $document->customer_id = 301;

        return [];
    }

    public function insert(DocumentType $type, array $prepared): int
    {
        if (++$this->inserts === 1) {
            throw new MoloniException('Timed out.', FailureType::Unknown);
        }

        $id = 7000 + $this->inserts;
        $this->issued[$id] = $this->total;

        return $id;
    }

    public function reconcile(InvoiceDocument $document, Closure $recordedElsewhere): Reconciliation
    {
        return Reconciliation::absent();
    }

    public function document(DocumentType $type, int $documentId): RemoteDocument
    {
        return new RemoteDocument(number: "S/{$documentId}", totalCents: $this->issued[$documentId], cancelled: false);
    }
}
