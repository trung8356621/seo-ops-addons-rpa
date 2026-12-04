<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SocialAutomation\Models\SaSite;
use Omnichannel\Addons\SocialAutomation\Services\DefaultSitePath;

return new class extends Migration
{
    protected $connection = 'omi_social_automation';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasColumn('sa_paths', 'is_default')) {
            $schema->table('sa_paths', function (Blueprint $table): void {
                $table->boolean('is_default')->default(false);
            });
        }

        SaSite::query()->select(['id', 'key'])->eachById(DefaultSitePath::ensure(...));
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('sa_paths', function (Blueprint $table): void {
            $table->dropColumn('is_default');
        });
    }
};
