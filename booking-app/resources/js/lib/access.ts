import { usePage } from '@inertiajs/react';

/**
 * Whether the signed-in person holds a permission, for showing or hiding
 * UI only. The server checks again on every action.
 */
export function useCan(): (permission: string) => boolean {
    const { access } = usePage().props;

    return (permission) =>
        access !== null && access.permissions.includes(permission);
}
