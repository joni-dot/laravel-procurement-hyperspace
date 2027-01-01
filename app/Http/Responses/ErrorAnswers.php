<?php

namespace App\Http\Responses;

use App\Auth\SessionChecks;
use App\Companies\CompanySuspended;
use App\Http\Middleware\HandleAppearance;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Inertia\Support\SessionKey;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The last step of every error answer (the exception handler's respond callback), so a person never meets
 * Laravel's bare error page inside the app:
 *
 * - A change sent from a page of the app that is refused (a record changed or removed in another tab, rights
 *   lost meanwhile, an expired page, too many tries) goes back to that page with a message. "Not found" and
 *   "not allowed" get the same words, so the message doesn't tell whether a record exists.
 * - A page that can't be shown is the app's error page, in the app's layout for someone signed in. A server
 *   fault gets the page without any shared data, as the database or the session may be the cause, and
 *   developers keep Laravel's detailed page.
 *
 * JSON and API answers, the health checks and Precognition are left as they are. The security log has already
 * recorded the refusal by the time this runs (SecurityEvents::recordRefusedRequest).
 */
final class ErrorAnswers
{
    /** Refused changes that go back to their page with a message. */
    private const array REFUSED_CHANGES = [403, 404, 419, 429];

    /** Answers drawn as the app's error page. 405: an address that only takes form posts, typed in or bookmarked. */
    private const array PAGES = [403, 404, 405, 419, 429, 500, 503];

    /** Answers that refuse the person, who may just have lost access: the browser forgets the pages it kept. */
    private const array REFUSALS = [403, 404];

    public function __construct(private readonly Router $router, private readonly Kernel $kernel) {}

    public function __invoke(Response $response, Throwable $exception, Request $request): Response
    {
        if ($this->isRedirectAfterChange($request, $response)) {
            // The browser must follow with GET, not repeat the method. HandleInertiaRequests does this for normal
            // answers, but an exception thrown by middleware that runs before it (EndSessionsWithOldPassword) would get a 302.
            return $response->setStatusCode(Response::HTTP_SEE_OTHER);
        }

        if (! $this->isForTheAppsPage($request, $response, $exception)) {
            return $response;
        }

        $status = $response->getStatusCode();

        try {
            if ($this->isRefusedChangeFromTheApp($request, $status)) {
                return $this->backWithMessage($request, $status);
            }

            $page = $this->page($exception, $request, $status, 'errors/Error', ['status' => $status]);
            // HTTP says a 405 names the methods the address does take.
            if ($response->headers->has('Allow')) {
                $page->headers->set('Allow', $response->headers->get('Allow'));
            }

            return $page;
        } catch (Throwable $failure) {
            // Drawing the page failed as well: the plain answer is better than none.
            report($failure);
            // No page took it, so the next, unrelated page would clear the history.
            if ($request->hasSession()) {
                $request->session()->forget(SessionKey::CLEAR_HISTORY);
            }

            return $response;
        }
    }

    /**
     * An Inertia page for an exception. The shared data is the account's, worked out like on any page: inside
     * the open company, or with none open (a company refused by EnterCompany is never opened) in the person's
     * home company, like on account pages.
     *
     * @param  array<string, mixed>  $props
     */
    public function page(Throwable $exception, Request $request, int $status, string $component, array $props = []): Response
    {
        // Read by the page when it is made, so this comes first.
        $this->forgetKeptPagesIfRefused($request, $status);

        $page = (new ExceptionResponse($exception, $request, new Response('', $status), $this->router, $this->kernel))
            // The AGPL needs the link to the source code on every page, including those without shared data.
            ->render($component, [...$props, 'sourceCodeUrl' => config('app.source_code_url')]);

        // An address no route knows runs without a session, so nobody is signed in to share anything with. Data
        // HandleInertiaRequests shared before a fault is dropped too: it may be what failed. An account is shown
        // only once its session passed the checks that sign people out (a throttled request comes before them).
        if ($status < 500 && $request->hasSession() && ($request->user() === null || SessionChecks::passed($request))) {
            $page->withSharedData();
        } else {
            Inertia::flushShared();
        }

        HandleAppearance::share($request);

        return $page->toResponse($request);
    }

    private function isRedirectAfterChange(Request $request, Response $response): bool
    {
        return $request->header('X-Inertia') !== null && $response->getStatusCode() === Response::HTTP_FOUND
            && in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true);
    }

    private function isForTheAppsPage(Request $request, Response $response, Throwable $exception): bool
    {
        $status = $response->getStatusCode();

        return in_array($status, self::PAGES, true)
            && ! ($status >= 500 && config('app.debug'))
            // Answers a piece of code chose itself, such as the suspended company's page.
            && ! $exception instanceof HttpResponseException
            && ! $exception instanceof CompanySuspended
            && ! $request->is('api', 'api/*', 'health', 'up')
            && ! $request->expectsJson()
            && ! $request->isPrecognitive()
            && ! str_contains((string) $response->headers->get('Content-Type'), 'json');
    }

    private function isRefusedChangeFromTheApp(Request $request, int $status): bool
    {
        return $request->header('X-Inertia') !== null
            && ! $request->isMethodSafe()
            && in_array($status, self::REFUSED_CHANGES, true)
            && $request->hasSession();
    }

    /**
     * Back is always a GET, which never comes here again, so this can't loop.
     */
    private function backWithMessage(Request $request, int $status): Response
    {
        $message = match ($status) {
            419 => __('This page expired. Please try again.'),
            429 => __('Too many tries. Wait a moment, then try again.'),
            default => __("This couldn't be done. It was changed or removed meanwhile, or you no longer have access. The page now shows what's there."),
        };

        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);
        $this->forgetKeptPagesIfRefused($request, $status);

        // Also an error (under a key no form shows), so the page treats it as refused, not saved: forms keep what
        // was typed, dialogs stay open and the add queue gives the name back with the reason.
        return redirect()->to($this->pageTheChangeCameFrom($request), Response::HTTP_SEE_OTHER)
            ->withErrors(['refused' => $message]);
    }

    /**
     * Someone just refused a company, project or record may have lost access to it, and Back would show the pages
     * of it the browser kept, without asking the server. Inertia drops the key those pages are encrypted with, so
     * Back asks the server for each of them again. A guest has no account whose pages could have been kept.
     */
    private function forgetKeptPagesIfRefused(Request $request, int $status): void
    {
        if (in_array($status, self::REFUSALS, true) && $request->hasSession() && $request->user() !== null) {
            Inertia::clearHistory();
        }
    }

    /** Only a page of this site: the Referer header is the browser's word, never a reason to send someone elsewhere. */
    private function pageTheChangeCameFrom(Request $request): string
    {
        $referer = $request->headers->get('referer');
        $site = $request->getSchemeAndHttpHost();

        return is_string($referer) && ($referer === $site || str_starts_with($referer, $site.'/')) ? $referer : url('/');
    }
}
