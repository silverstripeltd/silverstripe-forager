<?php

namespace SilverStripe\Forager\Tests\Fake;

use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\DataObject\DataObjectFetcher;
use SilverStripe\Forager\Interfaces\DocumentFetcherInterface;
use SilverStripe\Forager\Interfaces\DocumentInterface;

/**
 * A fetcher that does not implement ClassExcludingFetcherInterface, so it returns every record of its class
 */
class NonExcludingFetcherFake implements DocumentFetcherInterface, TestOnly
{

    use Injectable;

    private DataObjectFetcher $fetcher;

    public function __construct(string $class)
    {
        $this->fetcher = DataObjectFetcher::create($class);
    }

    public function getBatchSize(): int
    {
        return $this->fetcher->getBatchSize();
    }

    public function setBatchSize(int $batchSize): void
    {
        $this->fetcher->setBatchSize($batchSize);
    }

    public function getOffset(): int
    {
        return $this->fetcher->getOffset();
    }

    public function setOffset(int $offset): void
    {
        $this->fetcher->setOffset($offset);
    }

    public function incrementOffsetUp(): void
    {
        $this->fetcher->incrementOffsetUp();
    }

    public function incrementOffsetDown(): void
    {
        $this->fetcher->incrementOffsetDown();
    }

    public function fetch(): array
    {
        return $this->fetcher->fetch();
    }

    public function getTotalDocuments(): int
    {
        return $this->fetcher->getTotalDocuments();
    }

    public function getTotalBatches(): int
    {
        return $this->fetcher->getTotalBatches();
    }

    public function createDocument(array $data): ?DocumentInterface
    {
        return $this->fetcher->createDocument($data);
    }

}
