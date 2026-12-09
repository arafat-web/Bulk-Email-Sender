<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inbox_messages')) {
            return;
        }

        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('email_account_id')->constrained('email_accounts')->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('one_time_senders')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('email_contacts')->nullOnDelete();
            $table->unsignedBigInteger('imap_uid')->nullable();
            $table->string('folder', 64)->default('INBOX');
            $table->string('direction', 16)->default('inbound')->index(); // inbound, outbound
            $table->string('message_id', 255)->nullable()->index();
            $table->string('in_reply_to', 255)->nullable()->index();
            $table->string('thread_key', 128)->index();
            $table->string('from_email', 255)->index();
            $table->string('from_name', 255)->nullable();
            $table->string('to_email', 255)->index();
            $table->string('subject', 500)->default('(No Subject)');
            $table->longText('body_text')->nullable();
            $table->longText('body_html')->nullable();
            $table->string('snippet', 255)->nullable();
            $table->boolean('is_read')->default(false)->index();
            $table->boolean('is_starred')->default(false)->index();
            $table->boolean('is_archived')->default(false)->index();
            $table->boolean('is_warmup')->default(false)->index();
            $table->boolean('is_bounce')->default(false)->index();
            $table->timestamp('received_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['email_account_id', 'folder', 'imap_uid'], 'inbox_messages_account_folder_uid_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_messages');
    }
};
