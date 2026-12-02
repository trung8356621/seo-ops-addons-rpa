<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SocialAutomation\Domain\AccountBusinessIdLookup;
use Omnichannel\Addons\SocialAutomation\Models\SaAccount;
use Omnichannel\Addons\SocialAutomation\Support\SocialAutomationServiceConfig;
use PHPUnit\Framework\TestCase;

final class AccountBusinessIdLookupTest extends TestCase
{
    private Capsule $capsule;

    private ?Container $previousApp = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite unavailable');
        }

        $this->previousApp = Facade::getFacadeApplication() instanceof Container
            ? Facade::getFacadeApplication()
            : null;

        $this->capsule = new Capsule;
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ], SocialAutomationServiceConfig::CONNECTION);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
        $this->capsule->getDatabaseManager()->setDefaultConnection(SocialAutomationServiceConfig::CONNECTION);

        $app = new Container;
        $app->instance('db', $this->capsule->getDatabaseManager());
        $app->instance('db.schema', $this->capsule->schema(SocialAutomationServiceConfig::CONNECTION));
        $app->instance('events', new Dispatcher($app));
        Facade::setFacadeApplication($app);
        Container::setInstance($app);

        Schema::connection(SocialAutomationServiceConfig::CONNECTION)->create('sa_accounts', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('account_uuid')->unique();
            $t->string('installation_id')->nullable();
            $t->string('platform')->default('wordpress');
            $t->string('name')->nullable();
            $t->timestamps();
        });

        // Ambiguous pair: numeric id 5 vs UUID starting with "5a…"
        SaAccount::query()->create([
            'id' => 5,
            'account_uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'installation_id' => 'inst-a',
            'platform' => 'wordpress',
            'name' => 'numeric-five',
        ]);
        SaAccount::query()->create([
            'id' => 10,
            'account_uuid' => '5aff51fe-a48e-45e7-ad11-50e97d5dfd29',
            'installation_id' => 'inst-a',
            'platform' => 'wordpress',
            'name' => 'uuid-leading-digit',
        ]);
        SaAccount::query()->create([
            'id' => 11,
            'account_uuid' => '7bbc9936-145f-4daf-a7f8-c02a357069c6',
            'installation_id' => 'inst-a',
            'platform' => 'wordpress',
            'name' => 'uuid-leading-digit-7',
        ]);
        SaAccount::query()->create([
            'id' => 12,
            'account_uuid' => 'eaff51fe-a48e-45e7-ad11-50e97d5dfd29',
            'installation_id' => 'inst-a',
            'platform' => 'wordpress',
            'name' => 'uuid-leading-letter',
        ]);
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication($this->previousApp);
        Container::setInstance($this->previousApp);
        parent::tearDown();
    }

    public function test_is_numeric_id_rejects_uuid_prefixes(): void
    {
        self::assertTrue(AccountBusinessIdLookup::isNumericId('5'));
        self::assertTrue(AccountBusinessIdLookup::isNumericId('10'));
        self::assertFalse(AccountBusinessIdLookup::isNumericId('5aff51fe-a48e-45e7-ad11-50e97d5dfd29'));
        self::assertFalse(AccountBusinessIdLookup::isNumericId('eaff51fe-a48e-45e7-ad11-50e97d5dfd29'));
        self::assertFalse(AccountBusinessIdLookup::isNumericId(''));
    }

    public function test_uuid_leading_digit_maps_to_exact_account_not_numeric_id(): void
    {
        $hit = AccountBusinessIdLookup::find('5aff51fe-a48e-45e7-ad11-50e97d5dfd29');
        self::assertInstanceOf(SaAccount::class, $hit);
        self::assertSame(10, (int) $hit->id);
        self::assertNotSame(5, (int) $hit->id);
    }

    public function test_uuid_leading_letter_exact_match(): void
    {
        $hit = AccountBusinessIdLookup::find('eaff51fe-a48e-45e7-ad11-50e97d5dfd29');
        self::assertInstanceOf(SaAccount::class, $hit);
        self::assertSame(12, (int) $hit->id);
    }

    public function test_numeric_id_still_supported(): void
    {
        $hit = AccountBusinessIdLookup::find('5');
        self::assertInstanceOf(SaAccount::class, $hit);
        self::assertSame(5, (int) $hit->id);
        self::assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', (string) $hit->account_uuid);
    }

    public function test_unknown_uuid_returns_null(): void
    {
        self::assertNull(AccountBusinessIdLookup::find('00000000-0000-0000-0000-000000000099'));
    }

    public function test_unsafe_legacy_or_where_pattern_absent_from_session_sync(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/src/Registry/SessionSyncService.php');
        self::assertStringContainsString('AccountBusinessIdLookup::find', $src);
        self::assertStringNotContainsString("->orWhere('id', \$targetAccountId)", $src);
    }

    public function test_mysql_coercion_semantics_probe_when_available(): void
    {
        $dsn = getenv('E22_MYSQL_DSN') ?: getenv('RPA_QA_MYSQL_DSN') ?: '';
        if ($dsn === '' || ! in_array('mysql', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Set E22_MYSQL_DSN for live MySQL coercion probe');
        }
        $pdo = new \PDO($dsn, getenv('E22_MYSQL_USER') ?: null, getenv('E22_MYSQL_PASS') ?: null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('CREATE TEMPORARY TABLE e22_acct_coercion (
            id INT PRIMARY KEY,
            account_uuid VARCHAR(64) NOT NULL
        ) ENGINE=InnoDB');
        $pdo->exec("INSERT INTO e22_acct_coercion (id, account_uuid) VALUES
            (5, 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'),
            (10, '5aff51fe-a48e-45e7-ad11-50e97d5dfd29')");

        $unsafe = $pdo->prepare('SELECT id FROM e22_acct_coercion WHERE account_uuid = ? OR id = ? ORDER BY id ASC LIMIT 1');
        $unsafe->execute(['5aff51fe-a48e-45e7-ad11-50e97d5dfd29', '5aff51fe-a48e-45e7-ad11-50e97d5dfd29']);
        $unsafeId = (int) $unsafe->fetchColumn();
        self::assertSame(5, $unsafeId, 'MySQL still coerces UUID prefix against INT id in unsafe OR query');

        $safe = $pdo->prepare('SELECT id FROM e22_acct_coercion WHERE account_uuid = ? LIMIT 1');
        $safe->execute(['5aff51fe-a48e-45e7-ad11-50e97d5dfd29']);
        self::assertSame(10, (int) $safe->fetchColumn());
    }
}
