<?php


namespace SilverStripe\Headless\Tasks;


use SilverStripe\Dev\BuildTask;
use SilverStripe\Headless\Services\ChangeTracker;
use SilverStripe\ORM\DB;

/**
 * Remove queue rows that will never be published.
 *
 * Two things fill PublishQueueItem over time:
 *
 *  - non-content objects (LoginSession, ChangeSet, Member, ...), which the
 *    tracker now rejects but which older code queued on every request;
 *  - content rows older than the retention window.
 *
 * The delete is chunked so it does not lock the table for a long transaction.
 *
 *   sake dev/tasks/prune-publish-queue dry=1
 *   sake dev/tasks/prune-publish-queue days=30 chunk=10000
 */
class PrunePublishQueueTask extends BuildTask
{
    private static $segment = 'prune-publish-queue';

    protected $title = 'Prune publish queue';

    protected $description = 'Deletes queue rows for non-content classes and rows older than the retention window.';

    public function run($request)
    {
        $days = max(1, (int) ($request->getVar('days') ?: 30));
        $chunk = max(100, (int) ($request->getVar('chunk') ?: 10000));
        $dry = (bool) $request->getVar('dry');

        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        $excluded = (array) ChangeTracker::config()->get('excluded_classes');
        $namespaces = (array) ChangeTracker::config()->get('excluded_namespaces');

        $conditions = [];
        $params = [];
        foreach ($namespaces as $namespace) {
            // LEFT() rather than LIKE: backslashes in class names are LIKE
            // escape characters, so a namespace pattern would never match.
            $conditions[] = 'LEFT(`ObjectClass`, ?) = ?';
            $params[] = strlen($namespace);
            $params[] = $namespace;
        }
        if (!empty($excluded)) {
            $conditions[] = '`ObjectClass` IN (' . implode(', ', array_fill(0, count($excluded), '?')) . ')';
            foreach ($excluded as $class) {
                $params[] = $class;
            }
        }
        $conditions[] = '`Created` < ?';
        $params[] = $cutoff;
        $condition = '(' . implode(' OR ', $conditions) . ')';

        $total = 0;
        $countStatement = DB::prepared_query(
            'SELECT COUNT(*) AS total FROM `PublishQueueItem` WHERE ' . $condition,
            $params
        );
        foreach ($countStatement as $row) {
            $total = (int) $row['total'];
        }

        echo "Prune publish queue\n";
        echo "  retention : {$days} day(s), cutoff {$cutoff}\n";
        echo "  matching  : {$total} row(s)\n";
        echo "  mode      : " . ($dry ? 'dry run' : "delete, {$chunk} per batch") . "\n";

        if ($dry) {
            echo "Dry run complete. Nothing was deleted.\n";
            return;
        }

        $deleted = 0;
        do {
            DB::prepared_query(
                'DELETE FROM `PublishQueueItem` WHERE ' . $condition . ' LIMIT ' . $chunk,
                $params
            );
            $batch = (int) DB::get_conn()->affectedRows();
            $deleted += $batch;
            if ($batch > 0) {
                echo "  deleted {$deleted}\n";
            }
        } while ($batch > 0);

        echo "Done. Deleted {$deleted} row(s).\n";
    }
}
