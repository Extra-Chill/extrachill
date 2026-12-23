# Ticket sales totals

| Route | Ability |
|---|---|
| `GET /wp-json/extrachill/v1/shop/tickets/sales-totals` | `extrachill/get-seller-ticket-sales-totals` |

A thin adapter over the `extrachill-shop` ability. Name the seller with `seller_type` (`artist` | `venue` | `promoter`) and `seller_id`. The ability requires finance authority on the seller (`extrachill_shop_can_manage_seller()`), the same rule as [Stripe Connect](stripe-connect.md).

The Tickets tab in Venue Settings (and the promoter and artist equivalents) gets these totals together with payout status from [Ticket finances](ticket-finances.md). `/extrachill/v1/shop/` routes run on Shop through route affinity.

```bash
curl "https://shop.extrachill.com/wp-json/extrachill/v1/shop/tickets/sales-totals?seller_type=venue&seller_id=12" \
  -H "X-WP-Nonce: $NONCE"
```

```json
{
  "events": [
    {
      "event_id": 901,
      "totals": [
        {
          "currency": "usd",
          "orders": 2,
          "gross_minor": 4720,
          "fees_minor": 400,
          "refunds_minor": 0,
          "net_minor": 4320,
          "card_fees_paid_by_seller": true
        }
      ]
    }
  ]
}
```

Totals come from the ticket orders paid to the seller: paid, completed, disputed and refunded orders. Unpaid checkouts are left out. Each show has one entry per currency charged.

- `gross_minor`: what buyers paid, service fees included.
- `fees_minor`: Extra Chill's application fees. A refunded order's fee is returned, so it counts as 0.
- `refunds_minor`: money returned to buyers.
- `net_minor`: `gross_minor − refunds_minor − fees_minor`.
- `card_fees_paid_by_seller`: Stripe takes its card processing fee from the seller's payout on top of `net_minor`. Shop does not record that fee.
