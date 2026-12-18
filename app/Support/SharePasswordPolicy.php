<?php

namespace App\Support;

use App\Models\Setting;
use Closure;

/**
 * The rules a share password has to meet. Admins set them under
 * System settings > Shares; the uploader shows them live and the server
 * enforces them for every new share (web uploads, reverse-share uploads
 * and the app API).
 */
final class SharePasswordPolicy
{
    public const MIN_LENGTH_FLOOR = 4;
    public const MIN_LENGTH_CEILING = 128;
    public const DEFAULT_MIN_LENGTH = 10;

    private const KEYS = [
        'share_password_min_length',
        'share_password_require_uppercase',
        'share_password_require_lowercase',
        'share_password_require_number',
        'share_password_require_symbol',
    ];

    public function __construct(
        public readonly int $minLength,
        public readonly bool $requireUppercase,
        public readonly bool $requireLowercase,
        public readonly bool $requireNumber,
        public readonly bool $requireSymbol,
    ) {
    }

    public static function current(): self
    {
        $values = Setting::whereIn('key', self::KEYS)->pluck('value', 'key');

        // A missing setting (an older database before the migration ran)
        // falls back to the shipped defaults rather than to "no rules".
        $minLength = filter_var(
            $values['share_password_min_length'] ?? null,
            FILTER_VALIDATE_INT
        );
        if ($minLength === false) {
            $minLength = self::DEFAULT_MIN_LENGTH;
        }

        return new self(
            minLength: max(self::MIN_LENGTH_FLOOR, min(self::MIN_LENGTH_CEILING, $minLength)),
            requireUppercase: self::flag($values['share_password_require_uppercase'] ?? null, true),
            requireLowercase: self::flag($values['share_password_require_lowercase'] ?? null, true),
            requireNumber: self::flag($values['share_password_require_number'] ?? null, true),
            requireSymbol: self::flag($values['share_password_require_symbol'] ?? null, false),
        );
    }

    /**
     * The rules a password breaks, as short codes the frontend can translate:
     * min_length, uppercase, lowercase, number, symbol.
     *
     * @return list<string>
     */
    public function failures(string $password): array
    {
        $failures = [];

        if (mb_strlen($password) < $this->minLength) {
            $failures[] = 'min_length';
        }
        if ($this->requireUppercase && !preg_match('/\p{Lu}/u', $password)) {
            $failures[] = 'uppercase';
        }
        if ($this->requireLowercase && !preg_match('/\p{Ll}/u', $password)) {
            $failures[] = 'lowercase';
        }
        if ($this->requireNumber && !preg_match('/\p{N}/u', $password)) {
            $failures[] = 'number';
        }
        if ($this->requireSymbol && !preg_match('/[^\p{L}\p{N}\s]/u', $password)) {
            $failures[] = 'symbol';
        }

        return $failures;
    }

    public function passes(string $password): bool
    {
        return $this->failures($password) === [];
    }

    /**
     * A validation rule for Laravel's validator.
     */
    public function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (!is_string($value)) {
                return;
            }

            $failures = $this->failures($value);
            if ($failures !== []) {
                $fail($this->describe($failures));
            }
        };
    }

    /**
     * The rules as a plain list, for API clients that want to show them.
     */
    public function toArray(): array
    {
        return [
            'min_length' => $this->minLength,
            'require_uppercase' => $this->requireUppercase,
            'require_lowercase' => $this->requireLowercase,
            'require_number' => $this->requireNumber,
            'require_symbol' => $this->requireSymbol,
        ];
    }

    /**
     * @param list<string> $failures
     */
    public function describe(array $failures): string
    {
        $parts = [];
        foreach ($failures as $failure) {
            $parts[] = match ($failure) {
                'min_length' => "at least {$this->minLength} characters",
                'uppercase' => 'an uppercase letter',
                'lowercase' => 'a lowercase letter',
                'number' => 'a number',
                'symbol' => 'a special character',
                default => $failure,
            };
        }

        return 'The share password needs ' . implode(', ', $parts) . '.';
    }

    private static function flag(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
