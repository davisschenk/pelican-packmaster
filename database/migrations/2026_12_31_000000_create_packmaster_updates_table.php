<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modpack_installs', function (Blueprint $table) {
            $table->string('version_id', 100)->nullable()->after('modpack_version');
        });

        Schema::create('packmaster_policies', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->json('settings');
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });

        Schema::create('packmaster_updates', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->index();
            $table->string('status', 20)->index();
            $table->json('policy');
            $table->string('from_version_id', 100)->nullable();
            $table->string('from_label')->nullable();
            $table->string('to_version_id', 100);
            $table->string('to_label');
            $table->text('approval_reason')->nullable();
            $table->boolean('approved')->default(false);
            $table->boolean('forced')->default(false);
            $table->boolean('was_running')->default(false);
            $table->unsignedBigInteger('backup_id')->nullable();
            $table->unsignedBigInteger('install_id')->nullable();
            $table->longText('server_config')->nullable();
            $table->json('worker')->nullable();
            $table->unsignedTinyInteger('rollback_attempts')->default(0);
            $table->longText('log')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    // Like the installs table, history outlives the plugin being uninstalled.
    public function down(): void {}
};
