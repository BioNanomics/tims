<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemImportSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'location_id',
        'user_id',
        'file_path',
        'file_name',
        'file_size',
        'status',
        'column_mappings',
        'validation_results',
        'merge_decisions',
        'parsed_data',
        'total_rows',
        'valid_rows',
        'invalid_rows',
        'created_count',
        'updated_count',
        'failed_count',
        'error_log',
        'completed_at',
    ];

    protected $casts = [
        'column_mappings' => 'array',
        'validation_results' => 'array',
        'merge_decisions' => 'array',
        'parsed_data' => 'array',
        'error_log' => 'array',
        'file_size' => 'integer',
        'total_rows' => 'integer',
        'valid_rows' => 'integer',
        'invalid_rows' => 'integer',
        'created_count' => 'integer',
        'updated_count' => 'integer',
        'failed_count' => 'integer',
        'completed_at' => 'datetime',
    ];

    /**
     * Valid status values
     */
    public const STATUS_UPLOADED = 'uploaded';
    public const STATUS_PARSED = 'parsed';
    public const STATUS_MAPPED = 'mapped';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    /**
     * Get the location this import session belongs to.
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the user who initiated this import session.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Mark the session as parsed.
     */
    public function markAsParsed(array $parsedData, int $totalRows): self
    {
        $this->update([
            'status' => self::STATUS_PARSED,
            'parsed_data' => $parsedData,
            'total_rows' => $totalRows,
        ]);

        return $this;
    }

    /**
     * Mark the session as mapped with column mappings.
     */
    public function markAsMapped(array $columnMappings): self
    {
        $this->update([
            'status' => self::STATUS_MAPPED,
            'column_mappings' => $columnMappings,
        ]);

        return $this;
    }

    /**
     * Mark the session as validated with results.
     */
    public function markAsValidated(array $validationResults, int $validRows, int $invalidRows): self
    {
        $this->update([
            'status' => self::STATUS_VALIDATED,
            'validation_results' => $validationResults,
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidRows,
        ]);

        return $this;
    }

    /**
     * Store merge decisions from user.
     */
    public function storeMergeDecisions(array $mergeDecisions): self
    {
        $this->update([
            'merge_decisions' => $mergeDecisions,
        ]);

        return $this;
    }

    /**
     * Mark the session as completed with results.
     */
    public function markAsCompleted(int $createdCount, int $updatedCount, int $failedCount, ?array $errorLog = null): self
    {
        $this->update([
            'status' => self::STATUS_COMPLETED,
            'created_count' => $createdCount,
            'updated_count' => $updatedCount,
            'failed_count' => $failedCount,
            'error_log' => $errorLog,
            'completed_at' => now(),
        ]);

        return $this;
    }

    /**
     * Mark the session as failed with error log.
     */
    public function markAsFailed(array $errorLog): self
    {
        $this->update([
            'status' => self::STATUS_FAILED,
            'error_log' => $errorLog,
            'completed_at' => now(),
        ]);

        return $this;
    }

    /**
     * Check if the session can proceed to the next step.
     */
    public function canProceed(): bool
    {
        return ! in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED]);
    }

    /**
     * Check if the session is incomplete (not completed or failed).
     */
    public function isIncomplete(): bool
    {
        return in_array($this->status, [
            self::STATUS_UPLOADED,
            self::STATUS_PARSED,
            self::STATUS_MAPPED,
            self::STATUS_VALIDATED,
        ]);
    }

    /**
     * Scope query to incomplete sessions only.
     */
    public function scopeIncomplete($query)
    {
        return $query->whereIn('status', [
            self::STATUS_UPLOADED,
            self::STATUS_PARSED,
            self::STATUS_MAPPED,
            self::STATUS_VALIDATED,
        ]);
    }

    /**
     * Delete the session and its associated file from storage.
     */
    public function deleteWithFile(): bool
    {
        // Delete the file from storage if it exists
        if ($this->file_path && \Storage::disk('local')->exists($this->file_path)) {
            \Storage::disk('local')->delete($this->file_path);
        }

        // Delete the session record
        return $this->delete();
    }

    /**
     * Clean up all incomplete sessions for a specific user and location.
     * This is called before creating a new import session to ensure only
     * the newest session remains.
     *
     * @param int $locationId
     * @param int $userId
     * @return int Number of sessions deleted
     */
    public static function cleanupOldIncompleteSessions(int $locationId, int $userId): int
    {
        // Get all incomplete sessions for this user and location
        $incompleteSessions = self::where('location_id', $locationId)
            ->where('user_id', $userId)
            ->incomplete()
            ->get();

        // If there are no incomplete sessions, nothing to clean up
        if ($incompleteSessions->isEmpty()) {
            return 0;
        }

        // Delete all incomplete sessions (a new one will be created after this)
        $deletedCount = 0;

        foreach ($incompleteSessions as $session) {
            if ($session->deleteWithFile()) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }
}

