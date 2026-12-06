<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            if (! Schema::hasColumn('campaign_recipients', 'tracking_token')) {
                $table->string('tracking_token', 64)->nullable()->unique()->after('bounced_at');
                $table->timestamp('opened_at')->nullable()->after('tracking_token');
                $table->timestamp('last_opened_at')->nullable()->after('opened_at');
                $table->unsignedInteger('open_count')->default(0)->after('last_opened_at');
                $table->unsignedInteger('click_count')->default(0)->after('open_count');
                $table->timestamp('first_clicked_at')->nullable()->after('click_count');
            }
        });

        Schema::table('one_time_senders', function (Blueprint $table) {
            if (! Schema::hasColumn('one_time_senders', 'unique_opens_count')) {
                $table->unsignedInteger('unique_opens_count')->default(0)->after('skipped_count');
                $table->unsignedInteger('total_opens_count')->default(0)->after('unique_opens_count');
                $table->unsignedInteger('unique_clicks_count')->default(0)->after('total_opens_count');
                $table->unsignedInteger('total_clicks_count')->default(0)->after('unique_clicks_count');
            }
        });

        if (! Schema::hasTable('campaign_links')) {
            Schema::create('campaign_links', function (Blueprint $table) {
                $table->id();
                $table->foreignId('campaign_id')->constrained('one_time_senders')->cascadeOnDelete();
                $table->text('url');
                $table->char('url_hash', 64);
                $table->unsignedInteger('clicks_count')->default(0);
                $table->unsignedInteger('unique_clicks_count')->default(0);
                $table->timestamps();

                $table->unique(['campaign_id', 'url_hash']);
            });
        }

        if (! Schema::hasTable('campaign_link_clicks')) {
            Schema::create('campaign_link_clicks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('campaign_id')->constrained('one_time_senders')->cascadeOnDelete();
                $table->foreignId('campaign_link_id')->constrained('campaign_links')->cascadeOnDelete();
                $table->foreignId('recipient_id')->constrained('campaign_recipients')->cascadeOnDelete();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 500)->nullable();
                $table->timestamp('clicked_at')->useCurrent();
                $table->timestamps();

                $table->index(['campaign_id', 'clicked_at']);
                $table->index(['campaign_link_id', 'recipient_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_link_clicks');
        Schema::dropIfExists('campaign_links');

        Schema::table('one_time_senders', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['unique_opens_count', 'total_opens_count', 'unique_clicks_count', 'total_clicks_count'],
                fn ($c) => Schema::hasColumn('one_time_senders', $c)
            ));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['tracking_token', 'opened_at', 'last_opened_at', 'open_count', 'click_count', 'first_clicked_at'],
                fn ($c) => Schema::hasColumn('campaign_recipients', $c)
            ));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
