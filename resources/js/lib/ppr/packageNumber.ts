import { typedWholeNumber } from '@/lib/wholeNumber';

/**
 * A live preview of package numbers while a project manager edits the numbering.
 * Real numbers are made on the server by app/Modules/Ppr/Numbering/PackageNumberFormat.php;
 * this follows the same rules, and a browser test checks that both agree.
 */

/**
 * The highest setting a save accepts (each from 1): PackageNumberFormat's MAX_DIGITS,
 * MAX_SUB_DIGITS and MAX_FIRST_NUMBER.
 */
export const NUMBERING_LIMITS = {
    digits: 8,
    subDigits: 4,
    firstNumber: 999999,
} as const;

/**
 * A numbering setting as typed, or null if a save would refuse it, so the preview
 * never shows a number the project can't have.
 */
export function typedNumberingSetting(
    typed: string | number,
    max: number,
): number | null {
    const setting = typedWholeNumber(typed);

    return setting !== null && setting >= 1 && setting <= max ? setting : null;
}

/**
 * The prefix as typed, or null if a save would refuse it: at most 10 letters A–Z and digits, after the
 * server trims it (UpdateProjectNumberingRequest's number_prefix rules). Empty means no prefix.
 */
export function typedPrefix(typed: string): string | null {
    const prefix = typed.trim();

    return /^[A-Za-z0-9]{0,10}$/.test(prefix) ? prefix : null;
}

export type PackageNumberParts = {
    prefix: string | null;
    projectCode: string | null;
    categoryCode: string | null;
    separator: string;
    padding: number;
    runningNumber: number;
};

export function formatPackageNumber(parts: PackageNumberParts): string {
    return [
        parts.prefix,
        parts.projectCode,
        parts.categoryCode,
        pad(parts.runningNumber, parts.padding),
    ]
        .filter((part): part is string => part !== null && part !== '')
        .join(parts.separator);
}

export function formatSubPackageNumber(
    packageNumber: string,
    separator: string,
    subNumber: number,
    padding: number,
): string {
    return `${packageNumber}${separator}${pad(subNumber, padding)}`;
}

/**
 * The running number the next package gets: the first number, unless numbers
 * at or above it were already given. Same rule as Project::nextRunningNumber().
 */
export function nextRunningNumber(
    start: number,
    lastGiven: number | null,
): number {
    return Math.max(start, (lastGiven ?? 0) + 1);
}

function pad(value: number, length: number): string {
    return String(value).padStart(length, '0');
}
