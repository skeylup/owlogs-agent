<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Builds and emits the `validation.failed: <METHOD> <path>` line, shared by
 * the HTTP middleware and the Livewire hook so both produce the same shape.
 *
 * Only field names, a few redacted/truncated messages and counters are sent —
 * never the submitted values (those go through `request_input`, redacted).
 */
final class ValidationFailureLogger
{
    /** Max field names listed in `fields` / `errors`. */
    public const MAX_FIELDS = 50;

    /** Max messages kept per field. */
    public const MAX_MESSAGES_PER_FIELD = 2;

    /** Max characters kept per message. */
    public const MAX_MESSAGE_LENGTH = 200;

    /**
     * @param  array<string, mixed>  $extra  Extra context keys (source, route, component…)
     */
    public static function log(ValidationException $e, string $method, string $path, array $extra = []): void
    {
        Log::channel('owlogs')?->warning(
            'validation.failed: '.$method.' '.$path,
            self::context($e, $method, $path, $extra),
        );
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function context(ValidationException $e, string $method, string $path, array $extra = []): array
    {
        $errors = $e->errors();

        $context = array_merge([
            'status' => (int) $e->status,
            'method' => $method,
            'path' => $path,
            'source' => 'http',
            'fields' => array_map('strval', array_slice(array_keys($errors), 0, self::MAX_FIELDS)),
            // Total number of error messages across all fields.
            'error_count' => array_sum(array_map('count', $errors)),
            'error_bag' => $e->errorBag,
            'exception_class' => get_class($e),
        ], $extra);

        if (config('owlogs.auto_log.validation_messages', true)) {
            $context['errors'] = self::messages($errors);
        }

        return $context;
    }

    /**
     * @param  array<array-key, mixed>  $errors
     * @return array<string, mixed>
     */
    private static function messages(array $errors): array
    {
        $kept = [];

        foreach (array_slice($errors, 0, self::MAX_FIELDS, true) as $field => $messages) {
            $kept[(string) $field] = array_slice(array_map('strval', array_values((array) $messages)), 0, self::MAX_MESSAGES_PER_FIELD);
        }

        // Redact first (masks the messages of sensitive keys, scrubs value
        // regexes), truncate afterwards so a cut can't split a secret.
        $kept = app(Redactor::class)->redact($kept);

        foreach ($kept as $field => $messages) {
            if (is_array($messages)) {
                $kept[$field] = array_map(
                    fn ($m) => is_string($m) && mb_strlen($m) > self::MAX_MESSAGE_LENGTH ? mb_substr($m, 0, self::MAX_MESSAGE_LENGTH) : $m,
                    $messages,
                );
            }
        }

        return $kept;
    }
}
