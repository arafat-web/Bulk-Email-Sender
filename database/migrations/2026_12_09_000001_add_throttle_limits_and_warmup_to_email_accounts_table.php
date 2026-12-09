<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('email_accounts', 'daily_limit')) {
                $table->unsignedInteger('daily_limit')->nullable()->after('emails_sent');
            }
            if (! Schema::hasColumn('email_accounts', 'sent_today')) {
                $table->unsignedInteger('sent_today')->default(0)->after('daily_limit');
            }
            if (! Schema::hasColumn('email_accounts', 'sent_today_date')) {
                $table->date('sent_today_date')->nullable()->after('sent_today');
            }
            if (! Schema::hasColumn('email_accounts', 'min_delay_seconds')) {
                $table->unsignedInteger('min_delay_seconds')->nullable()->after('sent_today_date');
            }
            if (! Schema::hasColumn('email_accounts', 'max_delay_seconds')) {
                $table->unsignedInteger('max_delay_seconds')->nullable()->after('min_delay_seconds');
            }
            if (! Schema::hasColumn('email_accounts', 'warmup_enabled')) {
                $table->boolean('warmup_enabled')->default(false)->after('max_delay_seconds');
            }
            if (! Schema::hasColumn('email_accounts', 'warmup_started_at')) {
                $table->date('warmup_started_at')->nullable()->after('warmup_enabled');
            }
            if (! Schema::hasColumn('email_accounts', 'warmup_start_limit')) {
                $table->unsignedInteger('warmup_start_limit')->default(5)->after('warmup_started_at');
            }
            if (! Schema::hasColumn('email_accounts', 'warmup_daily_increment')) {
                $table->unsignedInteger('warmup_daily_increment')->default(5)->after('warmup_start_limit');
            }
            if (! Schema::hasColumn('email_accounts', 'warmup_max_limit')) {
                $table->unsignedInteger('warmup_max_limit')->default(50)->after('warmup_daily_increment');
            }
            if (! Schema::hasColumn('email_accounts', 'warmup_reply_rate')) {
                $table->unsignedInteger('warmup_reply_rate')->default(30)->after('warmup_max_limit');
            }
            if (! Schema::hasColumn('email_accounts', 'last_imap_uid')) {
                $table->unsignedBigInteger('last_imap_uid')->default(0)->after('imap_password');
            }
            if (! Schema::hasColumn('email_accounts', 'last_imap_synced_at')) {
                $table->timestamp('last_imap_synced_at')->nullable()->after('last_imap_uid');
            }
        });
    }

    public function down(): void
    {
        Schema::table('email_accounts', function (Blueprint $table) {
            $cols = [
                'daily_limit',
                'sent_today',
                'sent_today_date',
                'min_delay_seconds',
                'max_delay_seconds',
                'warmup_enabled',
                'warmup_started_at',
                'warmup_start_limit',
                'warmup_daily_increment',
                'warmup_max_limit',
                'warmup_reply_rate',
                'last_imap_uid',
                'last_imap_synced_at',
            ];

            $existing = array_values(array_filter($cols, fn ($c) => Schema::hasColumn('email_accounts', $c)));
            if (! empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
