import { Plus } from 'lucide-react';

export type Question = { question: string; answer: string };

/** What people ask before getting in touch, on the contact page. */
export function contactFaq(trialDays: number): Question[] {
    return [
        {
            question: 'How quickly will you reply?',
            answer: 'Within one working day, whether you use the form, email or WhatsApp. Every message reaches our team.',
        },
        {
            question: 'Can I see the software before I decide?',
            answer: `Yes. Ask for a demo with the Sales topic above and we walk you through it, or start a ${trialDays}-day free trial and try it yourself. No payment details are needed to start.`,
        },
        {
            question:
                'I already use Miles Global Softwares. Where do I get help?',
            answer: 'Choose Support above, or write to us by email or WhatsApp. Tell us your business name and what you were doing, and add a screenshot if you can.',
        },
        {
            question: 'Do you quote for custom software?',
            answer: 'Yes. Choose Custom software and describe what you need: the people who will use it, the work it covers and any systems it should connect to. We reply with questions or a quotation.',
        },
        {
            question: 'Can we partner with you?',
            answer: 'We are glad to hear from resellers, implementers and organizations that want to roll our products out to their members. Choose Partnership and tell us about your organization.',
        },
    ];
}

/** Questions about trials and billing, on the pricing page. */
export function pricingFaq(trialDays: number): Question[] {
    return [
        {
            question: 'What happens after the free trial?',
            answer: `Your trial runs for ${trialDays} days. Choose a plan to keep going; everything you set up stays in place.`,
        },
        {
            question: 'Is Finance included with an ERP?',
            answer: 'Not by default. Every ERP works on its own, with its own sales, stock and till reports. Finance & Accounting is our advanced accounting application: add it when you want full books, and your sales and purchases post to it automatically.',
        },
        {
            question: 'What does "Early access" mean?',
            answer: 'The product is live with selected customers while we finish it with them. You can try it, and we may still change it. Talk to us to join.',
        },
        {
            question: 'Is there a one-time purchase option?',
            answer: 'For Pharmacy ERP, yes: a standalone offline edition for a single branch on one Windows computer, bought once with no subscription and without cloud sync. Contact us for the price.',
        },
        {
            question: 'Do the desktop and mobile apps cost extra?',
            answer: 'No. Where a product has desktop or mobile apps that sync with the cloud, they are included with its cloud plan.',
        },
    ];
}

/** Open-one-at-a-time list of white cards. */
export default function FaqList({ items }: { items: Question[] }) {
    return (
        <div className="space-y-3">
            {items.map(({ question, answer }) => (
                <details
                    key={question}
                    name="faq"
                    className="group rounded-lg border border-site-line bg-white px-5 transition-colors duration-200 open:border-site-accent sm:px-6"
                >
                    <summary className="flex cursor-pointer list-none items-center justify-between gap-4 py-4 font-semibold sm:gap-6 sm:py-5 [&::-webkit-details-marker]:hidden">
                        {question}
                        <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-site-tint text-site-accent-ink transition-colors group-open:bg-site-accent-ink group-open:text-white">
                            <Plus
                                className="size-4 transition-transform duration-200 group-open:rotate-45"
                                aria-hidden
                            />
                        </span>
                    </summary>
                    <p className="pr-10 pb-5 text-sm leading-relaxed text-slate-600 sm:pr-12 sm:text-base">
                        {answer}
                    </p>
                </details>
            ))}
        </div>
    );
}
