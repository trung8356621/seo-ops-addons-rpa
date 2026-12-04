<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'omi_social_automation';

    public function up(): void
    {
        Schema::connection($this->connection)->create('sa_collected_posts', function (Blueprint $table): void {
            $table->char('scope_key', 64)->primary();
            $table->json('snapshot');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('sa_collected_posts');
    }
};
