<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restores', function (Blueprint $table): void {
            $table->json('deploy_project_keys')->nullable()->after('compose_warnings');
        });
    }

    public function down(): void
    {
        Schema::table('restores', function (Blueprint $table): void {
            $table->dropColumn('deploy_project_keys');
        });
    }
};
