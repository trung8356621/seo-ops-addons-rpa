<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use Omnichannel\Addons\SocialAutomation\Services\KnownPostCollectionStore;
use PHPUnit\Framework\TestCase;

final class KnownPostCollectionStoreTest extends TestCase
{
    public function testRepeatedObservationMergesCommentsAndPreservesAvailableValues(): void
    {
        $previous = Facade::getFacadeApplication();
        $container = new Container;
        $database = new Manager($container);
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'omi_social_automation');
        $container->instance('db', $database->getDatabaseManager());
        $container->bind('db.schema', fn () => $database->getConnection('omi_social_automation')->getSchemaBuilder());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        try {
            $migration = require __DIR__.'/../../database/migrations/2026_12_04_000000_create_sa_collected_posts_table.php';
            $migration->up();
            $connection = $database->getConnection('omi_social_automation');
            $store = new KnownPostCollectionStore;
            $record = [
                'platform' => 'facebook', 'site_key' => 'qa', 'group' => 'group', 'post_id' => 'post',
                'observed_at' => '2026-12-04T03:00:00.000Z', 'status' => 'complete',
                'post' => ['content' => 'original', 'author' => 'QA', 'published_at' => null, 'metrics' => ['comment_count' => 0]],
                'comments' => [['comment_id' => 'parent', 'parent_comment_id' => null, 'content' => 'original comment']],
            ];
            $connection->transaction(fn () => $store->store('installation', 12, $record));
            $next = $record;
            $next['observed_at'] = '2026-12-04T03:00:00.005Z';
            $next['status'] = 'partial';
            $next['post']['content'] = null;
            $next['post']['metrics']['comment_count'] = null;
            $next['comments'][0]['content'] = null;
            $next['comments'][] = ['comment_id' => 'child', 'parent_comment_id' => 'parent', 'content' => 'new reply'];
            $connection->transaction(fn () => $store->store('installation', 12, $next));
            $connection->transaction(fn () => $store->store('installation', 12, $next));
            $connection->transaction(fn () => $store->store('installation', 12, $record));

            $table = $connection->table('sa_collected_posts');
            self::assertSame(1, $table->count());
            $saved = json_decode($table->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('partial', $saved['status']);
            self::assertSame('original', $saved['post']['content']);
            self::assertSame(0, $saved['post']['metrics']['comment_count']);
            self::assertSame('original comment', $saved['comments'][0]['content']);
            self::assertSame('parent', $saved['comments'][1]['parent_comment_id']);
            self::assertCount(2, $saved['comments']);
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previous);
        }
    }
}
