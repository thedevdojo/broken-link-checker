# Broken Link Checker

A first-party [DevDojo](https://devdojo.com) plugin. It finds every link, picture, file and `#section` on your site that leads nowhere, and lets you fix each one where it is written.

![The Broken Link Checker listing what it found](screenshots/checker.png)

## What it checks

DevDojo compiles every page of your draft and reads it the way a visitor is served it, so links that come from layouts, components and CMS data are all covered.

| Kind | Broken when |
| --- | --- |
| **Page** | The site has no page at that address, and no redirect for it. |
| **File** | A picture, script, stylesheet or download isn't in the site. |
| **Section** | The page has no element with that `#id`. |
| **Other website** | It answers 404 or 410, or its name doesn't exist. A site that times out or turns the check away is listed apart, as *couldn't be checked*. |

A dead link in the header counts as one problem, not one per page. The list says every page that carries it.

## Fixing

- **Change to …**: when the site has something close (`/about` for `/abuot`, `#pricing` for `#pricng`), one click rewrites the link in every file that spells it. Each changed file gets an undo point.
- **Edit Link**: type the new address yourself.
- **Add Redirect**: for a page that's gone, send its old address on to a new one. It works at once, on the draft and the live site.
- **Ask the Agent to Fix**: hand the ticked links to the AI as one request.

## Installing

In DevDojo, open a site, then **menu › Plugins › Browse Plugins…** and choose **Add to Site**. Each site adds plugins separately. Removing the plugin keeps the fixes and redirects it made.

![Browse Plugins](screenshots/browse.png)

Once it's added, it's under **Plugins** in the menu and in search.

![The Plugins menu](screenshots/menu.png)

## What it can do

DevDojo shows these permissions before the plugin is added:

| Permission | Why |
| --- | --- |
| `site:read` | To read every page of the draft as a visitor gets it. |
| `site:write` | To change a link where it is written, when you ask. |
| `redirects:write` | To send an old address on to a new one, when you ask. |
| `network` | To check that links to other websites still answer. |

## How a DevDojo plugin is put together

This repo is the reference for how plugins are published:

- **`devdojo.plugin.json`** is the manifest: `id`, `name`, `version`, `tagline`, `description`, `author`, `category`, `icon`, `readme`, `permissions` (each an `id` DevDojo knows and the `reason` this plugin needs it) and `contributes` (what it adds to the editor).
- **`icon.svg`** is a self-contained SVG, under 50 KB.
- **Releases are tags.** DevDojo runs a plugin at a pinned tag, `v` plus the manifest's `version` (`v1.0.0`), never at the head of `main`. `php artisan plugins:sync` fetches each listed plugin at its tag, validates the manifest and keeps a copy. A new version ships by tagging a release and moving the pin.

> **Where the code lives, for now:** the scanner and fixer run inside DevDojo itself (the compiled-page reader, the safe external-link prober and the in-place rewriter), and the panel is part of the editor. This repo holds the manifest, icon and docs. When the plugin runtime lands, the checker's logic and panel move here, calling DevDojo's host APIs.

## License

MIT
