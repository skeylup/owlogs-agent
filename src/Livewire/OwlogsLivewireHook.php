<?php

declare(strict_types=1);

namespace Skeylup\OwlogsAgent\Livewire;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;
use Illuminate\Validation\ValidationException;
use Livewire\ComponentHook;
use Skeylup\OwlogsAgent\Compat\ContextShim;
use Skeylup\OwlogsAgent\Support\Redactor;
use Skeylup\OwlogsAgent\Support\ValidationFailureLogger;

/**
 * Captures Livewire component activity into the Owlogs Context so the
 * `/livewire-{hash}/update` endpoint can be logged as a feature-level URI
 * (e.g. `POST /livewire — pages.users.index::delete`) rather than an
 * opaque hash, and so the detail view can show which components/methods
 * actually ran during the request.
 *
 * Wired in only when `livewire/livewire` is installed — gated by
 * `class_exists()` in OwlogsAgentServiceProvider, so projects without
 * Livewire (classic Laravel, Inertia, etc.) pay zero cost.
 */
class OwlogsLivewireHook extends ComponentHook
{
    /** Cap stored call records so a runaway loop can't bloat the log row. */
    private const MAX_CALLS_STORED = 10;

    /** Per-param string cap inside `livewire_calls` to keep the row small. */
    private const MAX_PARAM_LENGTH = 256;

    /**
     * Fires at the start of every subsequent component request (the
     * `/livewire/update` endpoint). Initial-render `mount` deliberately is
     * NOT hooked: we don't want to overwrite the host page's URI just
     * because it embeds a Livewire component.
     *
     * @param  array<string, mixed>  $memo
     */
    public function hydrate($memo): void
    {
        if (ContextShim::hasHidden('livewire_label')) {
            return;
        }

        $name = $this->resolveName($memo);
        $this->applyLabel($name);
    }

    /**
     * Fires for each method invoked on the component during the request.
     * The most specific call wins for the label — if a batch executes
     * `save` then `close`, we keep the *last* method (matches how Livewire
     * resolves the user-visible action).
     *
     * @param  array<int, mixed>  $params
     */
    public function call($method, $params, $returnEarly, $metadata, $componentContext): void
    {
        $name = $this->resolveName();
        $label = $name.'::'.$method;
        $this->applyLabel($label);

        $existing = ContextShim::getHidden('livewire_calls');
        $existingCount = is_array($existing) ? count($existing) : 0;

        if ($existingCount < self::MAX_CALLS_STORED) {
            ContextShim::pushHidden('livewire_calls', [
                'component' => $name,
                'method' => (string) $method,
                'params' => $this->sanitizeParams(is_array($params) ? $params : []),
            ]);
        }

        // Optional standalone auto-log so the call appears as a discrete line
        // in the trace timeline, not just embedded in extra.livewire.calls.
        // Toggled via owlogs.auto_log.livewire_call (off by default).
        if (config('owlogs.auto_log.livewire_call', false)) {
            Log::channel('owlogs')?->debug('livewire.call: '.$label, [
                'component' => $name,
                'method' => (string) $method,
            ]);
        }
    }

    /**
     * Fires when a component method or form object throws. Livewire's own
     * SupportValidation hook swallows ValidationException, so it never reaches
     * the HTTP middleware: log it here. Purely observational — we neither call
     * `$stopPropagation` nor throw, so Livewire's behaviour is unchanged.
     *
     * @param  mixed  $stopPropagation
     */
    public function exception($e, $stopPropagation = null): void
    {
        if (! $e instanceof ValidationException || ! config('owlogs.auto_log.validation_failed', true)) {
            return;
        }

        try {
            $manager = app('livewire');
            $path = '/'.ltrim(
                method_exists($manager, 'originalPath') ? (string) $manager->originalPath() : Request::path(),
                '/',
            );

            ValidationFailureLogger::log($e, Request::method(), $path, [
                'source' => 'livewire',
                'component' => $this->resolveName(),
                'route' => Request::route()?->getName(),
            ]);
        } catch (\Throwable) {
            // Observability must never break the component.
        }
    }

    /**
     * Write the label + rewrite the URI right away so any log emitted later
     * in the same request — model events, DB warnings, etc — captures the
     * feature-level URI rather than the opaque `/livewire-{hash}/update` one
     * the middleware seeded before Livewire took over.
     */
    private function applyLabel(string $label): void
    {
        ContextShim::addHidden('livewire_label', $label);
        ContextShim::addHidden('route_action', $label);

        $method = Request::method();
        ContextShim::addHidden('uri', $method.' /livewire — '.$label);
    }

    /**
     * @param  array<string, mixed>|null  $memo
     */
    private function resolveName(?array $memo = null): string
    {
        if (is_array($memo) && isset($memo['name']) && is_string($memo['name'])) {
            return $memo['name'];
        }

        if ($this->component !== null && method_exists($this->component, 'getName')) {
            return (string) $this->component->getName();
        }

        return 'unknown';
    }

    /**
     * Mask sensitive keys via the shared config-driven Redactor
     * (config('owlogs.redaction')), then truncate oversized strings.
     *
     * @param  array<mixed>  $params
     * @return array<mixed>
     */
    private function sanitizeParams(array $params): array
    {
        $params = app(Redactor::class)->redact($params);

        array_walk_recursive($params, function (&$value): void {
            if (is_string($value) && mb_strlen($value) > self::MAX_PARAM_LENGTH) {
                $value = mb_substr($value, 0, self::MAX_PARAM_LENGTH).'…';
            }
        });

        return $params;
    }
}
