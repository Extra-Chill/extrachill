# Blog Homepage

The extrachill.com homepage is a router to the whole network: what people come for first, then the parts we want them to find. It gives no single site the whole page.

## Files

- `inc/home/homepage-hooks.php`: renders the page on the theme's `extrachill_homepage_content` action, loads `assets/css/home.css`, and sets the search description.
- `inc/home/homepage-queries.php`: reads the content and prints tracked links.
- `inc/home/templates/router.php`: the page.
- `inc/core/nav.php`: hides the Latest/Interviews/Reviews bar here, because the page links to every section itself.

## Sections

| Section | Content | Source |
|---|---|---|
| Shows tonight | Three shows that have not started, each from a different city | `events-tonight` projection |
| Community | Latest three topics, replies and comments | `extrachill_get_community_activity_items()` |
| Stories | Latest three interviews and live reviews with a photo | Local posts |
| Free tools | One each for fans, artists, and venues and bands | `extrachill_blog_get_home_tools()` |
| News | Latest three News Wire stories | `wire-recent-activity` projection |
| Bottom links | Artists, Shop, Newsletter, Docs, About | Static |

A signed-in member's saved Local Scene leads the shows when it has one tonight. The homepage never asks for a location; "Find shows near you" opens the Events site's Near Me page, which does.

Rendering makes no HTTP request. Projections are described in extrachill-network's `docs/owner-projections.md`. A cold projection shows the card with one line of text and its links.

## Caching

The Events site rebuilds tonight's shows hourly and purges the cached homepage when they change. Shows that have started are also dropped at render.

## Click tracking

Every link has a `data-ec-track` name starting with `home-` and the placement `homepage`. Links to other sites also carry the network bridge tags.

## Styling

`home.css` lays out the page with the theme's tokens. City badges are the shared taxonomy badges.
