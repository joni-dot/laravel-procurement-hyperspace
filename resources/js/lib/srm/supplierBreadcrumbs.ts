import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import { trans } from '@/lib/i18n';
import type { BreadcrumbItem } from '@/types';

/**
 * Suppliers › <supplier name> › <more>, for a supplier page's layout options. Worked out from the page's own
 * props on every render, so no page's breadcrumbs outlive it (Inertia's setLayoutProps store does, on visits
 * that keep the page's state: a refused save, or Back after the browser forgot the pages it kept).
 */
export function supplierBreadcrumbs(
    supplier: { id: number; name: string },
    ...more: BreadcrumbItem[]
): { breadcrumbs: BreadcrumbItem[] } {
    return {
        breadcrumbs: [
            { title: trans('Suppliers'), href: SupplierController.index() },
            {
                title: supplier.name,
                href: SupplierController.show({ supplier: supplier.id }),
            },
            ...more,
        ],
    };
}
