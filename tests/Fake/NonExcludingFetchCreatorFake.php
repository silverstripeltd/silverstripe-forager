<?php

namespace SilverStripe\Forager\Tests\Fake;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\Interfaces\DocumentFetchCreatorInterface;
use SilverStripe\Forager\Interfaces\DocumentFetcherInterface;

/**
 * Gives DataObjectFake and its subclasses a NonExcludingFetcherFake
 */
class NonExcludingFetchCreatorFake implements DocumentFetchCreatorInterface, TestOnly
{

    public function appliesTo(string $class): bool
    {
        return is_a($class, DataObjectFake::class, true);
    }

    public function createFetcher(string $class): DocumentFetcherInterface
    {
        return NonExcludingFetcherFake::create($class);
    }

}
