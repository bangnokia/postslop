import { useEffect, useRef, useState, type ReactNode } from "react";
import { accountOf, api, cleanUrl, handleOf, PLATFORM_NAMES, type Account, type Accounts, type Group, type Platform, type Post, type PostStatus } from "./api";
import { Icon } from "./components/icons";

const NAVIGATED = "postslop:navigated";

// Links from before routing by path, such as /#/posts/ID, open the same page.
if (window.location.hash.startsWith("#/")) {
  window.history.replaceState(null, "", window.location.hash.slice(1));
}

// A click on a link to one of the client's own pages changes the page without loading the client again.
document.addEventListener("click", (event) => {
  const link = (event.target as Element | null)?.closest?.("a");
  if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
  const href = link.getAttribute("href");
  if (!href?.startsWith("/") || href.startsWith("//") || link.target || link.hasAttribute("download")) return;
  if (/^\/(?:api|assets)\//.test(href)) return;
  event.preventDefault();
  go(href);
});

export function useRoute(): string[] {
  const read = () => window.location.pathname.split("/").filter(Boolean).map(decodeURIComponent);
  const [route, setRoute] = useState(read);
  useEffect(() => {
    const changed = () => setRoute(read());
    window.addEventListener("popstate", changed);
    window.addEventListener(NAVIGATED, changed);
    return () => {
      window.removeEventListener("popstate", changed);
      window.removeEventListener(NAVIGATED, changed);
    };
  }, []);
  return route;
}

// Calls tick every interval while active, for posts the queue is still publishing.
export function usePolling(active: boolean, tick: () => void, interval = 1500) {
  useEffect(() => {
    if (!active) return;
    const timer = window.setInterval(tick, interval);
    return () => window.clearInterval(timer);
  });
}

export function go(path: string) {
  if (path !== window.location.pathname) window.history.pushState(null, "", path);
  window.dispatchEvent(new Event(NAVIGATED));
}

// Any change to posts, from any page, drawer or modal, tells every open view to reload.
const CHANGED = "postslop:posts-changed";

export function postsChanged() {
  window.dispatchEvent(new Event(CHANGED));
}

export function usePostsChanged(reload: () => void) {
  const latest = useRef(reload);
  latest.current = reload;
  useEffect(() => {
    const listener = () => latest.current();
    window.addEventListener(CHANGED, listener);
    return () => window.removeEventListener(CHANGED, listener);
  }, []);
}

export interface AccountState {
  accounts?: Accounts;
  error?: string;
  // Asking the server, or waiting on an account the server is checking in the background.
  checking: boolean;
  refresh: () => void;
  // Shows the accounts an account change answered with.
  replace: (accounts: Accounts) => void;
  replaceAccount: (account: Account) => void;
  replaceGroups: (groups: Group[]) => void;
}

// Set up and turned on: the accounts the composer offers.
export const usable = (account?: { enabled: boolean; connected: boolean }) => Boolean(account?.enabled && account.connected);

export function useAccounts(): AccountState {
  const [accounts, setAccounts] = useState<Accounts>();
  const [error, setError] = useState<string>();
  const [loading, setLoading] = useState(true);
  const load = (refresh: boolean) => {
    setLoading(true);
    api
      .accounts(refresh)
      .then((value) => {
        setAccounts(value);
        setError(undefined);
      })
      .catch((reason: Error) => setError(reason.message))
      .finally(() => setLoading(false));
  };
  useEffect(() => load(false), []);
  // The server checks accounts on its queues and answers at once; ask again until every check has finished.
  const pending = Boolean(accounts?.accounts.some((account) => account.checking));
  usePolling(pending && !loading, () => {
    api
      .accounts()
      .then((value) => {
        setAccounts(value);
        setError(undefined);
      })
      .catch((reason: Error) => setError(reason.message));
  }, 2000);
  const checking = loading || pending;
  const replaceAccount = (account: Account) => setAccounts((current) => current ? {
    ...current,
    accounts: current.accounts.map((item) => item.id === account.id ? account : item),
  } : current);
  const replaceGroups = (groups: Group[]) => setAccounts((current) => (current ? { ...current, groups } : current));
  return { accounts, error, checking, refresh: () => load(true), replace: setAccounts, replaceAccount, replaceGroups };
}

export type Theme = "system" | "light" | "dark";

// The theme follows the system unless picked; the choice is a per-browser convenience.
export function useTheme(): [Theme, (theme: Theme) => void] {
  const [theme, setTheme] = useState<Theme>(() => {
    try {
      return (localStorage.getItem("postslop-theme") as Theme | null) ?? "system";
    } catch {
      return "system";
    }
  });
  useEffect(() => {
    if (theme === "system") document.documentElement.removeAttribute("data-theme");
    else document.documentElement.setAttribute("data-theme", theme);
    try {
      localStorage.setItem("postslop-theme", theme);
    } catch {
      // The choice simply is not remembered.
    }
  }, [theme]);
  return [theme, setTheme];
}

export function PlatformIcon({ platform, size = 20 }: { platform: Platform; size?: number }) {
  const style = { width: size, height: size };
  if (platform === "x")
    return (
      <span className="platform platform-x" style={style} aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="currentColor">
          <path d="M17.75 3h3.07l-6.7 7.66L22 21h-6.17l-4.83-6.32L5.47 21H2.4l7.17-8.2L2 3h6.33l4.37 5.77L17.75 3Zm-1.08 16.17h1.7L7.4 4.73H5.58l11.09 14.44Z" />
        </svg>
      </span>
    );
  if (platform === "bluesky")
    return (
      <span className="platform platform-bluesky" style={style} aria-hidden="true">
        <svg viewBox="0 0 32 32" fill="currentColor">
          <path d="M7 5c4 3 8 9 9 12 1-3 5-9 9-12 3-2 5-1 5 2 0 1-1 8-2 9-1 3-5 3-8 2 5 1 6 5 3 8-5 5-7-3-7-3s-2 8-7 3c-3-3-2-7 3-8-3 1-7 1-8-2C3 15 2 8 2 7c0-3 2-4 5-2Z" />
        </svg>
      </span>
    );
  if (platform === "linkedin")
    return (
      <span className="platform platform-linkedin" style={style} aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="currentColor">
          <path d="M20.45 20.45h-3.55v-5.57c0-1.33-.03-3.04-1.85-3.04-1.85 0-2.14 1.45-2.14 2.94v5.67H9.35V9h3.41v1.56h.05c.48-.9 1.64-1.85 3.37-1.85 3.6 0 4.27 2.37 4.27 5.46v6.28ZM5.34 7.43a2.06 2.06 0 1 1 0-4.13 2.06 2.06 0 0 1 0 4.13Zm1.78 13.02H3.56V9h3.56v11.45ZM22.23 0H1.77C.79 0 0 .77 0 1.73v20.54C0 23.23.79 24 1.77 24h20.45c.98 0 1.78-.77 1.78-1.73V1.73C24 .77 23.2 0 22.22 0Z" />
        </svg>
      </span>
    );
  if (platform === "threads")
    return (
      <span className="platform platform-threads" style={style} aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
          <path d="M20 7C18.8 3.8 16.2 2 12.1 2 6.1 2 3 5.9 3 12s3.1 10 9.1 10c5 0 8.4-2.8 8.4-6.5 0-3.4-2.9-5.3-7.4-5.3-3.3 0-5.1 1.5-5.1 3.6 0 1.9 1.4 3 3.3 3 2.7 0 4.3-2 4.3-5.7 0-3.2-1.3-5-3.8-5-1.7 0-3 .8-3.7 2" />
        </svg>
      </span>
    );
  if (platform === "instagram")
    return (
      <span className="platform platform-instagram" style={style} aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
          <rect x="3" y="3" width="18" height="18" rx="5" />
          <circle cx="12" cy="12" r="4" />
          <path d="M17.5 6.5h.01" />
        </svg>
      </span>
    );
  if (platform === "youtube")
    return (
      <span className="platform platform-youtube" style={style} aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="currentColor">
          <path d="M23 7.2a3 3 0 0 0-2.1-2.1C19 4.6 12 4.6 12 4.6s-7 0-8.9.5A3 3 0 0 0 1 7.2 31 31 0 0 0 .5 12a31 31 0 0 0 .5 4.8 3 3 0 0 0 2.1 2.1c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 0 0 2.1-2.1 31 31 0 0 0 .5-4.8 31 31 0 0 0-.5-4.8ZM9.7 15V9l5.8 3-5.8 3Z" />
        </svg>
      </span>
    );
  // dev-null.sh's own mark, from https://dev-null.sh/favicon.svg.
  return (
    <span className="platform platform-dev-null" style={style} aria-hidden="true">
      <svg viewBox="1.6 1.5 45 45">
        <path className="ink" d="M2 42h10L26 6H16Z" />
        <path className="accent" fillRule="evenodd" clipRule="evenodd" d="M17.81 43.5h13.22L46.19 4.5H32.97ZM22.19 40.5l12.84-33h6.78l-12.84 33Z" />
      </svg>
    </span>
  );
}

export const STATUS_LABELS: Record<PostStatus, string> = {
  draft: "Draft",
  scheduled: "Scheduled",
  queued: "Queued",
  publishing: "Publishing",
  published: "Published",
  partial: "Partly published",
  failed: "Not published",
  unknown: "Check result",
};

export function StatusBadge({ status }: { status: PostStatus }) {
  return <span className={`badge badge-${status}`}>{STATUS_LABELS[status]}</span>;
}

// Media needs the token, so it is fetched into an object URL that lives as long as the component.
function useMediaUrl(id: string): string | undefined {
  const [src, setSrc] = useState<string>();
  useEffect(() => {
    let url: string | undefined;
    let live = true;
    api
      .media(id)
      .then((blob) => {
        url = URL.createObjectURL(blob);
        if (live) setSrc(url);
      })
      .catch(() => {});
    return () => {
      live = false;
      if (url) URL.revokeObjectURL(url);
    };
  }, [id]);
  return src;
}

export function MediaThumb({ id, alt }: { id: string; alt: string }) {
  const src = useMediaUrl(id);
  return src ? <img className="thumb" src={src} alt={alt || "Attached image"} /> : <span className="thumb-loading" />;
}

export function MediaVideo({ id, alt }: { id: string; alt: string }) {
  const src = useMediaUrl(id);
  return src ? <video className="thumb" src={src} controls muted playsInline preload="metadata" aria-label={alt || "Attached video"} /> : <span className="thumb-loading" />;
}

// A card shows that a post has a video without downloading it; the post itself plays it.
export function VideoTile({ label = "Video" }: { label?: string }) {
  return (
    <span className="video-tile">
      <Icon name="play" size={20} />
      {label}
    </span>
  );
}

// Each destination's result, naming the account it went to.
export function Results({ post }: { post: Post }) {
  if (!post.results.length) return null;
  return (
    <ul className="results">
      {post.results.map((result) => {
        const url = cleanUrl(result.url);
        const handle = handleOf(accountOf(post, result.platform));
        return (
          <li key={result.platform} data-state={result.status}>
            <PlatformIcon platform={result.platform} size={18} />
            <span className="result-name">
              {PLATFORM_NAMES[result.platform]}
              {handle && <small className="result-handle">@{handle}</small>}
            </span>
            <span className="result-detail">{result.status === "published" ? "Published" : result.status === "queued" ? "Waiting" : result.status === "sending" ? "Sending…" : (result.error ?? result.status)}</span>
            {url && (
              <a className="btn btn-ghost btn-sm" href={url} target="_blank" rel="noopener noreferrer">
                View <Icon name="external" size={14} />
              </a>
            )}
          </li>
        );
      })}
    </ul>
  );
}

// Closes on Escape and keeps scrolling to the layer on top.
function useLayer(onClose: () => void) {
  const latest = useRef(onClose);
  latest.current = onClose;
  useEffect(() => {
    const key = (event: KeyboardEvent) => {
      if (event.key === "Escape") latest.current();
    };
    document.addEventListener("keydown", key);
    document.body.style.overflow = "hidden";
    return () => {
      document.removeEventListener("keydown", key);
      document.body.style.overflow = "";
    };
  }, []);
}

export function Drawer({ title, onClose, children }: { title: string; onClose: () => void; children: ReactNode }) {
  useLayer(onClose);
  return (
    <div className="layer" role="presentation" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
      <aside className="drawer" role="dialog" aria-modal="true" aria-label={title}>
        <header className="layer-header">
          <h2>{title}</h2>
          <button type="button" className="btn btn-ghost btn-icon btn-sm" aria-label="Close" onClick={onClose}>
            <Icon name="close" />
          </button>
        </header>
        <div className="layer-body">{children}</div>
      </aside>
    </div>
  );
}

export function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: ReactNode }) {
  useLayer(onClose);
  return (
    <div className="layer layer-center" role="presentation" onMouseDown={(event) => event.target === event.currentTarget && onClose()}>
      <section className="modal" role="dialog" aria-modal="true" aria-label={title}>
        <header className="layer-header">
          <h2>{title}</h2>
          <button type="button" className="btn btn-ghost btn-icon btn-sm" aria-label="Close" onClick={onClose}>
            <Icon name="close" />
          </button>
        </header>
        <div className="layer-body">{children}</div>
      </section>
    </div>
  );
}
