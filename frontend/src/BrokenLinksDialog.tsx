import { Button, Modal, cx, type PluginApiError, type PluginContext, type PluginDialogProps } from '@devdojo/plugin-kit';
import { CircleCheck, CornerDownRight, ExternalLink, FileX, Hash, LoaderCircle, Pencil, RefreshCw, Sparkles, Unlink } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { askAgentMessage, onPages, readCheck, without, type ApiLinkCheck, type BrokenSiteLink, type LinkCheck, type LinkCheckProgress, type LinkKind } from './links';

const KIND: Record<LinkKind, { label: string; icon: typeof Unlink }> = {
  page: { label: 'Page', icon: Unlink },
  file: { label: 'File', icon: FileX },
  anchor: { label: 'Section', icon: Hash },
  external: { label: 'Other website', icon: ExternalLink },
};

const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/** How often a running check is asked about. */
const POLL_MS = 1200;

interface Links {
  /** `checking` is waiting on the server (with `progress`). */
  status: 'idle' | 'checking' | 'ready' | 'error';
  progress: LinkCheckProgress | null;
  /** The last finished check, less the links put right since. Kept on show while checking again. */
  check: LinkCheck | null;
  error: string | null;
  /** The link a fix or a redirect is on its way for. */
  fixing: string | null;
}

const said = (error: unknown) => (error instanceof Error ? error.message : 'Something went wrong. Try again in a moment.');

/**
 * The check, read from the plugin's server side: it runs on DevDojo's queue, so a running one is
 * asked about again until it is done. A newer check, or the dialog closing, drops an older answer.
 */
function useLinks(ctx: PluginContext) {
  const [links, setLinks] = useState<Links>({ status: 'idle', progress: null, check: null, error: null, fixing: null });
  const latest = useRef(0);
  useEffect(() => () => void latest.current++, []);

  const check = useCallback(
    async (fresh = false) => {
      const mine = ++latest.current;
      setLinks((now) => ({ ...now, status: 'checking', error: null, progress: null }));
      for (let first = true; mine === latest.current; first = false) {
        let answer: LinkCheck;
        try {
          answer = readCheck(await ctx.api.get<ApiLinkCheck>('links', first && fresh ? { fresh: 1 } : undefined));
        } catch (error) {
          if (mine === latest.current) setLinks((now) => ({ ...now, status: 'error', error: said(error), progress: null }));
          return;
        }
        if (mine !== latest.current) return;
        if (answer.scan.status === 'done') return void setLinks((now) => ({ ...now, status: 'ready', check: answer, progress: null }));
        if (answer.scan.status === 'failed') return void setLinks((now) => ({ ...now, status: 'error', error: answer.scan.message ?? 'The links could not be checked. Try again in a moment.', progress: null }));
        setLinks((now) => ({ ...now, progress: answer.scan }));
        await new Promise((resolve) => setTimeout(resolve, POLL_MS));
      }
    },
    [ctx],
  );

  /** Put one link right, through `links/fix` or `links/redirect`. Resolves with why it could not be done, or null. */
  const fix = async (id: string, how: 'fix' | 'redirect', to: string): Promise<string | null> => {
    if (links.fixing) return 'One change at a time. Try again in a moment.';
    setLinks((now) => ({ ...now, fixing: id }));
    try {
      await ctx.api.post(`links/${how}`, { id, to });
      setLinks((now) => ({ ...now, check: now.check ? without(now.check, id) : null }));
      // The pages on the canvas show the change.
      await ctx.refreshSite();
      return null;
    } catch (error) {
      return (error as PluginApiError).message ?? said(error);
    } finally {
      setLinks((now) => ({ ...now, fixing: null }));
    }
  };

  return { links, check, fix };
}

/**
 * The Broken Link Checker (main menu › Plugins, and the search). DevDojo reads every page of the
 * draft as a visitor gets it and lists each link, picture, file and section link that leads
 * nowhere, once however many pages carry it. Each is put right here, where it is written, or sent
 * on with a redirect, or ticked and handed to the agent with the others. A link to another website
 * that could not be asked is listed apart: it may well work for a person.
 */
