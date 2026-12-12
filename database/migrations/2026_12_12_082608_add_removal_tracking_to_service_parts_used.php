<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('service_parts_used', function (Blueprint $table): void {
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('return_inventory_movement_id')
                ->nullable()
                ->unique()
                ->constrained('inventory_movements')
                ->restrictOnDelete();
            $table->index(['service_job_id', 'removed_at'], 'service_parts_job_removed_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException(
            'Service part removal and return history must be preserved; use a forward migration instead.',
        );
    }
};
