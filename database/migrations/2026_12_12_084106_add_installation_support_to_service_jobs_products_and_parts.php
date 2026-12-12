<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_jobs', function (Blueprint $table): void {
            $table->string('job_type', 20)->default('repair')->index();
            $table->text('installation_address')->nullable();
            $table->timestamp('scheduled_at')->nullable()->index();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('customer_signoff_confirmed')->default(false);
            $table->string('customer_signoff_name')->nullable();
            $table->text('customer_signoff_notes')->nullable();
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('requires_serial_number')->default(false);
            $table->unsignedSmallInteger('warranty_period_months')->nullable();
        });

        Schema::table('service_parts_used', function (Blueprint $table): void {
            $table->string('usage_type', 30)->default('repair_part');
            $table->json('serial_numbers')->nullable();
            $table->index(['service_job_id', 'usage_type'], 'service_parts_job_usage_index');
        });

        Schema::create('service_job_installed_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_job_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_part_used_id')->constrained('service_parts_used')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('serial_number', 120)->unique();
            $table->date('warranty_started_at')->nullable();
            $table->unsignedSmallInteger('warranty_period_months')->nullable();
            $table->timestamps();
            $table->index(['service_job_id', 'product_id'], 'installed_units_job_product_index');
            $table->index(['customer_id', 'product_id'], 'installed_units_customer_product_index');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Installation and installed-unit warranty history must be preserved; use a forward migration instead.',
        );
    }
};
