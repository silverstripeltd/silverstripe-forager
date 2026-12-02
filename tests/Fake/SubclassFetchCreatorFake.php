<?php

namespace SilverStripe\Forager\Tests\Fake;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\Interfaces\DocumentFetchCreatorInterface;
use SilverStripe\Forager\Interfaces\DocumentFetcherInterface;

/**
 * Gives DataObjectSubclassFake, and no other class, a DataObjectFetcherFake
 */
class SubclassFetchCreatorFake implements DocumentFetchCreatorInterface, TestOnly
{

    public function appliesTo(string $class): bool
    {
        return $class === DataObjectSubclassFake::class;
    }

    public function createFetcher(string $class): DocumentFetcherInterface
    {
        return DataObjectFetcherFake::create($class);
    }

}
