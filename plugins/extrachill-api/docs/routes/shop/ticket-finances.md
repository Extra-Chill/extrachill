# Ticket finances

| Route | Ability |
|---|---|
| `GET /wp-json/extrachill/v1/shop/tickets/finances` | `extrachill/get-seller-ticket-finances` |

A thin adapter over the `extrachill-shop` ability. Name the seller with `seller_type` (`artist` | `venue` | `promoter`) and `seller_id`. The ability requires finance authority on the seller, the same rule as [Stripe Connect](stripe-connect.md) status; anyone else gets `cannot_manage_seller` (403).

It returns payout status and ticket sales totals together. The Tickets tab in Venue Settings (and the promoter and artist equivalents) calls it once after it loads the sales list, so a slow Shop never holds the list up. `/extrachill/v1/shop/` routes run on Shop through route affinity.

```bash
curl "https://shop.extrachill.com/wp-json/extrachill/v1/shop/tickets/finances?seller_type=venue&seller_id=12" \
  -H "X-WP-Nonce: $NONCE"
```

- `payout_status`: the same object as `GET /shop/stripe-connect/status` ([Stripe Connect](stripe-connect.md)).
- `sales_totals`: the same object as `GET /shop/tickets/sales-totals` ([Ticket sales totals](ticket-sales-totals.md)).

If one part fails, the response is still 200. That key holds an error and the other part is unaffected:

```json
{
  "payout_status": {
    "error": { "code": "stripe_status_check_failed", "message": "Could not reach Stripe." }
  },
  "sales_totals": { "events": [] }
}
```
