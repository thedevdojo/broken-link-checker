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

## Writing a DevDojo plugin

This repo is the reference plugin. Everything the checker does lives here: DevDojo's core has no
link-checking code. Adding the plugin to a site turns it on; removing it turns it off.

A plugin is a GitHub repo with four parts:

```
devdojo.plugin.json      the manifest
icon.svg                 a self-contained SVG, under 50 KB
backend/src/*.php        its server side, run inside DevDojo     (optional)
frontend/dist/plugin.js  its editor side, one ES module           (optional)
```

### The manifest

```json
{
  "manifest": 1,
  "id": "hello-world",
  "name": "Hello World",
  "version": "1.0.0",
  "tagline": "The smallest plugin there is.",
  "description": "Says hello. A starting point for your own plugin.",
  "author": { "name": "You", "url": "https://example.com" },
  "category": "Example",
  "icon": "icon.svg",
  "readme": "README.md",
  "permissions": [{ "id": "site:read", "reason": "To say hello to the site by name." }],
  "backend": { "namespace": "Acme\\HelloWorld", "class": "Acme\\HelloWorld\\Plugin", "src": "backend/src" },
  "frontend": "frontend/dist/plugin.js"
}
```

DevDojo shows each permission and its `reason` before someone adds the plugin. Known ids:
`site:read`, `site:write`, `redirects:write`, `ai`, `network`, `google`. `backend.src` defaults
to `backend/src`, and the whole `backend/` folder ships, so it can keep files beside its code (the
SEO plugin keeps its fonts in `backend/resources`). The namespace is the plugin's own: `App\` and
`DevDojo\Plugin` are refused.

### The server side

`class Plugin extends \DevDojo\Plugin\Plugin`, with one method. Everything is registered there:

```php
<?php

namespace Acme\HelloWorld;

use DevDojo\Plugin\Hooks;
use DevDojo\Plugin\PluginException;
use DevDojo\Plugin\Registrar;
use DevDojo\Plugin\Site;
use Illuminate\Http\Request;

class Plugin extends \DevDojo\Plugin\Plugin
{
    public function register(Registrar $plugin): void
    {
        // GET api/sites/{site}/plugins/hello-world/hello
        $plugin->get('hello', fn (Site $site) => ['message' => 'Hello from '.$site->name()]);

        // POST …/greet. A PluginException becomes a clean refusal the editor shows.
        $plugin->post('greet', function (Site $site, Request $request) {
            $name = trim((string) $request->input('name'))
                ?: throw PluginException::invalid('Say who to greet.');
            $site->storage()->put('last', $name);

            return ['message' => "Hello, {$name}!"];
        });

        // Change every page a publish serves.
        $plugin->on(Hooks::PUBLISH_PAGE, fn (string $html, Site $site, array $page) =>
            str_replace('</head>', '<meta name="hello" content="world"></head>', $html));
    }
}
```

What `Registrar` offers:

| Call | What it registers |
| --- | --- |
| `get/post/delete($path, fn)` | A route at `api/sites/{site}/plugins/{id}/{path}`, for the editor. `{param}` segments become arguments. GET needs a token that may read the site, the others one that may write it. `post($path, fn, ai: true)` also needs one that may use AI. |
| `web($method, $path, fn)` | A browser route at `plugins/{id}/web/{path}`: an OAuth return, a page someone opens. |
| `on($hook, fn)` | A hook (below). |
| `task($name, fn)` | Queued work, started with `$site->dispatch($name, $args)`. |
| `schedule($cron, fn)` | Runs for every site that has the plugin. |
| `config($key)` | What DevDojo's `config/plugins.php` › `config.{id}` gives the plugin (limits, API keys). |

The hooks:

| Hook | Handler | When |
| --- | --- | --- |
| `Hooks::INSTALLED` | `fn (Site $site)` | The site added the plugin. |
| `Hooks::UNINSTALLED` | `fn (Site $site)` | The site removed it. What it wrote stays. |
| `Hooks::FILE_SAVED` | `fn (Site $site, string $path)` | Any file of the draft was written. Keep it fast; queue a task for real work. |
| `Hooks::PUBLISH_PAGE` | `fn (string $html, Site $site, array $page): string` | A filter on each page a publish or an export serves. |
| `Hooks::PUBLISHED` | `fn (Site $site, array $publish)` | The site was just published. |

