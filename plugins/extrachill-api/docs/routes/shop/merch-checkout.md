# Buy now merch checkout

`POST /wp-json/extrachill/v1/shop/checkout`

Public, no account required. Turnstile is checked first, followed by the shared
per-client public-write limiter (`merch-checkout`, default 5/minute; filter
`extrachill_api_merch_checkout_rate_limit`). Missing security support fails closed.

Body: `{product: integer, variation?: integer, size?: string (max 100),
quantity?: integer (1–10, default 1), email?: string, return_url?: string,
turnstile_response: string}`. A variable (sized) product needs `variation` or
`size`, or the request fails with `size_required` (400). `return_url` must be a
page on an Extra Chill network host; cancelling checkout returns there instead of
the cart.

Returns `{checkout_url, session_id}`. Redirect the buyer to `checkout_url`, a
Stripe hosted checkout that collects the shipping address for physical products.
Out of stock and seller payments unavailable return 409.

The route has Shop site affinity and invokes Shop's hidden
`extrachill/start-merch-checkout` ability locally. That ability creates a pending
order for the one product, adds the flat shipping line unless the product ships
free, and starts checkout through the same merch Session builder as the cart, so
fees, the shipping hold and seller routing match. The signed Connect webhook marks
the order paid and copies the collected shipping address onto it.
