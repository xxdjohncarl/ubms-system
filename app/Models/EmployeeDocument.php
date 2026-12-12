<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'employee_id',
    'document_type',
    'original_name',
    'file_path',
    'mime_type',
    'size_bytes',
    'uploaded_by',
    'uploaded_at',
])]
class EmployeeDocument extends Model
{
    public static function types(): array
    {
        return [
            'resume' => 'Resume or CV',
            'valid_id' => 'Valid ID',
            'employment_contract' => 'Employment contract',
            'government_document' => 'Government-related document',
            'certificate' => 'Certificate',
            'supporting_document' => 'Other supporting document',
        ];
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
