<?php

namespace SilverStripe\Forager\DataObject;

use InvalidArgumentException;
use ReflectionMethod;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forager\Interfaces\ClassExcludingFetcherInterface;
use SilverStripe\Forager\Interfaces\DocumentInterface;
use SilverStripe\Forager\Service\IndexConfiguration;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;

class DataObjectFetcher implements ClassExcludingFetcherInterface
{

    use Configurable;
    use Injectable;

    private ?string $dataObjectClass = null;

    private int $batchSize;

    private int $offset = 0;

    /**
     * @var string[]
     */
    private array $excludedClasses = [];

    /**
     * The excluded classes and their subclasses. setExcludedClasses() finds them once for all later queries
     *
     * @var string[]
     */
    private array $excludedClassNames = [];

    private static string $fetch_sort = 'ID';

    private static string $fetch_sort_direction = 'ASC';

    public function __construct(string $class)
    {
        if (!is_subclass_of($class, DataObject::class)) {
            throw new InvalidArgumentException(sprintf(
                '%s is not a subclass of %s',
                $class,
                DataObject::class
            ));
        }

        $this->dataObjectClass = $class;
        // Default batch size is whatever has been configured for this class (or the default index batch size)
        $this->batchSize = IndexConfiguration::singleton()->getLowestBatchSizeForClass($class);
    }

    public function getBatchSize(): int
    {
        return $this->batchSize;
    }

    public function setBatchSize(int $batchSize): void
    {
        $this->batchSize = $batchSize;
    }

    public function setExcludedClasses(array $classes): void
    {
        $this->excludedClasses = array_values($classes);
        $excludedClassNames = [];

        foreach ($this->excludedClasses as $class) {
            $excludedClassNames = array_merge($excludedClassNames, array_values(ClassInfo::subclassesFor($class)));
        }

        $this->excludedClassNames = array_values(array_unique($excludedClassNames));
    }

    public function getExcludedClasses(): array
    {
        return $this->excludedClasses;
    }

    /**
     * True when this class declares both fetch() and getTotalDocuments(), as both use createDataList()
     *
     * A subclass that overrides either method gets false, because its query might not apply the excluded classes.
     * A subclass that applies them, for example through createDataList(), can override this method to return true.
     */
    public function canExcludeClasses(): bool
    {
        foreach (['fetch', 'getTotalDocuments'] as $method) {
            if ((new ReflectionMethod($this, $method))->getDeclaringClass()->getName() !== self::class) {
                return false;
            }
        }

        return true;
    }

    public function getOffset(): int
    {
        return $this->offset;
    }

    public function setOffset(int $offset): void
    {
        $this->offset = $offset;
    }

    public function incrementOffsetUp(): void
    {
        $this->offset += $this->batchSize;
    }

    public function incrementOffsetDown(): void
    {
        // Never go below 0
        $this->offset = max(0, $this->offset - $this->batchSize);
    }

    /**
     * @return DocumentInterface[]
     */
    public function fetch(): array
    {
        // get configurable sort options
        $sortBy = static::config()->get('fetch_sort') ?? 'ID';
        $sortDirection = static::config()->get('fetch_sort_direction') ?? 'ASC';

        // sort (default by ID) to ensure consistent ordering across batches
        $list = $this->createDataList($this->getBatchSize(), $this->getOffset())
            ->sort($sortBy, $sortDirection);

        $docs = [];

        foreach ($list as $record) {
            $docs[] = DataObjectDocument::create($record);
        }

        return $docs;
    }

    public function getTotalDocuments(): int
    {
        return $this->createDataList()->count();
    }

    public function getTotalBatches(): int
    {
        $total = $this->getTotalDocuments();

        if ($total === 0) {
            return 0;
        }

        return max(1, (int) ceil($total / $this->getBatchSize()));
    }

    public function createDocument(array $data): ?DocumentInterface
    {
        $idField = DataObjectDocument::config()->get('record_id_field');
        $ID = $data[$idField] ?? null;

        if (!$ID) {
            throw new InvalidArgumentException(sprintf(
                'No %s field found: %s',
                $idField,
                print_r($data, true)
            ));
        }

        $dataObject = DataObject::get_by_id($this->dataObjectClass, $ID);

        if (!$dataObject) {
            return null;
        }

        return DataObjectDocument::create($dataObject);
    }

    protected function createDataList(?int $limit = null, ?int $offset = 0): DataList
    {
        $list = DataList::create($this->dataObjectClass);

        if ($this->excludedClassNames) {
            $list = $list->exclude('ClassName', $this->excludedClassNames);
        }

        return $list->limit($limit, $offset);
    }

}
