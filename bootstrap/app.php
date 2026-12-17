<?php

use App\Support\ProblemLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            \App\Http\Middleware\LogoutInactiveUser::class,
            \App\Http\Middleware\RestrictSalesExecutive::class,
            \App\Http\Middleware\RequireCheckIn::class, // owner's rule: check in before using the app (not Sundays, not the Customer)
            \App\Http\Middleware\UploadRedirectAsJson::class,
            \App\Http\Middleware\AssembleChunkedUploads::class, // files sent before in 5 MB pieces (upload-progress.js)
            \App\Http\Middleware\SecurityHeaders::class,
        ]);
        // Cloudflare proxy (orange cloud) and the server's own nginx in front: the visitor's real IP comes from
        // X-Forwarded-For only when the request itself came from them (login limits, Turnstile, Problem log)
        $middleware->trustProxies(at: [
            '127.0.0.1', '::1',
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
            '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ], headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->validateCsrfTokens(except: ['webhooks/*']); // Meta posts here, checked by signature
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
            'permission' => \App\Http\Middleware\EnsurePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->reportable(fn (Throwable $e) => ProblemLog::exception($e)); // Settings > Problem log (+ the normal log file)

        // A form sent from an old tab or tapped twice (already done, or changed meanwhile), or a page left open
        // until the session ran out: the browser goes straight back to the page, which shows a popup, instead of
        // a bare 403 / 419 / 422 page. The status stays the same (nothing was done); opening a page (GET) keeps
        // its real 403 page, and script calls that want JSON (chat) get their status as before.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            $code = $e->getStatusCode();
            $upload = $request->hasHeader('X-Upload-Progress');
            if ($request->isMethodSafe() || ! in_array($code, [403, 419, 422], true)
                || ($request->expectsJson() && ! $upload) || ($code !== 419 && ! $request->user())) {
                return null;
            }

            $message = $code === 419
                ? 'This page was open for too long. Please try again.'
                : 'This could not be done: it was already done, or it changed meanwhile. The page now shows the latest state.';
            ProblemLog::refused($request, $code, $e->getMessage());
            $request->session()->flash('popup', $message);
            $back = url()->previous(route('dashboard'));
            if ($upload) { // upload-progress.js opens the page and stops the other files
                return response()->json(['redirect' => $back, 'errors' => true], $code);
            }

            return response('<!DOCTYPE html><meta charset="utf-8"><meta http-equiv="refresh" content="0;url='.e($back).'">'
                .'<title>Back</title><p style="font-family:sans-serif">'.e($message).' <a href="'.e($back).'">Back</a></p>', $code);
        });
    })->create();
