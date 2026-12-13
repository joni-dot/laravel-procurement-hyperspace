export type QuantityMeaning = 'thousands' | 'decimals';

/**
 * The two ways to read a quantity like "2,125" or "2.125" as typed: a thousand with a separator ("2125"), or a
 * number with three decimals (as typed). The server refuses such a quantity unless it is told which one was
 * meant; this is the same pattern as App\Http\DecimalText::couldBeThousands(), without the minus sign, since a
 * quantity must be more than zero anyway. Null for anything else, which the server reads only one way.
 */
export function quantityReadings(
    typed: string,
): Record<QuantityMeaning, string> | null {
    const text = typed.trim();

    if (!/^[1-9]\d{0,2}[.,]\d{3}$/.test(text)) {
        return null;
    }

    return { thousands: text.replace(/[.,]/, ''), decimals: text };
}
