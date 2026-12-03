import { definePlugin } from '@devdojo/plugin-kit';
import { Unlink } from 'lucide-react';
import { BrokenLinksDialog } from './BrokenLinksDialog';

/**
 * The Broken Link Checker's editor side: one dialog, opened from the menu's Plugins and from the
 * search. Everything it reads and changes goes through the plugin's own server side (`ctx.api`).
 */
export default definePlugin({
  menu: [{ id: 'open', label: 'Broken Link Checker', icon: Unlink, dialog: 'check' }],
  palette: [{ id: 'open', label: 'Broken Link Checker', icon: Unlink, keywords: 'broken links dead 404 check fix missing images anchors redirect', dialog: 'check' }],
  dialogs: { check: BrokenLinksDialog },
});
