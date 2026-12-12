<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class EmployeeDocumentStorage
{
    /**
     * @param  array<int, array{document_type: string, file: UploadedFile}>  $documents
     * @param  array<int, string>  $storedPaths
     */
    public function storeMany(Employee $employee, array $documents, User $user, array &$storedPaths): void
    {
        foreach ($documents as $document) {
            $file = $document['file'];
            $path = $file->store('employee-documents/'.$employee->id, $this->disk());

            if ($path === false) {
                throw new RuntimeException('Unable to store the employee document.');
            }

            $storedPaths[] = $path;
            $employee->documents()->create([
                'document_type' => $document['document_type'],
                'original_name' => $this->originalName($file),
                'file_path' => $path,
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size_bytes' => $file->getSize(),
                'uploaded_by' => $user->id,
                'uploaded_at' => now(),
            ]);
        }
    }

    public function storeReplacement(Employee $employee, int $documentId, UploadedFile $file, string $type, User $user): void
    {
        try {
            $storedPath = null;
            $oldPath = null;
            DB::transaction(function () use ($employee, $documentId, $file, $type, $user, &$storedPath, &$oldPath): void {
                $document = $employee->documents()->lockForUpdate()->findOrFail($documentId);
                $storedPath = $file->store('employee-documents/'.$employee->id, $this->disk());

                if ($storedPath === false) {
                    throw new RuntimeException('Unable to store the replacement employee document.');
                }

                $oldPath = $document->file_path;
                $document->update([
                    'document_type' => $type,
                    'original_name' => $this->originalName($file),
                    'file_path' => $storedPath,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $file->getSize(),
                    'uploaded_by' => $user->id,
                    'uploaded_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath)) {
                $this->deleteStoredPaths([$storedPath]);
            }
            throw $exception;
        }

        if (is_string($oldPath)) {
            $this->deleteStoredPaths([$oldPath]);
        }
    }

    public function deleteDocument(Employee $employee, int $documentId): void
    {
        DB::transaction(function () use ($employee, $documentId): void {
            $document = $employee->documents()->lockForUpdate()->findOrFail($documentId);
            $deleted = Storage::disk($this->disk())->delete($document->file_path);
            if (! $deleted) {
                throw new RuntimeException('Unable to remove the employee document from private storage.');
            }

            $document->delete();
        });
    }

    /**
     * @param  array<int, string>  $paths
     */
    public function deleteStoredPaths(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (! Storage::disk($this->disk())->delete($path)) {
                    Log::warning('A temporary employee document could not be removed from private storage.', [
                        'path' => $path,
                    ]);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function disk(): string
    {
        return (string) config('filesystems.employee_document_disk', 'local');
    }

    private function originalName(UploadedFile $file): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? $name);
        $name = Str::limit($name, 255, '');

        return $name !== '' ? $name : 'employee-document';
    }
}