export function BrokenLinksDialog({ ctx }: PluginDialogProps) {
  const { links, check: checkLinks, fix } = useLinks(ctx);
  const closeDialog = ctx.closeDialog;
  const [ticked, setTicked] = useState<Set<string> | null>(null);
  const check = links.check;

  // Every opening asks: the server answers at once with the list it has for the draft as it is, or checks.
  useEffect(() => void checkLinks(), [checkLinks]);

  const broken = useMemo(() => check?.results.filter((link) => link.state === 'broken') ?? [], [check]);
  const unverified = useMemo(() => check?.results.filter((link) => link.state === 'unverified') ?? [], [check]);
  // Until something is ticked by hand, every broken link is.
  const chosen = ticked ?? new Set(broken.map((link) => link.id));
  const asked = check?.results.filter((link) => chosen.has(link.id)) ?? [];
  const toggle = (id: string) => {
    const next = new Set(chosen);
    if (next.has(id)) next.delete(id);
    else next.add(id);
    setTicked(next);
  };

  return (
    <Modal
      width={760}
      title="Broken Link Checker"
      subtitle="Every link, picture and file on your site that leads nowhere, read off the pages as visitors get them."
      onClose={closeDialog}
      footer={
        <div className="flex w-full items-center justify-between gap-3">
          <Button variant="ghost" busy={links.status === 'checking'} onClick={() => void checkLinks(true)}>
            <RefreshCw size={13} />
            Check Again
          </Button>
          <div className="flex items-center gap-2">
            <Button onClick={closeDialog}>Close</Button>
            <Button variant="primary" disabled={asked.length === 0 || links.fixing !== null} onClick={() => ctx.askAgent(askAgentMessage(asked))}>
              <Sparkles size={13} />
              {asked.length > 0 ? `Ask the Agent to Fix ${asked.length}` : 'Ask the Agent to Fix'}
            </Button>
          </div>
        </div>
      }
    >
      <div className="flex min-h-[260px] flex-col gap-4" data-broken-links="">
        <Status links={links} onRetry={() => void checkLinks()} />

        {check && (
          <>
            {broken.length > 0 && (
              <Group title={count(broken.length, 'broken link', 'broken links')}>
                {broken.map((link) => (
                  <LinkRow key={link.id} ctx={ctx} link={link} fixing={links.fixing} fix={fix} ticked={chosen.has(link.id)} onTick={() => toggle(link.id)} />
                ))}
              </Group>
            )}
            {unverified.length > 0 && (
              <Group title="Couldn’t be checked" note="These websites did not give a clear answer. Open each in your browser before changing anything.">
                {unverified.map((link) => (
                  <LinkRow key={link.id} ctx={ctx} link={link} fixing={links.fixing} fix={fix} ticked={chosen.has(link.id)} onTick={() => toggle(link.id)} />
                ))}
              </Group>
            )}
            {broken.length === 0 && unverified.length === 0 && links.status !== 'checking' && (
              <div className="flex flex-col items-center gap-2 py-10 text-center" role="status">
                <CircleCheck size={22} className="text-success" />
                <p className="text-sm font-medium text-ink">Every link leads somewhere</p>
                <p className="text-xs text-ink-3">{count(check.summary?.pages ?? 0, 'page', 'pages')} checked, with every link, picture and file on them.</p>
              </div>
            )}
          </>
        )}
      </div>
    </Modal>
  );
}

