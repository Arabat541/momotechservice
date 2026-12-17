<?php

namespace Tests\Feature;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ExceptionContextTest extends TestCase
{
    public function test_logged_errors_include_the_http_method_and_url_without_the_query_string(): void
    {
        Event::fake([MessageLogged::class]);
        Route::post('/_test/erreur', fn () => throw new RuntimeException('panne'));

        $this->post('/_test/erreur?q=0700000000')->assertStatus(500);

        Event::assertDispatched(
            MessageLogged::class,
            fn (MessageLogged $event) => $event->message === 'panne'
                && ($event->context['method'] ?? null) === 'POST'
                && ($event->context['url'] ?? null) === url('/_test/erreur')
        );
    }
}
