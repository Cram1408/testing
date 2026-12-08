<?php

namespace App\Support;

class ValidationRules
{
    public static function name(string $field = 'name'): array
    {
        // BUG-066 residual: allow apostrophes, hyphens, dots and
        // non-ASCII letters (e.g. "D'Souza", "Mary-Jane", Devanagari).
        return [$field => ['required', 'string', 'max:100', "regex:/^[\\p{L}][\\p{L}\\s.'-]*$/u"]];
    }

    public static function phone(string $field = 'phone', bool $required = true, bool $unique = false, ?int $ignoreId = null): array
    {
        $rules = [
            $required ? 'required' : 'nullable',
            'digits:10',
            'regex:/^[6-9]\d{9}$/',
        ];
        if ($unique) { // BUG-018
            $rules[] = $ignoreId ? "unique:users,phone,{$ignoreId}" : 'unique:users,phone';
        }
        return [$field => $rules];
    }

    public static function addressFields(bool $required = false): array
    {
        $presence = $required ? 'required' : 'nullable';

        return [
            'city'        => [$presence, 'string', 'max:100', "regex:/^[\\p{L}][\\p{L}\\s.'-]*$/u"],
            'state'       => [$presence, 'string', 'max:100', "regex:/^[\\p{L}][\\p{L}\\s.'-]*$/u"],
            // BUG-066 residual: Indian PIN codes never start with 0,
            // so 000000 (and any 0xxxxx) is rejected.
            'postal_code' => [$presence, 'digits:6', 'regex:/^[1-9]\d{5}$/'],
        ];
    }

    public static function avatar(): array
    {
        return ['avatar' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:2048']];
    }

    public static function commonMessages(string $nameField = 'name', string $phoneField = 'phone'): array
    {
        return [
            "{$nameField}.required" => 'Full name is required.',
            "{$nameField}.regex"    => 'Full name may only contain letters, spaces, apostrophes, hyphens and dots.',
            "{$phoneField}.required" => 'Mobile number is required.',
            "{$phoneField}.digits"   => 'Phone number must contain exactly 10 digits.',
            "{$phoneField}.regex"    => 'Phone number must be a valid 10-digit number without alphabets or special characters.',
            // Generic on purpose: do not confirm the number is registered.
            "{$phoneField}.unique"   => 'These details cannot be used. If you already have an account, please sign in or reset your password.',
            'city.required'          => 'City is required.',
            'city.regex'             => 'City may only contain letters, spaces, apostrophes, hyphens and dots.',
            'state.required'         => 'State is required.',
            'state.regex'            => 'State may only contain letters, spaces, apostrophes, hyphens and dots.',
            'postal_code.required'   => 'PIN code is required.',
            'postal_code.digits'     => 'PIN code must contain exactly 6 digits.',
            'postal_code.regex'      => 'PIN code must be a valid 6-digit Indian PIN code.',
            'avatar.image'           => 'The profile picture must be an image file.',
            'avatar.mimes'           => 'The profile picture must be a JPG, PNG, or WEBP image.',
            'avatar.max'             => 'The profile picture size must not exceed 2MB.',
        ];
    }
}

