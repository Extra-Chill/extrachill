# Studio My Articles

`GET /wp-json/extrachill/v1/studio/my-articles?page=1` returns 20 main-site posts per page, newest first. It requires Studio access and uses the signed-in user as the primary author, ignoring any `author` parameter.

The response contains `articles` and `has_more`. Each row has an `id`, `title`, `status_label`, and `date` formatted using the main site's settings. Only published rows include a live `url` and the all-time `views` counter.

The Studio proxy calls `GET /wp-json/extrachill/v1/blog/studio-my-articles` as the same user. That route only serves requests on the main site and applies the same Studio access and authorship checks.