A hook only runs for sites that added the plugin, and a handler that throws is reported and skipped:
one plugin can never break a save or a publish.

`Site` is the plugin's whole view of a site: `name()`, `slug()`, `liveUrl()`, `pages()`,
`render($url)` (a page as a visitor gets it), `files()`, `read($path)`, `write($path, $content)`,
`edit(fn)` (several writes, one undo point), `updatePage()`, `redirects()`, `saveRedirects()`,
`storage()` (the plugin's own settings for this site; `put($key, $value, secret: true)` encrypts),
`cache()`, `net()` (outside requests and a safe link prober), `ai()`, `dispatch()`, `url()`,
`callbackUrl()`/`oauthState()` for OAuth, `ownerIsPro()`/`upgradeUrl()` for paid features.
Every write goes through DevDojo's file rules and keeps an undo point.

### The editor side

The bundle's default export is `definePlugin({...})`, written in React and TypeScript against
`@devdojo/plugin-kit` (copied into `frontend/kit/`):

```tsx
import { Button, Modal, definePlugin, type PluginDialogProps } from '@devdojo/plugin-kit';
import { Hand } from 'lucide-react';
import { useEffect, useState } from 'react';

function Hello({ ctx }: PluginDialogProps) {
  const [message, setMessage] = useState('…');
  useEffect(() => void ctx.api.get<{ message: string }>('hello').then((r) => setMessage(r.message)), [ctx]);

  return (
    <Modal title="Hello World" onClose={ctx.closeDialog}
      footer={<Button onClick={() => ctx.api.post('greet', { name: 'you' }).then(() => ctx.toast('Greeted!'))}>Greet</Button>}>
      <p className="p-5 text-sm text-ink">{message}</p>
    </Modal>
  );
}

export default definePlugin({
  menu: [{ id: 'hello', label: 'Say Hello', icon: Hand, dialog: 'hello' }],
  palette: [{ id: 'hello', label: 'Say Hello', keywords: 'greet wave', dialog: 'hello' }],
  dialogs: { hello: Hello },
});
```

Where a plugin can show up:

| Key | Where |
| --- | --- |
| `menu` | Under **menu › Plugins**. One item opens directly; more make a submenu. |
| `palette` | In search (⌘K). |
| `dialogs` | Dialogs, opened by `{ dialog: id }` or `ctx.openDialog(id, props)`. |
| `views` | A whole view in place of the canvas, at `/{site}/plugin/{id}/{view}` (the SEO plugin is one). |
| `slots['style.section']` | A small part under the Style tab's details of the selected section. |
| `slots['style.page']` | The same, for the open page. |
| `slots['site.notices']` | A notice over the canvas. |

Each part is handed `ctx`: `site`, `pages`, `api.get/post/delete` (only the plugin's own routes;
a refusal rejects with its `status`, `error`, `message` and `upgradeUrl`), `toast`, `askAgent`
(hand a request to the AI), `openDialog`/`closeDialog`, `openView`, `openCanvas(url)`,
`openExternal(url)` and `refreshSite()` after the plugin changed files. The editor's own `Button`,
`Modal`, `Section`, `Row`, `Field`, `Switch`, `Segmented`, `Tabs` and `Tab` come from the kit, and
Tailwind classes use the editor's theme (`text-ink`, `bg-panel`, `border-line`…), so a plugin
looks like the rest of DevDojo. React is the editor's own; it is never bundled.

Build it:

```sh
cd frontend
npm install
npm run build   # dist/plugin.js: your code and its CSS, in one file (2 MB at most)
```

Commit `dist/plugin.js`: DevDojo runs the built file, not the source.

### Shipping

**Releases are tags.** DevDojo runs a plugin at a pinned tag (`v` plus the manifest's `version`),
never at the head of `main`. `php artisan plugins:sync` downloads each listed plugin at its tag,
validates the manifest, and keeps the manifest, icon, README, `backend/` and `plugin.js`. A new
version ships by tagging a release and moving the pin in `config/plugins.php`.

While writing one, list it in `config/plugins.php` › `first_party` (`'hello-world' => ['repo' =>
'you/hello-world', 'ref' => 'v1.0.0']`), then sync it straight from a local clone:

```sh
php artisan plugins:sync --plugin=hello-world --local=../hello-world
```

## License

MIT
