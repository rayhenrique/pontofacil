<?php

namespace Database\Factories;

use App\Domain\PTRP\Enums\TreatmentEventStatus;
use App\Models\Employee;
use App\Models\EmployeeOccurrence;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeOccurrence> */
class EmployeeOccurrenceFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'requested_by' => User::factory(),
            'employee_id' => fn (array $attributes) => Employee::create(['user_id' => $attributes['requested_by']])->id,
            'status' => TreatmentEventStatus::Pending, 'version' => 1,
            'category' => 'vacation', 'subtype' => 'vacation', 'public_summary' => 'Férias',
            'start_date' => '2026-10-05', 'end_date' => '2026-10-05', 'days_count' => 1,
            'starts_at_local' => '2026-10-05 00:00:00', 'ends_at_local' => '2026-10-06 00:00:00',
            'timezone' => 'America/Fortaleza', 'reason_text' => 'Pedido de teste',
            'has_sensitive_medical_data' => false, 'warnings' => [],
        ];
    }
}
