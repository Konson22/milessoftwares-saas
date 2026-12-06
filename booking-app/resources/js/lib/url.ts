/**
 * Booking is served at {workspace}/booking (PLATFORM_PATH): every link,
 * form action and request starts there. appUrl('/bookings') is
 * '/booking/bookings'; appUrl('/') is the dashboard.
 */
export const base = '/booking';

export function appUrl(path: string): string {
    return path === '/' ? base : `${base}${path}`;
}
