<?php

namespace SilverStripe\Forager\Interfaces;

/**
 * A fetcher that can leave out the records of some subclasses of the class it fetches
 *
 * A ReindexJob gives a configured subclass its own fetcher when the subclass needs a smaller batch size or a
 * different fetcher. It then excludes the subclass from the fetcher of its parent, so each record is fetched once.
 * Fetchers that do not implement this interface fetch every record of their class, subclasses included.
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
