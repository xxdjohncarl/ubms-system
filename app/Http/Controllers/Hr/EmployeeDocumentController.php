<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Services\Hr\EmployeeDocumentStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends Controller
{
    public function view(Employee $employee, int $document): StreamedResponse
    {
        $employeeDocument = $employee->documents()->findOrFail($document);
        $disk = (string) config('filesystems.employee_document_disk', 'local');
        abort_unless(Storage::disk($disk)->exists($employeeDocument->file_path), 404);

        return Storage::disk($disk)->response(
            $employeeDocument->file_path,
            basename($employeeDocument->original_name),
            [
                'Content-Type' => $employeeDocument->mime_type,
                'X-Content-Type-Options' => 'nosniff',
            ],
            'inline',
        );
    }

    public function download(Employee $employee, int $document): StreamedResponse
    {
        $employeeDocument = $employee->documents()->findOrFail($document);
        $disk = (string) config('filesystems.employee_document_disk', 'local');
        abort_unless(Storage::disk($disk)->exists($employeeDocument->file_path), 404);

        return Storage::disk($disk)->download(
            $employeeDocument->file_path,
            basename($employeeDocument->original_name),
            [
                'Content-Type' => $employeeDocument->mime_type,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function replace(Request $request, Employee $employee, int $document, EmployeeDocumentStorage $documentStorage): RedirectResponse
    {
        $validated = $request->validate([
            'document_type' => ['required', Rule::in(array_keys(EmployeeDocument::types()))],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'extensions:pdf,jpg,jpeg,png,docx', 'max:10240'],
        ]);

        $documentStorage->storeReplacement(
            $employee,
            $document,
            $validated['file'],
            $validated['document_type'],
            $request->user(),
        );

        return back()->with('status', 'Employee document replaced.');
    }

    public function destroy(Employee $employee, int $document, EmployeeDocumentStorage $documentStorage): RedirectResponse
    {
        $documentStorage->deleteDocument($employee, $document);

        return back()->with('status', 'Employee document removed.');
    }
}
