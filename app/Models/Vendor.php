<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany; // Used for vendorRelationships()

class Vendor extends Model
{
    use HasFactory;
    protected $fillable = [
        'name',                      // required
        'customer_service_email',    // optional
        'customer_service_phone',    // optional
        'sales_email',               // optional
        'sales_phone',               // optional
        'website',                   // optional
        'url_product_pattern',       // optional - regex pattern for extracting product numbers from URLs
        'location_id',
        'is_global',
        'created_by_user_id',
        // Global approval workflow fields
        'global_approval_status',
        'global_approval_requested_at',
        'global_approval_reviewed_by',
        'global_approval_reviewed_at',
        'global_approval_notes',
    ];

    protected $casts = [
        'is_global' => 'boolean',
        'global_approval_requested_at' => 'datetime',
        'global_approval_reviewed_at' => 'datetime',
    ];

    /**
     * Get the location that owns this vendor (null if global).
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Get the user who created this vendor.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Get location-specific notes for this vendor.
     */
    public function locationNotes(): HasMany
    {
        return $this->hasMany(LocationVendorNote::class);
    }

    /**
     * Get location-specific contacts for this vendor.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(VendorContact::class);
    }

    /**
     * Get the location-specific note for a given location.
     */
    public function noteForLocation(int $locationId): ?LocationVendorNote
    {
        return $this->locationNotes()->where('location_id', $locationId)->first();
    }

    /**
     * Get contacts for a specific location.
     */
    public function contactsForLocation(int $locationId)
    {
        return $this->contacts()->where('location_id', $locationId)->get();
    }

    /**
     * Get items associated with this vendor with vendor-specific information.
     */
    public function items(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'item_vendor')
            ->withPivot(['item_number', 'vendor_sku', 'product_link', 'preference'])
            ->withTimestamps();
    }

    /**
     * Scope to get only global vendors.
     */
    public function scopeGlobal(Builder $query): Builder
    {
        return $query->where('is_global', true);
    }

    /**
     * Scope to get vendors accessible to a location (global + location-specific).
     */
    public function scopeForLocation(Builder $query, int $locationId): Builder
    {
        return $query->where(function ($q) use ($locationId) {
            $q->where('is_global', true)
              ->orWhere('location_id', $locationId);
        });
    }

    /**
     * Check if this vendor is global.
     */
    public function isGlobal(): bool
    {
        return $this->is_global;
    }

    /**
     * Check if this vendor is local to a specific location.
     */
    public function isLocal(): bool
    {
        return !$this->is_global && $this->location_id !== null;
    }

    /**
     * Get the user who reviewed the global approval request.
     */
    public function globalApprovalReviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'global_approval_reviewed_by');
    }

    /**
     * Check if this vendor has a pending global approval request.
     */
    public function hasPendingGlobalApproval(): bool
    {
        return $this->global_approval_status === 'pending';
    }

    /**
     * Check if this vendor's global approval request was rejected.
     */
    public function wasGlobalApprovalRejected(): bool
    {
        return $this->global_approval_status === 'rejected';
    }

    /**
     * Check if this vendor's global approval request was approved.
     */
    public function wasGlobalApprovalApproved(): bool
    {
        return $this->global_approval_status === 'approved';
    }

    /**
     * Approve the global vendor request and convert to global vendor.
     */
    public function approveGlobalStatus(User $reviewer, ?string $notes = null): void
    {
        $this->update([
            'is_global' => true,
            'location_id' => null,
            'global_approval_status' => 'approved',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_reviewed_at' => now(),
            'global_approval_notes' => $notes,
        ]);
    }

    /**
     * Reject the global vendor request and keep as local vendor.
     */
    public function rejectGlobalStatus(User $reviewer, ?string $notes = null): void
    {
        $this->update([
            'global_approval_status' => 'rejected',
            'global_approval_reviewed_by' => $reviewer->id,
            'global_approval_reviewed_at' => now(),
            'global_approval_notes' => $notes,
        ]);
    }

    /**
     * Scope to get vendors with pending global approval.
     */
    public function scopePendingGlobalApproval(Builder $query): Builder
    {
        return $query->where('global_approval_status', 'pending');
    }

    /**
     * Validation rules for vendors.
     * Only name is required, everything else is optional.
     */
    public static function validationRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'website' => 'nullable|url|max:255',
            'customer_service_email' => [
                'nullable',
                'email:rfc',
                'max:255',
                // Ensure email has a valid TLD (at least 2 characters after the last dot)
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
            ],
            'customer_service_phone' => [
                'nullable',
                'string',
                'max:255',
                // Require at least 10 digits (standard phone number length)
                // Optional country code with + prefix, accepts formats like:
                // (555) 123-4567, 555-123-4567, +1-555-123-4567, 5551234567, 555.123.4567
                function ($attribute, $value, $fail) {
                    if ($value === null || $value === '') {
                        return; // nullable is handled separately
                    }
                    // Remove all non-digit characters except the leading +
                    $digitsOnly = preg_replace('/[^0-9]/', '', $value);
                    if (strlen($digitsOnly) < 10) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' must contain at least 10 digits.');
                    }
                    if (strlen($digitsOnly) > 15) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' must not exceed 15 digits.');
                    }
                    // Validate format: only allow digits, spaces, dashes, dots, parentheses, and optional leading +
                    if (!preg_match('/^[\+]?[0-9()\-\s\.]+$/', $value)) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' format is invalid.');
                    }
                },
            ],
            'sales_email' => [
                'nullable',
                'email:rfc',
                'max:255',
                // Ensure email has a valid TLD (at least 2 characters after the last dot)
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
            ],
            'sales_phone' => [
                'nullable',
                'string',
                'max:255',
                // Require at least 10 digits (standard phone number length)
                // Optional country code with + prefix, accepts formats like:
                // (555) 123-4567, 555-123-4567, +1-555-123-4567, 5551234567, 555.123.4567
                function ($attribute, $value, $fail) {
                    if ($value === null || $value === '') {
                        return; // nullable is handled separately
                    }
                    // Remove all non-digit characters except the leading +
                    $digitsOnly = preg_replace('/[^0-9]/', '', $value);
                    if (strlen($digitsOnly) < 10) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' must contain at least 10 digits.');
                    }
                    if (strlen($digitsOnly) > 15) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' must not exceed 15 digits.');
                    }
                    // Validate format: only allow digits, spaces, dashes, dots, parentheses, and optional leading +
                    if (!preg_match('/^[\+]?[0-9()\-\s\.]+$/', $value)) {
                        $fail('The ' . str_replace('_', ' ', $attribute) . ' format is invalid.');
                    }
                },
            ],
            'is_global' => 'nullable|boolean',
            'location_id' => 'nullable|exists:locations,id',
            'url_product_pattern' => [
                'nullable',
                'string',
                'max:500',
                // Validate that the pattern is a valid regex
                function ($attribute, $value, $fail) {
                    if ($value === null || $value === '') {
                        return;
                    }
                    // Test if the pattern is a valid regex by attempting to use it
                    // Use # as delimiter to avoid conflicts with forward slashes in the pattern
                    // Suppress errors and check for false return
                    set_error_handler(function () {
                    });
                    $result = @preg_match('#' . $value . '#', '');
                    restore_error_handler();
                    if ($result === false) {
                        $fail('The URL product pattern must be a valid regular expression.');
                    }
                },
            ],
        ];
    }
}
