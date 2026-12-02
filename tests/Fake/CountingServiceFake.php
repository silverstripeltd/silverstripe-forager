<?php

namespace SilverStripe\Forager\Tests\Fake;

/**
 * A ServiceFake that counts how many batches it was sent, so a test can tell one job carrying many
 * documents apart from many jobs carrying one each.
 */
class CountingServiceFake extends ServiceFake
{

    public int $addDocumentsCalls = 0;

    /**
     * The identifier of each document sent to addDocuments(), once per send
     *
     * @var string[]
     */
    public array $addedIdentifiers = [];

    public function addDocuments(string $indexSuffix, array $documents): array
    {
        $this->addDocumentsCalls++;

        foreach ($documents as $document) {
            $this->addedIdentifiers[] = $document->getIdentifier();
        }

        return parent::addDocuments($indexSuffix, $documents);
    }

}
