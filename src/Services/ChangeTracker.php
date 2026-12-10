<?php


namespace SilverStripe\Headless\Services;


use SilverStripe\Assets\File;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\EventDispatcher\Dispatch\Dispatcher;
use SilverStripe\EventDispatcher\Symfony\Event;
use SilverStripe\Headless\Extensions\DataObjectHashExtension;
use SilverStripe\Headless\GraphQL\ModelLoader;
use SilverStripe\Headless\Model\PublishQueueItem;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\ValidationException;

/**
 * Does idempotent tracking of changes to dataobjects during a request
 */
class ChangeTracker
{
    use Injectable;
    use Configurable;

    const TYPE_UPDATED = 'UPDATED';
    const TYPE_DELETED = 'DELETED';
    const STAGE_ALL = 'ALL';

    /**
     * Classes that are never content and must never enter the publish queue.
     *
     * The model loader is often configured with `included_dataobjects: '*'`,
     * which exposes every DataObject to GraphQL. That is not the same thing as
     * "this object should be published", and using the same list caused
     * LoginSession rows to be queued on every CMS request (949k rows on
     * Griffin's before this was added).
     *
     * @config
     * @var array
     */
    private static $excluded_classes = [
        'SilverStripe\\Versioned\\ChangeSet',
        'SilverStripe\\Versioned\\ChangeSetItem',
    ];

    /**
     * Whole namespaces that are never publishable content. Security and session
     * objects are written on every login; the queue is not the place for them.
     *
     * @config
     * @var array
     */
    private static $excluded_namespaces = [
        'SilverStripe\\Security\\',
        'SilverStripe\\SessionManager\\',
        'SilverStripe\\Headless\\Model\\',
        'SilverStripe\\NextJS\\Model\\',
        'Sminnee\\ApiKey\\',
    ];

    /**
     * @var bool
     */
    private static $has_registered = false;

    /**
     * @var array
     */
    private static $queue = [];

    /**
     * This class should only work as a singleton, but track the registration state so that
     * use of instances doesn't create redundancies.
     */
    public function __construct()
    {
        if (!self::$has_registered) {
            \register_shutdown_function([static::class, 'persist']);
            self::$has_registered = true;
        }
    }

    /**
     * Whether this object should be tracked at all.
     */
    public static function tracks(DataObject $dataObject): bool
    {
        $className = $dataObject->ClassName;

        foreach ((array) static::config()->get('excluded_namespaces') as $namespace) {
            if (str_starts_with($className, $namespace)) {
                return false;
            }
        }

        foreach ((array) static::config()->get('excluded_classes') as $class) {
            if (is_a($dataObject, $class)) {
                return false;
            }
        }

        return ModelLoader::includes($dataObject);
    }

    /**
     * @param DataObject&DataObjectHashExtension $dataObject
     * @param string $event
     * @param string $stage
     */
    public function record(DataObject $dataObject, string $event, string $stage): void
    {
        if (!static::tracks($dataObject)) {
            return;
        }

        // Overwrite the previous state. We only care about what happened last.
        self::$queue[$dataObject->getHashID() . '__' . $stage] = [
            $dataObject->baseClass(),
            $dataObject->ID,
            $event,
            $stage
        ];
    }

    /**
     * Persist everything recorded during this request.
     *
     * One DELETE and one multi-row INSERT replace the previous 2 queries per
     * changed object. The queue is cleared first so the writes below cannot
     * re-enter the tracker and duplicate themselves at shutdown.
     *
     * @throws ValidationException
     */
    public static function persist(): void
    {
        $queue = self::$queue;
        if (empty($queue)) {
            return;
        }
        self::$queue = [];

        $rows = [];
        foreach ($queue as $sku => $tuple) {
            list ($class, $id, $event) = $tuple;
            list ($hash, $stage) = explode('__', $sku);

            $size = 0;
            if ($class === File::class || is_subclass_of($class, File::class)) {
                $file = File::get_by_id($id);
                $size = $file ? $file->getAbsoluteSize() : 0;
            }

            $rows[] = [
                'ObjectClass' => $class,
                'ObjectID' => $id,
                'Type' => $event,
                'Stage' => $stage,
                'ObjectHash' => $hash,
                'Size' => $size,
            ];
        }

        $conditions = [];
        $deleteParams = [];
        foreach ($rows as $row) {
            $conditions[] = '(`ObjectHash` = ? AND `Stage` = ?)';
            $deleteParams[] = $row['ObjectHash'];
            $deleteParams[] = $row['Stage'];
        }
        DB::prepared_query(
            'DELETE FROM `PublishQueueItem` WHERE ' . implode(' OR ', $conditions),
            $deleteParams
        );

        $now = DBDatetime::now()->getValue();
        $placeholders = [];
        $insertParams = [];
        foreach ($rows as $row) {
            $placeholders[] = '(?,?,?,?,?,?,?,?)';
            $insertParams[] = $row['ObjectClass'];
            $insertParams[] = $row['ObjectID'];
            $insertParams[] = $row['Type'];
            $insertParams[] = $row['Stage'];
            $insertParams[] = $row['ObjectHash'];
            $insertParams[] = $row['Size'];
            $insertParams[] = $now;
            $insertParams[] = $now;
        }
        DB::prepared_query(
            'INSERT INTO `PublishQueueItem` '
            . '(`ObjectClass`,`ObjectID`,`Type`,`Stage`,`ObjectHash`,`Size`,`Created`,`LastEdited`) '
            . 'VALUES ' . implode(', ', $placeholders),
            $insertParams
        );

        Dispatcher::singleton()->trigger(
            'trackedContentChanged',
            new Event(
                'changeTracker',
                [
                    'queue' => $queue
                ]
            )
        );
    }

    /**
     * @return array
     */
    public static function getQueue(): array
    {
        return static::$queue;
    }

}
