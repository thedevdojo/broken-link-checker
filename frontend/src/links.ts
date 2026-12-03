/**
 * What the plugin's server side answers (`GET links`, `POST links/fix`, `POST links/redirect`),
 * as the dialog keeps it, and the request that hands chosen links to the Assistant.
 */

/** A link to a page of the site, a file a page loads, a `#section`, or another website. */
export type LinkKind = 'page' | 'file' | 'anchor' | 'external';

export interface BrokenSiteLink {
  /** What a fix or a redirect names it by, for as long as it is on the list. */
  id: string;
  kind: LinkKind;
  /** `broken` is the site's or the other website's own answer. `unverified` is a website that could not be asked: it may work for a person. */
  state: 'broken' | 'unverified';
  /** Where it points: a path, a path and `#section`, or a whole address. */
  target: string;
  /** The link exactly as the page spells it, which is where an edit starts from. */
  raw: string;
  /** The words of the link, or the picture's description. */
  text: string;
  /** The addresses of the pages that carry it, home first. */
  pages: string[];
  reason: string;
  status: number | null;
  /** The files it is written in. Empty when a section or setting works it out, so it cannot be changed here. */
  sources: string[];
  /** A page of the site that is not there: a redirect can stand in for it. */
  redirectable: boolean;
  /** What it most likely meant, when the site has something close (`/about` for `/abuot`). */
  suggestion: string | null;
}

export interface LinkCheckProgress {
  status: 'queued' | 'running' | 'done' | 'failed';
  /** Reading the site's own pages, then asking other websites. */
  phase: 'pages' | 'external';
  done: number;
  total: number;
  message: string | null;
}

export interface LinkCheck {
  scan: LinkCheckProgress;
  checkedAt: string | null;
  summary: { pages: number; broken: number; unverified: number; truncated: boolean; skippedExternal: number } | null;
  results: BrokenSiteLink[];
}

export interface ApiLinkCheck {
  scan?: Partial<LinkCheckProgress>;
  checked_at?: string | null;
  summary?: { pages?: number; broken?: number; unverified?: number; truncated?: boolean; skipped_external?: number };
  results?: Array<Partial<BrokenSiteLink> & { id: string; target: string }>;
}

const KINDS: readonly LinkKind[] = ['page', 'file', 'anchor', 'external'];

const result = (raw: Partial<BrokenSiteLink> & { id: string; target: string }): BrokenSiteLink => ({
  id: raw.id,
  kind: KINDS.includes(raw.kind as LinkKind) ? (raw.kind as LinkKind) : 'external',
  state: raw.state === 'unverified' ? 'unverified' : 'broken',
  target: raw.target,
  raw: raw.raw ?? raw.target,
  text: raw.text ?? '',
  pages: [...(raw.pages ?? [])],
  reason: raw.reason ?? '',
  status: typeof raw.status === 'number' ? raw.status : null,
  sources: [...(raw.sources ?? [])],
  redirectable: raw.redirectable === true,
  suggestion: typeof raw.suggestion === 'string' ? raw.suggestion : null,
});

export function readCheck(raw: ApiLinkCheck): LinkCheck {
  const done = raw.scan?.status === 'done';
  return {
    scan: {
      status: raw.scan?.status ?? 'failed',
      phase: raw.scan?.phase === 'external' ? 'external' : 'pages',
      done: raw.scan?.done ?? 0,
      total: raw.scan?.total ?? 0,
      message: raw.scan?.message ?? null,
    },
    checkedAt: raw.checked_at ?? null,
    summary: done
      ? {
          pages: raw.summary?.pages ?? 0,
          broken: raw.summary?.broken ?? 0,
          unverified: raw.summary?.unverified ?? 0,
          truncated: raw.summary?.truncated === true,
          skippedExternal: raw.summary?.skipped_external ?? 0,
        }
      : null,
    results: done ? (raw.results ?? []).map(result) : [],
  };
}

/** The check without a link that was just put right: the server's list now stands for the site after the fix. */
export function without(check: LinkCheck, id: string): LinkCheck {
  if (!check.summary) return check;
  const gone = check.results.find((link) => link.id === id);
  const field = gone?.state === 'unverified' ? 'unverified' : 'broken';
  return { ...check, results: check.results.filter((link) => link.id !== id), summary: { ...check.summary, [field]: Math.max(0, check.summary[field] - 1) } };
}

/** "On /", "On / and /about", "On /, /about and 3 more". */
export function onPages(pages: string[]): string {
  if (pages.length <= 2) return pages.length === 0 ? '' : `On ${pages.join(' and ')}`;
  return `On ${pages[0]}, ${pages[1]} and ${pages.length - 2} more`;
}

/**
 * The request that hands the links to the Assistant: each named with its words, where it points,
 * the pages it is on and why it fails, then what a good fix is for each kind, so the Assistant
 * does not simply delete them all.
 */
export function askAgentMessage(links: readonly BrokenSiteLink[]): string {
  const line = (link: BrokenSiteLink) => {
    const what = link.kind === 'file' ? `the file${link.text ? ` “${link.text}”` : ''} loaded from ${link.target}` : `the link${link.text ? ` “${link.text}”` : ''} to ${link.target}`;
    const hint = link.suggestion ? ` (probably meant ${link.suggestion})` : '';
    return `- ${onPages(link.pages)}, ${what}${hint}: ${link.reason}`;
  };
  return [
    `The Broken Link Checker found ${links.length === 1 ? 'this link' : `these ${links.length} links`} on my site. Please fix ${links.length === 1 ? 'it' : 'each one'}:`,
    ...links.map(line),
    '',
    'For a link to a page that is not there, point it at the closest page that is, or make the page if the site needs it. For a missing picture or file, use one the site has or take the reference out. For a missing section, add the id to the right section or point the link at one that exists. For a link to another website that is gone, find where the page went, and remove the link only if there is nowhere. Leave every other link as it is.',
  ].join('\n');
}
