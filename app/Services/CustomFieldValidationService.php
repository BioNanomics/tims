<?php

namespace App\Services;

use App\Models\Category;
use App\Support\FractionParser;
use Illuminate\Support\Facades\Log;

class CustomFieldValidationService
{
    /**
     * Validate custom field values against category field definitions.
     *
     * @param  array<int, int|string>  $categoryIds
     * @return array<string, string> Validation errors keyed like custom_field_values.{name}
     */
    public function validate(array $categoryIds, array $customFieldValues): array
    {
        $errors = [];
        $debug = config('items.debug_custom_field_validation', false);

        if (empty($categoryIds)) {
            return $errors;
        }

        $categories = Category::whereIn('id', $categoryIds)->get();
        $allFields = [];

        foreach ($categories as $category) {
            if (is_array($category->custom_fields)) {
                foreach ($category->custom_fields as $field) {
                    $fieldName = $field['name'];
                    if (! isset($allFields[$fieldName])) {
                        $allFields[$fieldName] = $field;
                    } elseif (! empty($field['required'])) {
                        $allFields[$fieldName]['required'] = true;
                    }
                }
            }
        }

        foreach ($allFields as $fieldName => $field) {
            $value = $customFieldValues[$fieldName] ?? null;
            $type = $field['type'] ?? 'text';
            $isRequired = ! empty($field['required']);
            $options = $field['options'] ?? [];

            if ($debug) {
                Log::debug('Custom field validation START', [
                    'field_name' => $fieldName,
                    'raw_value' => $value,
                    'value_type' => gettype($value),
                    'is_required' => $isRequired,
                    'field_type' => $type,
                    'options_count' => count($options),
                ]);
            }

            if (is_string($value)) {
                $value = trim($value);
                $value = $this->normalizeQuotes($value);
                if ($debug) {
                    Log::debug('Custom field validation TRIMMED & NORMALIZED', [
                        'field_name' => $fieldName,
                        'normalized_value' => $value,
                    ]);
                }
            }

            if (in_array($type, ['select', 'multiselect'], true) && ! empty($options)) {
                $options = array_map($this->normalizeQuotes(...), $options);
                if ($debug) {
                    Log::debug('Custom field validation OPTIONS NORMALIZED', [
                        'field_name' => $fieldName,
                        'normalized_options' => $options,
                    ]);
                }
            }

            if ($isRequired) {
                $isEmpty = $value === null || $value === '' || (is_array($value) && empty($value));
                if ($debug) {
                    Log::debug('Custom field validation REQUIRED CHECK', [
                        'field_name' => $fieldName,
                        'is_empty' => $isEmpty,
                    ]);
                }
                if ($isEmpty) {
                    $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field is required.";

                    continue;
                }
            }

            if ($value === null || $value === '') {
                if ($debug) {
                    Log::debug('Custom field validation SKIPPED (empty optional)', [
                        'field_name' => $fieldName,
                    ]);
                }

                continue;
            }

            if (is_array($value) && empty($value)) {
                if ($debug) {
                    Log::debug('Custom field validation SKIPPED (empty array)', [
                        'field_name' => $fieldName,
                    ]);
                }

                continue;
            }

            if ($debug) {
                Log::debug('Custom field validation PROCEEDING to type validation', [
                    'field_name' => $fieldName,
                    'value' => $value,
                    'type' => $type,
                ]);
            }

            switch ($type) {
                case 'number':
                    if (! FractionParser::isValid($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be a number (decimals like '1.25' or fractions like '3/4' or '1-1/4').";
                    }
                    break;

                case 'date':
                    if (! $this->isValidDate($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be a valid date.";
                    }
                    break;

                case 'boolean':
                    $boolValues = ['true', 'false', '1', '0', 'yes', 'no', 'y', 'n'];
                    if (! is_bool($value) && ! is_int($value) && ! in_array(strtolower(trim((string) $value)), $boolValues, true)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be true or false.";
                    }
                    break;

                case 'select':
                    if ($debug) {
                        Log::debug('Custom field validation SELECT', [
                            'field_name' => $fieldName,
                            'value' => $value,
                            'options' => $options,
                            'in_array_result' => in_array($value, $options, true),
                        ]);
                    }
                    if (! empty($options) && ! in_array($value, $options, true)) {
                        if ($debug) {
                            Log::debug('Custom field validation SELECT FAILED', [
                                'field_name' => $fieldName,
                                'value' => $value,
                                'options' => $options,
                            ]);
                        }
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be one of: ".implode(', ', $options).'.';
                    }
                    break;

                case 'multiselect':
                    if (! is_array($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be an array.";
                    } elseif (! empty($options)) {
                        $invalidValues = array_diff($value, $options);
                        if (! empty($invalidValues)) {
                            $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field contains invalid options: ".implode(', ', $invalidValues).'.';
                        }
                    }
                    break;

                case 'text':
                default:
                    if (! is_string($value) && ! is_numeric($value)) {
                        $errors["custom_field_values.{$fieldName}"] = "The {$fieldName} field must be text.";
                    }
                    break;
            }
        }

        return $errors;
    }

    /**
     * Normalize custom field values based on their types.
     *
     * @param  array<int, int|string>  $categoryIds
     */
    public function normalize(array $categoryIds, array $customFieldValues): array
    {
        if (empty($categoryIds) || empty($customFieldValues)) {
            return $customFieldValues;
        }

        $categories = Category::whereIn('id', $categoryIds)->get();
        $fieldTypes = [];

        foreach ($categories as $category) {
            if (is_array($category->custom_fields)) {
                foreach ($category->custom_fields as $field) {
                    $fieldTypes[$field['name']] = $field['type'] ?? 'text';
                }
            }
        }

        $normalized = [];
        foreach ($customFieldValues as $fieldName => $value) {
            $type = $fieldTypes[$fieldName] ?? 'text';

            if ($type === 'boolean' && $value !== null && $value !== '') {
                $normalized[$fieldName] = $this->parseBooleanValue($value);
            } elseif ($type === 'number' && $value !== null && $value !== '') {
                $parsedValue = FractionParser::parse($value);
                $normalized[$fieldName] = $parsedValue !== null ? $parsedValue : $value;
            } else {
                $normalized[$fieldName] = $value;
            }
        }

        return $normalized;
    }

    public function normalizeQuotes(string $value): string
    {
        $value = str_replace([chr(0xE2).chr(0x80).chr(0x9C), chr(0xE2).chr(0x80).chr(0x9D)], '"', $value);
        $value = str_replace([chr(0xE2).chr(0x80).chr(0x98), chr(0xE2).chr(0x80).chr(0x99)], "'", $value);

        return $value;
    }

    private function isValidDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $timestamp = strtotime($value);

        return $timestamp !== false;
    }

    /**
     * Convert a boolean-like value to actual boolean (matches ItemImportService).
     */
    public function parseBooleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $falseValues = ['false', '0', 'no', 'n', ''];

        return ! in_array(strtolower(trim((string) $value)), $falseValues, true);
    }
}
