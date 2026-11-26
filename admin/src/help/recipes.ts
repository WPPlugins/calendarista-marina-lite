import { __ } from '@wordpress/i18n';

/**
 * The "How do I…?" recipes: questions in the operator's words, answered in
 * a few steps with a button to the right screen.
 *
 * Every answer is checked against the code. When the plugin cannot do
 * something, the recipe SAYS so ('no') and offers the closest workaround —
 * an operator who searches "coupon" and finds an honest "not yet" asks us;
 * one who finds nothing assumes the worst and asks for a refund.
 *
 * `keywords` is one translatable, comma-separated list so translators can
 * add the words people in their language actually type.
 *
 * i18n gotcha (see CLAUDE.md): keep every wp.i18n.__() on ONE line, or the
 * extractor's TSX pass silently skips it.
 */
export type RecipeStatus = 'yes' | 'workaround' | 'no';

export interface Recipe {
  id: string;
  title: string;
  keywords: string;
  status: RecipeStatus;
  steps: string[];
  note?: string;
  screen?: string;
  screenLabel?: string;
}

export function recipes(): Recipe[] {
  return [
    // ── parking, power, extras ──────────────────────────────────────────
    {
      id: 'parking',
      title: wp.i18n.__('Charge for car parking', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('car, cars, parking, parking space, vehicle, vehicles, trailer, trailer parking, permit, space', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Extras and click Add extra.', 'calendarista-marina-lite'),
        wp.i18n.__('Name it “Car parking”, choose Per night and set the price.', 'calendarista-marina-lite'),
        wp.i18n.__('Guests pick how many at checkout; the price is added per night.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('Give it a Stock if you have a fixed number of parking spaces: it then sells out for the nights that are full.', 'calendarista-marina-lite'),
      screen: 'extras',
      screenLabel: wp.i18n.__('Open Extras', 'calendarista-marina-lite'),
    },
    {
      id: 'extra-by-type',
      title: wp.i18n.__('Offer an extra only on some berths', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('only some berths, per berth type, not on buoys, shore power on pontoons, limit, most per booking, restrict extra', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Extras and edit the extra.', 'calendarista-marina-lite'),
        wp.i18n.__('Under Offered on, choose Only some berth types.', 'calendarista-marina-lite'),
        wp.i18n.__('Tick the types that offer it and set the most per booking for each. Leave a type unticked to not offer it at all (shore power on a mooring buoy, say).', 'calendarista-marina-lite'),
      ],
      screen: 'extras',
      screenLabel: wp.i18n.__('Open Extras', 'calendarista-marina-lite'),
    },
    {
      id: 'plates',
      title: wp.i18n.__('Collect registration plates, phone numbers or arrival times', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('plate, number plate, license plate, registration, reg, phone, mobile, arrival time, eta, special requests, notes, form fields, custom fields', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Settings and find Checkout form.', 'calendarista-marina-lite'),
        wp.i18n.__('Set Phone, Vehicle registration, Expected arrival time and Special requests to Optional or Required.', 'calendarista-marina-lite'),
        wp.i18n.__('Answers show on the reservation and in the booking email.', 'calendarista-marina-lite'),
      ],
      screen: 'settings',
      screenLabel: wp.i18n.__('Open Settings', 'calendarista-marina-lite'),
    },
    {
      id: 'terms',
      title: wp.i18n.__('Make guests accept my terms and conditions', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('terms, conditions, policy, cancellation policy, rules, marina rules, agree, consent, checkbox', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Settings → Checkout form.', 'calendarista-marina-lite'),
        wp.i18n.__('Switch on “Guests must accept your terms and conditions” and paste the link to your terms page.', 'calendarista-marina-lite'),
        wp.i18n.__('The time each guest accepted is saved on their reservation.', 'calendarista-marina-lite'),
      ],
      screen: 'settings',
      screenLabel: wp.i18n.__('Open Settings', 'calendarista-marina-lite'),
    },
    {
      id: 'shore-power',
      title: wp.i18n.__('Charge for shore power', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('electricity, electric, shore power, power, 16A, 32A, pedestal, kwh, metered, pump-out, water', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Extras and add “Shore power”, Per night, with your price.', 'calendarista-marina-lite'),
        wp.i18n.__('Under Offered on, tick only the berth types that have a power pedestal.', 'calendarista-marina-lite'),
        wp.i18n.__('Charge a pump-out the same way, as a Per stay extra.', 'calendarista-marina-lite'),
      ],
      screen: 'extras',
      screenLabel: wp.i18n.__('Open Extras', 'calendarista-marina-lite'),
    },
    {
      id: 'rentals',
      title: wp.i18n.__('Rent out things I only have a few of (kayaks, bikes, paddleboards)', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('kayak, canoe, bike, bicycle, e-bike, sup, paddleboard, tender, dinghy, rental, hire, stock, inventory, limited, sold out', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Extras and add the item with its price.', 'calendarista-marina-lite'),
        wp.i18n.__('Set Stock to how many you own, e.g. 3.', 'calendarista-marina-lite'),
        wp.i18n.__('Stock is shared: every booking holds its quantity for each night of its stay, so the fourth guest on the same night sees “Sold out for your dates”.', 'calendarista-marina-lite'),
      ],
      screen: 'extras',
      screenLabel: wp.i18n.__('Open Extras', 'calendarista-marina-lite'),
    },

    // ── prices and rules ─────────────────────────────────────────────
    {
      id: 'seasons',
      title: wp.i18n.__('Charge more in high season', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('season, high season, peak, summer, august, holidays, christmas, easter, weekend price, price change, rates, dynamic', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Rates and pick the berth type.', 'calendarista-marina-lite'),
        wp.i18n.__('Add a rule with the season’s dates and its nightly price, with a higher priority than your all-year rule.', 'calendarista-marina-lite'),
        wp.i18n.__('To charge more on weekends only, limit the rule to Friday and Saturday.', 'calendarista-marina-lite'),
      ],
      screen: 'rates',
      screenLabel: wp.i18n.__('Open Rates', 'calendarista-marina-lite'),
    },
    {
      id: 'min-stay',
      title: wp.i18n.__('Set a minimum stay or fixed arrival days', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('minimum stay, min nights, at least, 3 nights, 7 nights, week, arrival day, saturday to saturday, changeover, check-in day', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Rates and edit (or add) the rule for those dates.', 'calendarista-marina-lite'),
        wp.i18n.__('Set Min stay (nights), and Arrival days if guests may only arrive on certain weekdays.', 'calendarista-marina-lite'),
        wp.i18n.__('The rule is checked on the server too, so it cannot be bypassed.', 'calendarista-marina-lite'),
      ],
      screen: 'rates',
      screenLabel: wp.i18n.__('Open Rates', 'calendarista-marina-lite'),
    },
    {
      id: 'weekly',
      title: wp.i18n.__('Give a discount for longer stays', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('weekly, monthly, long stay discount, 7 nights, discount, cheaper, length of stay', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Rates and pick the rate plan.', 'calendarista-marina-lite'),
        wp.i18n.__('Under Length-of-stay pricing, add a tier, e.g. from 7 nights: 10% off.', 'calendarista-marina-lite'),
      ],
      screen: 'rates',
      screenLabel: wp.i18n.__('Open Rates', 'calendarista-marina-lite'),
    },
    {
      id: 'per-person',
      title: wp.i18n.__('Charge per person, or extra for children', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('per person, per adult, extra person, child, children, kids, family, occupancy, guests', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Berth types and set Included guests (covered by the nightly price) and Max guests.', 'calendarista-marina-lite'),
        wp.i18n.__('Open Rates and set Extra adult / night and Extra child / night on the rule.', 'calendarista-marina-lite'),
        wp.i18n.__('Guests enter adults and children on the booking map; the price follows.', 'calendarista-marina-lite'),
      ],
      screen: 'rates',
      screenLabel: wp.i18n.__('Open Rates', 'calendarista-marina-lite'),
    },
    {
      id: 'tourist-tax',
      title: wp.i18n.__('Add tourist tax', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('tourist tax, city tax, local tax, visitor levy, taxe de séjour, kurtaxe, imposta di soggiorno, boravišna', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Tourist tax and switch on Charge tourist tax.', 'calendarista-marina-lite'),
        wp.i18n.__('Set the amount per person per night, child exemption and any cap on nights.', 'calendarista-marina-lite'),
        wp.i18n.__('Choose whether it is part of the booking total or collected separately on arrival.', 'calendarista-marina-lite'),
      ],
      screen: 'compliance',
      screenLabel: wp.i18n.__('Open Tourist tax', 'calendarista-marina-lite'),
    },
    {
      id: 'coupons',
      title: wp.i18n.__('Offer discount codes or coupons', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('coupon, discount code, promo code, voucher code, promotion, returning guest discount', 'calendarista-marina-lite'),
      status: 'no',
      steps: [
        wp.i18n.__('Discount codes are not available yet.', 'calendarista-marina-lite'),
        wp.i18n.__('Workaround: for one guest, create the booking yourself under Reservations → New reservation and set the price manually.', 'calendarista-marina-lite'),
        wp.i18n.__('For everyone staying longer, use a length-of-stay discount on the Rates screen.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('Tell us you need it (Support screen) — requests decide what we build next.', 'calendarista-marina-lite'),
      screen: 'support',
      screenLabel: wp.i18n.__('Ask for this feature', 'calendarista-marina-lite'),
    },
    {
      id: 'gift-vouchers',
      title: wp.i18n.__('Sell gift vouchers', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('gift, gift card, voucher, present, certificate', 'calendarista-marina-lite'),
      status: 'no',
      steps: [
        wp.i18n.__('Gift vouchers are not available yet.', 'calendarista-marina-lite'),
        wp.i18n.__('Workaround: sell the voucher outside the plugin, then create the booking yourself and record the payment under Reservations → Take payment.', 'calendarista-marina-lite'),
      ],
      screen: 'support',
      screenLabel: wp.i18n.__('Ask for this feature', 'calendarista-marina-lite'),
    },

    // ── payments ─────────────────────────────────────────────────────
    {
      id: 'refund',
      title: wp.i18n.__('Refund or cancel a booking', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('refund, cancel, cancellation, money back, give back', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Reservations and find the booking.', 'calendarista-marina-lite'),
        wp.i18n.__('Use the ⋮ menu: Refund records money you hand back; Cancel frees the berth.', 'calendarista-marina-lite'),
      ],
      screen: 'reservations',
      screenLabel: wp.i18n.__('Open Reservations', 'calendarista-marina-lite'),
    },

    // ── berths and assignment ───────────────────────────────────────
    {
      id: 'by-type',
      title: wp.i18n.__('Let guests book a type of berth and assign the exact berth myself', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('any berth, assign, allocate, mooring field, buoys, first come, not a specific berth, move later', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Berth types, edit the type and choose “Any berth of this type — you assign it”.', 'calendarista-marina-lite'),
        wp.i18n.__('Guests book the type; a free berth is assigned for now and marked provisional.', 'calendarista-marina-lite'),
        wp.i18n.__('Filter Reservations by “Needs a berth confirmed” to confirm or move each one.', 'calendarista-marina-lite'),
      ],
      screen: 'berth-types',
      screenLabel: wp.i18n.__('Open Berth types', 'calendarista-marina-lite'),
    },
    {
      id: 'move',
      title: wp.i18n.__('Move a guest to another berth or change their dates', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('move, change berth, swap, reassign, change dates, extend, shorten, reschedule, edit booking', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Reservations and click Edit on the booking.', 'calendarista-marina-lite'),
        wp.i18n.__('Choose the new berth and/or dates and save. A move onto an occupied berth is refused, never double-booked.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('Moving does not re-price the stay; change the total in the same form if it should. Changing the boat does re-price it.', 'calendarista-marina-lite'),
      screen: 'reservations',
      screenLabel: wp.i18n.__('Open Reservations', 'calendarista-marina-lite'),
    },
    {
      id: 'block',
      title: wp.i18n.__('Close a berth for maintenance', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('close, block, maintenance, repair, out of service, unavailable, not bookable, retire', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Berths and edit the berth.', 'calendarista-marina-lite'),
        wp.i18n.__('Set its status to Blocked (maintenance) — guests see it as closed. Set it back to Active to reopen it.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('To close it for certain dates only, create a booking for those dates under Reservations → New reservation.', 'calendarista-marina-lite'),
      screen: 'berths',
      screenLabel: wp.i18n.__('Open Berths', 'calendarista-marina-lite'),
    },
    {
      id: 'vessel',
      title: wp.i18n.__('Stop boats booking berths they will not fit', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('boat, vessel, length, loa, beam, width, draft, draught, depth, size, too big, too long, too wide, too deep, fit, multihull, catamaran', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Berths and set each berth’s maximum boat length, beam and depth. A limit you leave empty is no limit.', 'calendarista-marina-lite'),
        wp.i18n.__('Guests enter their boat’s size on the map; a berth it will not fit says why and cannot be booked.', 'calendarista-marina-lite'),
        wp.i18n.__('At the desk you can still place a boat on a berth it does not fit: tick the override on the reservation.', 'calendarista-marina-lite'),
      ],
      screen: 'berths',
      screenLabel: wp.i18n.__('Open Berths', 'calendarista-marina-lite'),
    },
    {
      id: 'per-length',
      title: wp.i18n.__('Charge by the metre or foot of boat', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('per metre, per foot, loa, length pricing, tariff, price by length, berth length, minimum length, multihull, catamaran surcharge, bands', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Rates and edit the rate plan.', 'calendarista-marina-lite'),
        wp.i18n.__('Set “Prices are” to per metre (or per foot), per night. Each seasonal price on that plan is then read per unit of length.', 'calendarista-marina-lite'),
        wp.i18n.__('Optional: charge the berth’s length when it is longer than the boat, set a minimum charged length, add a multihull surcharge, or give a seasonal price a length band so longer boats pay a different rate.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('Guests see the charged length and the price per metre or foot in their total.', 'calendarista-marina-lite'),
      screen: 'rates',
      screenLabel: wp.i18n.__('Open Rates', 'calendarista-marina-lite'),
    },
    {
      id: 'feet',
      title: wp.i18n.__('Work in feet instead of metres', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('feet, foot, ft, imperial, metres, unit, units, length unit', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Marinas and edit the marina.', 'calendarista-marina-lite'),
        wp.i18n.__('Set “Lengths in” to Feet. Boat and berth sizes, and a price per length, are then shown and typed in feet.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('Prices are not converted: a price per metre becomes the same number per foot, so check your rates after switching.', 'calendarista-marina-lite'),
      screen: 'properties',
      screenLabel: wp.i18n.__('Open Marinas', 'calendarista-marina-lite'),
    },
    {
      id: 'groups',
      title: wp.i18n.__('Take group bookings for several berths', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('group, groups, several berths, multiple berths, flotilla, cruise in company, club, rally, regatta', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Guests add several berths to their trip on the map and check out once.', 'calendarista-marina-lite'),
        wp.i18n.__('Each berth gets its own add-ons at checkout (shore power on each, parking on one…).', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('A group discount is not automatic yet; adjust the total on the reservation with Edit.', 'calendarista-marina-lite'),
      screen: 'reservations',
      screenLabel: wp.i18n.__('Open Reservations', 'calendarista-marina-lite'),
    },

    // ── the booking page ─────────────────────────────────────────────
    {
      id: 'publish',
      title: wp.i18n.__('Put the booking map on my website', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('website, page, embed, widget, block, shortcode, booking form, book now, publish', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Edit any page and add the “Calendarista Marina Map” block.', 'calendarista-marina-lite'),
        wp.i18n.__('Or paste the shortcode from the Marina map screen anywhere shortcodes work (classic editor, page builders, widgets).', 'calendarista-marina-lite'),
      ],
      screen: 'marina-map',
      screenLabel: wp.i18n.__('Get the shortcode', 'calendarista-marina-lite'),
    },
    {
      id: 'demo',
      title: wp.i18n.__('Try the plugin with a sample marina first', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('demo, sample, example, test data, try, explore, fake bookings, playground, look around', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open the Setup wizard and click “Load the demo marina”. Saltmere Marina appears beside your own marinas, with berths on a map, prices, extras and about ninety bookings.', 'calendarista-marina-lite'),
        wp.i18n.__('Pick it in the marina switcher at the top and try anything — check guests in, move bookings, take payments. The guests are made up and nobody is emailed.', 'calendarista-marina-lite'),
        wp.i18n.__('When you are done, click “Remove the demo marina” on its Dashboard. Only the demo marina is deleted.', 'calendarista-marina-lite'),
      ],
      screen: 'setup',
      screenLabel: wp.i18n.__('Open the Setup wizard', 'calendarista-marina-lite'),
    },
    {
      id: 'preview',
      title: wp.i18n.__('See my booking page the way guests see it', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('preview, test, guest view, check, try, look, mobile, phone, before publishing', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Click “Preview as a guest” at the top of any screen. It opens your marina’s map on your website, with your theme, even before you have published a page.', 'calendarista-marina-lite'),
        wp.i18n.__('Switch between Computer and Phone in the bar at the bottom to see both layouts.', 'calendarista-marina-lite'),
        wp.i18n.__('Everything works as for a guest — prices, extras, checkout. A booking you finish there is real, so cancel it in Reservations afterwards.', 'calendarista-marina-lite'),
      ],
      screen: 'marina-map',
      screenLabel: wp.i18n.__('Open Marina map', 'calendarista-marina-lite'),
    },
    {
      id: 'style',
      title: wp.i18n.__('Make the booking map match my website', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('style, design, colour, color, theme, font, look, brand, dark mode, flat, corners, customise, customize', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Settings → Brand color sets the accent on the map and in every email.', 'calendarista-marina-lite'),
        wp.i18n.__('Select the block in the editor: the Style panel sets a flat or card frame, square corners, light or dark, and its own accent colour.', 'calendarista-marina-lite'),
        wp.i18n.__('Developers can restyle it further with CSS variables (see the documentation).', 'calendarista-marina-lite'),
      ],
      screen: 'settings',
      screenLabel: wp.i18n.__('Open Settings', 'calendarista-marina-lite'),
    },
    {
      id: 'no-map',
      title: wp.i18n.__('Show a simple list instead of a map', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('no map, list, without map, simple, no plan, table', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Select the block and open its Layout panel.', 'calendarista-marina-lite'),
        wp.i18n.__('Switch off “Show the marina map” (or set “Opens in” to List view to keep both).', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('With the shortcode, add map="no" or view="list".', 'calendarista-marina-lite'),
    },
    {
      id: 'plan',
      title: wp.i18n.__('Use my own marina plan and place the berths on it', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('plan, map image, site plan, layout, draw, place berths, drag, background, svg', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Marina map and upload your plan as the background.', 'calendarista-marina-lite'),
        wp.i18n.__('Drag each berth to where it really is, rotate and resize it, then Save map.', 'calendarista-marina-lite'),
      ],
      screen: 'marina-map',
      screenLabel: wp.i18n.__('Open Marina map', 'calendarista-marina-lite'),
    },

    // ── running the marina ─────────────────────────────────────────────
    {
      id: 'channels',
      title: wp.i18n.__('Stop double bookings with another booking site', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('booking site, portal, harbour guide, booking.com, airbnb, ical, sync, channel manager, calendar sync, ota', 'calendarista-marina-lite'),
      status: 'workaround',
      steps: [
        wp.i18n.__('Open Channels. Under Your calendar links, copy each berth’s link into the other booking site.', 'calendarista-marina-lite'),
        wp.i18n.__('Then click Follow a calendar and paste the calendar link each platform gives you for that berth.', 'calendarista-marina-lite'),
        wp.i18n.__('Nights sold elsewhere then show as taken on your map.', 'calendarista-marina-lite'),
      ],
      note: wp.i18n.__('This is iCal calendar sync: platforms check it every few hours, not instantly. Prices are not synced.', 'calendarista-marina-lite'),
      screen: 'channels',
      screenLabel: wp.i18n.__('Open Channels', 'calendarista-marina-lite'),
    },
    {
      id: 'closures',
      title: wp.i18n.__('Close the marina or some berths for a few days', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('close, closed, closure, block dates, maintenance, holiday, out of season, unavailable, flood, private event', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Closed days and click Close days.', 'calendarista-marina-lite'),
        wp.i18n.__('Pick the first and last closed day, then the whole marina or the berths to close, and save.', 'calendarista-marina-lite'),
        wp.i18n.__('Those nights can no longer be booked anywhere. Reservations already on them are not changed: the screen tells you how many there are.', 'calendarista-marina-lite'),
      ],
      screen: 'closures',
      screenLabel: wp.i18n.__('Open Closed days', 'calendarista-marina-lite'),
    },
    {
      id: 'emails',
      title: wp.i18n.__('Change the booking emails', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('email, emails, confirmation, message, template, wording, sender, notification', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Emails, pick the email and edit its subject and text.', 'calendarista-marina-lite'),
        wp.i18n.__('Use the tokens listed there (guest name, dates, plates…); the preview updates as you type.', 'calendarista-marina-lite'),
      ],
      screen: 'emails',
      screenLabel: wp.i18n.__('Open Emails', 'calendarista-marina-lite'),
    },
    {
      id: 'staff',
      title: wp.i18n.__('Give staff access to the front desk', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('staff, employee, reception, front desk, user, access, permission, role', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Open Settings → Roles with access and add the staff role.', 'calendarista-marina-lite'),
        wp.i18n.__('Staff can run reservations, check-in and the map; the email sender and who has access stay owner-only.', 'calendarista-marina-lite'),
      ],
      screen: 'settings',
      screenLabel: wp.i18n.__('Open Settings', 'calendarista-marina-lite'),
    },
    {
      id: 'another-marina',
      title: wp.i18n.__('Add a second marina', 'calendarista-marina-lite'),
      keywords: wp.i18n.__('second marina, another harbour, new property, multiple marinas, two sites', 'calendarista-marina-lite'),
      status: 'yes',
      steps: [
        wp.i18n.__('Run the Setup wizard again — it adds a new marina and leaves the others alone.', 'calendarista-marina-lite'),
        wp.i18n.__('Switch between marinas with the selector at the top of this admin.', 'calendarista-marina-lite'),
      ],
      screen: 'setup',
      screenLabel: wp.i18n.__('Open the Setup wizard', 'calendarista-marina-lite'),
    },
  ];
}

/** Lowercase, strip accents — so "séjour" matches "sejour". */
export function fold(text: string): string {
  return text
    .toLowerCase()
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '');
}

/** Filler words that say nothing about the task (English; other languages simply match less). */
const STOPWORDS = new Set(['a', 'an', 'the', 'on', 'one', 'in', 'of', 'to', 'for', 'my', 'i', 'how', 'do', 'can', 'is', 'it', 'and', 'or', 'with', 'at', 'per', 'we', 'our', 'me', 'want', 'set', 'up', 'get', 'make', 'have', 'does', 'this', 'that']);

/** "vehicles" → "vehicle", "berths" → "berth": enough stemming for short recipe texts. */
function stem(word: string): string {
  if (word.length > 4 && word.endsWith('es')) return word.slice(0, -2);
  if (word.length > 3 && word.endsWith('s')) return word.slice(0, -1);
  return word;
}

/**
 * Rank recipes for a query the way people actually ask: filler words are
 * dropped, plurals match singulars, and a recipe need not contain EVERY word
 * — "shore power on a mooring buoy" must find the vehicle recipes, which
 * an all-words rule did not. Recipes matching more of the words rank first;
 * title and keyword hits outweigh hits in the steps. At least half of the
 * meaningful words must match, so a long question still filters.
 * An empty query returns everything in order.
 */
export function search(all: Recipe[], query: string): Recipe[] {
  const words = fold(query)
    .split(/[^\p{L}\p{N}.]+/u)
    .filter((w) => w.length > 1 && !STOPWORDS.has(w));
  if (words.length === 0) return all;
  const needed = Math.max(1, Math.ceil(words.length / 2));
  const scored = all
    .map((recipe) => {
      const head = fold(`${recipe.title} ${recipe.keywords}`);
      const body = fold(`${recipe.steps.join(' ')} ${recipe.note ?? ''}`);
      let matched = 0;
      let score = 0;
      for (const word of words) {
        const root = stem(word);
        if (head.includes(word) || head.includes(root)) {
          matched++;
          score += 3;
        } else if (body.includes(word) || body.includes(root)) {
          matched++;
          score += 1;
        }
      }
      return { recipe, matched, score };
    })
    .filter((row) => row.matched >= needed);
  scored.sort((a, b) => b.matched - a.matched || b.score - a.score);
  return scored.map((row) => row.recipe);
}
