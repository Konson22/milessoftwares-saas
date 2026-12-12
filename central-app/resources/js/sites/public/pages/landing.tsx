import ProductProfile from '@/sites/public/components/product-profile';
import type { ProductProfileProps } from '@/sites/public/components/product-profile';
import type { HeroPicture } from '@/sites/public/components/image-hero';

/** Hero pictures for the products that have one, by catalog slug. */
const heroes: Record<string, HeroPicture> = {
    assets: {
        src: '/images/hero/assets-hero.webp?v=20261210b',
        small: '/images/hero/assets-hero-1280.webp?v=20261210b',
        // The picture's plain left side.
        base: 'bg-[#012368]',
    },
    // Composed like the products hero, with the POS, inventory and analytics icons.
    retail: {
        src: '/images/hero/retail-hero.webp?v=20261211b',
        small: '/images/hero/retail-hero-1280.webp?v=20261211b',
        base: 'bg-site-accent',
        from: 'xl',
    },
    booking: {
        src: '/images/hero/booking-hero.webp?v=20261210',
        small: '/images/hero/booking-hero-1280.webp?v=20261210',
        // The picture's bottom edge, which the copy sits under below 2xl.
        base: 'bg-[#5cc5fd]',
        light: true,
        // Its devices start at the middle: the band keeps the picture's 3:1.
        from: '2xl',
    },
};

/** A hero's own heading and paragraph, where the owner set one. */
const heroTexts: Record<string, { title: string; intro: string }> = {
    booking: {
        title: 'Every booking. One platform.',
        intro: 'Manage reservations, appointments, shared resources and availability in one centralized booking system. Simplify scheduling, streamline approvals and prevent double bookings.',
    },
};

/**
 * Every ERP and application page without one of its own (Pharmacy and
 * Finance have theirs): the product profile, from the catalog and the
 * registry. A product not released yet offers its waitlist.
 */
export default function LandingPage(props: ProductProfileProps) {
    return (
        <ProductProfile
            {...props}
            hero={heroes[props.product.slug]}
            heroText={heroTexts[props.product.slug]}
        />
    );
}
