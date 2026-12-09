<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warmup_logs')) {
            return;
        }

        Schema::create('warmup_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_account_id')->constrained('email_accounts')->cascadeOnDelete();
            $table->foreignId('to_account_id')->constrained('email_accounts')->cascadeOnDelete();
            $table->string('warmup_token', 64)->unique();
            $table->string('message_id', 255)->nullable()->index();
            $table->string('subject', 255);
            $table->string('status', 32)->default('queued')->index(); // queued, sent, replied, failed
            $table->boolean('moved_from_spam')->default(false);
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamp('replied_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['from_account_id', 'sent_at']);
            $table->index(['to_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warmup_logs');
    }
};
