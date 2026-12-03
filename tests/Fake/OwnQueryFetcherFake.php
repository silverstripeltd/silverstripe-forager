<?php

namespace SilverStripe\Forager\Tests\Fake;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\DataObject\DataObjectDocument;
use SilverStripe\Forager\DataObject\DataObjectFetcher;
use SilverStripe\ORM\DataList;

/**
 * A DataObjectFetcher subclass whose fetch() runs its own query, which does not apply the excluded classes
 */
class OwnQueryFetcherFake extends DataObjectFetcher implements TestOnly
{

    public function __construct(private string $class)
    {
        parent::__construct($class);
    }

    public function fetch(): array
    {
        $list = DataList::create($this->class)
            ->sort('ID', 'ASC')
            ->limit($this->getBatchSize(), $this->getOffset());
        $docs = [];

        foreach ($list as $record) {
            $docs[] = DataObjectDocument::create($record);
        }

        return $docs;
    }

}
