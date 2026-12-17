<?php

use Illuminate\Http\Client\Events\ConnectionFailed as IlluminateConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending as IlluminateRequestSending;
use Illuminate\Http\Client\Events\ResponseReceived as IlluminateResponseReceived;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use KolayBi\RequestTracer\Contracts\NullContextProvider;
use KolayBi\RequestTracer\Contracts\TraceContextProvider;
use KolayBi\RequestTracer\Events\Soap\ConnectionFailedEvent as SoapConnectionFailedEvent;
use KolayBi\RequestTracer\Events\Soap\ResponseReceivedEvent as SoapResponseReceivedEvent;
use KolayBi\RequestTracer\RequestTracerServiceProvider;

function bootWithOutgoingDisabled(): void
{
    Factory::flushMacros();
    PendingRequest::flushMacros();
    Event::forget(IlluminateRequestSending::class);
    Event::forget(IlluminateResponseReceived::class);
    Event::forget(IlluminateConnectionFailed::class);
    Event::forget(SoapResponseReceivedEvent::class);
    Event::forget(SoapConnectionFailedEvent::class);

    config(['kolaybi.request-tracer.outgoing.enabled' => false]);

    new RequestTracerServiceProvider(app())->boot();
}

it('registers TraceContextProvider as singleton', function () {
    $provider1 = app(TraceContextProvider::class);
    $provider2 = app(TraceContextProvider::class);

    expect($provider1)->toBe($provider2);
});

it('uses NullContextProvider when no context_provider is configured', function () {
    config(['kolaybi.request-tracer.context_provider' => null]);

    // Force a fresh resolution
    app()->forgetInstance(TraceContextProvider::class);

    expect(app(TraceContextProvider::class))->toBeInstanceOf(NullContextProvider::class);
});

it('merges package config', function () {
    expect(config('kolaybi.request-tracer.queue_connection'))->toBeString()
        ->and(config('kolaybi.request-tracer.outgoing.enabled'))->toBeBool()
        ->and(config('kolaybi.request-tracer.incoming.enabled'))->toBeBool();
});

it('does not register event listeners when outgoing.enabled is false', function () {
    bootWithOutgoingDisabled();

    expect(Event::hasListeners(IlluminateRequestSending::class))->toBeFalse()
        ->and(Event::hasListeners(IlluminateResponseReceived::class))->toBeFalse()
        ->and(Event::hasListeners(IlluminateConnectionFailed::class))->toBeFalse()
        ->and(Event::hasListeners(SoapResponseReceivedEvent::class))->toBeFalse()
        ->and(Event::hasListeners(SoapConnectionFailedEvent::class))->toBeFalse();
});

it('keeps the Http tracing methods callable without tracing when outgoing.enabled is false', function () {
    bootWithOutgoingDisabled();
    Queue::fake();
    Http::fake(['*' => Http::response('ok')]);

    expect(Http::traceOf('payment')->get('https://example.com/api')->ok())->toBeTrue()
        ->and(Http::channel('payment')->get('https://example.com/api')->ok())->toBeTrue()
        ->and(Http::withTraceExtra(['order_id' => 123])->get('https://example.com/api')->ok())->toBeTrue();

    Queue::assertNothingPushed();
});

it('registers the tracing macros on both the Http factory and pending requests', function () {
    bootWithOutgoingDisabled();

    foreach (['traceOf', 'channel', 'withTraceExtra'] as $macro) {
        expect(Factory::hasMacro($macro))->toBeTrue()
            ->and(PendingRequest::hasMacro($macro))->toBeTrue();
    }
});

it('resolves custom context_provider class from config', function () {
    $customProvider = new class () implements TraceContextProvider {
        public function tenantId(): int|string|null
        {
            return 'custom-tenant';
        }

        public function userId(): int|string|null
        {
            return 'custom-user';
        }

        public function clientIp(): ?string
        {
            return '1.2.3.4';
        }

        public function serverIdentifier(): ?string
        {
            return 'custom-server';
        }
    };

    $customClass = $customProvider::class;

    config(['kolaybi.request-tracer.context_provider' => $customClass]);
    app()->forgetInstance(TraceContextProvider::class);

    $resolved = app(TraceContextProvider::class);

    expect($resolved)->toBeInstanceOf($customClass)
        ->and($resolved->tenantId())->toBe('custom-tenant')
        ->and($resolved->userId())->toBe('custom-user');
});
