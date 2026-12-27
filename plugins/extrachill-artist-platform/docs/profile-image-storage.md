# Profile image attachment IDs

The artist profile and its Link Page each own their displayed title and image.
Attachment IDs are local to one WordPress site, not network-wide.

- `extrachill/update-artist.profile_image_id` uses the **artist site's** media
  library.
- `extrachill/save-link-page-settings.profile_image_id` and the corresponding
  field on `extrachill/artist-update-links` use the **Link Page storage site's**
  media library. `0` clears the image on both sites.
- The Link Page editor uploads its image into the Link Page storage site.

The artist title, bio and image are copied to the Link Page once, at creation.
Later artist saves do not change them; they sync schema type and URL only. The
one exception is the first bio: when a profile that had no bio gets one and the
Link Page has none, the bio is copied to the page. A bio already on the page is
never overwritten.

Cross-site image copies store
`_ec_source_attachment = <source-blog-id>:<source-attachment-id>` on the copy.
Reverse saves use the same mapping and resolve an originating attachment rather
than copying it back again. Repeated materialization reuses the existing copy.
Copies have their own files and generated WordPress image metadata. Old copies
are retained because they may be referenced elsewhere.

Migrated images are adopted without changing the page's attachment ID only when
the source and destination files have identical SHA-256 hashes. An ID collision
or matching title is never sufficient. Missing/unreadable source files return an
error rather than writing a foreign ID. This implementation requires local,
readable source media files; offloaded media must expose a readable local file.
