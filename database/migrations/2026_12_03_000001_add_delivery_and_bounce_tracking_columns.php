<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            if (! Schema::hasColumn('campaign_recipients', 'message_id')) {
                $table->string('message_id', 255)->nullable()->index()->after('sent_at');
            }
            if (! Schema::hasColumn('campaign_recipients', 'smtp_response')) {
                $table->string('smtp_response', 500)->nullable()->after('message_id');
            }
            if (! Schema::hasColumn('campaign_recipients', 'bounced_at')) {
                $table->timestamp('bounced_at')->nullable()->after('smtp_response');
            }
        });

        Schema::table('one_time_senders', function (Blueprint $table) {
            if (! Schema::hasColumn('one_time_senders', 'bounced_count')) {
                $table->integer('bounced_count')->default(0)->after('failed_count');
            }
        });

        Schema::table('email_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('email_accounts', 'imap_host')) {
                $table->string('imap_host')->nullable()->after('notes');
                $table->integer('imap_port')->nullable()->after('imap_host');
                $table->enum('imap_encryption', ['ssl', 'tls', 'none'])->default('ssl')->after('imap_port');
                $table->string('imap_username')->nullable()->after('imap_encryption');
                $table->text('imap_password')->nullable()->after('imap_username');
            }
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $cols = array_values(array_filter(['message_id', 'smtp_response', 'bounced_at'], fn ($c) => Schema::hasColumn('campaign_recipients', $c)));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('one_time_senders', function (Blueprint $table) {
            if (Schema::hasColumn('one_time_senders', 'bounced_count')) {
                $table->dropColumn('bounced_count');
            }
        });

        Schema::table('email_accounts', function (Blueprint $table) {
            $cols = array_values(array_filter(['imap_host', 'imap_port', 'imap_encryption', 'imap_username', 'imap_password'], fn ($c) => Schema::hasColumn('email_accounts', $c)));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
