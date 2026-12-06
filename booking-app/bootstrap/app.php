<?php

use App\Exceptions\BookingConflict;
use App\Exceptions\InvalidTransition;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Miles\PlatformClient\Http\Middleware\SecurityHeaders;
use Miles\PlatformClient\PlatformConfig;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Booking shares the workspace's origin: same browser policy.
        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Signed out: sign in through the platform, on this workspace.
        $middleware->redirectGuestsTo(fn () => route('platform.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is(app(PlatformConfig::class)->path().'/platform/*')
                || $request->expectsJson(),
        );

        // A booking that breaks a rule or meets another reservation: back to
        // the form with the reasons and any free alternatives.
        $exceptions->render(function (BookingConflict $e, Request $request) {
            $payload = [
                'messages' => $e->messages(),
                'alternatives' => $e->alternatives,
                'occurrences' => $e->occurrences,
            ];

            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $e->getMessage(), 'conflict' => $payload], 409);
            }

            return back()->withInput()
                ->withErrors(['booking' => $e->getMessage()])
                ->with('conflict', $payload);
        });

        $exceptions->render(function (InvalidTransition $e, Request $request) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['booking' => $e->getMessage()]);
        });
    })->create();
