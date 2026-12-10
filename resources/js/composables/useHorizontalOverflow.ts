import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';

/** Less than this many pixels out of view counts as none, so rounding never shows a hint. */
const TOLERANCE = 2;

/**
 * Whether an element that scrolls sideways has content out of view, and on which side.
 * Measured when the element or its content changes size, and when it scrolls; a scroll only reads
 * three numbers, and the refs change (and redraw) only when an answer changes, so this costs nothing
 * per row and next to nothing while scrolling.
 */
export function useHorizontalOverflow(
    scroller: Readonly<Ref<HTMLElement | null>>,
) {
    const overflows = ref(false);
    const hiddenBefore = ref(false);
    const hiddenAfter = ref(false);

    let observer: ResizeObserver | null = null;
    let observed: HTMLElement | null = null;

    function measure(): void {
        const element = scroller.value;

        if (element === null) {
            return;
        }

        const hiddenWidth = element.scrollWidth - element.clientWidth;
        // Negative when the page is written right to left.
        const scrolled = Math.abs(element.scrollLeft);

        overflows.value = hiddenWidth > TOLERANCE;
        hiddenBefore.value = overflows.value && scrolled > TOLERANCE;
        hiddenAfter.value =
            overflows.value && scrolled < hiddenWidth - TOLERANCE;
    }

    onMounted(() => {
        observed = scroller.value;

        if (observed === null) {
            return;
        }

        observer = new ResizeObserver(measure);
        observer.observe(observed);

        // The content's own size changes when rows or columns change, without the box changing.
        for (const child of Array.from(observed.children)) {
            observer.observe(child);
        }

        observed.addEventListener('scroll', measure, { passive: true });
        measure();
    });

    onBeforeUnmount(() => {
        observer?.disconnect();
        observed?.removeEventListener('scroll', measure);
    });

    return { overflows, hiddenBefore, hiddenAfter };
}
