<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('messaging_campaigns')) {
            Schema::create('messaging_campaigns', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('green_api_instance_id')->nullable()->constrained('green_api_instances')->nullOnDelete();
                $table->string('channel', 24)->default('whatsapp')->index();
                $table->string('name');
                $table->text('message_body')->nullable();
                $table->string('media_url', 1024)->nullable();
                $table->string('media_path', 512)->nullable();
                $table->string('media_filename', 255)->nullable();
                $table->string('media_type', 32)->nullable(); // image, video, audio, document
                $table->string('status', 24)->default('draft')->index(); // draft, scheduled, queued, processing, paused, completed, failed
                $table->boolean('rotate_instances')->default(false);
                $table->boolean('only_verified')->default(false);
                $table->boolean('use_keywords')->default(true);
                $table->timestamp('scheduled_at')->nullable()->index();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->unsignedInteger('total_recipients')->default(0);
                $table->unsignedInteger('pending_count')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('delivered_count')->default(0);
                $table->unsignedInteger('read_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('messaging_campaign_recipients')) {
            Schema::create('messaging_campaign_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('messaging_campaign_id')->constrained('messaging_campaigns')->cascadeOnDelete();
                $table->foreignId('contact_id')->nullable()->constrained('email_contacts')->nullOnDelete();
                $table->foreignId('green_api_instance_id')->nullable()->constrained('green_api_instances')->nullOnDelete();
                $table->string('recipient_name', 255)->nullable();
                $table->string('phone', 64)->nullable();
                $table->string('chat_id', 128)->index();
                $table->string('status', 24)->default('pending')->index(); // pending, queued, sent, delivered, read, failed, skipped
                $table->string('provider_message_id', 255)->nullable()->index();
                $table->text('error_message')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamps();

                $table->unique(['messaging_campaign_id', 'chat_id'], 'msg_campaign_recipient_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_campaign_recipients');
        Schema::dropIfExists('messaging_campaigns');
    }
};
