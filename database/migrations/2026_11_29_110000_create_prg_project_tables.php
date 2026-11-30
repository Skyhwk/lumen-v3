<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('prg_projects')) {
            Schema::create('prg_projects', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('code', 32)->unique();
                $table->string('title', 255);
                $table->string('project_type', 32);
                $table->string('status', 32)->default('draft');
                $table->string('priority', 16)->default('normal');
                $table->text('business_summary')->nullable();
                $table->text('business_flow')->nullable();
                $table->text('acceptance_criteria')->nullable();
                $table->text('technical_notes')->nullable();
                $table->string('process_owner_divisi', 120)->nullable();
                $table->string('process_owner_name', 120)->nullable();
                $table->json('release_channels')->nullable();
                $table->date('target_start')->nullable();
                $table->date('target_done')->nullable();
                $table->unsignedBigInteger('linked_ticket_id')->nullable();
                $table->string('linked_menu_label', 120)->nullable();
                $table->unsignedBigInteger('manager_karyawan_id');
                $table->unsignedBigInteger('spv_karyawan_id')->nullable();
                $table->decimal('planned_hours', 8, 2)->nullable();
                $table->decimal('actual_hours', 8, 2)->nullable();
                $table->boolean('skip_release_checklist')->default(false);
                $table->dateTime('approved_for_planning_at')->nullable();
                $table->dateTime('closed_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->index(['status', 'is_active']);
                $table->index(['project_type', 'is_active']);
                $table->index('manager_karyawan_id');
                $table->index('spv_karyawan_id');
                $table->index('linked_ticket_id');
            });
        }

        if (!Schema::hasTable('prg_work_packages')) {
            Schema::create('prg_work_packages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('project_id');
                $table->string('code', 32);
                $table->string('title', 255);
                $table->text('description')->nullable();
                $table->text('technical_flow')->nullable();
                $table->text('test_checklist')->nullable();
                $table->unsignedInteger('sequence')->default(1);
                $table->unsignedBigInteger('depends_on_package_id')->nullable();
                $table->unsignedBigInteger('assignee_karyawan_id')->nullable();
                $table->string('status', 32)->default('todo');
                $table->date('planned_start')->nullable();
                $table->date('planned_end')->nullable();
                $table->decimal('planned_hours', 8, 2)->nullable();
                $table->dateTime('dev_started_at')->nullable();
                $table->dateTime('dev_finished_at')->nullable();
                $table->dateTime('test_started_at')->nullable();
                $table->dateTime('test_finished_at')->nullable();
                $table->text('handoff_note')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['project_id', 'code']);
                $table->index(['project_id', 'status', 'is_active']);
                $table->index(['assignee_karyawan_id', 'status']);
                $table->foreign('project_id')->references('id')->on('prg_projects')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('prg_time_logs')) {
            Schema::create('prg_time_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('work_package_id');
                $table->string('log_type', 16);
                $table->dateTime('started_at');
                $table->dateTime('ended_at')->nullable();
                $table->unsignedInteger('duration_minutes')->nullable();
                $table->text('note')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['work_package_id', 'log_type']);
                $table->foreign('work_package_id')->references('id')->on('prg_work_packages')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('prg_package_qa')) {
            Schema::create('prg_package_qa', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('work_package_id');
                $table->unsignedBigInteger('tested_by');
                $table->string('result', 16);
                $table->text('notes')->nullable();
                $table->string('attachment_path', 500)->nullable();
                $table->dateTime('tested_at');
                $table->timestamps();

                $table->index('work_package_id');
                $table->foreign('work_package_id')->references('id')->on('prg_work_packages')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('prg_qa_gates')) {
            Schema::create('prg_qa_gates', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('project_id');
                $table->unsignedBigInteger('tested_by')->nullable();
                $table->string('mode', 16)->default('in_app');
                $table->string('result', 16)->default('pending');
                $table->text('notes')->nullable();
                $table->string('attachment_path', 500)->nullable();
                $table->string('uat_signoff_name', 120)->nullable();
                $table->dateTime('tested_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['project_id', 'is_active']);
                $table->foreign('project_id')->references('id')->on('prg_projects')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('prg_release_checklists')) {
            Schema::create('prg_release_checklists', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('project_id');
                $table->string('channel', 32);
                $table->boolean('is_required')->default(true);
                $table->boolean('is_done')->default(false);
                $table->unsignedBigInteger('done_by')->nullable();
                $table->dateTime('done_at')->nullable();
                $table->text('release_note')->nullable();
                $table->string('version_tag', 64)->nullable();
                $table->timestamps();

                $table->index(['project_id', 'channel']);
                $table->foreign('project_id')->references('id')->on('prg_projects')->onDelete('cascade');
            });
        }

        if (!Schema::hasTable('prg_activity_logs')) {
            Schema::create('prg_activity_logs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('project_id')->nullable();
                $table->unsignedBigInteger('work_package_id')->nullable();
                $table->string('event', 64);
                $table->json('payload')->nullable();
                $table->unsignedBigInteger('actor_karyawan_id')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['project_id', 'created_at']);
                $table->foreign('project_id')->references('id')->on('prg_projects')->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prg_activity_logs');
        Schema::dropIfExists('prg_release_checklists');
        Schema::dropIfExists('prg_qa_gates');
        Schema::dropIfExists('prg_package_qa');
        Schema::dropIfExists('prg_time_logs');
        Schema::dropIfExists('prg_work_packages');
        Schema::dropIfExists('prg_projects');
    }
};