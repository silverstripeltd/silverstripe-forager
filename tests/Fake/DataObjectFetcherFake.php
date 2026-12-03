<?php

namespace SilverStripe\Forager\Tests\Fake;

use SilverStripe\Dev\TestOnly;
use SilverStripe\Forager\DataObject\DataObjectFetcher;

/**
 * A fetcher class other than DataObjectFetcher. It represents a fetcher that a project adds
 */
class DataObjectFetcherFake extends DataObjectFetcher implements TestOnly
{
}
