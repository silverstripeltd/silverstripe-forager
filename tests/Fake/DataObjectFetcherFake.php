<?php

namespace SilverStripe\Forager\Tests\Fake;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\DataObject\DataObjectFetcher;

/**
 * A fetcher of a different class from DataObjectFetcher, standing in for a project's own fetcher
 */
class DataObjectFetcherFake extends DataObjectFetcher implements TestOnly
{
}
