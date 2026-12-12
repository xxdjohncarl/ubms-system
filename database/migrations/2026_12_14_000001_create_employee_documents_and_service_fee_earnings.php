<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->string('document_type', 40);
            $table->string('original_name');
            $table->string('file_path', 512)->unique();
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at');
            $table->timestamps();
            $table->index(['employee_id', 'uploaded_at']);
        });

        Schema::create('employee_service_fee_earnings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_job_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_id')->nullable()->constrained('payroll')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->timestamp('completed_at');
            $table->timestamps();
            $table->index(['employee_id', 'completed_at']);
            $table->index(['employee_id', 'payroll_id']);
        });

        Schema::table('payroll', function (Blueprint $table): void {
            $table->decimal('service_fees', 14, 2)->default(0)->after('allowances');
        });
    }

    public function down(): void
    {
        Schema::table('payroll', function (Blueprint $table): void {
            $table->dropColumn('service_fees');
        });

        Schema::dropIfExists('employee_service_fee_earnings');
        Schema::dropIfExists('employee_documents');
    }
};
