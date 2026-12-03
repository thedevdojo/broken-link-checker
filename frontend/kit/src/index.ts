/**
 * `@devdojo/plugin-kit` as a plugin imports it. At build time it is bundled into the plugin; at
 * run time it reads what the editor put on `globalThis.DevDojoPlugin`, so the plugin shares the
 * editor's React and draws with the editor's own buttons and dialogs.
 */
import type { PluginDefinition, PluginHostGlobal, PluginUiKit } from './types';
import { PLUGIN_API } from './types';

export * from './types';

/** A plugin's whole editor side. The default export of its bundle. */
export function definePlugin(definition: Omit<PluginDefinition, 'api' | 'css'>): PluginDefinition {
  return { api: PLUGIN_API, css: typeof __PLUGIN_CSS__ === 'string' ? __PLUGIN_CSS__ : undefined, ...definition };
}

/** The plugin's stylesheet: the build (build.mjs) puts it here. */
declare const __PLUGIN_CSS__: string | undefined;

const host = (globalThis as { DevDojoPlugin?: PluginHostGlobal }).DevDojoPlugin;
const ui = (host?.ui ?? {}) as unknown as PluginUiKit;

export const Button = ui.Button;
export const IconButton = ui.IconButton;
export const Modal = ui.Modal;
export const Section = ui.Section;
export const Row = ui.Row;
export const Field = ui.Field;
export const Switch = ui.Switch;
export const Segmented = ui.Segmented;
export const Tabs = ui.Tabs;
export const Tab = ui.Tab;
export const cx: PluginUiKit['cx'] = (...parts) => parts.filter(Boolean).join(' ');
