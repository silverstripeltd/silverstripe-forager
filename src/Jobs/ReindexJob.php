<?php

namespace SilverStripe\Forager\Jobs;

use InvalidArgumentException;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forager\Interfaces\ClassExcludingFetcherInterface;
use SilverStripe\Forager\Interfaces\DocumentFetcherInterface;
use SilverStripe\Forager\Service\DocumentFetchCreatorRegistry;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\Forager\Service\IndexData;
use SilverStripe\Forager\Service\Indexer;
use SilverStripe\Forager\Service\Traits\ConfigurationAware;
use SilverStripe\Forager\Service\Traits\RegistryAware;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * @property DocumentFetcherInterface[]|null $fetchers
 * @property int|null $fetcherIndex
 * @property string|null $indexSuffix
 * @property array|null $onlyClasses
 */
class ReindexJob extends BatchJob
{

    use Injectable;
    use ConfigurationAware;
    use Extensible;
    use RegistryAware;

    private static array $dependencies = [
        'registry' => '%$' . DocumentFetchCreatorRegistry::class,
        'configuration' => '%$' . IndexConfiguration::class,
    ];

    public function __construct(?string $indexSuffix = null, ?array $onlyClasses = [])
    {
        parent::__construct();

        $this->setIndexSuffix($indexSuffix);
        $this->setOnlyClasses($onlyClasses);
    }

