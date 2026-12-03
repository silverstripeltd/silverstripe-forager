<?php

namespace SilverStripe\Forager\Interfaces;

/**
 * A fetcher that can leave out the records of some subclasses of the class it fetches
 *
 * ReindexJob can give a configured subclass a fetcher of its own. If canExcludeClasses() returns true, the job then
 * passes the subclass to the parent's fetcher through setExcludedClasses(). The parent's fetcher then does not return
 * those records. A fetcher that does not implement this interface returns every record of its class, subclasses
 * included.
 */
interface ClassExcludingFetcherInterface extends DocumentFetcherInterface
{

    /**
     * Whether fetch() and getTotalDocuments() both leave out the excluded classes
     *
     * ReindexJob stops paging a fetcher when the offset reaches getTotalDocuments(). If only that method left the
     * records out, the job would not send the last records of the fetcher. Return false unless both methods apply
     * the excluded classes.
     */
    public function canExcludeClasses(): bool;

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
