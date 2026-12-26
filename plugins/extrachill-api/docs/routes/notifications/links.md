# Notification links

Paths are relative to `/wp-json/extrachill/v1`; source files are under `inc/routes/notifications/`. These are links people follow from notification cards and emails, so all three are public GET routes: the signed token in the URL authorizes the write, and no login or nonce is needed. They have no site affinity and work on every site.

**Owner:** `extrachill-users` mints the links and handles them, in `inc/notifications/read-redirect.php` and `inc/notifications/unsubscribe.php`. The route files only declare the URLs and arguments.

## GET /notifications/read

**Source:** `read.php`. **Parameters:** `token` string, optional `to` URL.

Marks one notification read, then redirects (302) to `to`. A `to` outside the network's allowed hosts falls back to the community notifications page. A missing, invalid or expired token changes nothing and still redirects.

## GET /notifications/read-all

**Source:** `read.php`. **Parameters:** `token` string, optional `to` URL.

Marks all of the user's notifications read, then redirects like `/notifications/read`.

## GET /notifications/unsubscribe

**Source:** `unsubscribe.php`. **Parameters:** `token` string.

Turns off notification digest emails for the token's user and prints an HTML confirmation page. A missing, invalid or expired token prints an HTML error page and changes nothing.