    public function getTitle(): string
    {
        $title = sprintf('Reindex all documents in index with suffix "%s"', $this->getIndexSuffix());

        if ($this->getOnlyClasses()) {
            $title = sprintf('%s %s', $title, implode(',', $this->getOnlyClasses()));
        }

        return $title;
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function setup(): void
    {
        $this->extend('onBeforeSetup');

        if (!$this->getIndexSuffix()) {
            throw new InvalidArgumentException('An index suffix must be specified');
        }

        $config = $this->getConfiguration();
        $indexData = $config->getIndexDataForSuffix($this->getIndexSuffix());

        $indexData->withIndexContext(function (IndexData $indexData): void {
            // A fetcher for a class also returns the records of its subclasses. A class that extends another class
            // in the list gets no fetcher here, so the job does not fetch its records twice
            $classes = $this->getOnlyClasses()
                ? $indexData::withoutSubclasses($this->getOnlyClasses())
                : $indexData->getBaseClasses();

            // Batch sizes apply across indexes, so a subclass another index configures can have its own fetcher
            $fetchers = $this->createFetchers($classes, $this->getConfiguration()->getSearchableClasses());
            $steps = 0;

            foreach ($fetchers as $class => $fetcher) {
                $batches = $fetcher->getTotalBatches();

                // process() takes one step per fetch. A fetcher with no batches would take a step the total does
                // not count, and the job would complete before its last fetcher
                if ($batches === 0) {
                    unset($fetchers[$class]);

                    continue;
                }

                $steps += $batches;
            }

            $this->totalSteps = $steps;
            $this->isComplete = $steps === 0;
            $this->currentStep = 0;
            $this->setFetchers(array_values($fetchers));
            $this->setFetcherIndex(0);
        });

        $this->extend('onAfterSetup');
    }

    /**
     * Let's process a single node
     */
    public function process(): void
    {
        $this->currentStep++;
        $this->extend('onBeforeProcess');
        $config = $this->getConfiguration();
        $indexData = $config->getIndexDataForSuffix($this->getIndexSuffix());

        $indexData->withIndexContext(function (): void {

            $fetcher = $this->getFetcher($this->getFetcherIndex());

            // We must have finished processing all of our Fetchers
            if (!$fetcher) {
                $this->isComplete = true;

                return;
            }

            // The Fetcher itself knows what batch size and offset to use.
            // It's ok if this is an empty array. The Indexer
            // will simply not process anything
            $documents = $fetcher->fetch();

            // Use the same batch size on the Fetcher for the Indexer
            $indexer = Indexer::create(
                $this->getIndexSuffix(),
                $documents,
                Indexer::METHOD_ADD,
                $fetcher->getBatchSize()
            );
            $indexer->setProcessDependencies(false);

            while (!$indexer->finished()) {
                $indexer->processNode();
            }

            // Let's check if the Fetcher still has more records for us to process
            $nextOffset = $fetcher->getOffset() + $fetcher->getBatchSize();

            if ($nextOffset >= $fetcher->getTotalDocuments()) {
                // We have finished processing all the records for this Fetcher, so let's move to the next one
                $this->incrementFetcherIndex();
            } else {
                // Keep going with this Fetcher, but move to the next batch
                $fetcher->incrementOffsetUp();
            }
        });

        $this->extend('onAfterProcess');

        // We've completed all the steps that we expected to have
        if ($this->currentStep >= $this->totalSteps) {
            $this->isComplete = true;

            return;
        }

        $this->cooldown();
    }

    /**
     * Create a fetcher for each class, and for each configured subclass that needs a fetcher of its own
     *
     * The job runs the fetchers in the order of the result. A parent comes before its subclasses, so the documents
     * from a subclass's fetcher replace the documents from its parent's fetcher.
     *
     * @param string[] $classes Classes that do not extend one another
     * @param string[] $configuredClasses The classes that the indexes configure
     * @return array<string, DocumentFetcherInterface> The fetchers, keyed by declared class name
     */
    private function createFetchers(array $classes, array $configuredClasses): array
    {
        $fetchers = [];

        foreach ($classes as $class) {
            $fetcher = $this->getRegistry()->getFetcher($class);

            // Keyed by the declared class name, which is what get_parent_class() returns below
            if ($fetcher) {
                $fetchers[ClassInfo::class_name($class)] = $fetcher;
            }
        }

        $subclasses = [];

        foreach ($configuredClasses as $configuredClass) {
            foreach ($classes as $class) {
                if (is_subclass_of($configuredClass, $class)) {
                    $subclasses[] = ClassInfo::class_name($configuredClass);

                    break;
                }
            }
        }

        $subclasses = array_unique($subclasses);

        // Sort parents before subclasses. The loop then finds the fetcher of a subclass's nearest parent among the
        // fetchers it already created
        usort($subclasses, function (string $a, string $b): int {
            return count(class_parents($a)) <=> count(class_parents($b));
        });

        foreach ($subclasses as $subclass) {
            $parent = get_parent_class($subclass);

            while ($parent && !array_key_exists($parent, $fetchers)) {
                $parent = get_parent_class($parent);
            }

            $fetcher = $this->getRegistry()->getFetcher($subclass);

            if (!$parent || !$fetcher) {
                continue;
            }

            $parentFetcher = $fetchers[$parent];
            $canExclude = $parentFetcher instanceof ClassExcludingFetcherInterface
                && $parentFetcher->canExcludeClasses();
            $differentFetcher = $fetcher::class !== $parentFetcher::class;
            $smallerBatches = $fetcher->getBatchSize() < $parentFetcher->getBatchSize();

            // A smaller batch size has an effect only when the parent's fetcher leaves the records out. A subclass
            // with a different fetcher class keeps that fetcher in all cases. It runs after the parent's fetcher, so
            // its documents replace the parent's
            if (!$differentFetcher && !($smallerBatches && $canExclude)) {
                continue;
            }

            // setup() drops a fetcher with no batches. The parent's fetcher then keeps this subclass, so it returns
            // subclass records that are added while the job runs
            if ($fetcher->getTotalBatches() === 0) {
                continue;
            }

            if ($canExclude) {
                $parentFetcher->setExcludedClasses(array_merge($parentFetcher->getExcludedClasses(), [$subclass]));
            }

            $fetchers[$subclass] = $fetcher;
        }

        return $fetchers;
    }

    public function getFetchers(): ?array
    {
        if (is_bool($this->fetchers)) {
            return null;
        }

        return $this->fetchers;
    }

    private function setFetchers(?array $fetchers): void
    {
        $this->fetchers = $fetchers;
    }

    public function getFetcher(int $index): ?DocumentFetcherInterface
    {
        return $this->getFetchers()[$index] ?? null;
    }

    public function setFetcher(int $index, DocumentFetcherInterface $fetcher): void
    {
        $this->fetchers[$index] = $fetcher;
    }

    public function getFetcherIndex(): ?int
    {
        if (is_bool($this->fetcherIndex)) {
            return null;
        }

        return $this->fetcherIndex;
    }

    private function setFetcherIndex(?int $fetchIndex): void
    {
        $this->fetcherIndex = $fetchIndex;
    }

    private function incrementFetcherIndex(): void
    {
        $this->fetcherIndex++;
    }

    public function getIndexSuffix(): ?string
    {
        if (is_bool($this->indexSuffix)) {
            return null;
        }

        return $this->indexSuffix;
    }

    private function setIndexSuffix(?string $indexSuffix): void
    {
        $this->indexSuffix = $indexSuffix;
    }

    public function getOnlyClasses(): ?array
    {
        if (is_bool($this->onlyClasses)) {
            return null;
        }

        return $this->onlyClasses;
    }

    private function setOnlyClasses(?array $onlyClasses): void
    {
        $this->onlyClasses = $onlyClasses;
    }

}
