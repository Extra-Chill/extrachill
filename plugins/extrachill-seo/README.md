# Extra Chill SEO

## Version 0.6.1

Network-activated plugin.

Lean SEO plugin for the Extra Chill Platform, replacing Yoast SEO with code-first meta tags, structured data, and robots directives.

## Documentation

- [Abilities reference](docs/abilities.md) — inputs, outputs, permissions, transports, and side effects.

## Requirements

- WordPress 6.0+
- PHP 8.1+
- WordPress Multisite

## Installation

- Network-activate this plugin.
- Verify SEO output on key pages.

## Features

- **Meta Tags**: Title, description, canonical
- **Open Graph**: Facebook, LinkedIn sharing
- **Twitter Cards**: X/Twitter sharing
- **Structured Data**: WebSite, Organization, Article, BreadcrumbList, WebPage schemas
- **Robots**: Smart noindex for search results and date archives
- **Agent discovery**: `/llms.txt` on the main, Link Pages, and Events sites, with links to the MCP server and its discovery card. The Events version also explains how to list a show for free.

Plugins can extend the Markdown with the `extrachill_seo_llms_txt` filter. It receives the complete document and the site key (`main`, `link_pages`, or `events`). Return the updated document as a string.

## Configuration

SEO rules are code-defined (based on WordPress page context) with a small set of network settings for required integrations.

### Network Settings

In Network Admin, open the SEO settings page under the existing Extra Chill multisite menu:

- **Default OG Image**: Fallback `og:image` when a post has no featured image
- **IndexNow Key**: When set, the plugin pings IndexNow on publish/unpublish/delete and on published post updates. You must also host `/{key}.txt` as a static file at the domain root.

## License

GPL v2 or later
