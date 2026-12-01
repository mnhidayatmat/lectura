<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssessmentSubmission extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'assessment_id', 'user_id', 'student_group_id',
        'notes', 'is_late', 'submitted_at', 'status', 'drive_folder_id', 'original_files',
        'resubmission_count', 'previous_files',
    ];

    protected function casts(): array
    {
        return [
            'is_late' => 'boolean',
            'submitted_at' => 'datetime',
            'original_files' => 'array',
            'resubmission_count' => 'integer',
            'previous_files' => 'array',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function studentGroup(): BelongsTo
    {
        return $this->belongsTo(StudentGroup::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(AssessmentSubmissionFile::class);
    }

    public function score(): HasOne
    {
        return $this->hasOne(AssessmentScore::class, 'assessment_submission_id');
    }

    /** A graded submission can only be replaced while the lecturer has reopened the assessment. */
    public function canBeReplaced(Assessment $assessment): bool
    {
        return $this->status !== 'graded' || (bool) $assessment->allow_resubmission;
    }

    /**
     * Move the current files of a graded submission into `previous_files` so the marked
     * script stays on record; the stored objects are kept, only the file rows go.
     */
    public function archiveFiles(): void
    {
        $this->loadMissing('files');

        $archived = $this->files->map(fn (AssessmentSubmissionFile $file) => [
            'file_name' => $file->file_name,
            'file_type' => $file->file_type,
            'file_size_bytes' => $file->file_size_bytes,
            'storage_path' => $file->storage_path,
            'graded_file_path' => $file->graded_file_path,
            'annotated_image_path' => $file->annotated_image_path,
            'drive_file_id' => $file->drive_file_id,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'replaced_at' => now()->toIso8601String(),
        ])->all();

        $this->files->each->delete();
        $this->setRelation('files', $this->files()->get());
        $this->update(['previous_files' => [...($this->previous_files ?? []), ...$archived]]);
    }

    public function resubmissionRemark(): ?string
    {
        $count = (int) $this->resubmission_count;

        return $count > 0 ? 'Resubmitted '.$count.' '.($count === 1 ? 'time' : 'times') : null;
    }

    public function getStatusBadgeAttribute(): array
    {
        return match ($this->status) {
            'graded' => ['label' => 'Graded', 'color' => 'emerald'],
            default => ['label' => 'Submitted', 'color' => 'blue'],
        };
    }
}
