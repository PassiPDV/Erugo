<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSharesSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Admin middleware handles auth
    }

    public function rules(): array
    {
        return [
            'max_share_size' => 'sometimes|integer|min:1',
            'max_share_size_unit' => 'sometimes|in:MB,GB,TB',
            'default_expiry_time' => 'sometimes|integer|min:1',
            'max_expiry_time' => 'sometimes|integer|min:1',
            'expiry_warning_days' => 'sometimes|integer|min:0',
            'deletion_warning_days' => 'sometimes|integer|min:0',
            'clean_files_after_days' => 'sometimes|integer|min:1',
            'allow_reverse_shares' => 'sometimes|boolean',
            'share_url_mode' => 'sometimes|in:haiku,pattern',
            'share_url_pattern' => 'nullable|string|max:255',
            'default_upload_mode' => 'sometimes|in:chunked,direct',
            'allow_direct_uploads' => 'sometimes|boolean',
            'allow_chunked_uploads' => 'sometimes|boolean',
            'share_password_min_length' => 'sometimes|integer|min:4|max:128',
            'share_password_require_uppercase' => 'sometimes|boolean',
            'share_password_require_lowercase' => 'sometimes|boolean',
            'share_password_require_number' => 'sometimes|boolean',
            'share_password_require_symbol' => 'sometimes|boolean',
            'share_password_max_attempts' => 'sometimes|integer|min:1|max:1000',
            'share_password_lockout_minutes' => 'sometimes|integer|min:1|max:1440',
            'share_password_max_attempts_total' => 'sometimes|integer|min:0|max:100000',
            'share_password_total_window_minutes' => 'sometimes|integer|min:1|max:1440',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            // Cross-field validation: max_expiry >= default_expiry
            $default = $this->input('default_expiry_time');
            $max = $this->input('max_expiry_time');
            
            if ($default !== null && $max !== null && $max < $default) {
                $validator->errors()->add(
                    'max_expiry_time',
                    'Max expiry time must be greater than or equal to default expiry time.'
                );
            }
        });
    }
}
