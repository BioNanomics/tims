<?php

namespace App\Http\Controllers;

use App\Models\ItemImportSession;
use App\Models\Location;
use App\Services\ItemImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ItemImportController extends Controller
{
    public function __construct(
        protected ItemImportService $importService
    ) {}

    /**
     * Show the import page with active sessions.
     */
    public function index(Location $location): InertiaResponse
    {
        Gate::authorize('manageInventory', $location);

        $activeSessions = ItemImportSession::where('location_id', $location->id)
            ->where('user_id', auth()->id())
            ->whereNotIn('status', [
                ItemImportSession::STATUS_COMPLETED,
                ItemImportSession::STATUS_FAILED,
            ])
            ->latest()
            ->get();

        $importableFieldsRaw = $this->importService->getImportableFields($location);

        // Convert associative array to array of objects for frontend
        $importableFields = [];
        foreach ($importableFieldsRaw as $name => $meta) {
            $importableFields[] = [
                'name' => $name,
                'label' => $meta['label'],
                'required' => $meta['required'] ?? false,
                'type' => $meta['type'] ?? 'string',
            ];
        }

        return Inertia::render('Locations/Items/Import/Index', [
            'location' => $location,
            'activeSessions' => $activeSessions,
            'importableFields' => $importableFields,
        ]);
    }

    /**
     * Handle file upload and create import session.
     */
    public function uploadFile(Request $request, Location $location): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:5120', // 5MB
                'mimes:csv,txt,xlsx',
            ],
        ]);

        try {
            $file = $request->file('file');
            $fileName = $file->getClientOriginalName();
            $fileSize = $file->getSize();

            // Clean up old incomplete sessions for this user and location
            // This keeps only the most recent incomplete session and deletes older ones
            $deletedCount = ItemImportSession::cleanupOldIncompleteSessions(
                $location->id,
                auth()->id()
            );

            if ($deletedCount > 0) {
                \Log::info('Cleaned up old incomplete import sessions', [
                    'location_id' => $location->id,
                    'user_id' => auth()->id(),
                    'deleted_count' => $deletedCount,
                ]);
            }

            // Store file in private storage
            $path = $file->store('imports', 'local');

            if (!$path) {
                throw new \Exception('Failed to store uploaded file. Please check storage permissions.');
            }

            // Create import session
            $session = ItemImportSession::create([
                'location_id' => $location->id,
                'user_id' => auth()->id(),
                'file_path' => $path,
                'file_name' => $fileName,
                'file_size' => $fileSize,
                'status' => ItemImportSession::STATUS_UPLOADED,
            ]);

            return response()->json([
                'session' => $session,
                'message' => 'File uploaded successfully',
            ]);
        } catch (\Exception $e) {
            \Log::error('File upload failed', [
                'location_id' => $location->id,
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Failed to upload file: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download CSV template.
     */
    public function downloadTemplate(Location $location): StreamedResponse
    {
        Gate::authorize('manageInventory', $location);

        $csvContent = $this->importService->generateTemplate($location);

        return response()->streamDownload(function () use ($csvContent) {
            echo $csvContent;
        }, 'item-import-template.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Parse the uploaded file and return headers with sample data.
     */
    public function parseFile(Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Check if already parsed
        if ($session->status !== ItemImportSession::STATUS_UPLOADED) {
            return response()->json([
                'session' => $session,
                'headers' => array_keys($session->parsed_data[0] ?? []),
                'sample_rows' => $this->importService->getSampleRows($session->parsed_data ?? []),
                'total_rows' => $session->total_rows,
                'importable_fields' => $this->importService->getImportableFields($location),
            ]);
        }

        try {
            $result = $this->importService->parseFile($session->file_path, $session->file_name);

            // Update session with parsed data
            $session->markAsParsed($result['rows'], $result['total_rows']);

            return response()->json([
                'session' => $session->fresh(),
                'headers' => $result['headers'],
                'sample_rows' => $this->importService->getSampleRows($result['rows']),
                'total_rows' => $result['total_rows'],
                'importable_fields' => $this->importService->getImportableFields($location),
            ]);
        } catch (\Exception $e) {
            $session->markAsFailed(['parse_error' => $e->getMessage()]);

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Save column mappings.
     */
    public function saveMapping(Request $request, Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Verify session is in correct state
        if (!in_array($session->status, [ItemImportSession::STATUS_PARSED, ItemImportSession::STATUS_MAPPED])) {
            return response()->json([
                'message' => 'Session must be parsed before mapping can be saved.',
            ], 422);
        }

        $request->validate([
            'mappings' => 'required|array',
            'mappings.*' => 'nullable|string',
        ]);

        $mappings = $request->input('mappings');

        // Validate the mappings
        $validationResult = $this->importService->validateMappings($mappings, $location);

        if (!$validationResult['valid']) {
            return response()->json([
                'valid' => false,
                'errors' => $validationResult['errors'],
            ], 422);
        }

        // Save the mappings to the session
        $session->markAsMapped($mappings);

        return response()->json([
            'valid' => true,
            'message' => 'Column mappings saved successfully.',
            'session' => $session->fresh(),
        ]);
    }

    /**
     * Get suggested column mappings based on file headers.
     */
    public function getSuggestedMappings(Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Session must be parsed
        if ($session->status === ItemImportSession::STATUS_UPLOADED) {
            return response()->json([
                'message' => 'File must be parsed before getting mapping suggestions.',
            ], 422);
        }

        // Get headers from parsed data
        $parsedData = $session->parsed_data ?? [];
        $headers = !empty($parsedData) ? array_keys($parsedData[0]) : [];

        $suggestions = $this->importService->getSuggestedMappings($headers, $location);

        return response()->json([
            'headers' => $headers,
            'suggestions' => $suggestions,
            'importable_fields' => $this->importService->getImportableFields($location),
        ]);
    }

    /**
     * Validate all data rows.
     */
    public function validateData(Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Verify session is in correct state
        if (!in_array($session->status, [ItemImportSession::STATUS_MAPPED, ItemImportSession::STATUS_VALIDATED])) {
            return response()->json([
                'message' => 'Session must have column mappings before validation.',
            ], 422);
        }

        // Get parsed data and mappings from session
        $parsedData = $session->parsed_data ?? [];
        $mappings = $session->column_mappings ?? [];

        if (empty($parsedData)) {
            return response()->json([
                'message' => 'No data to validate.',
            ], 422);
        }

        if (empty($mappings)) {
            return response()->json([
                'message' => 'Column mappings are required before validation.',
            ], 422);
        }

        // Validate all rows
        $validationResult = $this->importService->validateData($parsedData, $mappings, $location);

        // Update session with validation results
        $session->markAsValidated(
            $validationResult,
            $validationResult['summary']['valid'],
            $validationResult['summary']['invalid']
        );

        return response()->json([
            'summary' => $validationResult['summary'],
            'valid_rows' => count($validationResult['valid_rows']),
            'invalid_rows' => $validationResult['invalid_rows'],
            'session' => $session->fresh(),
        ]);
    }

    /**
     * Preview import with create/update detection.
     */
    public function previewImport(Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Verify session is validated
        if ($session->status !== ItemImportSession::STATUS_VALIDATED) {
            return response()->json([
                'message' => 'Data must be validated before previewing import.',
            ], 422);
        }

        // Get valid rows from validation results
        $validationResults = $session->validation_results ?? [];
        $validRows = $validationResults['valid_rows'] ?? [];

        if (empty($validRows)) {
            return response()->json([
                'message' => 'No valid rows to preview.',
            ], 422);
        }

        try {
            // Generate preview with merge detection
            $preview = $this->importService->generateImportPreview($validRows, $location);

            return response()->json([
                'summary' => $preview['summary'],
                'creates' => $preview['creates'],
                'updates' => $preview['updates'],
                'session' => $session->fresh(),
            ]);
        } catch (\Exception $e) {
            \Log::error('Import preview generation failed', [
                'location_id' => $location->id,
                'session_id' => $session->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Failed to generate import preview: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Execute the import with merge decisions.
     */
    public function executeImport(Request $request, Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Verify session is validated
        if ($session->status !== ItemImportSession::STATUS_VALIDATED) {
            return response()->json([
                'message' => 'Data must be validated before executing import.',
            ], 422);
        }

        $request->validate([
            'merge_decisions' => 'nullable|array',
            'merge_decisions.*' => 'in:update,skip,create_new',
        ]);

        // Get valid rows from validation results
        $validationResults = $session->validation_results ?? [];
        $validRows = $validationResults['valid_rows'] ?? [];

        if (empty($validRows)) {
            return response()->json([
                'message' => 'No valid rows to import.',
            ], 422);
        }

        // Get merge decisions from request (row_index => decision)
        $mergeDecisions = $request->input('merge_decisions', []);

        // Execute the import
        $results = $this->importService->executeImport(
            $validRows,
            $mergeDecisions,
            $location,
            auth()->user()
        );

        // Update session with results
        if ($results['failed'] > 0 && $results['created'] === 0 && $results['updated'] === 0) {
            // All failed
            $session->markAsFailed($results['errors']);
        } else {
            // At least some succeeded
            $session->markAsCompleted(
                $results['created'],
                $results['updated'],
                $results['failed'],
                $results['errors']
            );
        }

        // Clean up the uploaded file
        if ($session->file_path && Storage::disk('local')->exists($session->file_path)) {
            Storage::disk('local')->delete($session->file_path);
        }

        return response()->json([
            'success' => true,
            'results' => [
                'created' => $results['created'],
                'updated' => $results['updated'],
                'skipped' => $results['skipped'],
                'failed' => $results['failed'],
            ],
            'errors' => $results['errors'],
            'session' => $session->fresh(),
        ]);
    }

    /**
     * Download validation error report.
     */
    public function downloadErrors(Location $location, ItemImportSession $session): StreamedResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Get validation results from session
        $validationResults = $session->validation_results ?? [];
        $invalidRows = $validationResults['invalid_rows'] ?? [];

        if (empty($invalidRows)) {
            abort(404, 'No errors to download.');
        }

        // Build CSV content
        $csvContent = $this->importService->generateErrorReport($invalidRows, $session->column_mappings ?? []);

        return response()->streamDownload(
            function () use ($csvContent) {
                echo $csvContent;
            },
            'import-errors-' . date('Y-m-d-His') . '.csv',
            [
                'Content-Type' => 'text/csv',
            ]
        );
    }

    /**
     * Cancel/delete an import session.
     */
    public function destroy(Location $location, ItemImportSession $session): JsonResponse
    {
        Gate::authorize('manageInventory', $location);

        // Verify session belongs to this location and user
        abort_if(
            $session->location_id !== $location->id || $session->user_id !== auth()->id(),
            403,
            'Unauthorized access to import session'
        );

        // Delete the session and its file
        $session->deleteWithFile();

        return response()->json([
            'message' => 'Import session cancelled.',
        ]);
    }
}

