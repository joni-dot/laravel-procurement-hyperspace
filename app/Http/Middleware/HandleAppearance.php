<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    private const array ALLOWED_APPEARANCES = ['light', 'dark', 'system'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        self::share($request);

        return $next($request);
    }

    /**
     * Also called for error pages, which may be drawn before this middleware ran (ErrorAnswers).
     */
    public static function share(Request $request): void
    {
        $appearance = $request->cookie('appearance');

        View::share('appearance', in_array($appearance, self::ALLOWED_APPEARANCES, true) ? $appearance : 'system');
    }
}
