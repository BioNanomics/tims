/**
 * Shared status badge CSS class mappings.
 * Use these instead of duplicating status-to-color maps across components.
 */

const defaultStatusClass = 'bg-gray-100 text-gray-800';

/** Transfer statuses: pending, approved, completed, rejected, cancelled, returned */
export function getTransferStatusBadgeClass(status: string): string {
    const classes: Record<string, string> = {
        pending: 'bg-yellow-100 text-yellow-800',
        approved: 'bg-blue-100 text-blue-800',
        completed: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        cancelled: 'bg-gray-100 text-gray-800',
        returned: 'bg-purple-100 text-purple-800',
    };
    return classes[status] ?? defaultStatusClass;
}

/** Trust relationship statuses: pending, approved, rejected, revoked */
export function getTrustStatusBadgeClass(status: string): string {
    const classes: Record<string, string> = {
        pending: 'bg-yellow-100 text-yellow-800',
        approved: 'bg-green-100 text-green-800',
        rejected: 'bg-red-100 text-red-800',
        revoked: 'bg-gray-100 text-gray-800',
    };
    return classes[status] ?? defaultStatusClass;
}

/** Purchase order statuses */
export function getPurchaseOrderStatusBadgeClass(status: string): string {
    const classes: Record<string, string> = {
        draft: 'bg-gray-100 text-gray-800',
        ordered: 'bg-blue-100 text-blue-800',
        partially_received: 'bg-yellow-100 text-yellow-800',
        received: 'bg-green-100 text-green-800',
        cancelled: 'bg-red-100 text-red-800',
    };
    return classes[status] ?? defaultStatusClass;
}

/** Human-readable labels for purchase order statuses */
export function getPurchaseOrderStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        draft: 'Draft',
        ordered: 'Ordered',
        partially_received: 'Partially Received',
        received: 'Received',
        cancelled: 'Cancelled',
    };
    return labels[status] ?? status;
}
