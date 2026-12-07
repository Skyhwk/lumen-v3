<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employee_documents') || !Schema::hasColumn('employee_documents', 'document_type')) {
            return;
        }

        DB::statement('ALTER TABLE employee_documents MODIFY document_type VARCHAR(255) NOT NULL');
    }

    public function down(): void
    {
        if (!Schema::hasTable('employee_documents') || !Schema::hasColumn('employee_documents', 'document_type')) {
            return;
        }

        DB::statement('ALTER TABLE employee_documents MODIFY document_type VARCHAR(50) NOT NULL');
    }
};
