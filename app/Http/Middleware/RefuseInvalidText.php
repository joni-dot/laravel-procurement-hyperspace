<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Text that isn't valid UTF-8, or holds a NUL character, can't be stored or searched (PostgreSQL refuses
 * both), so a request carrying any is answered "bad request" before it reaches a page, instead of failing
 * deep inside with a server error and a long error log entry.
 */
class RefuseInvalidText
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->isValid($request->query->all()) && $this->isValid($request->input()), 400);

        return $next($request);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function isValid(array $values): bool
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && ! $this->isStorable($key)) {
                return false;
            }

            if ((is_string($value) && ! $this->isStorable($value)) || (is_array($value) && ! $this->isValid($value))) {
                return false;
            }
        }

        return true;
    }

    private function isStorable(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0");
    }
}
