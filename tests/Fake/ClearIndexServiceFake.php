<?php

namespace SilverStripe\Forager\Tests\Fake;

/**
 * A service whose clearIndexDocuments() returns a scripted number of removed documents per call. A 0 in the script
 * stands for a call that was served documents the service had already deleted.
 */
class ClearIndexServiceFake extends ServiceFake
{

    /**
     * @var int[] Documents removed by each call, in order. Calls beyond the script remove nothing.
     */
    public array $removals = [];

    public int $total = 0;

    public int $clearCalls = 0;

    public function __construct(array $removals = [], int $total = 0)
    {
        $this->removals = $removals;
        $this->total = $total;
    }

    public function clearIndexDocuments(string $indexSuffix, int $batchSize): int
    {
        $this->clearCalls++;
        $removed = (int) array_shift($this->removals);
        $this->total = max(0, $this->total - $removed);

        return $removed;
    }

    public function getDocumentTotal(string $indexSuffix): int
    {
        return $this->total;
    }

}