/** What the check is doing, or what it found, in one line. */
function Status({ links, onRetry }: { links: Links; onRetry: () => void }) {
  const summary = links.check?.summary;

  if (links.status === 'error') {
    return (
      <div role="alert" className="flex items-start justify-between gap-4 rounded-lg bg-danger-soft px-3 py-2.5">
        <p className="text-xs leading-relaxed text-danger">{links.error}</p>
        <Button size="sm" onClick={onRetry}>
          Try Again
        </Button>
      </div>
    );
  }

  if (links.status === 'checking' || links.status === 'idle') {
    const progress = links.progress;
    const words =
      progress?.phase === 'external'
        ? `Asking other websites${progress.total ? ` · ${progress.done} of ${progress.total}` : ''}`
        : `Reading your pages${progress?.total ? ` · ${progress.done} of ${progress.total}` : ''}`;
    const part = progress?.total ? progress.done / progress.total : null;
    return (
      <div aria-live="polite" className="flex flex-col gap-2">
        <p className="flex items-center gap-2 text-xs text-ink-2">
          <LoaderCircle size={14} className="animate-spin text-ink-3" />
          {words}
          <span className="text-ink-3">· you can keep working</span>
        </p>
        <div className="h-1 overflow-hidden rounded-full bg-hover">
          <div className={cx('h-full rounded-full bg-accent transition-[width] duration-300', part === null && 'w-1/4 animate-pulse')} style={part === null ? undefined : { width: `${Math.max(4, part * 100)}%` }} />
        </div>
      </div>
    );
  }

  if (!summary) return null;
  const extra = [
    summary.truncated ? 'Only the first pages were read: the site has more than are checked in one go.' : null,
    summary.skippedExternal > 0 ? `${count(summary.skippedExternal, 'link', 'links')} to other websites were left out: only the first few hundred are asked.` : null,
  ].filter(Boolean);

  return (
    <div className="flex flex-col gap-1.5" aria-live="polite">
      <p className="text-xs text-ink">
        <span className="font-medium">{summary.broken === 0 ? 'No broken links' : count(summary.broken, 'broken link', 'broken links')}</span>
        <span className="text-ink-3">
          {' '}
          on {count(summary.pages, 'page', 'pages')}
          {summary.unverified > 0 ? ` · ${summary.unverified} couldn’t be checked` : ''}
        </span>
      </p>
      {extra.map((line) => (
        <p key={line} className="text-[11.5px] text-ink-3">
          {line}
        </p>
      ))}
    </div>
  );
}

function Group({ title, note, children }: { title: string; note?: string; children: ReactNode }) {
  return (
    <section className="flex flex-col gap-2">
      <header>
        <h3 className="text-[11px] font-medium tracking-wide text-ink-3 uppercase">{title}</h3>
        {note && <p className="mt-0.5 text-[11.5px] text-ink-3">{note}</p>}
      </header>
      <ul className="flex flex-col overflow-hidden rounded-[10px] border border-line-strong">{children}</ul>
    </section>
  );
}

