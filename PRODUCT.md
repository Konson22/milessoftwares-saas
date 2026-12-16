# Product

<!-- impeccable:product-schema 1 -->

This record covers the whole Miles suite: the public site, the Central platform and the product
applications. An application that needs its own facts can add a PRODUCT.md in its folder.

## Platform

web

The phone apps (`*-mobile-app`, Expo) and desktop apps (`*-electron-app`) are separate products
with their own conventions; this record does not set their design language.

## Users

Two audiences count equally; neither leads (confirmed 2026-12-09).

- **Owner-managers of small and mid-sized businesses**: pharmacies, shops and wholesalers,
  restaurants, petrol stations, schools. They have outgrown spreadsheets and cash books, choose the
  software themselves, and want to know what was sold, what is in stock and where the money is.
- **NGOs and government institutions**: programme, finance, procurement and asset teams who need
  approvals, donor and grant reporting, and a trail of who did what.

Around both are the people who use the software all day, such as cashiers, pharmacists,
storekeepers, attendants, accountants and field staff. Many work at a counter or on a phone.

Each product page speaks to its own audience. Shared pages (home, pricing, about, contact, sign-in)
must work for both and not read as written for only one.

## Product Purpose

Miles Global Softwares makes business software: ready-made products by trade, shared applications
such as finance, HR and procurement, and custom systems. An organization starts with one
application and adds the next when it is ready, with one sign-in, one team and one set of books.

On the public site, success is a visitor finding the product that fits and starting a trial,
asking for a demo or getting in touch. In the applications, it is work recorded once, correctly,
where it happens, and reaching the accounts without being typed again.

## Positioning

**A local company with local support** (confirmed 2026-12-09 as the main reason to choose Miles).
Miles is based in Juba, South Sudan. It sets the software up, loads the data, trains the team,
adapts the product or builds a new one, and supports it afterwards as agreed.

Supporting reasons, in no fixed order:

- Built for the trade: batches and expiry for medicines; barcodes, credit customers and price lists
  for shops.
- One connected workspace: one sign-in, shared team and permissions, one set of books.
- Keeps working offline, where the product has a desktop or phone app that offers it.

## Operating Context

- Power and internet connections are not always reliable.
- Organizations often work in more than one currency and across several branches.
- People move between a counter, a store room, an office and the field; the same record may be
  started on a phone and reviewed on a computer.
- Every organization has its own workspace address, and its applications open from there.
- Buying is by subscription, by one-time purchase where an offline edition is offered, or by
  quotation.

## Capabilities and Constraints

- What is sold, its status and its trial come from the server catalog. Pages must show that status
  (early access, coming soon) and never present an unfinished product as finished.
- As of 2026-12-09 every product in the catalog file (`central-app/database/erp-products.json`) is a
  pilot. None is marked generally available.
- Offline use is per product. Never claim it for the whole suite.
- Permissions are enforced by the server; screens hide what a person cannot do.
- Product wording lives in `central-app/resources/content/marketing-catalog.json`; shared site copy in
  `central-app/resources/js/sites/public/components/content.ts`.
- The web applications are Laravel with Inertia, React and Tailwind, and share `packages/ui`.
- Undecided: Miles Booking's price, and which workspace gets it first.

## Brand Commitments

Set by the owner. These are binding.

- **Names:** the brand is Miles Global Softwares, a product of Miles Global Link Co. Ltd. Products are
  named "Miles <Product>".
- **Logo:** the navy and gold interlocking "M" (since 2026-12-16, "Navy-gold interlocking M logo.png") set beside
  the wordmark: navy "Miles Global" and deep-gold "Softwares" (`central-app/public/images/logo-original.png` is the
  mark, `logo-wordmark.png` the name, recoloured by the script). On dark backgrounds "Miles Global" turns white,
  "Softwares" gold and the mark's navy is lifted to a lighter blue. The square icon and favicons are the mark alone.
  `central-app/scripts/cut-logo.php` cuts them all. Do not redraw it.
- **Colour:** the logo's palette: navy `#0C2961`, deep blue `#1A4491` (buttons, white text), gold `#FFC20E`,
  pale gold `#FFF4CF`, ink `#0A1A3C`, slate `#4A5A78`, white and cool greys. The tokens and their roles are in
  `central-app/resources/css/app.css`; Central's signed-in brand tokens use the same navy and blues. Gold is for
  icons, outlines and highlighted words on navy only, never text on white; as a fill it carries navy text.
- **Solid colours only:** no gradients, opacity or transparency effects.
- **No eyebrows:** no small label above a heading.
- **No browser confirm boxes:** applications use their own dialogs.
- **Kept on purpose:** the product cards with badges and ribbons on the public site. Do not simplify
  them away.
- **Petrol** keeps its navy, square-cornered look and its Segoe typeface.
- **Voice:** plain and concrete, in the words of the trade ("We start at the counter"). Say what it
  does; avoid big-vendor language.

## Evidence on Hand

- **Screenshots:** screens of the working applications may be used, with demo data only, never a real
  customer's. Product profile decks are in `docs/marketing/`.
- **Named customers:** wanted, none supplied. Do not name or imply a customer until the owner gives the
  name and confirms permission.
- **Testimonials and results:** wanted, none supplied. Do not write quotes, ratings, customer counts,
  savings or other figures.
- The home page's laptop and phone picture (`central-app/public/images/home/hero-devices.webp`) is an
  illustration with sample figures, not a screenshot.

## Product Principles

1. **Show the people behind it.** Local set-up, training and support are the reason to choose Miles, so
   make reaching a person easy and say what they will do.
2. **Speak to the trade in front of you.** Use a pharmacist's words for pharmacists and a programme
   officer's for NGOs; keep shared pages fair to both.
3. **Enter it once.** A sale, delivery or approval is recorded where it happens and carried through to
   the accounts.
4. **Say only what is true today.** Status, offline support, prices and proof match what exists.
5. **Expect interruptions.** Design for slow connections, shared devices and people called away halfway
   through.

## Accessibility & Inclusion

- Public pages are checked automatically with axe
  (`central-app/resources/js/sites/public/pages/accessibility.test.tsx`); keep those checks passing.
- Motion respects the reduced-motion setting.
- The target is WCAG 2.2 AA (set 2026-12-09). No formal audit has been done, so do not claim conformance.
- The interface is in English.
