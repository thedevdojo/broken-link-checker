/**
 * The contract between DevDojo's editor and a plugin's editor code. A plugin's bundle is one ES
 * module whose default export is `definePlugin({...})`; DevDojo imports it once the open site has
 * added the plugin, and puts what it declares where it says: items in the menu and the search,
 * dialogs, whole views beside the canvas, and small parts inside the editor's own panels (slots).
 *
 * Everything a plugin does to the site goes through its own server side (`ctx.api`, the routes
 * its PHP registered), so the editor never hands a plugin a token or a store.
 *
 * `PLUGIN_API` is this contract's version. A bundle names the one it was built for; DevDojo loads
 * one it knows and says so plainly for one it does not.
 */
import type { ComponentType, ReactNode } from 'react';

export const PLUGIN_API = 1;

/** The open site, as a plugin sees it. */
export interface PluginSite {
  slug: string;
  name: string;
  /** Where the published site is; null before it is published. */
  liveUrl: string | null;
  published: boolean;
  /** An App Mode site keeps its pages in a Laravel workspace. */
  appMode: boolean;
}

/** A refusal from the plugin's own server side: its HTTP status and the `error` word it sent. */
export interface PluginApiError extends Error {
  status: number;
  /** `invalid`, `not-found`, `pro`, `plugin-not-installed`, or a word of the plugin's own. */
  error: string;
  /** Where to upgrade, for a refusal that a better plan lifts (`error: 'pro'`). */
  upgradeUrl: string | null;
  payload: Record<string, unknown>;
}

/** The routes the plugin's PHP registered (`$plugin->get('links', …)` is `api.get('links')`). */
export interface PluginApi {
  get<T = unknown>(path: string, query?: Record<string, string | number | boolean | undefined>): Promise<T>;
  post<T = unknown>(path: string, body?: unknown): Promise<T>;
  delete<T = unknown>(path: string): Promise<T>;
}

export interface PluginToastAction {
  label: string;
  run(): void;
}

/** What a plugin is handed: the open site, its own server side, and what it may ask the editor to do. */
export interface PluginContext {
  plugin: { id: string; name: string; version: string };
  site: PluginSite;
  /** The site's pages as the editor last read them, home first. */
  pages: { path: string; url: string | null; name: string; dynamic: boolean }[];
  api: PluginApi;
  toast(message: string, tone?: 'info' | 'error', action?: PluginToastAction): void;
  /** Hand a request to the Assistant, as if the person had typed it. */
  askAgent(prompt: string): void;
  /** Open one of this plugin's dialogs (`dialogs` below). */
  openDialog(id: string, props?: Record<string, unknown>): void;
  closeDialog(): void;
  /** Show one of this plugin's views (`views` below) in place of the canvas. */
  openView(id: string): void;
  /** Back to the canvas, on a page of the site by its address (`/about`) or from the start. */
  openCanvas(url?: string): void;
  /** Open an address in the person's browser. */
  openExternal(url: string): void;
  /** Read the site again after the plugin changed its files, so the canvas shows the change. */
  refreshSite(): Promise<void>;
}

/** An icon the editor draws at the size it needs: any lucide-react icon fits. */
export type PluginIcon = ComponentType<{ size?: number; className?: string }>;

/** What a menu item, a search result or a button of the editor does. Exactly one. */
export type PluginAction = { dialog: string; props?: Record<string, unknown> } | { view: string } | { run(ctx: PluginContext): void };

export type PluginMenuItem = PluginAction & {
  id: string;
  label: string;
  icon?: PluginIcon;
};

export type PluginPaletteItem = PluginAction & {
  id: string;
  label: string;
  /** Words a person might search for it by. */
  keywords?: string;
  icon?: PluginIcon;
};

export interface PluginDialogProps<P = Record<string, unknown>> {
  ctx: PluginContext;
  props: P;
}

export interface PluginView {
  title: string;
  icon?: PluginIcon;
  component: ComponentType<{ ctx: PluginContext }>;
}

/**
 * Places inside the editor's own panels where a plugin may add a small part. Each is handed the
 * context and what it is about:
 *
 *   style.section   under the Style tab's details of the selected section     { section: { id, name, file } }
 *   style.page      under the Style tab's details of the open page            { page: { path, url, name } }
 *   site.notices    over the canvas, beside DevDojo's own notices             {}
 */
export interface PluginSlotProps {
  'style.section': { section: { id: string; name: string; file: string | null } };
  'style.page': { page: { path: string; url: string | null; name: string } };
  'site.notices': {};
}

export type PluginSlotName = keyof PluginSlotProps;

export type PluginSlots = { [K in PluginSlotName]?: ComponentType<{ ctx: PluginContext } & PluginSlotProps[K]> };

export interface PluginDefinition {
  /** The contract the bundle was built for: `PLUGIN_API`. */
  api: number;
  /** Under the plugin's own name in the menu's Plugins. One item opens it directly; more make a submenu. */
  menu?: PluginMenuItem[];
  /** In the search (⌘K), under Plugins. */
  palette?: PluginPaletteItem[];
  /** Dialog id => what it shows. A dialog draws its own `Modal`, and closes with `ctx.closeDialog()`. */
  dialogs?: Record<string, ComponentType<PluginDialogProps<any>>>;
  /** View id => a whole view in place of the canvas, at `/{site}/plugin/{plugin}/{view}`. */
  views?: Record<string, PluginView>;
  slots?: PluginSlots;
  /** The plugin's stylesheet, put on the page while the plugin is loaded. The build fills it in. */
  css?: string;
}

/** What the editor puts on `globalThis.DevDojoPlugin` before it loads any bundle. */
export interface PluginHostGlobal {
  api: number;
  React: typeof import('react');
  jsxRuntime: typeof import('react/jsx-runtime');
  ui: Record<string, unknown>;
}

/** The editor's own parts, for a plugin to look like the rest of it. */
export interface PluginUiKit {
  Button: ComponentType<{ variant?: 'primary' | 'secondary' | 'ghost' | 'danger'; size?: 'sm' | 'md' | 'lg'; busy?: boolean } & import('react').ButtonHTMLAttributes<HTMLButtonElement>>;
  IconButton: ComponentType<{ label: string; active?: boolean; size?: 'sm' | 'md' } & import('react').ButtonHTMLAttributes<HTMLButtonElement>>;
  Modal: ComponentType<{ title: ReactNode; subtitle?: ReactNode; onClose(): void; width?: number; footer?: ReactNode; children?: ReactNode }>;
  Section: ComponentType<{ title: ReactNode; action?: ReactNode; children: ReactNode }>;
  Row: ComponentType<{ label: ReactNode; title?: string; children: ReactNode }>;
  Field: ComponentType<{ label: string; error?: string | null; hint?: ReactNode; children: ReactNode }>;
  Switch: ComponentType<{ checked: boolean; onChange(checked: boolean): void; label?: string; disabled?: boolean }>;
  Segmented: <T extends string>(props: { options: { value: T; label: ReactNode; title?: string; disabled?: boolean }[]; value: T | null; onChange(value: T): void; label?: string; className?: string }) => ReactNode;
  Tabs: ComponentType<{ label: string; children: ReactNode }>;
  Tab: ComponentType<{ active: boolean } & import('react').ButtonHTMLAttributes<HTMLButtonElement>>;
  cx(...parts: (string | false | null | undefined)[]): string;
}