/** One link: what it is, where it is, why it fails, and the ways to put it right. */
function LinkRow({
  ctx,
  link,
  fixing,
  fix,
  ticked,
  onTick,
}: {
  ctx: PluginContext;
  link: BrokenSiteLink;
  fixing: string | null;
  fix: (id: string, how: 'fix' | 'redirect', to: string) => Promise<string | null>;
  ticked: boolean;
  onTick: () => void;
}) {
  const pages = ctx.pages;
  const [mode, setMode] = useState<'edit' | 'redirect' | null>(null);
  const [to, setTo] = useState('');
  const [problem, setProblem] = useState<string | null>(null);
  const kind = KIND[link.kind];
  const Icon = kind.icon;
  const busy = fixing === link.id;
  const editable = link.sources.length > 0;
  const targets = pages.filter((page) => page.url && page.url !== link.target && !page.dynamic);

  const run = async (how: 'edit' | 'redirect', value: string) => {
    setProblem(null);
    const why = await fix(link.id, how === 'edit' ? 'fix' : 'redirect', value);
    if (why) setProblem(why);
    return why === null;
  };
  const open = (how: 'edit' | 'redirect') => {
    setProblem(null);
    setMode(how);
    setTo(how === 'edit' ? (link.suggestion ?? link.raw) : (link.suggestion ?? targets[0]?.url ?? '/'));
  };

  return (
    <li className="flex gap-3 border-b border-line px-3 py-2.5 last:border-b-0" data-link={link.target}>
      <input type="checkbox" className="mt-1 shrink-0" checked={ticked} onChange={onTick} aria-label={`Ask the agent about ${link.target}`} />
      <div className="min-w-0 flex-1">
        <div className="flex items-center gap-2">
          <Icon size={13} className={cx('shrink-0', link.state === 'broken' ? 'text-danger' : 'text-proposal')} />
          <span className="shrink-0 text-[10.5px] font-medium text-ink-3">{kind.label}</span>
          {link.text && <span className="truncate text-xs font-medium text-ink">“{link.text}”</span>}
        </div>
        <p className="mt-1 truncate font-mono text-[11.5px] text-ink" data-selectable="" title={link.target}>
          {link.target}
        </p>
        <p className="mt-0.5 text-[11.5px] leading-normal text-ink-2">{link.reason}</p>
        <p className="mt-0.5 truncate text-[11px] text-ink-3" title={link.pages.join(', ')}>
          {onPages(link.pages)}
        </p>

        {mode === null && (
          <div className="mt-2 flex flex-wrap items-center gap-1.5">
            {link.suggestion && editable && (
              <Button size="sm" variant="primary" busy={busy} disabled={fixing !== null && !busy} onClick={() => void run('edit', link.suggestion!)} title={`Change the link to ${link.suggestion} wherever it is written`}>
                <CornerDownRight size={12} />
                Change to {link.suggestion}
              </Button>
            )}
            {editable ? (
              <Button size="sm" disabled={fixing !== null} onClick={() => open('edit')}>
                <Pencil size={12} />
                Edit Link
              </Button>
            ) : (
              <span className="text-[11px] text-ink-3">Worked out by a section or setting, so the agent can change it.</span>
            )}
            {link.redirectable && (
              <Button size="sm" disabled={fixing !== null} onClick={() => open('redirect')}>
                Add Redirect
              </Button>
            )}
            {link.kind === 'external' && (
              <Button size="sm" variant="ghost" onClick={() => ctx.openExternal(link.target)}>
                <ExternalLink size={12} />
                Open
              </Button>
            )}
          </div>
        )}

        {mode !== null && (
          <form
            className="mt-2 flex items-center gap-1.5"
            onSubmit={(event) => {
              event.preventDefault();
              void run(mode, to.trim()).then((done) => done && setMode(null));
            }}
          >
            {mode === 'redirect' && targets.length > 0 ? (
              <select className="dd-input min-w-0 flex-1 text-[11.5px]" aria-label="Send visitors to" value={to} onChange={(event) => setTo(event.target.value)}>
                {!targets.some((page) => page.url === to) && <option value={to}>{to}</option>}
                {targets.map((page) => (
                  <option key={page.path} value={page.url!}>
                    {page.name} ({page.url})
                  </option>
                ))}
              </select>
            ) : (
              <input
                autoFocus
                className="dd-input min-w-0 flex-1 font-mono text-[11.5px]"
                aria-label={mode === 'edit' ? 'New address for the link' : 'Send visitors to'}
                placeholder="/page, #section or https://…"
                value={to}
                onChange={(event) => setTo(event.target.value)}
              />
            )}
            <Button size="sm" variant="primary" type="submit" busy={busy} disabled={to.trim() === ''}>
              {mode === 'edit' ? 'Save' : 'Redirect'}
            </Button>
            <Button size="sm" variant="ghost" onClick={() => setMode(null)}>
              Cancel
            </Button>
          </form>
        )}
        {mode === 'edit' && link.pages.length > 1 && <p className="mt-1 text-[11px] text-ink-3">Changes it on all {link.pages.length} pages that carry it.</p>}
        {mode === 'redirect' && <p className="mt-1 text-[11px] text-ink-3">Visitors to {link.target} go there instead, on the draft and the live site, at once. The link stays as it is.</p>}

        {problem && (
          <p role="alert" className="mt-1.5 text-[11.5px] text-danger">
            {problem}
          </p>
        )}
      </div>
    </li>
  );
}
