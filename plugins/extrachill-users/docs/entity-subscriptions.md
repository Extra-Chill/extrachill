# Entity Subscriptions

Entity subscriptions are private, network-wide preferences for purpose-specific identities registered by feature plugins. The generic layer defines no entity identities and never returns subscriber counts.

## Consumer abilities

Authenticated users manage only their own records through:

- `extrachill/entity-subscribe`
- `extrachill/entity-unsubscribe`
- `extrachill/entity-subscription-status`

`extrachill/resolve-entity-subscription-recipients` is a non-REST ability restricted to network administrators. Runtime producers use the private PHP contract below instead.

Every input includes `entity_type`, `taxonomy`, and `slug`. A feature must register its bounded identity through `extrachill_users_entity_subscription_entities`; unregistered identities fail closed.

## Producer contract

Feature-owned producers must register their own stable producer identifier through `extrachill_users_entity_subscription_producer_authorized`. They then call `extrachill_users_entity_subscription_recipients( $producer, $entity_type, $taxonomy, $slug )` and pass the returned IDs to `ec_users_notify_with_receipts()` with that producer identifier and a producer-owned stable idempotency key. Producers must treat `inserted` and `existing` as successful delivery and retry only `failed` recipients with the same key.

Recipient resolution is a private PHP contract, not a REST ability, and only returns unique user IDs. It is denied until the producer authorizes itself through the filter. Producers must not log, render, or count recipients. For normal bell notifications, use the default `notification` delivery; the notification substrate applies the user's digest-email preference when it sends email. Producers that directly deliver email must pass `email`, which excludes users who disabled notification emails.

## Aggregate counts

`extrachill_users_entity_subscription_counts( $producer, $entity_type, $taxonomy, $since = null )` is the counts-only demand reader. It validates the identity and requires the same producer authorization as `extrachill_users_entity_subscription_slugs()` (the filter sees a slugless entity and the `notification` delivery). It returns `[ 'total' => [ slug => subscribers ], 'new' => [ slug => subscribers ] ]`, sorted by slug, where `subscribers` is `COUNT(DISTINCT user_id)`. `new` counts rows created at or after `$since` (a UTC MySQL datetime or Unix timestamp) and is empty when `$since` is omitted. It never returns user IDs.
