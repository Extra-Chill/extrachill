# Paid tickets

Events owns offers and passes; Shop owns checkout, fee calculation, refunds, and seller settlement. The venue or promoter is seller of record, prices are tax-inclusive, and the seller is responsible for tax.

## Abilities

- `extrachill/get-event-ticket-offer`: public offer lookup by event slug or numeric ID. If the show is cancelled, it returns `cancelled: true`, `enabled: false`, and `sale_open: false`.
- `extrachill/get-event-ticket-seller`: service-only lookup by numeric event ID for Shop's refund and report permission checks. Returns the seller reference even for unpublished events.
- `extrachill/issue-ticket-passes`: service-only, quantity 1–10, name, email, idempotency key, Checkout Session `order_reference`, and `payment_reference`. Returns `issued` with code/URL pairs, or `sold_out` or `show_unavailable` with no passes, plus `emails_failed`: how many pass emails could not be queued on this call. For a show still accepting fulfilment, replaying a successful key returns the original passes without another email (`emails_failed` 0). Conflicting reuse returns 409.
- `extrachill/get-ticket-order-status`: service-only lookup by `order_reference`, with per-pass status, `any_redeemed`, and `refundable`.
- `extrachill/revoke-ticket-passes`: service-only, `order_reference` and `reason`. Revokes active passes atomically, or returns `ticket_already_redeemed` (409) without revoking any when a pass has been checked in. The reason (`dispute`, `seller_refund`, `stripe_refund`) is stored on each revoked pass as `revoke_reason`. A `dispute` revocation also emails the seller's finance owners.
- `extrachill/restore-ticket-passes`: service-only, `order_reference`, `reason` (only `dispute`), and an optional buyer `email`. Reactivates only the order's passes whose `revoke_reason` matches, keeping each pass code, so the buyer's existing pass scans again. Passes revoked for any other reason, or before reasons were recorded, stay revoked. Capacity isn't re-checked: the buyer paid for those spots. With an email, each restored pass is sent again with the normal pass email under a "works again" subject. Returns `{ restored }`; a replay restores and emails nothing. Shop calls it when a ticket dispute is won.
- `extrachill/resend-ticket-pass-emails`: service-only, `order_reference` and the buyer `email`. Emails each of the order's active passes again with the normal pass email; revoked and checked-in passes are skipped. Returns `{ emailed, failed }`. Not idempotent: every call sends. Shop calls it from its reconciliation job for orders whose issuance reported `emails_failed`, until nothing fails.

Offer settings are exposed by set/get-event-perk and the ticket setup page (`/guest-list/tickets/`, extrachill#2231), which the Venue Settings Tickets tab links to; neither guest list screen shows them. Changing the seller requires both event-management authority and the existing commerce seller finance check. Quantity zero uses perk capacity; a positive quantity additionally caps paid passes. Active and redeemed passes consume capacity; revoked passes do not.

## Cancellation and late payments

Cancelling a show's ticket sales records a persistent cancellation before asking Shop to refund paid orders. The ordinary ticket settings cannot reopen a cancelled show. An `EventCancelled` status in the event details also closes checkout and blocks pass issuance. It does not change the stored offer or trigger the seller's bulk refund workflow. If the event status is corrected, it no longer blocks sales; a seller's recorded cancellation still does. Stripe Checkout Sessions already open are not actively expired: if one is paid after cancellation, or while the show is unpublished or ticket sales are disabled, Shop refunds the payment rather than issuing passes. It revokes any passes from a prior incomplete attempt before refunding, without overriding a check-in. Sales closing at the scheduled end of a show does not by itself prevent fulfilment.

## Currency

Every amount (`ticket_price_minor`, `price_minor`, `amount_off_minor`, Shop's `*_minor` fields) is an integer in the currency's smallest unit, the same unit Stripe's `unit_amount` uses: cents for USD, whole yen for JPY. The number of decimal places comes from one helper, `ec_currency_exponent()` in [`extrachill-network/inc/commerce/currency.php`](../../extrachill-network/inc/commerce/currency.php) (0 for zero-decimal currencies such as JPY and KRW, 3 for BHD, JOD, KWD, OMR and TND, 2 otherwise). The ticket setup form, the checkout page and price preview, schema.org offers, the show report, the venue Tickets tab and Shop's WooCommerce orders and refunds all convert with it, so a ¥2,000 ticket is entered as 2000, charged as 2000 and recorded as a ¥2,000 WooCommerce total.

## Ticket types and codes

The offer meta can carry `ticket_types` (up to 10: `id`, `name`, `price_minor`, `quantity`, `hidden`) and `ticket_codes` (up to 50: `code`, `percent_off` 0–99 or `amount_off_minor`, `max_uses`, `ticket_types`). Shared rules live in [`TicketTypes.php`](../inc/Abilities/TicketTypes.php).

- **Legacy offers need no migration.** An offer with no types reads as one `general` "General admission" type at `ticket_price_minor`. Passes and orders with no type count as `general`.
- **`ticket_price_minor` follows the cheapest public type** whenever types are saved, so schema.org offers and "from" prices stay right.
- **Type quantity caps one type**; show quantity (or perk capacity) still caps everything. Fulfilment enforces both under the capacity lock (`RsvpPassesTable::issue_tickets()` with `ticket_type` and the type quantity). A type removed after payment still issues, capped only by the show.
- **Hidden types** are only listed by the offer when the entered code applies to them. `get-event-perk` strips codes and hidden types for anyone who can't manage the event.
- **Codes** are upper-cased and matched in constant time. A code with neither discount is an access code. Empty `ticket_types` means every public type. Codes are revalidated whenever types change, so removing a type a code names is refused instead of widening the code. A code can't bring a price to zero at checkout; free entry goes through the guest list.
- **Code use limits** are enforced by Shop, which counts paid and holding orders that used the code.

## Deployment

Configure `EXTRACHILL_EVENTS_TICKET_SERVICE_ASSERTION_KEYS` (key ID to secret map), or the `extrachill_events_ticket_service_assertion_keys` filter. Network target grants are restricted to POST on the exact service ability run routes (seller lookup, issue, status, revoke, restore, sales record, seller notification, pass email resend), service ID `extrachill.events.tickets`, and scope `extrachill/events:tickets`. Shop must register matching source grants and use Network-signed assertions. Normal users, including administrators, cannot invoke fulfillment directly.

Schema version 10 adds the nullable `ticket_type` column. Schema version 9 adds the nullable `revoke_reason` column. Schema version 7 adds nullable payment references and indexes through the existing dbDelta installer. The schema version is independent of release versions. Paid issuance uses the existing event-capacity named lock plus a key-specific lock and an InnoDB transaction. Refund revocation locks order rows so a concurrent check-in cannot slip between the redeemed guard and revocation.

## Tests

Ticket and guest list tests run on real WordPress and MySQL in the `managed-wordpress` suite (`phpunit-managed.xml.dist`): `homeboy review test extrachill-events`. Two connections competing for the same lock and deployed cross-site signatures still require integration verification.
