<?php

namespace App\Forms;

use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

/**
 * A fingerprint of the values an edit form showed when it was opened. The form sends it back with its save,
 * and the save is refused when the record has changed since: otherwise the form would quietly write its old
 * values over someone else's changes (two people editing at once, another tab, or a form brought back with
 * the Back button after it was saved). Only the values the form shows count, so a change it doesn't show
 * (a comment, a rating) never gets in the way.
 */
final class FormVersion
{
    public const string FIELD = 'form_version';

    /** A version is a SHA-256 hash in hex; anything else can't match one. */
    public const array RULES = ['required', 'string', 'size:64'];

    /**
     * @param  array<mixed>  $values  what the form shows, read the same way when it opens and when it is saved
     */
    public static function of(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * Call inside the transaction that saves, after locking the record's row and reading its values again, so
     * two saves from the same form version can't both pass.
     *
     * @param  array<mixed>  $currentValues
     *
     * @throws ValidationException
     */
    public static function ensureCurrent(string $sentVersion, array $currentValues, string $outdatedMessage): void
    {
        if (! self::matches($sentVersion, $currentValues)) {
            throw ValidationException::withMessages([self::FIELD => $outdatedMessage]);
        }
    }

    /**
     * @param  array<mixed>  $currentValues
     */
    public static function matches(mixed $sentVersion, array $currentValues): bool
    {
        return is_string($sentVersion) && hash_equals(self::of($currentValues), $sentVersion);
    }

    /**
     * A missing or broken version gets the same answer as an outdated one: reload the form.
     *
     * @return array<string, string>
     */
    public static function messages(string $outdatedMessage): array
    {
        return array_fill_keys(array_map(fn (string $rule) => self::FIELD.'.'.$rule, self::RULES), $outdatedMessage);
    }

    /**
     * Whether this page comes back from a save refused as outdated, whose message the form shows once: an edit
     * page that would otherwise send the person elsewhere (a record archived meanwhile) stays on the form, so what
     * was typed isn't lost.
     */
    public static function refusedSaveShownOn(Request $request): bool
    {
        $errors = $request->session()->get('errors');

        return $errors instanceof ViewErrorBag && $errors->getBag('default')->has(self::FIELD);
    }
}
