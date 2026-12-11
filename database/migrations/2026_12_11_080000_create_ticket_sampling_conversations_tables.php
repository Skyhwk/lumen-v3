<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTicketSamplingConversationsTables extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('ticket_sampling_conversations')) {
            Schema::create('ticket_sampling_conversations', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ticket_sampling_id');
                $table->unsignedBigInteger('sender_id')->nullable();
                $table->string('sender_name', 255);
                $table->string('sender_role', 50)->default('requester');
                $table->text('message');
                $table->string('attachment', 255)->nullable();
                $table->dateTime('created_at');
                $table->index('ticket_sampling_id');
            });
        }

        if (!Schema::hasTable('ticket_sampling_conversation_reads')) {
            Schema::create('ticket_sampling_conversation_reads', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ticket_sampling_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('last_read_message_id')->default(0);
                $table->dateTime('updated_at')->nullable();
                $table->unique(['ticket_sampling_id', 'user_id'], 'ts_conv_read_unique');
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('ticket_sampling_conversation_reads');
        Schema::dropIfExists('ticket_sampling_conversations');
    }
}
