# musician-builds-tabbed-page

Exploratory self-serve journey. With `link_page_tabs` opened to everyone (the
fixture mu-plugin raises the ceiling to `public`), a brand-new musician who is
not on the team, with no shows, products, or coverage, tries to build a
Links / Shows / Shop / News Link Page from the editor alone.

It answers one question: if tabs were open to everyone today, where does an
ordinary musician get stuck? Screenshots and DOM snapshots at each step are
the main output; `grade.php` records which paths completed and dumps the
stored tabs and sections.

Not in the nightly regression set. Run it with `workflow_dispatch` on
`journeys.yml`, `journeys: ["musician-builds-tabbed-page"]`.

| Step | What the musician does |
| --- | --- |
| `create-artist-and-page` | Create the artist and Link Page through the normal doors. |
| `layout-first-look` / `layout-mobile-first-look` | Open Layout and the add-tab menu, desktop and phone. |
| `build-tabs-from-suggestions` | Add Links, Shows, Shop, News from the suggestions. |
| `inspect-tabs-and-sources` | Look at each tab in the editor; open the source picker and the RSS form. |
| `connect-blog-without-feed-url` | Paste a Bandcamp URL into the RSS form. |
| `find-how-to-sell` | Start at the Shop tab and try to find where merch gets listed. |
| `public-*` | The page fans see, each tab, desktop and phone. |
