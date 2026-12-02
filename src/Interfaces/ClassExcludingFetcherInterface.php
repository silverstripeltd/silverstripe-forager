<?php

namespace SilverStripe\Forager\Interfaces;

/**
 * A fetcher that can leave out the records of some subclasses of the class it fetches
 *
 * ReindexJob can give a configured subclass a fetcher of its own. It then passes the subclass to the parent's fetcher
 * through setExcludedClasses(), so the parent's fetcher does not return those records. A fetcher that does not
 * implement this interface returns every record of its class, subclasses included.
 *
 * An implementation leaves the excluded records out of both fetch() and getTotalDocuments(). A subclass of
 * DataObjectFetcher that overrides either method must apply getExcludedClasses() itself, or the excluded records are
 * sent by both fetchers.
 */
interface ClassExcludingFetcherInterface extends DocumentFetcherInterface
{

    /**
     * Leave out the records of these classes and of their subclasses
     *
     * @param string[] $classes
     */
    public function setExcludedClasses(array $classes): void;

    /**
     * @return string[]
     */
    public function getExcludedClasses(): array;

}
