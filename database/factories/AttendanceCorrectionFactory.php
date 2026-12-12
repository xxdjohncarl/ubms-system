<?php

namespace Database\Factories;

use App\Models\AttendanceCorrection;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceCorrection>
 */
class AttendanceCorrectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'attendance_date' => fake()->date(),
            'requested_values' => [
                'status' => 'present',
                'time_in' => '09:00',
                'time_out' => '17:00',
            ],
            'reason' => fake()->sentence(),
            'status' => 'pending',
        ];
    }
}
