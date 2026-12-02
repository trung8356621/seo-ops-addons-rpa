<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\SocialAutomation\Enums\CampaignContentStatus;
use Omnichannel\Addons\SocialAutomation\Enums\CampaignStatus;
use Omnichannel\Addons\SocialAutomation\Enums\JobStatus;
use Omnichannel\Addons\SocialAutomation\Models\SaAccountExecutionLease;
use Omnichannel\Addons\SocialAutomation\Models\SaCampaign;
use Omnichannel\Addons\SocialAutomation\Models\SaCampaignContent;
use Omnichannel\Addons\SocialAutomation\Models\SaJob;
use Omnichannel\Addons\SocialAutomation\Models\SaJobAttempt;
use Omnichannel\Addons\SocialAutomation\Orchestration\CampaignOrchestrator;
use Omnichannel\Addons\SocialAutomation\Support\SocialAutomationServiceConfig;
use PHPUnit\Framework\TestCase;

/**
 * E22-10: Unknown with possible side effect must not ordinary-retry to pending.
 */
final class AdminRetryUnknownSafetyTest extends TestCase
{
    private Capsule $capsule;

    private ?Container $previousApp = null;

    private CampaignOrchestrator $orchestrator;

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

        $this->migrateMinimal();
        $this->orchestrator = new CampaignOrchestrator;
    }

    protected function tearDown(): void
    {
        Facade::setFacadeApplication($this->previousApp);
        Container::setInstance($this->previousApp);
        parent::tearDown();
    }

    private function migrateMinimal(): void
    {
        $s = Schema::connection(SocialAutomationServiceConfig::CONNECTION);
        $s->create('sa_campaigns', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('campaign_uuid')->unique();
            $t->string('installation_id');
            $t->string('status');
            $t->unsignedInteger('plan_version')->default(1);
            $t->json('meta')->nullable();
            $t->timestamp('next_recheck_at')->nullable();
            $t->timestamp('paused_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
        $s->create('sa_campaign_contents', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('campaign_id');
            $t->string('content_uuid')->unique();
            $t->string('status');
            $t->unsignedInteger('current_job_id')->nullable();
            $t->unsignedInteger('assigned_account_id')->nullable();
            $t->string('last_error_code')->nullable();
            $t->text('last_error_message')->nullable();
            $t->json('last_error_meta')->nullable();
            $t->string('admin_action_idempotency')->nullable();
            $t->timestamp('admin_action_at')->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->json('input')->nullable();
            $t->timestamps();
        });
        $s->create('sa_jobs', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('job_uuid')->unique();
            $t->unsignedInteger('campaign_id')->nullable();
            $t->unsignedInteger('campaign_content_id')->nullable();
            $t->unsignedInteger('agent_id')->nullable();
            $t->unsignedInteger('account_id')->nullable();
            $t->unsignedInteger('browser_session_id')->nullable();
            $t->string('status');
            $t->string('lease_token')->nullable();
            $t->timestamp('lease_expires_at')->nullable();
            $t->json('payload')->nullable();
            $t->string('error_code')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        $s->create('sa_job_attempts', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('job_id');
            $t->string('attempt_uuid')->unique();
            $t->string('status');
            $t->unsignedInteger('agent_id')->nullable();
            $t->unsignedInteger('account_id')->nullable();
            $t->string('error_code')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        $s->create('sa_account_execution_leases', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('account_id');
            $t->unsignedInteger('agent_id')->nullable();
            $t->unsignedInteger('browser_session_id')->nullable();
            $t->unsignedInteger('job_id')->nullable();
            $t->string('lease_token')->nullable();
            $t->unsignedInteger('fencing_generation')->default(1);
            $t->string('status');
            $t->timestamp('acquired_at')->nullable();
            $t->timestamp('heartbeat_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });
        // Schema gates for SocialAutomationSchema::campaignsReady()
        $s->create('sa_campaign_account_assignments', function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('campaign_id');
            $t->unsignedInteger('account_id');
            $t->unsignedInteger('content_id')->nullable();
            $t->string('reason')->nullable();
            $t->timestamps();
        });
        $s->create('sa_tasks', function (Blueprint $t): void {
            $t->increments('id');
            $t->string('task_uuid')->nullable();
            $t->timestamps();
        });
    }

    public function test_unknown_admin_retry_rejects_without_mutating_state(): void
    {
        $campaign = SaCampaign::query()->create([
            'campaign_uuid' => (string) Str::uuid(),
            'installation_id' => 'inst-e22',
            'status' => CampaignStatus::Running->value,
            'plan_version' => 1,
            'meta' => [],
        ]);
        $job = SaJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'campaign_id' => $campaign->id,
            'account_id' => 12,
            'agent_id' => 12,
            'status' => JobStatus::Unknown->value,
            'lease_token' => null,
            'error_code' => 'lease_expired',
        ]);
        $attempt = SaJobAttempt::query()->create([
            'job_id' => $job->id,
            'attempt_uuid' => (string) Str::uuid(),
            'status' => 'unknown',
            'agent_id' => 12,
            'account_id' => 12,
            'error_code' => 'lease_expired',
            'finished_at' => now(),
        ]);
        $content = SaCampaignContent::query()->create([
            'campaign_id' => $campaign->id,
            'content_uuid' => (string) Str::uuid(),
            'status' => CampaignContentStatus::Unknown->value,
            'current_job_id' => $job->id,
            'assigned_account_id' => 12,
            'last_error_code' => 'lease_expired',
            'last_error_message' => 'Agent lease expired during execution; outcome unknown',
            'sort_order' => 0,
            'input' => [],
        ]);
        $job->campaign_content_id = $content->id;
        $job->save();

        SaAccountExecutionLease::query()->create([
            'account_id' => 12,
            'agent_id' => 12,
            'job_id' => $job->id,
            'lease_token' => 'lease-keep',
            'status' => 'active',
            'acquired_at' => now(),
            'expires_at' => now()->subMinute(),
        ]);

        $beforeJobs = SaJob::query()->where('campaign_content_id', $content->id)->count();
        $result = $this->orchestrator->adminRetry($content, 'e22-10-reject-key');

        self::assertFalse($result['ok'] ?? true);
        self::assertContains('unknown_retry_requires_manual_reconciliation', $result['errors'] ?? []);

        $fresh = $content->fresh();
        self::assertSame(CampaignContentStatus::Unknown->value, (string) $fresh->status);
        self::assertSame((int) $job->id, (int) $fresh->current_job_id);
        self::assertNull($fresh->admin_action_idempotency);
        self::assertSame($beforeJobs, SaJob::query()->where('campaign_content_id', $content->id)->count());
        self::assertSame(JobStatus::Unknown->value, (string) $job->fresh()->status);
        self::assertSame('unknown', (string) $attempt->fresh()->status);
        self::assertSame('active', (string) SaAccountExecutionLease::query()->where('job_id', $job->id)->value('status'));
    }

    public function test_failed_locked_admin_retry_still_allowed(): void
    {
        $campaign = SaCampaign::query()->create([
            'campaign_uuid' => (string) Str::uuid(),
            'installation_id' => 'inst-e22',
            'status' => CampaignStatus::Running->value,
            'plan_version' => 1,
            'meta' => [],
        ]);
        $job = SaJob::query()->create([
            'job_uuid' => (string) Str::uuid(),
            'campaign_id' => $campaign->id,
            'account_id' => 1,
            'status' => JobStatus::Failed->value,
            'finished_at' => now(),
        ]);
        $content = SaCampaignContent::query()->create([
            'campaign_id' => $campaign->id,
            'content_uuid' => (string) Str::uuid(),
            'status' => CampaignContentStatus::FailedLocked->value,
            'current_job_id' => $job->id,
            'last_error_code' => 'ORC_ERROR',
            'sort_order' => 0,
            'input' => [],
        ]);
        $job->campaign_content_id = $content->id;
        $job->save();

        $result = $this->orchestrator->adminRetry($content, 'failed-locked-ok');
        self::assertTrue($result['ok'] ?? false);
        self::assertSame(CampaignContentStatus::Pending->value, (string) $content->fresh()->status);
        self::assertNull($content->fresh()->current_job_id);
    }
}
