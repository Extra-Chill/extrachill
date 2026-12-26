# Studio review article

## GET /blog/studio-review/{id}

**Source:** `inc/routes/blog/studio-review.php`. **Permission:** `ec_blog_can_read_studio_review()`: the request runs on the main site and the user may review submissions there (401 or 403 `rest_forbidden`). **Parameters:** `id`, the post ID in the path.

Renders one pending team article with the main site's content filters. Studio's review tab reads it over a cross-site request.

**Owner:** `ec_blog_read_studio_review()` in `extrachill-blog`. **Response:** `{content, featured_image, categories, tags}`; content is filtered HTML, and categories and tags are names. A post outside the pending team queue returns `submission_not_found` (404).

The route is registered only where Blog is active, which is the main site. Site affinity: `main`.
