/**
 * TypeScript types for the bulk item import feature.
 */

export interface ImportSession {
    id: number;
    location_id: number;
    user_id: number;
    file_path: string | null;
    file_name: string;
    file_size: number;
    status: ImportSessionStatus;
    parsed_data: Record<string, string>[] | null;
    column_mappings: Record<string, string> | null;
    validation_results: ValidationResults | null;
    items_created: number | null;
    items_updated: number | null;
    items_failed: number | null;
    error_details: ImportError[] | null;
    total_rows: number | null;
    created_at: string;
    updated_at: string;
}

export type ImportSessionStatus = 
    | 'uploaded'
    | 'parsed'
    | 'mapped'
    | 'validated'
    | 'completed'
    | 'failed';

export interface ImportableField {
    name: string;
    label: string;
    required: boolean;
    type: 'string' | 'integer' | 'decimal' | 'boolean';
    description?: string;
}

export interface ParsedFileResult {
    session: ImportSession;
    headers: string[];
    sample_rows: Record<string, string>[];
    total_rows: number;
}

export interface SuggestedMapping {
    header: string;
    suggested_field: string | null;
    confidence: number;
    sample_values: string[];
}

export interface ValidationResults {
    valid_count: number;
    invalid_count: number;
    valid_rows: ValidRow[];
    invalid_rows: InvalidRow[];
}

export interface ValidRow {
    row_index: number;
    original: Record<string, string>;
    mapped: Record<string, string>;
}

export interface InvalidRow {
    row_index: number;
    original: Record<string, string>;
    errors: RowError[];  // Now always structured {field, message} objects
}

export interface RowError {
    field: string;
    message: string;
    value?: string;
}

export interface ImportPreview {
    summary: ImportPreviewSummary;
    creates: CreatePreviewItem[];
    updates: UpdatePreviewItem[];
}

export interface ImportPreviewSummary {
    total: number;
    creates: number;
    updates: number;
}

export interface CreatePreviewItem {
    row_index: number;
    mapped: Record<string, string>;
    original?: Record<string, string>;
}

export interface UpdatePreviewItem {
    row_index: number;
    mapped: Record<string, string>;
    original?: Record<string, string>;
    existing_item: ExistingItemInfo;
    match_type: 'sku' | 'name_exact' | 'name_fuzzy';
    match_confidence: number;
    changes: FieldChange[];
}

export interface ExistingItemInfo {
    id: number;
    name: string;
    sku: string | null;
}

export interface FieldChange {
    field: string;
    old_value: string | number | boolean | null;
    new_value: string | number | boolean | null;
}

export interface ImportError {
    row_index: number;
    error: string;
}

export interface ImportResults {
    created: number;
    updated: number;
    skipped: number;
    failed: number;
}

export interface ExecuteImportResponse {
    success: boolean;
    results: ImportResults;
    errors: ImportError[];
    session: ImportSession;
}

export type MergeDecision = 'update' | 'skip' | 'create_new';

export type ImportStep = 'upload' | 'map' | 'validate' | 'preview' | 'complete';

export interface ImportWizardState {
    currentStep: ImportStep;
    session: ImportSession | null;
    headers: string[];
    sampleRows: Record<string, string>[];
    mappings: Record<string, string>;
    validationResults: ValidationResults | null;
    preview: ImportPreview | null;
    mergeDecisions: Record<number, MergeDecision>;
    results: ImportResults | null;
}

