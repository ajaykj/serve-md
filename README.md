# Serve Markdown

A WordPress plugin that serves clean Markdown versions of your content to AI agents and crawlers.

![Version](https://img.shields.io/wordpress/plugin/v/serve-md?label=version&color=orange) ![WordPress](https://img.shields.io/wordpress/plugin/wp-version/serve-md?label=requires%20WordPress&color=blue) ![Tested up to](https://img.shields.io/wordpress/plugin/tested/serve-md?label=WordPress&color=blue) ![PHP](https://img.shields.io/wordpress/plugin/required-php/serve-md?label=PHP&color=777BB4) ![Active installs](https://img.shields.io/wordpress/plugin/installs/serve-md?label=active%20installs&color=brightgreen) ![License: GPL-3.0](https://img.shields.io/badge/License-GPL--3.0-green)

**[Download from WordPress.org](https://wordpress.org/plugins/serve-md/)**

## Overview

AI agents from OpenAI, Anthropic, Google, Perplexity, and others are crawling the web constantly. They read your content not to index it for a search results page, but to understand it — so they can answer questions, summarize topics, and generate responses. These AI consumers don't care about your CSS or JavaScript. What they want is your content: clean, structured, and easy to parse.

Serve Markdown adds three access methods to your WordPress site so AI crawlers get exactly that. Every Markdown response includes YAML frontmatter with structured metadata — title, author, date, categories, tags, featured image — followed by your post content converted from WordPress HTML to clean Markdown. Zero configuration required: install, activate, and it works.

## Features

- **Content Negotiation** — Responds with Markdown when a request sends `Accept: text/markdown`
- **.md URLs** — Append `.md` to any post or page URL to get the Markdown version
- **Auto-discovery** — Adds `<link rel="alternate" type="text/markdown">` to every page head
- **Frontmatter** — YAML metadata block with configurable fields on every response
- **Crawler Log** — Identifies and logs AI bot requests with per-bot dashboard
- **Admin Controls** — Toggle features, choose post types, exclude categories/tags, map custom fields

## Requirements

- WordPress 6.5+
- PHP 8.1+

## Installation

1. Download `serve-md.zip` from the [latest release](https://github.com/ajaykj/serve-md/releases/latest) and upload it in **Plugins > Add New > Upload Plugin**, or upload the `serve-md` folder to `wp-content/plugins/`
2. Activate the plugin in **Plugins > Installed Plugins**
3. Visit **Settings > Serve Markdown** to review defaults
4. Test by appending `.md` to any published post URL

## Changelog

### 1.0.1

- Tested with WordPress 7.2.
- Fixed: `.md` URLs for pages and custom post types redirected to the HTML page instead of returning Markdown.
- Markdown served through the `Accept` header is marked uncacheable, so caches that ignore `Vary` (WordPress.com, many CDNs) can no longer serve it to browsers at the HTML URL.
- Responses send `Vary: Accept` when content negotiation is on.
- Jetpack share buttons, likes, and related posts are left out of the Markdown.
- Ordered lists keep their numbering, nested lists are indented, quotes keep paragraph breaks, and captions sit on their own line.
- Better Markdown for Details, Accordion, Tabs, Math (TeX), Playlist, File, Audio, Video, embeds, Verse, Preformatted, Buttons, and Social Icons.
- The settings page opens on the Crawler Log tab, now the first tab.

### 1.0

Initial release.

## License

GPL-3.0-or-later — see [LICENSE](LICENSE) for the full text.
