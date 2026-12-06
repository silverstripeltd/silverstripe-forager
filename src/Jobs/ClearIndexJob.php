<?php

namespace SilverStripe\Forager\Jobs;

use InvalidArgumentException;
use RuntimeException;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forager\Exception\IndexingServiceException;
use SilverStripe\Forager\Interfaces\IndexingInterface;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\Forager\Service\Traits\ServiceAware;

/**
 * Removes every document from an index, one batch per step.
 *
 * The job runs until consecutive steps remove nothing, rather than for a step count set from the index's document
 * total. A service can take a few seconds to hide deleted documents from its listings and totals, so a step can be
 * served documents that an earlier step already deleted. The service reports those as not removed, and the job waits
 * and tries again before it treats the index as empty.
 *
 * @property int|null $batchOffset
 * @property int|null $batchSize
 * @property string|null $indexSuffix
 * @property int|null $removedTotal
 * @property int|null $idleSteps
 */
class ClearIndexJob extends BatchJob
{

    use Injectable;
    use ServiceAware;

    private static array $dependencies = [
        'indexService' => '%$' . IndexingInterface::class,
    ];

    /**
     * The number of consecutive steps that must remove no documents before the index is treated as empty
     */
    private static int $idle_steps_to_complete = 2;

    /**
     * Seconds to wait after a step that removed no documents. Set it to at least the time the service takes to hide
     * deleted documents from listings, so that the next step sees the index as it is.
     */
    private static int $idle_step_wait_seconds = 5;

    public function __construct(?string $indexSuffix = null, ?int $batchSize = null)
    {
        parent::__construct();

        if (!$indexSuffix) {
            return;
        }

        // Use the provided batch size, or get the top level batch size from IndexConfiguration
        // Bit of an assumption here that using the global batch size is fine since this process usually doesn't involve
        // us interacting with DataObjects
        $batchSize = $batchSize ?: IndexConfiguration::singleton()->getBatchSize();

        $this->setIndexSuffix($indexSuffix);
        $this->setBatchSize($batchSize);

        if (!$this->getBatchSize() || $this->getBatchSize() < 1) {
            throw new InvalidArgumentException('Batch size must be greater than 0');
        }
    }

    /**
     * @throws IndexingServiceException
     */
    public function setup(): void
    {
        // An estimate for the progress display. The job runs until steps stop removing documents, so it can take more
        // steps than this. Minimum of 1 step so that we trigger process() at least once to report on our Documents
        $this->totalSteps = max(
            1,
            (int) ceil($this->getIndexService()->getDocumentTotal($this->getIndexSuffix()) / $this->getBatchSize())
        );
        $this->currentStep = 0;
        $this->removedTotal = 0;
        $this->idleSteps = 0;
    }

    public function getTitle(): string
    {
        return sprintf('Search clear index %s', $this->getIndexSuffix());
    }

    /**
     * @throws IndexingServiceException
     */
    public function process(): void
    {
        Environment::increaseMemoryLimitTo();
        Environment::increaseTimeLimitTo();

        $this->currentStep++;

        $numRemoved = $this->getIndexService()->clearIndexDocuments($this->getIndexSuffix(), $this->getBatchSize());

        if ($numRemoved > 0) {
            $this->removedTotal = (int) $this->removedTotal + $numRemoved;
            $this->idleSteps = 0;
            $this->keepRunning();

            $this->addMessage(sprintf(
                '[Step %d]: %d documents removed this iteration. %d removed in total.',
                $this->currentStep,
                $numRemoved,
                $this->removedTotal
            ));

            $this->cooldown();

            return;
        }

        // Nothing was removed: either the index is empty, or the service listed documents it had already deleted
        $this->idleSteps = (int) $this->idleSteps + 1;

        if ($this->idleSteps < $this->config()->get('idle_steps_to_complete')) {
            $this->keepRunning();
            $this->addMessage(sprintf(
                '[Step %d]: No documents removed this iteration. Checking again in %d seconds.',
                $this->currentStep,
                $this->config()->get('idle_step_wait_seconds')
            ));

            sleep($this->config()->get('idle_step_wait_seconds'));

            return;
        }

        $remainingDocuments = $this->getIndexService()->getDocumentTotal($this->getIndexSuffix());

        if ($remainingDocuments === 0) {
            $this->isComplete = true;
            $this->addMessage(sprintf(
                'Removed %d documents from index "%s". The index is empty.',
                $this->removedTotal,
                $this->getIndexSuffix()
            ));

            return;
        }

        throw new RuntimeException(sprintf(
            'Removed %d documents, but the document total from your index is still showing as %d and the last %d'
            . ' attempts removed nothing. Deleting documents is often an asynchronous task for services, so it might'
            . ' just still be processing your delete requests. Try running the job again after a few minutes.',
            $this->removedTotal,
            $remainingDocuments,
            $this->idleSteps
        ));
    }

    /**
     * Keeps the progress display's step count ahead of the current step while the job continues
     */
    private function keepRunning(): void
    {
        if ($this->currentStep < $this->totalSteps) {
            return;
        }

        $this->totalSteps = $this->currentStep + 1;
    }

    public function getBatchSize(): ?int
    {
        if (is_bool($this->batchSize)) {
            return null;
        }

        return $this->batchSize;
    }

    private function setBatchSize(?int $batchSize): void
    {
        $this->batchSize = $batchSize;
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

}
