<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('green_api_instances')) {
            return;
        }

        Schema::create('green_api_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('channel', 24)->default('whatsapp')->index(); // whatsapp, telegram, max
            $table->string('phone_number', 32)->nullable();
            $table->string('api_url', 255)->default('https://api.green-api.com');
            $table->string('media_url', 255)->nullable();
            $table->string('id_instance', 64)->unique();
            $table->text('api_token_instance');
            $table->string('webhook_secret', 128);
            $table->string('status', 32)->default('unknown')->index(); // unknown, authorized, notAuthorized, blocked, starting, sleepMode
            $table->timestamp('status_checked_at')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_default')->default(false)->index();
            $table->unsignedInteger('daily_limit')->nullable();
            $table->unsignedInteger('sent_today')->default(0);
            $table->date('sent_today_date')->nullable();
            $table->unsignedBigInteger('messages_sent')->default(0);
            $table->unsignedInteger('min_delay_seconds')->nullable();
            $table->unsignedInteger('max_delay_seconds')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['channel', 'is_active', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('green_api_instances');
    }
};
