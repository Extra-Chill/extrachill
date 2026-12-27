# Journey: studio-new-contributor

A single-scenario fixture user (not a persona): Jamie Rivera, a new
`extra_chill_team` member with no explicit grants who has never used
WordPress. Walks Studio's first day end to end; screenshots are the main output.

- `seed.php` adds one published article with 37 first-party visits, so the
  Network tab has something of Jamie's to show.
- `grade.php` checks the stored agreement, that the article was saved exactly once
  as pending, and that a title with no body was not submitted.
- Edit `build-journey.py`, then run it to regenerate `journey.json`.
