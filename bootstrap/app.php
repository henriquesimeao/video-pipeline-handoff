<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Livewire\Exceptions\PayloadTooLargeException;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Livewire refuses requests over `livewire.payload.max_size` before any validation runs (e.g. a huge pasted
        // script). Answer 413 with a short message, which Livewire shows in its error modal, instead of a 500.
        $exceptions->render(function (PayloadTooLargeException $exception, Request $request): Response {
            $message = 'A requisição ficou grande demais. Para roteiros grandes, use o envio de arquivo.';

            return $request->expectsJson()
                ? new JsonResponse(['message' => $message], Response::HTTP_REQUEST_ENTITY_TOO_LARGE)
                : new Response($message, Response::HTTP_REQUEST_ENTITY_TOO_LARGE, ['Content-Type' => 'text/plain; charset=UTF-8']);
        });
    })->create();
