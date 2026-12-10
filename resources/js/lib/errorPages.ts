import { trans } from '@/lib/i18n';

/**
 * The words of the app's error page (App\Http\Responses\ErrorAnswers) for each answer it is drawn for.
 * "Not found" doesn't say whether the page exists, only that it can't be shown to this person.
 */
export function errorPageText(status: number): {
    title: string;
    description: string;
} {
    switch (status) {
        case 403:
            return {
                title: trans('No access'),
                description: trans(
                    "You don't have access to this page. If you think you should, ask an admin of your company.",
                ),
            };
        case 404:
            return {
                title: trans('Page not found'),
                description: trans(
                    "This page doesn't exist, or you no longer have access to it.",
                ),
            };
        case 405:
            // An address only the app's buttons and forms use, typed in or bookmarked (such as /logout).
            return {
                title: trans("This address can't be opened"),
                description: trans(
                    "This address works only through the app's buttons and forms. Go to the start page and carry on from there.",
                ),
            };
        case 419:
            return {
                title: trans('Page expired'),
                description: trans('This page expired. Go back and try again.'),
            };
        case 429:
            return {
                title: trans('Too many tries'),
                description: trans(
                    'Too many tries. Wait a moment, then try again.',
                ),
            };
        case 503:
            return {
                title: trans('Back soon'),
                description: trans(
                    'The service is being updated. Try again in a few minutes.',
                ),
            };
        default:
            return {
                title: trans('Something went wrong'),
                description: trans(
                    'Something went wrong on our side. Try again in a moment. If it keeps happening, contact the service.',
                ),
            };
    }
}
