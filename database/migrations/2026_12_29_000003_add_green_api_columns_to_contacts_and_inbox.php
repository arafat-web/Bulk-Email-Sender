<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('email_contacts')) {
            Schema::table('email_contacts', function (Blueprint $table) {
                if (! Schema::hasColumn('email_contacts', 'whatsapp_chat_id')) {
                    $table->string('whatsapp_chat_id', 128)->nullable()->after('phone')->index();
                }
                if (! Schema::hasColumn('email_contacts', 'whatsapp_exists')) {
                    $table->boolean('whatsapp_exists')->nullable()->after('whatsapp_chat_id')->index();
                }
                if (! Schema::hasColumn('email_contacts', 'whatsapp_checked_at')) {
                    $table->timestamp('whatsapp_checked_at')->nullable()->after('whatsapp_exists');
                }
            });
        }

        if (Schema::hasTable('inbox_messages')) {
            Schema::table('inbox_messages', function (Blueprint $table) {
                $table->unsignedBigInteger('email_account_id')->nullable()->change();

                if (! Schema::hasColumn('inbox_messages', 'channel')) {
                    $table->string('channel', 24)->default('email')->after('id')->index();
                }
                if (! Schema::hasColumn('inbox_messages', 'green_api_instance_id')) {
                    $table->foreignId('green_api_instance_id')
                        ->nullable()
                        ->after('email_account_id')
                        ->constrained('green_api_instances')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('inbox_messages', 'chat_id')) {
                    $table->string('chat_id', 128)->nullable()->after('thread_key')->index();
                }
                if (! Schema::hasColumn('inbox_messages', 'provider_message_id')) {
                    $table->string('provider_message_id', 255)->nullable()->after('message_id')->index();
                }
                if (! Schema::hasColumn('inbox_messages', 'delivery_status')) {
                    $table->string('delivery_status', 24)->nullable()->after('direction')->index();
                }
                if (! Schema::hasColumn('inbox_messages', 'media_url')) {
                    $table->string('media_url', 1024)->nullable()->after('snippet');
                }
                if (! Schema::hasColumn('inbox_messages', 'media_type')) {
                    $table->string('media_type', 32)->nullable()->after('media_url');
                }
            });

            Schema::table('inbox_messages', function (Blueprint $table) {
                $table->unique(['green_api_instance_id', 'provider_message_id'], 'inbox_messages_green_api_provider_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inbox_messages')) {
            Schema::table('inbox_messages', function (Blueprint $table) {
                $table->dropUnique('inbox_messages_green_api_provider_unique');
                if (Schema::hasColumn('inbox_messages', 'green_api_instance_id')) {
                    $table->dropConstrainedForeignId('green_api_instance_id');
                }
                foreach (['channel', 'chat_id', 'provider_message_id', 'delivery_status', 'media_url', 'media_type'] as $col) {
                    if (Schema::hasColumn('inbox_messages', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('email_contacts')) {
            Schema::table('email_contacts', function (Blueprint $table) {
                foreach (['whatsapp_checked_at', 'whatsapp_exists', 'whatsapp_chat_id'] as $col) {
                    if (Schema::hasColumn('email_contacts', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
