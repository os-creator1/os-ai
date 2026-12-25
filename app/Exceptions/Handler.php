<?php

    namespace App\Exceptions;

    use Exception;
    use Illuminate\Auth\Access\AuthorizationException;
    use Illuminate\Auth\AuthenticationException;
    use Illuminate\Database\Eloquent\ModelNotFoundException;
    use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
    use Illuminate\Http\Exceptions\HttpResponseException;
    use Illuminate\Http\Request;
    use Illuminate\Session\TokenMismatchException;
    use Illuminate\Validation\ValidationException;
    use Illuminate\View\ViewException;
    use Symfony\Component\HttpFoundation\Response;
    use Symfony\Component\HttpKernel\Exception\HttpException;
    use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
    use Throwable;

    class Handler extends ExceptionHandler
    {
        /**
         * A list of the exception types that are not reported.
         *
         * @var array
         */
        protected $dontReport = [
            AuthenticationException::class,
            AuthorizationException::class,
            HttpException::class,
            ModelNotFoundException::class,
            ValidationException::class,
            TokenMismatchException::class,
            GeneralException::class,
        ];

        /**
         * A list of the inputs that are never flashed for validation exceptions.
         *
         * @var array
         */
        protected $dontFlash = [
            'password',
            'password_confirmation',
        ];

        /**
         * Report or log an exception.
         *
         *
         * @return void
         *
         * @throws Exception
         * @throws Throwable
         */
        public function report(Throwable $exception)
        {
            parent::report($exception);
        }

        /**
         * Render an exception into an HTTP response.
         *
         * @param Request $request
         * @return Response
         *
         * @throws Throwable
         */
        public function render($request, Throwable $exception)
        {

            // Owner app refusals carry a stable code the phone acts on (step-up,
            // stale preview), so they keep their own envelope and status.
            if ($exception instanceof \App\Library\OwnerApp\OwnerAppException) {
                return $exception->render();
            }

            // The application's JSON error envelope is unchanged:
            // {"status": "error", "message": ...}. What changed is the HTTP
            // status it travels with. This used to be 200 for EVERY exception,
            // so a JSON client could not tell "not found", "not signed in",
            // "invalid input" or a server fault from success without parsing the
            // body — and a tenancy denial answered a foreign Account's request
            // with a success status. The status now says what actually happened.
            if ($request->wantsJson()) {
                $status = $this->ownJsonStatus($exception);

                return response()->json([
                    'status'  => 'error',
                    'message' => $status === null ? $this->unexpectedErrorMessage($exception) : $exception->getMessage(),
                ], $status ?? Response::HTTP_INTERNAL_SERVER_ERROR, $this->safeJsonHeaders($exception));
            }

            if (config('app.env') != 'local') {
                // Customer-facing HTML errors are ALWAYS the one unified page, built only from
                // fixed copy keyed by status: the exception message, class and trace never reach it.
                // Detail stays in the server-side log (report() runs before render()).

                // A missing record is a missing page: it was answered as a 500,
                // which sent crawlers and monitors a server-fault signal for what
                // is a plain not-found.
                if ($exception instanceof ModelNotFoundException) {
                    return $this->errorPage(404);
                }
                if ($exception instanceof ViewException) {
                    return $this->errorPage(500);
                }

                // Not signed in: the 401 page with a "Log in" action (no redirect, so no loop).
                if ($exception instanceof AuthenticationException) {
                    return $this->errorPage(401);
                }

                if ($exception instanceof AuthorizationException) {
                    // A denial that names its own status (e.g. denyAsNotFound) keeps it, so a
                    // concealing 404 stays a 404. Otherwise this application's long-standing 401
                    // status is kept; a signed-in user is shown the "no access" copy rather than
                    // a misleading "please log in".
                    if ($exception->hasStatus()) {
                        return $this->errorPage((int) $exception->status());
                    }

                    return $this->errorPage(401, auth()->check() ? 403 : 401);
                }

                if ($exception instanceof TokenMismatchException) {
                    return $this->errorPage(419);
                }

                if ($exception instanceof HttpException) {
                    $status = $exception->getStatusCode();
                    $headers = $exception->getHeaders();

                    // A maintenance window is temporary (503, with Retry-After kept);
                    // a rate-limit rejection stays a 429 with its Retry-After and
                    // X-RateLimit-* headers.
                    if (in_array($status, [401, 419, 429, 503], true)) {
                        return $this->errorPage($status, $status, $headers);
                    }

                    // A 5xx is a server fault, not a missing page.
                    if ($status >= 500) {
                        return $this->errorPage($status, 500, $headers);
                    }

                    // Every other client error (including an explicit 403 abort) is answered as a
                    // 404, so a protected resource is indistinguishable from one that does not exist.
                    return $this->errorPage(404);
                }

                // Anything unexpected is a plain 500 page, even if APP_DEBUG was left on.
                if (! ($exception instanceof ValidationException)
                    && ! ($exception instanceof HttpResponseException)
                    && ! ($exception instanceof GeneralException)
                    && ! method_exists($exception, 'render')
                    && ! ($this->prepareException($this->mapException($exception)) instanceof HttpExceptionInterface)) {
                    return $this->errorPage(500);
                }
            }

            if ($exception instanceof GeneralException) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $exception->getMessage(),
                ]); // or 422 or custom code
            }


            return parent::render($request, $exception);
        }

        /**
         * The HTTP status a JSON error response carries: the exception's own.
         *
         * LARAVEL'S CANONICAL MAPPING FIRST. `prepareException()` is the
         * framework's own translation of domain exceptions into HTTP ones —
         * ModelNotFound and RecordsNotFound become 404, a token mismatch 419, a
         * suspicious operation 404, a bad request 400 — so this reuses it rather
         * than restating a table that would drift from the framework.
         *
         * TWO APPLICATION CONVENTIONS ARE KEPT, DELIBERATELY, because "change
         * the status, not the contract" is the scope of this fix:
         *
         *   AuthorizationException → 401, unless the denial carries its own
         *   status. That is what this application's HTML branch already
         *   renders in every non-local environment (errors.401), and what its
         *   permission-denial tests assert. A page request and an AJAX request
         *   for the same denial must not disagree.
         *
         *   GeneralException → 200. It is not an HTTP exception and has no
         *   status of its own: it is this application's user-facing business
         *   error, thrown in well over a hundred places, and render() already
         *   answers it as a 200 JSON body for non-JSON requests below. The
         *   legacy AJAX screens read `status: error` from that 200. Giving it a
         *   4xx/5xx would be redefining a business-error contract, not
         *   correcting an HTTP status.
         *
         * Anything else carries no HTTP status of its own, and this returns null
         * for it: that is an unexpected server fault, which the caller answers
         * with 500 AND a sanitized message (unexpectedErrorMessage()). One
         * classification decides both, so a fault can never get a 500 while
         * still leaking its raw message, or a safe message on the wrong status.
         */
        private function ownJsonStatus(Throwable $exception): ?int
        {
            if ($exception instanceof GeneralException) {
                return Response::HTTP_OK;
            }

            if ($exception instanceof HttpResponseException) {
                return $exception->getResponse()->getStatusCode();
            }

            if ($exception instanceof AuthenticationException) {
                return Response::HTTP_UNAUTHORIZED;
            }

            if ($exception instanceof AuthorizationException) {
                return $exception->hasStatus() ? (int) $exception->status() : Response::HTTP_UNAUTHORIZED;
            }

            if ($exception instanceof ValidationException) {
                return (int) $exception->status;
            }

            $prepared = $this->prepareException($this->mapException($exception));

            if ($prepared instanceof HttpExceptionInterface) {
                return $prepared->getStatusCode();
            }

            return null;
        }

        /**
         * What a JSON client is told about an unexpected server fault.
         *
         * An exception with no HTTP status of its own was not written for a
         * customer to read. Its message is whatever the failing layer produced:
         * a QueryException carries the SQL and the connection it ran on, an
         * ErrorException carries a server file path, a driver error carries a
         * host name. None of that belongs in a response body.
         *
         * So outside `local` the client receives one generic, localized message
         * — the application's existing `locale.exceptions.something_went_wrong`,
         * already shown to customers and already translated in every locale —
         * while the full exception still reaches the logs, because report() runs
         * before render() and is untouched by this.
         *
         * `local` keeps the raw message: that is where a developer needs it, and
         * it is the same `app.env` test this handler's page branch already uses
         * to decide between developer output and production pages. It is keyed on
         * the ENVIRONMENT, deliberately not on `app.debug`: a production server
         * deployed with debug accidentally left on must still not leak.
         *
         * Expected exceptions never reach this — a 404, 401, 403, 419, 422, a
         * GeneralException — their messages are written for the client and are
         * returned unchanged.
         */
        private function unexpectedErrorMessage(Throwable $exception): string
        {
            if (config('app.env') === 'local') {
                return $exception->getMessage();
            }

            return __('locale.exceptions.something_went_wrong');
        }


        /**
         * Protocol headers an HTTP exception carries that a JSON client needs (Retry-After, X-RateLimit-*,
         * Allow, WWW-Authenticate). Only those: nothing else an exception carries is forwarded.
         *
         * @return array<string, string>
         */
        private function safeJsonHeaders(Throwable $exception): array
        {
            $prepared = $this->prepareException($this->mapException($exception));

            if (! $prepared instanceof HttpExceptionInterface) {
                return [];
            }

            return array_filter(
                $prepared->getHeaders(),
                static fn ($value, $name) => is_string($name)
                    && preg_match('/^(retry-after|x-ratelimit-[a-z-]+|allow|www-authenticate)$/i', $name) === 1
                    && is_scalar($value),
                ARRAY_FILTER_USE_BOTH
            );
        }

        /**
         * Render the unified error page for a status, never throwing.
         *
         * @param int      $status  HTTP status sent on the response
         * @param int|null $display Which page copy to show (defaults to the status)
         * @param array    $headers Response headers to preserve (Retry-After, X-RateLimit-*)
         */
        private function errorPage(int $status, ?int $display = null, array $headers = []): Response
        {
            $page = $display ?? $status;
            if (! in_array($page, [401, 403, 404, 419, 429, 500, 503], true)) {
                $page = $page >= 500 ? 500 : 404;
            }

            try {
                return response()->view('errors.' . $page, [], $status, $headers);
            } catch (Throwable $e) {
                try {
                    report($e);
                } catch (Throwable) {
                    // nothing more can be done
                }

                return response(
                    '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Error</title></head>'
                    . '<body style="font-family:system-ui,sans-serif;background:#F7F6F2;color:#262522;text-align:center;padding:4rem 1rem"><h1 style="font-size:1.25rem">Something went wrong</h1>'
                    . '<p>We couldn\'t complete your request. Please try again.</p></body></html>',
                    $status,
                    $headers + ['Content-Type' => 'text/html; charset=UTF-8']
                );
            }
        }
    }
