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
                'permalink' => 'http://127.0.0.1:18846/facebook/groups/group/posts/post',
                'observed_at' => '2026-12-04T03:00:00.001Z', 'status' => 'complete',
                'coverage' => ['comments' => 'complete', 'stop_reason' => 'end_of_thread'],
                'post' => ['content' => 'original', 'author' => 'QA', 'published_at' => null, 'metrics' => ['comment_count' => 0]],
                'comments' => [['comment_id' => 'parent', 'parent_comment_id' => null, 'content' => 'original comment']],
            ];
            $table = $connection->table('sa_collected_posts');
            $legacyKey = hash('sha256', json_encode(['installation', 12, 'facebook', 'qa', 'group', 'post']));
            $legacy = json_encode(['legacy_unattributed' => true], JSON_THROW_ON_ERROR);
            $table->insert(['scope_key' => $legacyKey, 'snapshot' => $legacy]);
            $save = fn (array $value, int $account = 41, int $owner = 12) =>
                $connection->transaction(fn () => $store->store('installation', $owner, $account, $value));
            $read = fn (int $account) => (clone $table)->where('scope_key', hash('sha256', json_encode([
                'account-v1', 'installation', 12, $account, 'facebook', 'qa', 'group', 'post', $record['permalink'],
            ])))->value('snapshot');

            $save($record);
            $next = $record;
            $next['observed_at'] = '2026-12-04T03:00:00.005Z';
            $next['status'] = 'partial';
            $next['coverage'] = ['comments' => 'partial', 'stop_reason' => 'limit'];
            $next['post']['content'] = 'partial text';
            $next['post']['metrics']['comment_count'] = null;
            $next['comments'][0]['content'] = 'partial comment';
            $next['comments'][] = ['comment_id' => 'child', 'parent_comment_id' => 'parent', 'content' => 'new reply'];
            $summary = $save($next);
            self::assertSame('partial', $summary['latest_observation']['status']);
            self::assertSame('complete', $summary['known_coverage']);
            self::assertSame($record['observed_at'], $summary['last_complete_at']);
            self::assertSame(2, $summary['known_comment_count']);
            self::assertSame($summary, $save($next));

            $saved = json_decode($read(41), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('complete', $saved['status']);
            self::assertSame('original', $saved['post']['content']);
            self::assertSame(0, $saved['post']['metrics']['comment_count']);
            self::assertSame('original comment', $saved['comments'][0]['content']);
            self::assertSame('parent', $saved['comments'][1]['parent_comment_id']);
            self::assertCount(2, $saved['comments']);

            $otherAccount = $save($next, account: 42);
            self::assertSame('partial', $otherAccount['known_coverage']);
            self::assertNull($otherAccount['last_complete_at']);
            $other = json_decode($read(42), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('partial comment', $other['comments'][0]['content']);
            self::assertNull($other['post']['metrics']['comment_count']);
            self::assertSame($saved, json_decode($read(41), true, flags: JSON_THROW_ON_ERROR));

            $nextComplete = $record;
            $nextComplete['observed_at'] = '2026-12-04T03:00:00.009Z';
            $nextComplete['post']['content'] = 'complete edit';
            $nextComplete['post']['metrics']['comment_count'] = 2;
            $nextComplete['comments'][0]['content'] = 'complete comment edit';
            $save($nextComplete);

            $latePartial = $next;
            $latePartial['observed_at'] = '2026-12-04T03:00:00.003Z';
            $latePartial['comments'][1]['content'] = 'stale reply';
            $latePartial['comments'][] = ['comment_id' => 'late', 'parent_comment_id' => null, 'content' => 'newly delivered'];
            $summary = $save($latePartial);
            self::assertSame('complete', $summary['latest_observation']['status']);
            self::assertSame($nextComplete['observed_at'], $summary['last_complete_at']);
            self::assertSame(3, $summary['known_comment_count']);
            self::assertSame($summary, $save($record));
            $saved = json_decode($read(41), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('complete edit', $saved['post']['content']);
            self::assertSame('complete comment edit', $saved['comments'][0]['content']);
            self::assertSame('new reply', $saved['comments'][1]['content']);
            self::assertSame('parent', $saved['comments'][1]['parent_comment_id']);
            self::assertSame($other, json_decode($read(42), true, flags: JSON_THROW_ON_ERROR));
            self::assertSame('partial', $save($next, owner: 13)['known_coverage']);
            $otherPlatform = array_replace($next, ['platform' => 'threads', 'group' => null, 'permalink' => 'http://127.0.0.1:18846/threads/@qa/post/post']);
            self::assertSame('partial', $save($otherPlatform)['known_coverage']);
            self::assertSame(json_decode($legacy, true), json_decode((clone $table)->where('scope_key', $legacyKey)->value('snapshot'), true));
            self::assertSame(5, $table->count());
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previous);
        }
    }
}
