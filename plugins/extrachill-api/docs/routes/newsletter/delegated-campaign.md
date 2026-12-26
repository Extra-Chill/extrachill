# Newsletter delegated campaign handoff

## POST /newsletter/internal/delegated-campaign

**Source:** `inc/routes/newsletter/delegated-campaign.php`. **Permission:** a valid `token`, signed with `extrachill_sign()` for the purpose `newsletter.delegated-campaign.execute` and good for 60 seconds. Without one the request is refused (`rest_forbidden`, 401, or 403 when signed in).

This is an internal route. A delegated task on another site calls it over HTTP, so that Newsletter runs the campaign on its own site. Don't call it from a browser or an app.

**Parameters (JSON body):** `token` string. It carries the campaign `input` and `operation_ref`; nothing else in the request is used.

**Owner:** `extrachill_newsletter_receive_delegated_campaign()` in `extrachill-newsletter`. **Response:** the campaign result, including `status`, `record` and `error_code`. A signed token with a malformed `operation_ref` returns `newsletter_campaign_forbidden` (403).

The route is registered only on the Newsletter site. Site affinity: `newsletter`.
