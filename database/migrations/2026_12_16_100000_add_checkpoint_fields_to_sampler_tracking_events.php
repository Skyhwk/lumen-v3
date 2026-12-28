<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCheckpointFieldsToSamplerTrackingEvents extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('sampler_tracking_events')) {
            return;
        }

        Schema::table('sampler_tracking_events', function (Blueprint $table) {
            if (!Schema::hasColumn('sampler_tracking_events', 'checkpoint_key')) {
                $table->string('checkpoint_key', 32)->nullable()->after('event_type');
            }
            if (!Schema::hasColumn('sampler_tracking_events', 'checkpoint_scheduled_at')) {
                $table->timestamp('checkpoint_scheduled_at')->nullable()->after('checkpoint_key');
            }
        });

        Schema::table('sampler_tracking_events', function (Blueprint $table) {
            $table->index(
                ['sampler_tracking_member_id', 'event_type', 'checkpoint_key'],
                'idx_sampler_tracking_events_checkpoint'
            );
        });
    }

    public function down()
    {
        if (!Schema::hasTable('sampler_tracking_events')) {
            return;
        }

        Schema::table('sampler_tracking_events', function (Blueprint $table) {
            $table->dropIndex('idx_sampler_tracking_events_checkpoint');
            if (Schema::hasColumn('sampler_tracking_events', 'checkpoint_scheduled_at')) {
                $table->dropColumn('checkpoint_scheduled_at');
            }
            if (Schema::hasColumn('sampler_tracking_events', 'checkpoint_key')) {
                $table->dropColumn('checkpoint_key');
            }
        });
    }
}
