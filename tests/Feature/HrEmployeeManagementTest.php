<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Permission;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HrEmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_hr_can_create_employee_profiles_with_generated_ids(): void
    {
        $user = $this->userWithRole('hr_staff');
        $department = Department::query()->where('code', 'SALES')->firstOrFail();
        $position = Position::query()->where('code', 'SALES-ASSOC')->firstOrFail();

        $this->actingAs($user)->post(route('employees.store'), [
            'first_name' => 'Jamie',
            'last_name' => 'Rivera',
            'email' => 'jamie.rivera@example.test',
            'department_id' => $department->id,
            'position_id' => $position->id,
            'employment_type' => 'full_time',
            'status' => 'active',
            'hired_at' => '2026-01-15',
            'basic_salary' => '18500.00',
        ])->assertRedirect();

        $employee = Employee::query()->where('email', 'jamie.rivera@example.test')->firstOrFail();

        $this->assertSame('EMP-'.str_pad((string) $employee->id, 5, '0', STR_PAD_LEFT), $employee->employee_number);
        $this->assertSame('18500.00', $employee->basic_salary);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'hr.employee_created',
            'subject_id' => $employee->id,
        ]);
    }

    public function test_hr_employee_form_shows_aligned_middle_name_and_technical_positions(): void
    {
        $hrUser = $this->userWithRole('hr_staff');

        $response = $this->actingAs($hrUser)->get(route('employees.create'));
        $response->assertOk()
            ->assertSee('Middle name')
            ->assertSee('Technician')
            ->assertSee('Installer')
            ->assertSee('id="employee-service-fee-field"', false)
            ->assertSee('Technical Services');
        $this->assertMatchesRegularExpression(
            '/<label id="employee-service-fee-field"[^>]*\shidden(?:\s|>)/',
            $response->getContent(),
        );
    }

    public function test_hr_can_set_an_optional_service_fee_per_completed_repair(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $technicianPosition = Position::query()->where('code', 'TECHNICIAN')->firstOrFail();

        $this->actingAs($hrUser)->post(route('employees.store'), [
            'first_name' => 'Alex',
            'last_name' => 'Technician',
            'position_id' => $technicianPosition->id,
            'employment_type' => 'part_time',
            'status' => 'active',
            'basic_salary' => '0.00',
            'service_fee_per_completed_repair' => '1250.00',
        ])->assertRedirect();

        $employee = Employee::query()->where('first_name', 'Alex')->firstOrFail();
        $this->assertDatabaseHas('employees', [
            'first_name' => 'Alex',
            'last_name' => 'Technician',
            'employment_type' => 'part_time',
            'service_fee_per_completed_repair' => '1250.00',
        ]);

        $response = $this->actingAs($hrUser)->get(route('employees.edit', $employee));
        $response->assertOk()->assertSee('id="employee-service-fee-input"', false);
        $this->assertDoesNotMatchRegularExpression(
            '/<label id="employee-service-fee-field"[^>]*\shidden(?:\s|>)/',
            $response->getContent(),
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input id="employee-service-fee-input"[^>]*\sdisabled(?:\s|>)/',
            $response->getContent(),
        );
    }

    public function test_non_technicians_cannot_be_assigned_a_repair_service_fee(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $salesPosition = Position::query()->where('code', 'SALES-ASSOC')->firstOrFail();

        $this->actingAs($hrUser)
            ->from(route('employees.create'))
            ->post(route('employees.store'), [
                'first_name' => 'Jordan',
                'last_name' => 'Sales',
                'position_id' => $salesPosition->id,
                'employment_type' => 'full_time',
                'status' => 'active',
                'basic_salary' => '30000.00',
                'service_fee_per_completed_repair' => '125.00',
            ])
            ->assertRedirect(route('employees.create'))
            ->assertSessionHasErrors('service_fee_per_completed_repair');

        $this->assertDatabaseMissing('employees', ['first_name' => 'Jordan']);

        $technicianPosition = Position::query()->where('code', 'TECHNICIAN')->firstOrFail();
        $employee = Employee::factory()->create([
            'position_id' => $technicianPosition->id,
            'service_fee_per_completed_repair' => '125.00',
        ]);
        $this->actingAs($hrUser)->put(route('employees.update', $employee), [
            'first_name' => $employee->first_name,
            'last_name' => $employee->last_name,
            'position_id' => $salesPosition->id,
            'employment_type' => $employee->employment_type,
            'status' => $employee->status,
            'basic_salary' => $employee->basic_salary,
        ])->assertRedirect();
        $this->assertNull($employee->fresh()->service_fee_per_completed_repair);
    }

    public function test_hr_can_upload_view_download_replace_and_remove_employee_documents(): void
    {
        Storage::fake('local');
        config(['filesystems.employee_document_disk' => 'local']);
        $hrUser = $this->userWithRole('hr_staff');

        $this->actingAs($hrUser)->post(route('employees.store'), [
            'first_name' => 'Jamie',
            'last_name' => 'Rivera',
            'employment_type' => 'full_time',
            'status' => 'active',
            'basic_salary' => '18500.00',
            'new_documents' => [
                ['document_type' => 'resume', 'file' => UploadedFile::fake()->create('resume.pdf', 100, 'application/pdf')],
                ['document_type' => 'valid_id', 'file' => UploadedFile::fake()->create('valid-id.pdf', 100, 'application/pdf')],
            ],
        ])->assertRedirect();

        $employee = Employee::query()->where('first_name', 'Jamie')->firstOrFail();
        $this->actingAs($hrUser)->put(route('employees.update', $employee), [
            'first_name' => $employee->first_name,
            'last_name' => $employee->last_name,
            'employment_type' => $employee->employment_type,
            'status' => $employee->status,
            'basic_salary' => $employee->basic_salary,
            'new_documents' => [
                ['document_type' => 'employment_contract', 'file' => UploadedFile::fake()->create('contract.pdf', 100, 'application/pdf')],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $documents = EmployeeDocument::query()->where('employee_id', $employee->id)->orderBy('id')->get();
        $this->assertCount(3, $documents);
        $this->assertSame('resume.pdf', $documents[0]->original_name);
        $this->assertSame('resume', $documents[0]->document_type);
        Storage::disk('local')->assertExists($documents[0]->file_path);
        $this->actingAs($hrUser)->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertSee('Resume or CV')
            ->assertSee($documents[0]->uploaded_at->format('M j, Y'));

        $this->actingAs($hrUser)
            ->get(route('employees.documents.view', [$employee, $documents[0]]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($hrUser)
            ->get(route('employees.documents.download', [$employee, $documents[0]]))
            ->assertDownload('resume.pdf');

        $oldPath = $documents[0]->file_path;
        $this->actingAs($hrUser)->put(route('employees.documents.replace', [$employee, $documents[0]]), [
            'document_type' => 'certificate',
            'file' => UploadedFile::fake()->create('updated-certificate.pdf', 100, 'application/pdf'),
        ])->assertRedirect();

        $documents[0]->refresh();
        $this->assertSame('certificate', $documents[0]->document_type);
        $this->assertSame('updated-certificate.pdf', $documents[0]->original_name);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($documents[0]->file_path);

        $this->actingAs($hrUser)
            ->delete(route('employees.documents.destroy', [$employee, $documents[1]]))
            ->assertRedirect();
        $this->assertDatabaseMissing('employee_documents', ['id' => $documents[1]->id]);
        Storage::disk('local')->assertMissing($documents[1]->file_path);
    }

    public function test_employee_documents_require_manage_permission_and_reject_oversized_files(): void
    {
        Storage::fake('local');
        config(['filesystems.employee_document_disk' => 'local']);
        $hrUser = $this->userWithRole('hr_staff');
        $employee = Employee::factory()->create();

        $this->actingAs($hrUser)
            ->from(route('employees.create'))
            ->post(route('employees.store'), [
                'first_name' => 'Large',
                'last_name' => 'Upload',
                'employment_type' => 'full_time',
                'status' => 'active',
                'basic_salary' => '18000.00',
                'new_documents' => [
                    ['document_type' => 'resume', 'file' => UploadedFile::fake()->create('oversized.pdf', 10241, 'application/pdf')],
                ],
            ])
            ->assertRedirect(route('employees.create'))
            ->assertSessionHasErrors('new_documents.0.file');

        $this->assertDatabaseCount('employee_documents', 0);

        $this->actingAs($hrUser)
            ->from(route('employees.create'))
            ->post(route('employees.store'), [
                'first_name' => 'Invalid',
                'last_name' => 'Extension',
                'employment_type' => 'full_time',
                'status' => 'active',
                'basic_salary' => '18000.00',
                'new_documents' => [
                    ['document_type' => 'resume', 'file' => UploadedFile::fake()->create('payload.exe', 100, 'application/x-msdownload')],
                ],
            ])
            ->assertRedirect(route('employees.create'))
            ->assertSessionHasErrors('new_documents.0.file');

        $this->assertDatabaseCount('employee_documents', 0);

        $documentViewerRole = Role::query()->create(['name' => 'document_viewer', 'label' => 'Document Viewer']);
        $documentViewerRole->permissions()->attach(Permission::query()->where('name', 'employees.view')->firstOrFail());
        $viewer = User::factory()->create();
        $viewer->roles()->attach($documentViewerRole);
        $document = EmployeeDocument::query()->create([
            'employee_id' => $employee->id,
            'document_type' => 'resume',
            'original_name' => 'private.pdf',
            'file_path' => 'employees/'.$employee->id.'/private.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 100,
            'uploaded_by' => $hrUser->id,
            'uploaded_at' => now(),
        ]);

        $this->actingAs($viewer)
            ->get(route('employees.documents.download', [$employee, $document]))
            ->assertForbidden();
    }

    public function test_employee_manager_without_payroll_permission_cannot_set_service_fee(): void
    {
        $permission = Permission::query()->where('name', 'employees.manage')->firstOrFail();
        $role = Role::query()->create(['name' => 'employee_manager', 'label' => 'Employee Manager']);
        $role->permissions()->attach($permission);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($user)->get(route('employees.create'))
            ->assertOk()
            ->assertDontSee('Basic salary')
            ->assertDontSee('Service fee per completed repair');

        $this->actingAs($user)->post(route('employees.store'), [
            'first_name' => 'Casey',
            'last_name' => 'Manager',
            'employment_type' => 'part_time',
            'status' => 'active',
            'basic_salary' => '99999.00',
            'service_fee_per_completed_repair' => '9999.00',
        ])->assertRedirect();

        $this->assertDatabaseHas('employees', [
            'first_name' => 'Casey',
            'last_name' => 'Manager',
            'basic_salary' => '0.00',
            'service_fee_per_completed_repair' => null,
        ]);
    }

    public function test_employee_view_permission_does_not_expose_salary(): void
    {
        $employee = Employee::query()->create([
            'employee_number' => 'EMP-90000',
            'first_name' => 'Taylor',
            'last_name' => 'Staff',
            'status' => 'active',
            'employment_type' => 'full_time',
            'basic_salary' => 90000,
        ]);

        $permission = Permission::query()->where('name', 'employees.view')->firstOrFail();
        $role = Role::query()->create(['name' => 'employee_viewer', 'label' => 'Employee Viewer']);
        $role->permissions()->attach($permission);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $this->actingAs($user)->get(route('employees.index'))
            ->assertOk()
            ->assertSee('Taylor Staff')
            ->assertDontSee('Basic salary')
            ->assertDontSee('₱90,000.00');

        $this->assertSame(90000.0, (float) $employee->fresh()->basic_salary);
    }

    public function test_hr_can_link_an_employee_account_assign_an_approver_and_set_workdays(): void
    {
        $hrUser = $this->userWithRole('hr_staff');
        $employeeUser = User::factory()->create();
        $managerUser = User::factory()->create();

        $this->actingAs($hrUser)->post(route('employees.store'), [
            'first_name' => 'Morgan',
            'last_name' => 'Lee',
            'email' => 'morgan.lee@example.test',
            'user_id' => $employeeUser->id,
            'manager_user_id' => $managerUser->id,
            'employment_type' => 'full_time',
            'status' => 'active',
            'basic_salary' => '18000.00',
            'work_schedules' => [
                1 => ['weekday' => 1, 'enabled' => '1', 'starts_at' => '09:00', 'ends_at' => '17:00', 'break_minutes' => 60],
                6 => ['weekday' => 6, 'enabled' => '1', 'starts_at' => '10:00', 'ends_at' => '16:00', 'break_minutes' => 30],
            ],
        ])->assertRedirect();

        $employee = Employee::query()->where('email', 'morgan.lee@example.test')->firstOrFail();
        $this->assertSame($employeeUser->id, $employee->user_id);
        $this->assertSame($managerUser->id, $employee->manager_user_id);
        $this->assertDatabaseHas('work_schedules', [
            'employee_id' => $employee->id,
            'weekday' => 1,
            'starts_at' => '09:00',
        ]);
        $this->assertDatabaseHas('work_schedules', [
            'employee_id' => $employee->id,
            'weekday' => 6,
            'starts_at' => '10:00',
        ]);
    }

    public function test_cashier_cannot_view_employee_profiles(): void
    {
        $this->actingAs($this->userWithRole('cashier'))
            ->get(route('employees.index'))
            ->assertForbidden();
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create();
        $role = Role::query()->where('name', $roleName)->firstOrFail();
        $user->roles()->attach($role);

        return $user;
    }
}
