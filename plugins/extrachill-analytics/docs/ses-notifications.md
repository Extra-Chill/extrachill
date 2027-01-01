# SES delivery notifications

`email_sent` still means the SMTP sender accepted the message. **Delivered means the receiving server accepted it, not inbox placement.** Bounce and complaint notifications are separate outcomes. Sendy's bounce handling is unchanged.

## Enable in AWS and WordPress

1. In the AWS console, select **US East (N. Virginia), us-east-1**. In Amazon SES → **Configuration sets**, create `extrachill-wordpress` (or choose another name).
2. In Amazon SNS → **Topics**, create a **Standard** topic named `extrachill-ses-outcomes`. Copy its ARN. Use signature version 2 if available; the endpoint verifies both versions. In the topic access policy, allow `sns:Publish` on this topic ARN to the service principal `ses.amazonaws.com`, conditioned on `aws:SourceAccount` matching your account ID and `aws:SourceArn` matching `arn:aws:ses:us-east-1:<account-id>:configuration-set/extrachill-wordpress` (substitute your configuration-set name). Don't share the topic with other publishers.
3. In SES, open the configuration set → **Event destinations** → **Add destination**. Select **Delivery**, **Bounce**, and **Complaint**, choose **Amazon SNS**, select the new topic, and enable the destination.
4. After deploying Analytics, API, and Events, configure `EXTRACHILL_SES_TOPIC_ARN` with the exact topic ARN and `EXTRACHILL_SES_CONFIGURATION_SET` with the configuration-set name in `wp-config.php`. Alternatively set network options `extrachill_ses_topic_arn` and `extrachill_ses_configuration_set`; constants take precedence. No topic means the endpoint rejects all requests; no configuration set means no headers are added.
5. In SNS, open the topic → **Create subscription** → protocol **HTTPS**. The endpoint **must** be `https://events.extrachill.com/wp-json/extrachill/v1/analytics/ses-notifications`. Leave raw message delivery **off** so the signed SNS envelope is preserved. Verify the subscription transitions to **Confirmed**. The digest listener is in `extrachill-events`, active on `events.extrachill.com` and inactive on `extrachill.com`; using the latter would store outcomes without updating signup requests.
6. Through the deployed WordPress mail path (not a separate SES console send), send individual messages to `success@simulator.amazonses.com`, `bounce@simulator.amazonses.com`, and `complaint@simulator.amazonses.com`. Run `wp extrachill email lookup <address>` for each. Check for delivered, permanent bounce, and complained respectively, and compare `message_id` to the corresponding `email_sent` row. Verify `wp extrachill email status` and, for a digest confirmation sent through the same path, `wp extrachill events digest-requests --by-provider --url=events.extrachill.com --user=admin`.

Live SES was not exercised during development. The simulator check is a deployment verification step.

## Matching and retention

Analytics joins sends and outcomes via the random `ec_message_id` SMTP tag. In the queued worker, `wp_mail_succeeded` leaves a one-use, in-memory send receipt. Events accepts the receipt only if the recipient hash and the fingerprint of the per-send confirmation token match the queued request. The token and its fingerprint never go in the SES tag or analytics records. Events saves the tag to the city ledger and immediately replays already-stored outcomes for that tag and account. Later notifications use the same exact match. Two city requests for one address are independent; there is no send-time guessing or backfill for untagged legacy mail. Outcomes without a matching tagged request remain analytics-only.

A complaint outranks a permanent bounce, which outranks delivery. Transient bounces do not block reminders. A newly accepted send clears delivery or transient bounce for the previous send but preserves a complaint or permanent bounce. The outcome remains separate from the send status.

SNS MessageId deduplication lasts while the analytics row is retained. The normal 30-day email analytics retention and export/erasure apply. Only bounded SMTP reply codes are stored, not the provider's free-text diagnostics or plaintext addresses. The provider summary groups masked email domains; it does not infer providers for custom domains or exclude suspected bots.

## Rollback

Unset `EXTRACHILL_SES_CONFIGURATION_SET` and remove any `extrachill_ses_configuration_set` network option. WordPress immediately stops adding SES headers to new sends. Leave the topic ARN and subscription enabled to drain in-flight notifications, then disable/remove the new event destination and subscription if desired. Do not alter Sendy settings.
