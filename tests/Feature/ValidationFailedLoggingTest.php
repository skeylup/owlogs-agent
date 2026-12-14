<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Skeylup\OwlogsAgent\Support\ValidationFailureLogger;
use Skeylup\OwlogsAgent\Transport\InMemoryLogBufferStore;
use Skeylup\OwlogsAgent\Transport\LogBufferStore;

beforeEach(function (): void {
    Bus::fake();
    Context::flush();

    // AddLogContext is already registered globally by the service provider.
    Route::post('/signup', function (Request $request) {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'min:8', 'confirmed'],
        ]);

        return 'ok';
    })->name('signup');
});

/**
 * Terminate the app (flushes the buffer) and return the buffered rows whose
 * message starts with the prefix.
 *
 * @return list<array<string, mixed>>
 */
function drainValidationRows(string $prefix): array
{
    app()->terminate();

    $store = app(LogBufferStore::class);

    if (! $store instanceof InMemoryLogBufferStore) {
        return [];
    }

    return array_values(array_filter(
        $store->drain(500),
        fn (array $row): bool => str_starts_with((string) ($row['message'] ?? ''), $prefix),
    ));
}

function invalidSignup(object $test): void
{
    $test->postJson('/signup', ['email' => 'nope', 'password' => 'secret123', 'password_confirmation' => 'other'])
        ->assertStatus(422);
}

it('logs validation.failed with fields, counts and masked sensitive messages', function (): void {
    invalidSignup($this);

    $rows = drainValidationRows('validation.failed');

    expect($rows)->toHaveCount(1);
    expect($rows[0]['message'])->toBe('validation.failed: POST signup');
    expect($rows[0]['level_name'])->toBe('WARNING');

    $context = json_decode((string) $rows[0]['context'], true);

    expect($context)->toMatchArray([
        'status' => 422,
        'method' => 'POST',
        'path' => 'signup',
        'route' => 'signup',
        'source' => 'http',
        'fields' => ['email', 'password'],
        'error_count' => 2,
        'error_bag' => 'default',
        'exception_class' => ValidationException::class,
    ]);
    expect($context['errors']['email'])->toBeArray()->not->toBeEmpty();
    expect($context['errors']['password'])->toBe(config('owlogs.redaction.mask', '********'));
    expect($rows[0]['route_name'] ?? null)->toBe('signup');
});

it('does not emit http.rejected for a validation failure', function (): void {
    invalidSignup($this);

    expect(drainValidationRows('http.rejected'))->toBeEmpty();
});

it('falls back to http.rejected when validation_failed is disabled', function (): void {
    config(['owlogs.auto_log.validation_failed' => false]);

    invalidSignup($this);

    app()->terminate();
    $store = app(LogBufferStore::class);
    $rows = $store->drain(500);
    $messages = array_column($rows, 'message');

    expect(array_filter($messages, fn ($m) => str_starts_with($m, 'validation.failed')))->toBeEmpty();
    expect(array_filter($messages, fn ($m) => str_starts_with($m, 'http.rejected: 422 POST signup')))->not->toBeEmpty();
});

it('sends only field names when validation_messages is disabled', function (): void {
    config(['owlogs.auto_log.validation_messages' => false]);

    invalidSignup($this);

    $rows = drainValidationRows('validation.failed');
    $context = json_decode((string) $rows[0]['context'], true);

    expect($context['fields'])->toBe(['email', 'password']);
    expect($context)->not->toHaveKey('errors');
});

it('keeps one row per invalid submit (no dedup collapse)', function (): void {
    foreach (range(1, 3) as $i) {
        invalidSignup($this);
    }

    $rows = drainValidationRows('validation.failed');

    expect($rows)->toHaveCount(3);
    foreach ($rows as $row) {
        expect($row['count'] ?? 1)->toBe(1);
    }
});

it('caps fields at 50 and messages per field at 2, truncated to 200 chars', function (): void {
    $messages = [];
    foreach (range(1, 60) as $i) {
        $messages['f'.$i] = [str_repeat('x', 300), 'second', 'third'];
    }

    $e = ValidationException::withMessages($messages);
    $context = ValidationFailureLogger::context($e, 'POST', 'x');

    expect($context['fields'])->toHaveCount(50);
    expect($context['error_count'])->toBe(180);
    expect($context['errors'])->toHaveCount(50);
    expect($context['errors']['f1'])->toHaveCount(2);
    expect(mb_strlen($context['errors']['f1'][0]))->toBe(200);
});

it('logs job.released_after_exception and job.timed_out', function (): void {
    $job = Mockery::mock(Job::class);
    $job->shouldReceive('resolveName')->andReturn('App\\Jobs\\SendInvoice');
    $job->shouldReceive('attempts')->andReturn(2);
    $job->shouldReceive('getQueue')->andReturn('default');

    Event::dispatch(new JobReleasedAfterException('redis', $job, 30));
    Event::dispatch(new JobTimedOut('redis', $job));

    $released = drainValidationRows('job.');
    $byMessage = array_column($released, null, 'message');

    expect($byMessage)->toHaveKeys(['job.released_after_exception: SendInvoice', 'job.timed_out: SendInvoice']);
    expect($byMessage['job.released_after_exception: SendInvoice']['level_name'])->toBe('WARNING');
    expect($byMessage['job.timed_out: SendInvoice']['level_name'])->toBe('ERROR');
    expect(json_decode((string) $byMessage['job.released_after_exception: SendInvoice']['context'], true))
        ->toMatchArray(['job' => 'App\\Jobs\\SendInvoice', 'attempt' => 2, 'queue' => 'default', 'connection' => 'redis', 'backoff' => 30]);
})->skip(
    ! class_exists(JobTimedOut::class) || ! class_exists(JobReleasedAfterException::class),
    'Queue events not available on this Laravel version',
);

describe('livewire', function (): void {
    it('logs validation.failed from a component without swallowing the validation', function (): void {
        Livewire\Livewire::component('validation-form', ValidationFormComponent::class);

        Livewire\Livewire::test('validation-form')
            ->set('password', 'x')
            ->call('save')
            ->assertHasErrors(['email', 'password']);

        $rows = drainValidationRows('validation.failed');

        expect($rows)->toHaveCount(1);
        expect($rows[0]['level_name'])->toBe('WARNING');

        $context = json_decode((string) $rows[0]['context'], true);

        expect($context)->toMatchArray([
            'source' => 'livewire',
            'component' => 'validation-form',
            'status' => 422,
        ]);
        expect($context['fields'])->toBe(['email', 'password']);
        expect($context['errors']['password'])->toBe(config('owlogs.redaction.mask', '********'));
    });
})->skip(! class_exists(Livewire\Livewire::class), 'Livewire not installed');

if (class_exists(Component::class)) {
    class ValidationFormComponent extends Component
    {
        public string $email = '';

        public string $password = '';

        public function save(): void
        {
            $this->validate(['email' => 'required|email', 'password' => 'required|min:8']);
        }

        public function render(): string
        {
            return '<div></div>';
        }
    }
}
